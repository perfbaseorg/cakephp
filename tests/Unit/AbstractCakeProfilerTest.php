<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Mockery;
use Perfbase\CakePHP\Lifecycle\AbstractCakeProfiler;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AbstractCakeProfilerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testStartsStopsAndSubmitsOnce(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once()->with('test');
        $perfbase->shouldReceive('stopTraceSpan')->once()->with('test')->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once()->andReturn(SubmitResult::success());

        $profiler = $this->makeProfiler($perfbase, ['enabled' => true, 'api_key' => 'test-key']);
        $profiler->startProfiling();
        $profiler->stopProfiling();
        $profiler->stopProfiling();

        $this->assertTrue(true);
    }

    public function testSampleRateZeroSkipsProfiling(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');

        $profiler = $this->makeProfiler($perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 0.0,
        ]);
        $profiler->startProfiling();

        $this->assertTrue(true);
    }

    public function testSubmitFailureIsHandledWithoutThrowingInProduction(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')
            ->once()
            ->andReturn(SubmitResult::retryableFailure(503, 'Service unavailable'));

        $profiler = $this->makeProfiler($perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'debug' => false,
            'log_errors' => false,
        ]);

        $profiler->startProfiling();
        $profiler->stopProfiling();

        $this->assertTrue(true);
    }

    public function testDebugModeRethrowsProfilingErrors(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')
            ->once()
            ->andThrow(new RuntimeException('boom'));

        $profiler = $this->makeProfiler($perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'debug' => true,
            'log_errors' => false,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $profiler->startProfiling();
    }

    public function testSetAttributeHelpersAndEnvironmentAccessorsWork(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $profiler = new class('test', $perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'debug' => false,
            'log_errors' => false,
            'environment' => 'staging',
            'app_version' => '3.2.1',
        ]) extends AbstractCakeProfiler {
            public function exposeEnvironment(): string
            {
                return $this->getEnvironment();
            }

            public function exposeAppVersion(): string
            {
                return $this->getAppVersion();
            }

            public function exposeSampleRateCheck(): bool
            {
                return $this->passesSampleRateCheck();
            }

            protected function shouldProfile(): bool
            {
                return true;
            }
        };

        $perfbase->shouldReceive('setAttribute')->with('custom', 'value')->once();
        $perfbase->shouldReceive('setAttribute')->with('exception', RuntimeException::class)->once();
        $perfbase->shouldReceive('setAttribute')->with('exit_code', '7')->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->with('test')->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once()->andReturn(SubmitResult::success());

        $profiler->startProfiling();
        $profiler->setAttributes(['custom' => 'value', 'skip_me' => null]);
        $profiler->setException(new RuntimeException('broken'));
        $profiler->setExitCode(7);
        $profiler->stopProfiling();

        $this->assertSame('staging', $profiler->exposeEnvironment());
        $this->assertSame('3.2.1', $profiler->exposeAppVersion());
        $this->assertTrue($profiler->exposeSampleRateCheck());
    }

    public function testStopDoesNotSubmitWhenStopTraceSpanReturnsFalse(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->with('test')->andReturn(false);
        $perfbase->shouldNotReceive('submitTrace');

        $profiler = $this->makeProfiler($perfbase, ['enabled' => true, 'api_key' => 'test-key']);
        $profiler->startProfiling();
        $profiler->stopProfiling();

        $this->assertTrue(true);
    }

    public function testStopResetsWithoutSubmittingWhenTraceShouldBeDropped(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->with('test')->andReturn(true);
        $perfbase->shouldNotReceive('submitTrace');
        $perfbase->shouldReceive('reset')->once();

        $profiler = new class('test', $perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'debug' => false,
            'log_errors' => false,
            'environment' => 'testing',
            'app_version' => '1.0.0',
        ]) extends AbstractCakeProfiler {
            protected function shouldProfile(): bool
            {
                return true;
            }

            protected function shouldSubmitTrace(): bool
            {
                return false;
            }
        };

        $profiler->startProfiling();
        $profiler->stopProfiling();

        $this->assertTrue(true);
    }

    public function testInvalidSampleRateFailsClosed(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $profiler = new class('test', $perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 'invalid',
            'debug' => false,
            'log_errors' => false,
        ]) extends AbstractCakeProfiler {
            public function exposeSampleRateCheck(): bool
            {
                return $this->passesSampleRateCheck();
            }

            protected function shouldProfile(): bool
            {
                return true;
            }
        };

        $this->assertFalse($profiler->exposeSampleRateCheck());
    }

    public function testSampleRateBetweenZeroAndOneUsesRandomBranch(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $profiler = new class('test', $perfbase, [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 0.5,
            'debug' => false,
            'log_errors' => false,
        ]) extends AbstractCakeProfiler {
            public function exposeSampleRateCheck(): bool
            {
                return $this->passesSampleRateCheck();
            }

            protected function shouldProfile(): bool
            {
                return true;
            }
        };

        $this->assertIsBool($profiler->exposeSampleRateCheck());
    }

    public function testStartProfilingNoOpsWhenAlreadyStarted(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once()->with('test');

        $profiler = $this->makeProfiler($perfbase, ['enabled' => true, 'api_key' => 'test-key']);
        $profiler->startProfiling();
        $profiler->startProfiling();

        $this->assertTrue(true);
    }

    private function makeProfiler($perfbase, array $config): AbstractCakeProfiler
    {
        return new class('test', $perfbase, array_replace([
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'debug' => false,
            'log_errors' => false,
            'environment' => 'testing',
            'app_version' => '1.0.0',
        ], $config)) extends AbstractCakeProfiler {
            protected function shouldProfile(): bool
            {
                return true;
            }
        };
    }
}
