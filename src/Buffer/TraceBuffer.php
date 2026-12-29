<?php

namespace Perfbase\CakePHP\Buffer;

use Cake\Cache\Cache;
use Cake\Log\Log;
use Cake\Utility\Text;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\SDK\Exception\PerfbaseException;

/**
 * Finished traces that wait for `bin/cake perfbase sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    private static bool $problemReported = false;

    private static int $fullLoggedAt = 0;

    /**
     * The store of the configured mode, or null when traces are sent at once:
     * in `sync` mode, and when the settings cannot be used.
     *
     * @throws PerfbaseException Only in debug mode, for unusable settings.
     */
    public static function make(): ?self
    {
        $mode = self::setting('mode');

        if ($mode === 'database') {
            return new DatabaseBuffer();
        }

        $problem = self::problem();

        if ($mode === 'file' && $problem === null) {
            return new FileBuffer();
        }

        if ($problem !== null && !self::$problemReported) {
            self::$problemReported = true;

            if (!empty(PerfbaseConfig::get()['debug'])) {
                throw new PerfbaseException($problem);
            }

            self::log($problem);
        }

        return null;
    }

    /**
     * Why the configured mode cannot be used, or null when it can.
     */
    public static function problem(): ?string
    {
        $mode = self::setting('mode');

        if ($mode === null || $mode === '' || $mode === 'sync' || $mode === 'database') {
            return null;
        }

        if ($mode !== 'file') {
            return 'unknown sending.mode, using sync. Use sync, database or file.';
        }

        $problem = FileBuffer::pathProblem(self::setting('file.path'));

        return $problem === null ? null : "sending.file.path $problem, using sync.";
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
                if ($this->cachedBytes() + strlen($payload) > self::limit('max_megabytes', 100) * 1048576) {
                    $this->logFull();

                    return;
                }

                $this->write([
                    'id' => Text::uuid(),
                    'w' => $wireVersion,
                    'v' => $extensionVersion,
                    't' => gmdate('Y-m-d\TH:i:s\Z'),
                ], $payload);
            });
        } catch (\Throwable $exception) {
            $message = sprintf('a trace could not be stored (%s).', self::reason($exception));

            if (!empty(PerfbaseConfig::get()['debug'])) {
                throw new PerfbaseException($message);
            }

            self::log($message);
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /**
     * What may be said about a failure: a database error, for one, quotes the whole trace.
     */
    public static function reason(\Throwable $exception): string
    {
        return $exception instanceof BufferException ? $exception->getMessage() : get_class($exception);
    }

    /**
     * Run the storing of a trace so that its failure stays its own.
     */
    protected function isolated(\Closure $store): void
    {
        $store();
    }

    /**
     * What a trace adds to the body of a request, at most.
     */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    public static function maxAgeSeconds(): int
    {
        return (int)(self::limit('max_age_hours', 24) * 3600);
    }

    public static function log(string $message): void
    {
        $config = PerfbaseConfig::get();

        if (array_key_exists('log_errors', $config) && !$config['log_errors']) {
            return;
        }

        $message = 'Perfbase: ' . $message;

        try {
            if (Log::warning($message)) {
                return;
            }
        } catch (\Throwable $exception) {
            // Fall back to PHP's own log.
        }

        error_log($message);
    }

    /**
     * Add up the size again, so that requests see what was just sent.
     */
    public function renewCachedBytes(): void
    {
        try {
            Cache::write($this->cacheKey('bytes'), [time(), $this->bytes()]);
        } catch (\Throwable $exception) {
            // The cache only saves time.
        }
    }

    /**
     * The total size, at most about 10 seconds old, so that requests don't add
     * it up each time. A cache config has one lifetime for all its entries,
     * so the time is kept beside the value.
     */
    private function cachedBytes(): int
    {
        try {
            $cached = Cache::read($this->cacheKey('bytes'));

            if (is_array($cached) && time() - $cached[0] < 10) {
                return (int)$cached[1];
            }
        } catch (\Throwable $exception) {
            return $this->bytes();
        }

        $bytes = $this->bytes();

        try {
            Cache::write($this->cacheKey('bytes'), [time(), $bytes]);
        } catch (\Throwable $exception) {
            // The cache only saves time.
        }

        return $bytes;
    }

    private function logFull(): void
    {
        $last = self::$fullLoggedAt;

        try {
            $last = max($last, (int)Cache::read($this->cacheKey('full')));
        } catch (\Throwable $exception) {
            // Then once an hour for each process.
        }

        if (time() - $last < 3600) {
            return;
        }

        self::$fullLoggedAt = time();

        try {
            Cache::write($this->cacheKey('full'), time());
        } catch (\Throwable $exception) {
            // As above.
        }

        self::log('the trace buffer is full, new traces are dropped. Is `bin/cake perfbase sync` running?');
    }

    private function cacheKey(string $name): string
    {
        return 'perfbase_' . $name . '_' . md5($this->identity());
    }

    /**
     * @return mixed
     */
    protected static function setting(string $path)
    {
        $value = PerfbaseConfig::get()['sending'] ?? [];

        foreach (explode('.', $path) as $key) {
            if (!is_array($value)) {
                return null;
            }

            $value = $value[$key] ?? null;
        }

        return $value;
    }

    private static function limit(string $key, int $default): float
    {
        $value = self::setting($key);

        return is_numeric($value) && $value > 0 ? (float)$value : $default;
    }

    /**
     * Which buffer this is, so that two of them never share a cached size.
     */
    abstract protected function identity(): string;

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /**
     * The payload of the trace that came last, left where it is.
     */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /**
     * Free again whatever is still claimed with this token.
     */
    abstract public function release(string $token): void;

    /**
     * @param array<int, int|string> $keys
     */
    abstract public function delete(array $keys): void;

    /**
     * Delete unclaimed traces older than the given time, return how many.
     */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
