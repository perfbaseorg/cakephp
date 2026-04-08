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

        self::$cache = array_replace_recursive(self::defaults(), $configured);

        return self::$cache;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function mergeAndWrite(array $config): void
    {
        Configure::write('Perfbase', array_replace_recursive(self::defaults(), $config));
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
