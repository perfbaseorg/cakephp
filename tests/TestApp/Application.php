<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Console\CommandCollection;
use Cake\Core\ContainerInterface;
use Cake\Http\BaseApplication;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\RouteBuilder;
use Perfbase\CakePHP\PerfbasePlugin;

/**
 * An application with this plugin and cakephp/migrations.
 */
class Application extends BaseApplication
{
    /** @var (callable(): void)|null Puts the fakes back: loading the plugin clears them. */
    public static $afterBootstrap = null;

    /** @var array<string, class-string> Commands that replace the plugin's. */
    public static array $commands = [];

    public function services(ContainerInterface $container): void
    {
        $container->add(Mailbox::class);
        $container->add(MailCommand::class)->addArgument(Mailbox::class);
    }

    public function bootstrap(): void
    {
        $this->addPlugin(PerfbasePlugin::class);
        $this->addPlugin('Migrations');
    }

    public function pluginBootstrap(): void
    {
        parent::pluginBootstrap();

        if (self::$afterBootstrap !== null) {
            call_user_func(self::$afterBootstrap);
        }
    }

    public function pluginConsole(CommandCollection $commands): CommandCollection
    {
        $commands = parent::pluginConsole($commands);
        foreach (self::$commands as $name => $class) {
            $commands->add($name, $class);
        }

        return $commands;
    }

    public function console(CommandCollection $commands): CommandCollection
    {
        return $commands;
    }

    public function routes(RouteBuilder $routes): void
    {
    }

    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        return $middlewareQueue;
    }
}
