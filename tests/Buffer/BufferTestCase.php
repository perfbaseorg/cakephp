<?php

namespace Perfbase\CakePHP\Tests\Buffer;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Perfbase\CakePHP\Buffer\TraceBuffer;
use Perfbase\CakePHP\PerfbaseMiddleware;
use Perfbase\CakePHP\PerfbasePlugin;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\InMemoryExtension;
use Perfbase\CakePHP\Tests\Helpers\QueuedHttpClient;
use Perfbase\CakePHP\Tests\TestApp\Application;
use Perfbase\CakePHP\Tests\TestApp\Console;
use Perfbase\CakePHP\Tests\TestApp\Database;
use Perfbase\CakePHP\Tests\TestApp\FakeSyncCommand;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

abstract class BufferTestCase extends TestCase
{
    protected InMemoryExtension $extension;

    protected QueuedHttpClient $sdkHttp;

    protected string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);

        Configure::clear();
        Configure::write('App.encoding', 'UTF-8');
        Configure::write('App.namespace', 'Perfbase\CakePHP\Tests\TestApp');
        $this->configure(['mode' => 'database', 'file' => ['path' => $this->directory . '/buffer']]);

        Cache::drop('default');
        Cache::setConfig('default', ['className' => ArrayEngine::class]);
        Log::drop('collect');
        Log::setConfig('collect', ['className' => ArrayLog::class]);

        $this->extension = new InMemoryExtension();
        $this->sdkHttp = new QueuedHttpClient();
        FakeSyncCommand::$ingest = null;
        Application::$commands = ['perfbase sync' => FakeSyncCommand::class];
        Application::$afterBootstrap = function (): void {
            $this->useFakes();
        };
    }

    protected function tearDown(): void
    {
        Application::$afterBootstrap = null;
        Application::$commands = [];
        PerfbasePlugin::resetForTests();
        // Commands run by a test stay registered on the global event manager.
        EventManager::instance(new EventManager());
        Log::drop('collect');
        Cache::drop('default');
        self::remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $sending
     * @param array<string, mixed> $settings
     */
    protected function configure(array $sending, array $settings = []): void
    {
        Configure::write('Perfbase', PerfbaseConfig::merge(
            (array)Configure::read('Perfbase'),
            $settings + [
                'enabled' => true,
                'api_key' => 'test-key',
                'api_url' => 'https://ingest.test',
                'sample_rate' => 1.0,
                'timeout' => 5,
                'include' => ['http' => ['*'], 'console' => ['*']],
                // The tests run the migration through the console, as a deploy does.
                'exclude' => ['http' => [], 'console' => ['migrations *']],
            ],
            // An empty list would replace the whole block.
            $sending === [] ? [] : ['sending' => $sending]
        ));
        PerfbaseConfig::clearCache();
        if (isset($this->extension)) {
            $this->useFakes();
        }
    }

    protected function useFakes(): void
    {
        $config = Config::fromArray(['api_key' => 'test-key']);
        PerfbaseLocator::setExtension($this->extension);
        PerfbaseLocator::setFactory(function () use ($config): Perfbase {
            return new Perfbase($config, $this->extension, new ApiClient($config, $this->sdkHttp));
        });
    }

    protected function useMode(string $mode): void
    {
        $this->configure(['mode' => $mode]);
    }

    /**
     * The database of the backend, with the table made by the plugin's migration.
     */
    protected function useDatabase(string $backend = 'sqlite'): void
    {
        $config = Database::config($backend, $this->directory);
        if ($config === null) {
            $this->markTestSkipped("No $backend server given.");
        }

        Database::use($config);
        Database::reset();
        $this->migrate();
    }

    protected function migrate(string $command = 'migrate'): void
    {
        $result = Console::run(['migrations', $command, '-p', 'Perfbase/CakePHP', '-c', 'default', '--no-lock']);
        $this->assertSame(0, $result['code'], $result['output']);
    }

    protected function prepare(string $mode): void
    {
        $this->useMode($mode);
        if ($mode !== 'file') {
            $this->useDatabase();
        }
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = TraceBuffer::make();
        $this->assertNotNull($buffer);

        return $buffer;
    }

    /**
     * @return array<int, string>
     */
    protected function logs(): array
    {
        /** @var ArrayLog $engine */
        $engine = Log::engine('collect');

        return $engine->read();
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    /**
     * One request through the middleware, during which the app calls `$call`.
     */
    protected function request(string $call, ?\Throwable $exception = null): ResponseInterface
    {
        $handler = new class ($this->extension, $call, $exception) implements RequestHandlerInterface {
            private InMemoryExtension $extension;

            private string $call;

            private ?\Throwable $exception;

            public function __construct(InMemoryExtension $extension, string $call, ?\Throwable $exception)
            {
                $this->extension = $extension;
                $this->call = $call;
                $this->exception = $exception;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->extension->call($this->call);
                if ($this->exception !== null) {
                    throw $this->exception;
                }

                return new Response(['body' => 'ok']);
            }
        };

        return (new PerfbaseMiddleware())->process(new ServerRequest(['url' => '/orders']), $handler);
    }

    /**
     * The request body, read back.
     *
     * @return array<int, array{header: array<string, mixed>, payload: string}>
     */
    public static function parseBatch(string $body): array
    {
        self::assertSame('PBB1', substr($body, 0, 4));
        $offset = 4;
        $next = function () use ($body, &$offset): string {
            $length = unpack('N', substr($body, $offset, 4))[1];
            $part = (string)substr($body, $offset + 4, $length);
            self::assertSame($length, strlen($part));
            $offset += 4 + $length;

            return $part;
        };

        $traces = [];
        while ($offset < strlen($body)) {
            $traces[] = ['header' => json_decode($next(), true), 'payload' => $next()];
        }

        return $traces;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff((array)scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        }
    }
}
