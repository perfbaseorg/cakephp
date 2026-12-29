<?php

namespace Perfbase\CakePHP\Tests\Integration;

use Cake\Core\Configure;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Mockery;
use Perfbase\CakePHP\Command\ProfiledCommand;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use Perfbase\SDK\Exception\PerfbaseException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ProfiledCommandTest extends TestCase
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

    public function testProfiledCommandWrapsExecutionAndRecordsExitCode(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class extends ProfiledCommand {
            protected static $defaultName = 'example success';

            public function execute(Arguments $args, ConsoleIo $io)
            {
                return 0;
            }
        };

        $result = $command->run(['example', 'success'], new ConsoleIo());

        $this->assertSame(0, $result);
    }

    public function testProfiledCommandStopsAndRethrowsOnException(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('exception', RuntimeException::class)->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class extends ProfiledCommand {
            protected static $defaultName = 'example fail';

            public function execute(Arguments $args, ConsoleIo $io)
            {
                throw new RuntimeException('command failed');
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('command failed');

        $command->run(['example', 'fail'], new ConsoleIo());
    }

    public function testProfilingErrorInDebugModeDoesNotReplaceTheCommandException(): void
    {
        Configure::write('Perfbase.debug', true);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')->once()->andThrow(new PerfbaseException('Extension returned empty trace data'));

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class extends ProfiledCommand {
            protected static $defaultName = 'example fail';

            public function execute(Arguments $args, ConsoleIo $io)
            {
                throw new RuntimeException('command failed');
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('command failed');

        $command->run(['example', 'fail'], new ConsoleIo());
    }

    public function testSubmitTraceThrowingKeepsTheCommandResult(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')->once()->andThrow(new PerfbaseException('Extension returned empty trace data'));

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class extends ProfiledCommand {
            protected static $defaultName = 'example success';

            public function execute(Arguments $args, ConsoleIo $io)
            {
                return 4;
            }
        };

        $this->assertSame(4, $command->run(['example', 'success'], new ConsoleIo()));
    }

    public function testProfiledCommandTreatsNullResultAsSuccessExitCode(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class extends ProfiledCommand {
            protected static $defaultName = 'example null';

            public function execute(Arguments $args, ConsoleIo $io)
            {
                return null;
            }
        };

        $result = $command->run(['example', 'null'], new ConsoleIo());

        $this->assertNull($result);
    }
}
