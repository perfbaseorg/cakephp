<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Mockery;
use Perfbase\CakePHP\Event\Cake5ConsoleListener;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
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
        ConsoleCommandLifecycle::resetActive();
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

    public function testExitCodeIsReadFromEventDataAsCakeDispatchesIt(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '3')->once();
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $listener = new Cake5ConsoleListener();
        $events = new EventManager();
        $events->on($listener);

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        // Same data keys, in the same order, as Cake\Console\BaseCommand::run().
        $io = new ConsoleIo();
        $events->dispatch(new Event('Command.beforeExecute', $command, ['args' => [], 'io' => $io]));
        $events->dispatch(new Event('Command.afterExecute', $command, ['args' => [], 'io' => $io, 'result' => 3]));

        $this->assertTrue(true);
    }

    public function testFlushPendingLifecyclesFinishesCommandsThatNeverReachedAfterExecute(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $listener = new Cake5ConsoleListener();
        $command = new class {
            public function getName(): string
            {
                return 'import data';
            }
        };

        // The command throws, so CakePHP never dispatches Command.afterExecute.
        $listener->beforeExecute(new Event('Command.beforeExecute', $command));
        $listener->flushPendingLifecycles();
        $listener->flushPendingLifecycles();

        $this->assertTrue(true);
    }
}
