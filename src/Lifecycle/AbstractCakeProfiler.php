<?php

namespace Perfbase\CakePHP\Lifecycle;

use Perfbase\CakePHP\Buffer\TraceBuffer;
use Perfbase\CakePHP\Support\ErrorHandler;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use RuntimeException;

abstract class AbstractCakeProfiler
{
    use ErrorHandler;

    protected ?Perfbase $perfbase;

    /**
     * @var array<string, string>
     */
    protected array $attributes = [];

    protected string $spanName;

    /**
     * @var array<string, mixed>
     */
    protected array $config;

    protected bool $started = false;

    protected bool $stopped = false;

    /**
     * The lifecycle that owns the running trace, per SDK client. A lifecycle
     * started inside it (a command run from a request or from another command)
     * is part of that trace: it must not submit or reset it.
     *
     * @var array<string, AbstractCakeProfiler>
     */
    private static array $owners = [];

    /**
     * The traces of capture() while it runs.
     *
     * @var array<int, string>|null
     */
    private static ?array $captured = null;

    /**
     * @param array<string, mixed>|null $config
     */
    public function __construct(string $spanName, ?Perfbase $perfbase = null, ?array $config = null)
    {
        $this->spanName = $spanName;
        $this->config = $config ?: PerfbaseConfig::get();
        $this->perfbase = $perfbase ?: PerfbaseLocator::get();
    }

    public function startProfiling(): void
    {
        if ($this->started || $this->stopped || !$this->perfbase) {
            return;
        }

        $owner = self::$owners[spl_object_hash($this->perfbase)] ?? null;
        if ($owner !== null) {
            if ($owner->isStillRunning($this)) {
                return;
            }

            $owner->abandon();
        }

        try {
            if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            $this->perfbase->startTraceSpan($this->spanName);
            $this->started = true;
            self::$owners[spl_object_hash($this->perfbase)] = $this;
            $this->setDefaultAttributes();
        } catch (\Throwable $exception) {
            // A span that did not start is never stopped, and in debug mode
            // the caller does not get as far as stopping it.
            if (!$this->started || !empty($this->config['debug'])) {
                $this->stopped = true;
                $this->clearTrace();
            }

            $this->handleProfilingError($exception, $this->config, 'start');
        }
    }

    public function stopProfiling(): void
    {
        if (!$this->perfbase || !$this->started || $this->stopped) {
            return;
        }

        $this->stopped = true;

        try {
            foreach ($this->attributes as $key => $value) {
                $this->perfbase->setAttribute($key, $value);
            }

            if (!$this->perfbase->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if (self::$captured !== null) {
                self::$captured[] = $this->takeTrace($this->perfbase)['payload'];

                return;
            }

            $buffer = TraceBuffer::make();
            if ($buffer !== null) {
                $trace = $this->takeTrace($this->perfbase);
                $buffer->store($trace['payload'], $trace['version'], $trace['wire']);

                return;
            }

            $result = $this->perfbase->submitTrace();
            if (!$result->isSuccess()) {
                $this->handleSubmitFailure($result);
            }
        } catch (\Throwable $exception) {
            $this->handleProfilingError($exception, $this->config, 'stop');
        } finally {
            // The extension keeps a trace until it is reset, and the SDK only
            // resets after a successful upload.
            $this->clearTrace();
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate. A profile that did not end inside, because
     * its command threw or aborted, is finished, as `bin/cake` does at shutdown.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        $before = self::$owners;
        self::$captured = [];

        try {
            $run();

            foreach (self::$owners as $client => $owner) {
                if (($before[$client] ?? null) !== $owner) {
                    $owner->stopProfiling();
                }
            }

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    /**
     * Take the finished trace from the extension. The caller clears the trace,
     * also when this fails.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(Perfbase $perfbase): array
    {
        $extension = PerfbaseLocator::extension();

        // As submitTrace() does, so that both ways record the same.
        $perfbase->setAttribute('feature_flags', (string)$extension->getFlags());
        $payload = $perfbase->getTraceData();
        $version = $extension->getVersion();
        $wireVersion = $extension->getWireVersion();

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new RuntimeException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Whether the work this lifecycle measures can still be going on. A request
     * always ends in the middleware, so only commands can be left behind.
     *
     * @param AbstractCakeProfiler|null $next The lifecycle about to start, if any.
     */
    protected function isStillRunning(?AbstractCakeProfiler $next = null): bool
    {
        return true;
    }

    /**
     * Drop a profile that never ended: clear what it collected, send nothing.
     */
    protected function abandon(): void
    {
        if (!$this->started || $this->stopped) {
            return;
        }

        $this->stopped = true;
        $this->clearTrace();
    }

    /**
     * @internal
     */
    public static function resetActive(): void
    {
        self::$owners = [];
    }

    private function clearTrace(): void
    {
        if (!$this->perfbase) {
            return;
        }

        $client = spl_object_hash($this->perfbase);
        if ((self::$owners[$client] ?? null) === $this) {
            unset(self::$owners[$client]);
        }

        try {
            $this->perfbase->reset();
        } catch (\Throwable $exception) {
            $this->handleProfilingError($exception, $this->config, 'reset');
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                continue;
            }

            $this->setAttribute($key, (string)$value);
        }
    }

    /**
     * Records the class name only: messages can hold personal data, tokens or
     * SQL values.
     */
    public function setException(\Throwable $exception): void
    {
        // An anonymous class name carries a NUL byte and a file path.
        $this->setAttribute('exception', explode("\0", get_class($exception))[0]);
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string)$exitCode);
    }

    protected function setDefaultAttributes(): void
    {
        $hostname = gethostname();

        $this->setAttributes([
            'hostname' => is_string($hostname) ? $hostname : '',
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config['sample_rate'] ?? 0.1;

        if (!is_numeric($sampleRate)) {
            return false;
        }

        $sampleRate = (float)$sampleRate;

        if ($sampleRate <= 0.0) {
            return false;
        }

        if ($sampleRate >= 1.0) {
            return true;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    protected function getEnvironment(): string
    {
        return (string)($this->config['environment'] ?? '');
    }

    protected function getAppVersion(): string
    {
        return (string)($this->config['app_version'] ?? '');
    }

    protected function handleSubmitFailure(SubmitResult $result): void
    {
        $this->handleProfilingError(
            new RuntimeException(sprintf(
                'Trace submission failed (%s): %s',
                $result->getStatus(),
                $result->getMessage()
            )),
            $this->config,
            'submit'
        );
    }

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }

    abstract protected function shouldProfile(): bool;
}
