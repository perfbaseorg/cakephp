<?php

namespace Perfbase\CakePHP\Support;

use Cake\Core\Configure;
use Perfbase\SDK\FeatureFlags;

class PerfbaseConfig
{
    /**
     * @var array<string, mixed>|null
     */
    private static ?array $cache = null;

    /**
     * Long-running commands excluded from console profiling by default. A
     * worker, dev server or REPL would otherwise be one trace that never ends.
     *
     * - `queue worker`: cakephp/queue and dereuromark/cakephp-queue
     * - `worker`: cakephp/queue's short name for `queue worker`
     * - `queue run`: dereuromark/cakephp-queue
     * - `server`: CakePHP's built-in development server
     * - `console`: the interactive REPL (cakephp/repl)
     */
    public const LONG_RUNNING_COMMANDS = ['queue worker', 'worker', 'queue run', 'server', 'console'];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'debug' => false,
            'log_errors' => true,
            'api_key' => null,
            'api_url' => 'https://ingress.perfbase.cloud',
            'sample_rate' => 0.1,
            'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
            'timeout' => 10,
            'proxy' => null,
            'flags' => FeatureFlags::DefaultFlags,
            'environment' => 'production',
            'app_version' => '',
            'sending' => [
                'mode' => 'sync',
                'max_megabytes' => 100,
                'max_age_hours' => 24,
                'database' => [
                    'connection' => null,
                    'table' => 'perfbase_traces',
                ],
                'file' => [
                    'path' => defined('ROOT') ? ROOT . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'perfbase' : null,
                ],
            ],
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => self::LONG_RUNNING_COMMANDS,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $configured = Configure::read('Perfbase');
        if (!is_array($configured)) {
            $configured = [];
        }

        self::$cache = self::merge(self::defaults(), $configured);

        return self::$cache;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function mergeAndWrite(array $config): void
    {
        Configure::write('Perfbase', self::merge(self::defaults(), $config));
        self::clearCache();
    }

    public static function clearCache(): void
    {
        self::$cache = null;
        PerfbaseLocator::clear();
    }

    public static function enabled(): bool
    {
        $config = self::get();

        return !empty($config['enabled']) && is_string($config['api_key']) && $config['api_key'] !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public static function sdkConfig(): array
    {
        $config = self::get();

        // Values often come from env() and arrive as strings ("12", ""); the
        // SDK Config is type-strict, so normalise them first.
        return [
            'api_key' => self::stringOrNull($config['api_key'] ?? null),
            'api_url' => self::stringOrNull($config['api_url'] ?? null) ?? 'https://ingress.perfbase.cloud',
            'flags' => self::intOrDefault($config['flags'] ?? null, FeatureFlags::DefaultFlags),
            'timeout' => self::intOrDefault($config['timeout'] ?? null, 10),
            'proxy' => self::stringOrNull($config['proxy'] ?? null),
        ];
    }

    /**
     * @param mixed $value
     */
    private static function stringOrNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param mixed $value
     */
    private static function intOrDefault($value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            return (int)$value;
        }

        return $default;
    }

    /**
     * @return array<string>
     */
    public static function includePatterns(string $context): array
    {
        return self::readPatternList('include', $context);
    }

    /**
     * @return array<string>
     */
    public static function excludePatterns(string $context): array
    {
        return self::readPatternList('exclude', $context);
    }

    /**
     * @return array<int>
     */
    public static function profileHttpStatusCodes(): array
    {
        $config = self::get();
        $statusCodes = $config['profile_http_status_codes'] ?? [...range(200, 299), ...range(500, 599)];

        if (!is_array($statusCodes)) {
            return [...range(200, 299), ...range(500, 599)];
        }

        $normalized = [];

        foreach ($statusCodes as $statusCode) {
            if (is_int($statusCode)) {
                $normalized[] = $statusCode;
                continue;
            }

            if (is_string($statusCode) && ctype_digit($statusCode)) {
                $normalized[] = (int)$statusCode;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Merge config layers. Associative arrays are merged recursively; lists
     * (pattern lists, status codes) are replaced as a whole, so an override
     * such as `'exclude' => ['console' => []]` really clears the defaults.
     *
     * @param array<string, mixed> ...$layers
     * @return array<string, mixed>
     */
    public static function merge(array ...$layers): array
    {
        $merged = [];

        foreach ($layers as $layer) {
            $merged = self::mergeLayer($merged, $layer);
        }

        return $merged;
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $layer
     * @return array<mixed>
     */
    private static function mergeLayer(array $base, array $layer): array
    {
        foreach ($layer as $key => $value) {
            if (is_array($value) && !self::isList($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = self::mergeLayer($base[$key], $value);
                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param array<mixed> $value
     */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @return array<string>
     */
    private static function readPatternList(string $bucket, string $context): array
    {
        $config = self::get();
        $patterns = $config[$bucket][$context] ?? [];

        if (!is_array($patterns)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $patterns), static function ($value): bool {
            return $value !== '';
        }));
    }
}
