<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Mockery;
use Perfbase\CakePHP\PerfbaseMiddleware;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use Perfbase\SDK\Exception\PerfbaseException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class PerfbaseMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        Configure::clear();
        Configure::write('App.encoding', 'UTF-8');
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
            'environment' => 'testing',
            'app_version' => '1.0.0',
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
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
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testProcessProfilesSuccessfulRequest(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('http_status_code', '202')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andReturn((new Response(['charset' => 'UTF-8']))->withStatus(202));

        $middleware = new PerfbaseMiddleware();
        $response = $middleware->process($this->makeRequest(), $handler);

        $this->assertSame(202, $response->getStatusCode());
    }

    public function testProcessProfilesExceptionPathAndRethrows(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('setAttribute')->with('exception', RuntimeException::class)->once();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andThrow(new RuntimeException('middleware failed'));

        $middleware = new PerfbaseMiddleware();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('middleware failed');

        $middleware->process($this->makeRequest(), $handler);
    }

    public function testProcessSkipsTraceSubmissionForDisallowedStatusCodeByDefault(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldNotReceive('submitTrace');
        $perfbase->shouldReceive('reset')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andReturn((new Response(['charset' => 'UTF-8']))->withStatus(404));

        $middleware = new PerfbaseMiddleware();
        $response = $middleware->process($this->makeRequest(), $handler);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testProcessSubmitsTraceForCustomAllowedStatusCode(): void
    {
        Configure::write('Perfbase.profile_http_status_codes', [200, 404]);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andReturn((new Response(['charset' => 'UTF-8']))->withStatus(404));

        $middleware = new PerfbaseMiddleware();
        $response = $middleware->process($this->makeRequest(), $handler);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSubmitTraceThrowingKeepsTheApplicationResponse(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')->once()->andThrow(new PerfbaseException('Extension returned empty trace data'));

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andReturn((new Response(['charset' => 'UTF-8']))->withStatus(201));

        $response = (new PerfbaseMiddleware())->process($this->makeRequest(), $handler);

        $this->assertSame(201, $response->getStatusCode());
    }

    public function testSubmitTraceThrowingRethrowsTheApplicationException(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')->once()->andThrow(new PerfbaseException('Extension returned empty trace data'));

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')->once()->andThrow(new RuntimeException('app failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('app failed');

        (new PerfbaseMiddleware())->process($this->makeRequest(), $handler);
    }

    public function testProfilingErrorInDebugModeDoesNotReplaceTheApplicationException(): void
    {
        Configure::write('Perfbase.debug', true);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('submitTrace')->once()->andThrow(new PerfbaseException('Extension returned empty trace data'));

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $handler = Mockery::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')->once()->andThrow(new RuntimeException('app failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('app failed');

        (new PerfbaseMiddleware())->process($this->makeRequest(), $handler);
    }

    private function makeRequest(): ServerRequest
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/health',
                'HTTP_HOST' => 'example.com',
            ],
        ]);

        return $request
            ->withUri($request->getUri()->withScheme('https')->withHost('example.com')->withPath('/health'))
            ->withAttribute('params', ['_matchedRoute' => '/health']);
    }
}
