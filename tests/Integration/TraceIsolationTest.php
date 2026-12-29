<?php

namespace Perfbase\CakePHP\Tests\Integration;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Perfbase\CakePHP\Command\ProfiledCommand;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\PerfbaseMiddleware;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\InMemoryExtension;
use Perfbase\CakePHP\Tests\Helpers\QueuedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Uses the real SDK client, with fakes only for the extension and the network.
 */
class TraceIsolationTest extends TestCase
{
    private InMemoryExtension $extension;

    private QueuedHttpClient $http;

    private Perfbase $client;

    protected function setUp(): void
    {
        parent::setUp();

        Configure::clear();
        Configure::write('App.encoding', 'UTF-8');
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'profile_http_status_codes' => [200],
            'include' => ['http' => ['*'], 'console' => ['*']],
            'exclude' => ['http' => [], 'console' => []],
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        $config = Config::fromArray(['api_key' => 'test-key']);
        $this->extension = new InMemoryExtension();
        $this->http = new QueuedHttpClient();
        $this->client = new Perfbase($config, $this->extension, new ApiClient($config, $this->http));

        $this->useClient();
    }

    protected function tearDown(): void
    {
        ConsoleCommandLifecycle::resetActive();
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        parent::tearDown();
    }

    public function testRefusedUploadLeavesNothingForTheNextTrace(): void
    {
        $this->http->results = [SubmitResult::retryableFailure(429, 'Too many requests'), SubmitResult::success()];

        $this->assertSecondTraceHoldsOnlyItsOwnData();
    }

    public function testThrowingUploadLeavesNothingForTheNextTrace(): void
    {
        $this->http->results = [new RuntimeException('network down'), SubmitResult::success()];

        $this->assertSecondTraceHoldsOnlyItsOwnData();
    }

    public function testThrowingAttributeLeavesNothingBehind(): void
    {
        $this->extension->failOnAttribute = 'http_status_code';

        $this->request('first', function (): void {
            $this->extension->call('firstCall');
        });

        $this->assertSame([], $this->extension->calls);
        $this->assertSame([], $this->extension->attributes);
    }

    public function testThrowingAttributeAtStartInDebugModeLeavesNothingBehind(): void
    {
        Configure::write('Perfbase.debug', true);
        PerfbaseConfig::clearCache();
        $this->useClient();
        $this->extension->failOnAttribute = 'action';

        try {
            $this->request('first', static function (): void {
            });
            $this->fail('Debug mode rethrows profiling errors');
        } catch (RuntimeException $exception) {
            $this->assertSame([], $this->extension->attributes);
        }

        $this->extension->failOnAttribute = null;
        $this->request('second', static function (): void {
        });

        $this->assertCount(1, $this->http->bodies);
    }

    public function testSpanThatCannotBeStoppedLeavesNothingBehind(): void
    {
        $this->request('first', function (): void {
            // The application resets the client, then carries on working.
            $this->client->reset();
            $this->extension->call('firstCall');
        });

        $this->assertSame([], $this->extension->calls);
        $this->assertSame([], $this->http->bodies);
    }

    public function testCommandInsideARequestDoesNotEndTheRequestTrace(): void
    {
        $this->request('outer', function (): void {
            $this->extension->call('beforeCommand');
            $this->command(function (): void {
                $this->extension->call('insideCommand');
            });
            $this->extension->call('afterCommand');
        });

        $this->assertCount(1, $this->http->bodies);
        $trace = json_decode($this->http->bodies[0], true);
        $this->assertSame(['beforeCommand', 'insideCommand', 'afterCommand'], $trace['calls']);
        $this->assertSame('http', $trace['attributes']['source']);
    }

    public function testRequestExceptionRecordsOnlyTheClassName(): void
    {
        $this->assertOnlyTheClassNameIsSent(function (callable $work): void {
            $this->request('first', $work);
        });
    }

    public function testCommandExceptionRecordsOnlyTheClassName(): void
    {
        $this->assertOnlyTheClassNameIsSent(function (callable $work): void {
            $this->command($work);
        });
    }

    private function useClient(): void
    {
        $client = $this->client;
        PerfbaseLocator::setFactory(static function () use ($client): Perfbase {
            return $client;
        });
    }

    private function assertOnlyTheClassNameIsSent(callable $run): void
    {
        $message = 'No user markerA1@example.test for tok_markerB2abc';

        try {
            $run(static function () use ($message): void {
                throw new RuntimeException($message);
            });
            $this->fail('The application exception is rethrown');
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertCount(1, $this->http->bodies);
        $this->assertStringNotContainsString('markerA1', $this->http->bodies[0]);
        $this->assertStringNotContainsString('tok_markerB2', $this->http->bodies[0]);
        $trace = json_decode($this->http->bodies[0], true);
        $this->assertSame(RuntimeException::class, $trace['attributes']['exception']);
    }

    private function assertSecondTraceHoldsOnlyItsOwnData(): void
    {
        $this->request('first', function (): void {
            $this->extension->call('firstCall');
            $this->client->setAttribute('first_only', 'yes');
        });
        $this->request('second', function (): void {
            $this->extension->call('secondCall');
        });

        $this->assertCount(2, $this->http->bodies);
        $trace = json_decode($this->http->bodies[1], true);
        $this->assertSame(['secondCall'], $trace['calls']);
        $this->assertArrayNotHasKey('first_only', $trace['attributes']);
        $this->assertStringContainsString('/second', $trace['attributes']['http_url']);
    }

    private function request(string $path, callable $work): void
    {
        $handler = new class ($work) implements RequestHandlerInterface {
            /** @var callable */
            private $work;

            public function __construct(callable $work)
            {
                $this->work = $work;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->work)();

                return new Response(['charset' => 'UTF-8']);
            }
        };

        $request = new ServerRequest(['environment' => ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/' . $path]]);

        (new PerfbaseMiddleware())->process($request, $handler);
    }

    private function command(callable $work): void
    {
        $command = new class extends ProfiledCommand {
            /** @var callable */
            public $work;

            public function execute(Arguments $args, ConsoleIo $io)
            {
                ($this->work)();

                return 0;
            }
        };
        $command->work = $work;

        $command->run([], new ConsoleIo());
    }
}
