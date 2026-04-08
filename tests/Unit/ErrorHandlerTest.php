<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Perfbase\CakePHP\Support\ErrorHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ErrorHandlerTest extends TestCase
{
    private string $errorLogFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLogFile = tempnam(sys_get_temp_dir(), 'perfbase-cakephp-errors-');
        ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        parent::tearDown();
    }

    public function testDebugModeRethrowsException(): void
    {
        $harness = new class {
            use ErrorHandler;

            public function invoke(\Throwable $exception, array $config, string $context): void
            {
                $this->handleProfilingError($exception, $config, $context);
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $harness->invoke(new RuntimeException('boom'), ['debug' => true], 'debug');
    }

    public function testProductionModeLogsWhenEnabled(): void
    {
        $harness = new class {
            use ErrorHandler;

            public function invoke(\Throwable $exception, array $config, string $context): void
            {
                $this->handleProfilingError($exception, $config, $context);
            }
        };

        $harness->invoke(new RuntimeException('logged'), ['debug' => false, 'log_errors' => true], 'prod');

        $contents = file_get_contents($this->errorLogFile);

        $this->assertIsString($contents);
        $this->assertStringContainsString('Perfbase profiling error in prod: logged', $contents);
    }

    public function testProductionModeSilencesWhenLoggingDisabled(): void
    {
        $harness = new class {
            use ErrorHandler;

            public function invoke(\Throwable $exception, array $config, string $context): void
            {
                $this->handleProfilingError($exception, $config, $context);
            }
        };

        $harness->invoke(new RuntimeException('quiet'), ['debug' => false, 'log_errors' => false], 'prod');

        $contents = file_get_contents($this->errorLogFile);

        $this->assertSame('', $contents === false ? '' : $contents);
    }
}
