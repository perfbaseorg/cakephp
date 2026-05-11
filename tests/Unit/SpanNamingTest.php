<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Http\ServerRequest;
use Perfbase\CakePHP\Support\SpanNaming;
use PHPUnit\Framework\TestCase;

class SpanNamingTest extends TestCase
{
    public function testUsesMatchedRouteForHttpNaming(): void
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/users/42',
            ],
        ]);
        $request = $request->withAttribute('params', ['_matchedRoute' => '/users/{id}']);

        $this->assertSame('http', SpanNaming::forHttp($request));
        $this->assertSame('GET /users/{id}', SpanNaming::httpAction($request));
    }

    public function testFallsBackToControllerIdentifierAndPath(): void
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/admin/users/edit',
            ],
        ]);
        $request = $request->withAttribute('params', [
            'prefix' => 'Admin',
            'controller' => 'Users',
            'action' => 'edit',
        ]);

        $this->assertSame('/admin/users/edit', SpanNaming::httpIdentifier($request));
    }

    public function testConsoleNamingUsesCommandNameOrClassBasename(): void
    {
        $namedCommand = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        $unnamedCommand = new class {
        };

        $this->assertSame('artisan', SpanNaming::forConsole($namedCommand));
        $this->assertSame('cache clear', SpanNaming::consoleAction($namedCommand));
        $this->assertSame('artisan', SpanNaming::forConsole($unnamedCommand));
    }

    public function testFallsBackToPathWhenNoRouteMetadataExists(): void
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '',
            ],
        ]);

        $this->assertSame('/', SpanNaming::httpIdentifier($request));
        $this->assertSame('GET /', SpanNaming::httpAction($request));
    }

    public function testConsoleIdentifierSupportsStringAndUnknownFallback(): void
    {
        $this->assertSame('bin/cake test', SpanNaming::consoleIdentifier('bin/cake test'));
        $this->assertSame('unknown', SpanNaming::consoleIdentifier(123));
    }

    public function testControllerIdentifierReturnsNullWithoutParams(): void
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/health',
            ],
        ]);

        $this->assertNull(SpanNaming::controllerIdentifier($request));
    }

    public function testGeneratedSpanNamesAreSdkSafe(): void
    {
        $span = SpanNaming::forConsole('bin/cake cache clear --verbose with a very long command name');

        $this->assertMatchesRegularExpression('/^[A-Za-z]+$/', $span);
        $this->assertLessThanOrEqual(64, strlen($span));
    }

    public function testNormalizePathCoversAttributeAndMissingSlashFallbacks(): void
    {
        $request = new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/users',
            ],
        ]);
        $request = $request->withAttribute('_matchedRoute', 'users');

        $this->assertSame('/users', SpanNaming::httpIdentifier($request));

        $emptyPathRequest = (new ServerRequest([
            'environment' => [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/',
            ],
        ]))->withUri((new ServerRequest())->getUri()->withPath(''));

        $this->assertSame('/', SpanNaming::httpIdentifier($emptyPathRequest));
    }
}
