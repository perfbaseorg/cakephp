<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Cake\Event\Event;
use Mockery;
use Perfbase\CakePHP\Event\Cake5ConsoleListener;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class Cake5ConsoleListenerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
            'environment' => 'testing',
            'app_version' => '1.0.0',
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();
    }

    protected function tearDown(): void
    {
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testImplementedEventsMapIsStable(): void
    {
        $listener = new Cake5ConsoleListener();

        $this->assertSame([
            'Command.beforeExecute' => 'beforeExecute',
            'Command.afterExecute' => 'afterExecute',
        ], $listener->implementedEvents());
    }

    public function testAfterExecuteWithNullResultRecordsExitCodeZero(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $listener = new Cake5ConsoleListener();
        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        $listener->beforeExecute(new Event('Command.beforeExecute', $command), null);
        $listener->afterExecute(new Event('Command.afterExecute', $command), null, null);

        $this->assertTrue(true);
    }
}
