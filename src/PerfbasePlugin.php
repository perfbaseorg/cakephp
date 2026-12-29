<?php

namespace Perfbase\CakePHP;

use Cake\Console\CommandCollection;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManager;
use Cake\Http\MiddlewareQueue;
use Perfbase\CakePHP\Command\PerfbaseClearCommand;
use Perfbase\CakePHP\Command\PerfbaseShowCommand;
use Perfbase\CakePHP\Command\PerfbaseSyncCommand;
use Perfbase\CakePHP\Event\Cake5ConsoleListener;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;

class PerfbasePlugin extends BasePlugin
{
    private static ?Cake5ConsoleListener $consoleListener = null;

    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        $this->loadDefaultConfig();

        if (PerfbaseConfig::enabled()) {
            $this->registerConsoleListener();
        }
    }

    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        $middlewareQueue = parent::middleware($middlewareQueue);

        if (PerfbaseConfig::enabled()) {
            $middlewareQueue->add(new PerfbaseMiddleware());
        }

        return $middlewareQueue;
    }

    public function console(CommandCollection $commands): CommandCollection
    {
        // Also when profiling is off, so that what is waiting can still be sent.
        return $commands->addMany([
            PerfbaseSyncCommand::defaultName() => PerfbaseSyncCommand::class,
            PerfbaseClearCommand::defaultName() => PerfbaseClearCommand::class,
            PerfbaseShowCommand::defaultName() => PerfbaseShowCommand::class,
        ]);
    }

    public function services(ContainerInterface $container): void
    {
        // For `perfbase show --run`, which builds a command itself.
        PerfbaseShowCommand::$container = $container;
    }

    public static function resetForTests(): void
    {
        if (self::$consoleListener !== null) {
            EventManager::instance()->off(self::$consoleListener);
            self::$consoleListener = null;
        }

        ConsoleCommandLifecycle::resetActive();
        PerfbaseShowCommand::$container = null;
        PerfbaseConfig::clearCache();
        PerfbaseLocator::clear();
    }

    private function loadDefaultConfig(): void
    {
        $defaults = require dirname(__DIR__) . '/config/perfbase.php';
        $configured = Configure::read('Perfbase');
        $appConfig = $this->readAppConfig();

        if (!is_array($configured)) {
            $configured = [];
        }

        Configure::write('Perfbase', PerfbaseConfig::merge($defaults['Perfbase'], $appConfig, $configured));
        PerfbaseConfig::clearCache();
    }

    private function registerConsoleListener(): void
    {
        if (self::$consoleListener !== null) {
            return;
        }

        self::$consoleListener = new Cake5ConsoleListener();
        EventManager::instance()->on(self::$consoleListener);
    }

    /**
     * @return array<string, mixed>
     */
    private function readAppConfig(): array
    {
        if (!defined('CONFIG')) {
            return [];
        }

        $path = rtrim((string)CONFIG, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'perfbase.php';
        if (!is_file($path)) {
            return [];
        }

        $config = require $path;
        if (!is_array($config)) {
            return [];
        }

        if (isset($config['Perfbase']) && is_array($config['Perfbase'])) {
            return $config['Perfbase'];
        }

        return $config;
    }
}
