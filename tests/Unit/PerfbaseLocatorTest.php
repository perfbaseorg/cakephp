<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Mockery;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PerfbaseLocatorTest extends TestCase
{
    private string $errorLogFile;

    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        $this->errorLogFile = tempnam(sys_get_temp_dir(), 'perfbase-cakephp-locator-');
        ini_set('error_log', $this->errorLogFile);
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
    }

    protected function tearDown(): void
    {
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testReturnsNullWhenConfigIsDisabled(): void
    {
        Configure::write('Perfbase', [
            'enabled' => false,
            'api_key' => null,
        ]);
        PerfbaseConfig::clearCache();

        $this->assertNull(PerfbaseLocator::get());
    }

    public function testFactoryResultIsCachedUntilClear(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $calls = 0;

        PerfbaseLocator::setFactory(static function () use ($perfbase, &$calls): Perfbase {
            $calls++;

            return $perfbase;
        });

        $first = PerfbaseLocator::get();
        $second = PerfbaseLocator::get();

        $this->assertSame($perfbase, $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $calls);

        PerfbaseLocator::clear();
        PerfbaseLocator::setFactory(static function () use ($perfbase, &$calls): Perfbase {
            $calls++;

            return $perfbase;
        });

        $third = PerfbaseLocator::get();

        $this->assertSame($perfbase, $third);
        $this->assertSame(2, $calls);
    }

    public function testNonPerfbaseFactoryResultReturnsNull(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        PerfbaseLocator::setFactory(static function (): string {
            return 'not-a-client';
        });

        $this->assertNull(PerfbaseLocator::get());
    }

    public function testFactoryExceptionsFailOpen(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        PerfbaseLocator::setFactory(static function (): Perfbase {
            throw new RuntimeException('factory failed');
        });

        $this->assertNull(PerfbaseLocator::get());
    }

    public function testFactoryExceptionsCanLogWhenEnabled(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'log_errors' => true,
        ]);
        PerfbaseConfig::clearCache();

        PerfbaseLocator::setFactory(static function (): Perfbase {
            throw new RuntimeException('factory failed loudly');
        });

        $this->assertNull(PerfbaseLocator::get());
        $contents = file_get_contents($this->errorLogFile);

        $this->assertIsString($contents);
        $this->assertStringContainsString('Perfbase profiling error in sdk_init: factory failed loudly', $contents);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDirectInstantiationPathCanCreateClient(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        $overload = Mockery::mock('overload:Perfbase\SDK\Perfbase');
        $overload->shouldReceive('__construct')->once();

        $client = PerfbaseLocator::get();

        $this->assertInstanceOf(Perfbase::class, $client);
        Mockery::close();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDirectInstantiationFailuresReturnNull(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        $overload = Mockery::mock('overload:Perfbase\SDK\Perfbase');
        $overload->shouldReceive('__construct')->once()->andThrow(new RuntimeException('ctor failed'));

        $this->assertNull(PerfbaseLocator::get());
        Mockery::close();
    }
}
