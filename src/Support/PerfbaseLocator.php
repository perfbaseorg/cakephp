<?php

namespace Perfbase\CakePHP\Support;

use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;

class PerfbaseLocator
{
    /**
     * @var callable|null
     */
    private static $factory = null;

    private static ?Perfbase $instance = null;

    private static ?ExtensionInterface $extension = null;

    /**
     * For tests: stands in for the native extension.
     */
    public static function setExtension(?ExtensionInterface $extension): void
    {
        self::$extension = $extension;
        self::$instance = null;
    }

    public static function extension(): ExtensionInterface
    {
        return self::$extension ?? new PerfbaseExtension();
    }

    /**
     * @param callable|null $factory
     */
    public static function setFactory($factory): void
    {
        self::$factory = $factory;
        self::$instance = null;
    }

    public static function clear(): void
    {
        self::$factory = null;
        self::$instance = null;
        self::$extension = null;
    }

    public static function get(): ?Perfbase
    {
        if (self::$instance instanceof Perfbase) {
            return self::$instance;
        }

        $config = PerfbaseConfig::get();
        if (empty($config['enabled']) || empty($config['api_key'])) {
            return null;
        }

        try {
            if (is_callable(self::$factory)) {
                $client = call_user_func(self::$factory, $config);
                self::$instance = $client instanceof Perfbase ? $client : null;

                return self::$instance;
            }

            self::$instance = new Perfbase(Config::fromArray(PerfbaseConfig::sdkConfig()), self::$extension);

            return self::$instance;
        } catch (\Throwable $exception) {
            if (!array_key_exists('log_errors', $config) || $config['log_errors']) {
                error_log(sprintf('Perfbase profiling error in sdk_init: %s', $exception->getMessage()));
            }

            return null;
        }
    }
}
