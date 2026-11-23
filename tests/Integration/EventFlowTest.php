<?php

namespace Perfbase\CakePHP\Tests\Integration;

use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Mockery;
use Perfbase\CakePHP\PerfbasePlugin;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class EventFlowTest extends TestCase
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
        PerfbasePlugin::resetForTests();
        Mockery::close();
        parent::tearDown();
    }

    public function testNestedCommandSharesTheOuterCommandTrace(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();
        $perfbase->shouldReceive('setAttribute')->with('action', 'cache clear')->once();
        $perfbase->shouldNotReceive('setAttribute')->with('action', 'migrations migrate');
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();
        $perfbase->shouldNotReceive('setAttribute')->with('exit_code', '2');

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(PerfbaseMockFactory::application());

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $commandA = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };
        $commandB = new class {
            public function getName(): string
            {
                return 'migrations migrate';
            }
        };

        $io = new ConsoleIo();
        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $commandA, ['args' => [], 'io' => $io]));
        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $commandB, ['args' => [], 'io' => $io]));
        EventManager::instance()->dispatch(new Event('Command.afterExecute', $commandB, ['args' => [], 'io' => $io, 'result' => 2]));
        EventManager::instance()->dispatch(new Event('Command.afterExecute', $commandA, ['args' => [], 'io' => $io, 'result' => 0]));

        $this->assertTrue(true);
    }

    public function testSequentialCommandsAreProfiledSeparately(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->twice();
        $perfbase->shouldReceive('stopTraceSpan')->twice()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->twice();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '2')->once();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(PerfbaseMockFactory::application());

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $commandA = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };
        $commandB = new class {
            public function getName(): string
            {
                return 'migrations migrate';
            }
        };

        $io = new ConsoleIo();
        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $commandA, ['args' => [], 'io' => $io]));
        EventManager::instance()->dispatch(new Event('Command.afterExecute', $commandA, ['args' => [], 'io' => $io, 'result' => 0]));
        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $commandB, ['args' => [], 'io' => $io]));
        EventManager::instance()->dispatch(new Event('Command.afterExecute', $commandB, ['args' => [], 'io' => $io, 'result' => 2]));

        $this->assertTrue(true);
    }

    public function testAfterExecuteWithoutMatchingBeforeExecuteDoesNothing(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('stopTraceSpan');

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(PerfbaseMockFactory::application());

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        EventManager::instance()->dispatch(new Event('Command.afterExecute', $command, ['args' => [], 'result' => 0]));

        $this->assertTrue(true);
    }
}
