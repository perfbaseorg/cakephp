<?php

namespace Perfbase\CakePHP\Tests\Helpers;

use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManager;
use Mockery;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

class PerfbaseMockFactory
{
    public static function create(): Perfbase
    {
        $mock = Mockery::mock(Perfbase::class);
        $mock->shouldReceive('isExtensionAvailable')->byDefault()->andReturn(true);
        $mock->shouldReceive('startTraceSpan')->byDefault()->andReturnNull();
        $mock->shouldReceive('stopTraceSpan')->byDefault()->andReturn(true);
        $mock->shouldReceive('setAttribute')->byDefault()->andReturnNull();
        $mock->shouldReceive('submitTrace')->byDefault()->andReturn(SubmitResult::success());
        $mock->shouldReceive('reset')->byDefault()->andReturnNull();

        return $mock;
    }

    /**
     * Host application double. CakePHP 5.4+ `BasePlugin::bootstrap()` asks the
     * application for its event manager.
     */
    public static function application(): PluginApplicationInterface
    {
        $app = Mockery::mock(PluginApplicationInterface::class);
        $app->shouldReceive('getEventManager')->byDefault()->andReturn(new EventManager());

        return $app;
    }
}
