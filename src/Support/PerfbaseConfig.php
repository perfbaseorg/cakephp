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
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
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

        return [
            'api_key' => $config['api_key'],
            'api_url' => $config['api_url'],
            'flags' => (int)$config['flags'],
            'timeout' => (int)$config['timeout'],
            'proxy' => $config['proxy'] ?: null,
        ];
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
     * @param array<string, mixed> ...$layers
     * @return array<string, mixed>
     */
    public static function merge(array ...$layers): array
    {
        $merged = [];
        $hasStatusCodeOverride = false;
        $statusCodeOverride = null;

        foreach ($layers as $layer) {
            $merged = array_replace_recursive($merged, $layer);

            if (array_key_exists('profile_http_status_codes', $layer)) {
                $statusCodeOverride = $layer['profile_http_status_codes'];
                $hasStatusCodeOverride = true;
            }
        }

        if ($hasStatusCodeOverride) {
            $merged['profile_http_status_codes'] = $statusCodeOverride;
        }

        return $merged;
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
