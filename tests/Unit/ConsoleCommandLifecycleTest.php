<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Mockery;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class ConsoleCommandLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'environment' => 'testing',
            'app_version' => '2.0.0',
            'include' => [
                'http' => ['*'],
                'console' => ['cache*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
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

    public function testConsoleAttributesAndExitCodeAreApplied(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $perfbase->shouldReceive('setAttribute')->with('action', 'cache clear')->once();
        $perfbase->shouldReceive('setAttribute')->with('source', 'console')->once();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '0')->once();

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        $lifecycle = new ConsoleCommandLifecycle($command);
        $lifecycle->startProfiling();
        $lifecycle->setExitCode(0);
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    /**
     * @return array<string, array{string}>
     */
    public function longRunningCommandProvider(): array
    {
        return [
            'cakephp/queue worker' => ['queue worker'],
            'cakephp/queue short name' => ['worker'],
            'dereuromark/cakephp-queue runner' => ['queue run'],
            'development server' => ['server'],
            'REPL' => ['console'],
        ];
    }

    /**
     * @dataProvider longRunningCommandProvider
     */
    public function testLongRunningCommandsAreNotProfiledByDefault(string $name): void
    {
        Configure::delete('Perfbase');
        PerfbaseConfig::mergeAndWrite([
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'log_errors' => false,
        ]);

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new ConsoleCommandLifecycle($name);
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testExcludedCommandDoesNotStart(): void
    {
        Configure::write('Perfbase.exclude.console', ['cache*']);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        $lifecycle = new ConsoleCommandLifecycle($command);
        $lifecycle->startProfiling();

        $this->assertTrue(true);
    }

    public function testStringCommandNameCanBeProfiled(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $perfbase->shouldReceive('setAttribute')->with('action', 'cache warmup')->once();

        $lifecycle = new ConsoleCommandLifecycle('cache warmup');
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testDisabledConfigSkipsProfiling(): void
    {
        Configure::write('Perfbase.enabled', false);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $lifecycle = new ConsoleCommandLifecycle('cache warmup');
        $lifecycle->startProfiling();

        $this->assertTrue(true);
    }

    public function testShouldProfileFailsClosedWhenDisabled(): void
    {
        Configure::write('Perfbase.enabled', false);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $lifecycle = new class('cache warmup') extends ConsoleCommandLifecycle {
            public function exposeShouldProfile(): bool
            {
                return $this->shouldProfile();
            }
        };

        $this->assertFalse($lifecycle->exposeShouldProfile());
    }
}
