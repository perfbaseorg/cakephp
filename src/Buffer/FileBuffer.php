<?php

namespace Perfbase\CakePHP\Buffer;

/**
 * One file per trace: a JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 */
class FileBuffer extends TraceBuffer
{
    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    /**
     * What is wrong with the folder, or null. It must never be reachable from
     * the web.
     *
     * @param mixed $path
     */
    public static function pathProblem($path): ?string
    {
        if (!is_string($path) || $path === '') {
            return 'is not set';
        }

        if (preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path) !== 1 || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path) === 1) {
            return 'must be a full path without ".."';
        }

        if (defined('WWW_ROOT')) {
            $web = self::resolve((string)constant('WWW_ROOT'));

            if (strpos(self::resolve($path) . '/', $web . '/') === 0) {
                return 'is inside the web folder';
            }
        }

        return null;
    }

    /**
     * The path with every symlink followed, as far as it exists.
     */
    private static function resolve(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $rest = '';

        while (($real = realpath($path)) === false && dirname($path) !== $path) {
            $rest = '/' . basename($path) . $rest;
            $path = dirname($path);
        }

        return rtrim(str_replace('\\', '/', $real === false ? $path : $real), '/') . $rest;
    }

    protected function identity(): string
    {
        // Each server has its own files, also when the cache is shared.
        return gethostname() . ':' . $this->directory();
    }

    protected function write(array $header, string $payload): void
    {
        $directory = $this->directory();
        $this->createDirectory($directory);

        $line = json_encode($header + ['s' => strlen($payload)]) . "\n";
        $temporary = $directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';

        try {
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) {
                throw new BufferException('Cannot create the trace file');
            }

            // Before anything is in it.
            @chmod($temporary, 0600);
            // In two parts, so that the payload is not copied.
            $written = (int)@fwrite($handle, $line) + (int)@fwrite($handle, $payload);
            $closed = fclose($handle);

            if ($written !== strlen($line) + strlen($payload) || !$closed) {
                throw new BufferException('Short write');
            }

            if (!@rename($temporary, $directory . '/' . $name)) {
                throw new BufferException('Cannot rename the trace file');
            }
        } finally {
            // Still there only if something above failed.
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        clearstatcache();
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int)@filesize($path);
        }

        return $bytes;
    }

    public function newest(): ?string
    {
        $path = array_key_last($this->files());
        $content = $path === null ? false : @file_get_contents($path);
        $header = $content === false ? false : strpos($content, "\n");

        if ($content === false || $header === false) {
            return null;
        }

        return (string)substr($content, $header + 1);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            clearstatcache(true, $path);
            $bytes += self::bytesInRequest((int)@filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory() . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string)fgets($handle), true);
            $payload = (string)stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !is_string($header['id'] ?? null)
                || !is_int($header['w'] ?? null)
                || !is_string($header['v'] ?? null)
                || !is_string($header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
                || self::header($header) === null
            ) {
                @unlink($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory() . '/' . $file['name']);
            }
        }
    }

    public function delete(array $keys): void
    {
        foreach ($keys as $path) {
            @unlink((string)$path);
        }
    }

    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        clearstatcache();
        foreach ($this->temporaryFiles() as $path) {
            if ((int)@filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        foreach ($this->temporaryFiles() as $path) {
            @unlink($path);
        }

        return $cleared;
    }

    private function directory(): string
    {
        return rtrim((string)self::setting('file.path'), '/');
    }

    private function createDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new BufferException('Cannot create the trace folder');
        }

        @chmod($directory, 0700);
        @file_put_contents($directory . '/.gitignore', "*\n");
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        $directory = $this->directory();
        clearstatcache();

        if (!is_dir($directory)) {
            return [];
        }

        $names = @scandir($directory);
        if ($names === false) {
            throw new BufferException('Cannot read the trace folder. Run `perfbase sync` as the user of your app.');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int)substr($match[2], 0, -6),
                    'until' => (int)($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /**
     * @return array<int, string>
     */
    private function temporaryFiles(): array
    {
        return glob($this->directory() . '/*.tmp') ?: [];
    }
}
