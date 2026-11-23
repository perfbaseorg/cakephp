<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Mockery;
use Perfbase\CakePHP\Lifecycle\HttpRequestLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class HttpRequestLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
            'environment' => 'testing',
            'app_version' => '1.2.3',
            'include' => [
                'http' => ['GET *'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
            'log_errors' => false,
        ]);
        Configure::write('App.encoding', 'UTF-8');
        PerfbaseConfig::clearCache();
    }

    protected function tearDown(): void
    {
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testAttributesAreAddedAndSubmitted(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $perfbase->shouldReceive('setAttribute')->with('action', 'GET /users/{id}')->once();
        $perfbase->shouldReceive('setAttribute')->with('http_status_code', '201')->once();
        $perfbase->shouldReceive('setAttribute')->with('user_id', '42')->once();
        $perfbase->shouldReceive('setAttribute')->with('http_url', 'https://example.com/users/42?token=REDACTED')->once();

        $request = $this->makeRequest();
        $lifecycle = new HttpRequestLifecycle($request);
        $lifecycle->startProfiling();

        $response = (new Response(['charset' => 'UTF-8']))->withStatus(201);
        $lifecycle->setResponse($response);
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testExcludedRequestDoesNotStartProfiling(): void
    {
        Configure::write('Perfbase.exclude.http', ['GET /users/{id}']);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new HttpRequestLifecycle($this->makeRequest());
        $lifecycle->startProfiling();

        $this->assertTrue(true);
    }

    public function testIdentityWithoutIdentifierIsIgnored(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $perfbase->shouldNotReceive('setAttribute')->with('user_id', Mockery::any());

        $request = $this->makeRequest()->withAttribute('identity', new \stdClass());
        $lifecycle = new HttpRequestLifecycle($request);
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testScalarIdentityIsCapturedAndFallbackPathIsUsed(): void
    {
        Configure::write('Perfbase.include.http', ['POST *']);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $perfbase->shouldReceive('setAttribute')->with('action', 'POST /plain/path')->once();
        $perfbase->shouldReceive('setAttribute')->with('user_id', 'abc-123')->once();

        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/plain/path?secret=yes',
                'HTTP_HOST' => 'example.com',
                'HTTPS' => 'on',
            ],
        ]);
        $request = $request
            ->withUri($request->getUri()->withScheme('https')->withHost('example.com')->withPath('/plain/path')->withQuery('secret=yes'))
            ->withAttribute('identity', 'abc-123');

        $lifecycle = new HttpRequestLifecycle($request);
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testHttpUrlKeepsQueryStringAndRedactsCredentials(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $perfbase->shouldReceive('setAttribute')
            ->with('http_url', 'https://example.com/ajax?method=example&token=REDACTED')
            ->once();
        $perfbase->shouldReceive('setAttribute')->with('action', 'GET /ajax')->once();

        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/ajax?method=example&token=secret',
                'HTTP_HOST' => 'example.com',
                'HTTPS' => 'on',
            ],
        ]);
        $request = $request->withUri($request->getUri()
            ->withScheme('https')
            ->withHost('example.com')
            ->withPath('/ajax')
            ->withQuery('method=example&token=secret'));

        $lifecycle = new HttpRequestLifecycle($request);
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testDisabledConfigSkipsHttpProfiling(): void
    {
        Configure::write('Perfbase.enabled', false);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new HttpRequestLifecycle($this->makeRequest());
        $lifecycle->startProfiling();

        $this->assertTrue(true);
    }

    public function testStopProfilingSkipsSubmittingForDisallowedStatusCodeByDefault(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldNotReceive('submitTrace');
        $perfbase->shouldReceive('reset')->once();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new HttpRequestLifecycle($this->makeRequest());
        $lifecycle->startProfiling();
        $lifecycle->setResponse((new Response(['charset' => 'UTF-8']))->withStatus(404));
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testStopProfilingSubmitsForCustomAllowedStatusCode(): void
    {
        Configure::write('Perfbase.profile_http_status_codes', [200, 404]);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('stopTraceSpan')->once()->andReturn(true);
        $perfbase->shouldReceive('submitTrace')->once();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new HttpRequestLifecycle($this->makeRequest());
        $lifecycle->startProfiling();
        $lifecycle->setResponse((new Response(['charset' => 'UTF-8']))->withStatus(404));
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }

    public function testShouldProfileFailsClosedWhenDisabled(): void
    {
        Configure::write('Perfbase.enabled', false);
        PerfbaseConfig::clearCache();

        $perfbase = PerfbaseMockFactory::create();
        PerfbaseLocator::setFactory(static function () use ($perfbase) {
            return $perfbase;
        });

        $lifecycle = new class($this->makeRequest()) extends HttpRequestLifecycle {
            public function exposeShouldProfile(): bool
            {
                return $this->shouldProfile();
            }
        };

        $this->assertFalse($lifecycle->exposeShouldProfile());
    }

    private function makeRequest(): ServerRequest
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/users/42?token=secret',
                'HTTP_HOST' => 'example.com',
                'HTTPS' => 'on',
            ],
            'url' => 'users/42',
        ]);

        $request = $request->withUri($request->getUri()
            ->withScheme('https')
            ->withHost('example.com')
            ->withPath('/users/42')
            ->withQuery('token=secret'));

        $request = $request->withAttribute('params', [
            '_matchedRoute' => '/users/{id}',
            'controller' => 'Users',
            'action' => 'view',
        ]);

        return $request->withAttribute('identity', new class {
            public function getIdentifier(): int
            {
                return 42;
            }
        });
    }
}
