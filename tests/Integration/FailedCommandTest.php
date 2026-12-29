<?php

namespace Perfbase\CakePHP\Tests\Integration;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\CommandCollection;
use Cake\Console\CommandRunner;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Core\ConsoleApplicationInterface;
use Cake\Event\EventListenerInterface;
use Cake\Event\EventManager;
use Perfbase\CakePHP\Event\Cake5ConsoleListener;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\InMemoryExtension;
use Perfbase\CakePHP\Tests\Helpers\QueuedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * CakePHP does not dispatch `Command.afterExecute` when a command throws. These
 * tests run commands through CakePHP's own runner and `executeCommand()`.
 */
class FailedCommandTest extends TestCase
{
    private InMemoryExtension $extension;

    private QueuedHttpClient $http;

    private Cake5ConsoleListener $listener;

    /** @var array<int, Command> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        // CakePHP 4 dispatches no command events; ProfiledCommand has its own try/catch.
        if (version_compare(Configure::version(), '5.0', '<')) {
            $this->markTestSkipped('Automatic command profiling needs CakePHP 5');
        }

        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'include' => ['http' => ['*'], 'console' => ['*']],
            'exclude' => ['http' => [], 'console' => ['cake worker']],
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        $config = Config::fromArray(['api_key' => 'test-key']);
        $this->extension = new InMemoryExtension();
        $this->http = new QueuedHttpClient();
        $client = new Perfbase($config, $this->extension, new ApiClient($config, $this->http));
        PerfbaseLocator::setFactory(static function () use ($client): Perfbase {
            return $client;
        });

        $this->listener = new Cake5ConsoleListener();
        EventManager::instance()->on($this->listener);
    }

    protected function tearDown(): void
    {
        if (isset($this->listener)) {
            EventManager::instance()->off($this->listener);
        }
        // CommandRunner leaves each command listening on the global event manager.
        foreach ($this->commands as $command) {
            if ($command instanceof EventListenerInterface) { // since CakePHP 5.3
                EventManager::instance()->off($command);
            }
        }
        ConsoleCommandLifecycle::resetActive();
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        parent::tearDown();
    }

    public function testNextCommandDoesNotJoinTheTraceOfAFailedOne(): void
    {
        $this->runCommand('worker', function (Command $worker): void {
            $this->executeFailing($worker);
            $this->extension->call('betweenJobs');
            $worker->executeCommand($this->job('secondJob'));
        });

        $this->assertSame([['secondJob']], $this->sentCalls());
    }

    public function testFailedCommandIsNotSentOnceItsCallerHasEnded(): void
    {
        $this->runCommand('worker', function (Command $worker): void {
            $this->executeFailing($worker);
            $this->extension->call('betweenJobs');
        });
        $this->listener->flushPendingLifecycles();

        $this->assertSame([], $this->sentCalls());
    }

    public function testFailedCommandIsNotSentWhenTheProcessStopsInsideItsCaller(): void
    {
        $this->runCommand('worker', function (Command $worker): void {
            $this->executeFailing($worker);
            $this->extension->call('betweenJobs');
            $this->listener->flushPendingLifecycles();
        });

        $this->assertSame([], $this->sentCalls());
        $this->assertSame([], $this->extension->calls);
    }

    public function testSameCommandInstanceCanRunAgainAfterItFailed(): void
    {
        $this->runCommand('worker', function (Command $worker): void {
            $attempts = 0;
            $job = $this->job('unused', function () use (&$attempts): void {
                $this->extension->call('attempt' . ++$attempts);
                if ($attempts === 1) {
                    throw new RuntimeException('job failed');
                }
            });

            try {
                $worker->executeCommand($job);
            } catch (RuntimeException $exception) {
                $this->extension->call('betweenJobs');
            }
            $worker->executeCommand($job);
        });

        $this->assertSame([['unused', 'attempt2']], $this->sentCalls());
    }

    public function testRunningCommandStaysTheOwnerAroundNestedOnes(): void
    {
        $this->runCommand('import', function (Command $import): void {
            $this->extension->call('before');
            $this->executeFailing($import);
            $import->executeCommand($this->job('nestedJob'));
            $this->extension->call('after');
        });

        $this->assertSame([['root', 'before', 'failingJob', 'nestedJob', 'after']], $this->sentCalls());
    }

    public function testCommandThatRunsItselfStaysTheOwner(): void
    {
        $depth = 0;
        $this->runCommand('import', function (Command $import) use (&$depth): void {
            $this->extension->call('level' . $depth);
            if ($depth++ === 0) {
                $import->executeCommand($import);
                $this->extension->call('after');
            }
        });

        $this->assertSame([['root', 'level0', 'root', 'level1', 'after']], $this->sentCalls());
    }

    public function testFailedTopLevelCommandIsStillSentAtShutdown(): void
    {
        try {
            $this->runCommand('import', function (): void {
                throw new RuntimeException('import failed');
            });
            $this->fail('The command exception is rethrown');
        } catch (RuntimeException $exception) {
            $this->assertSame('import failed', $exception->getMessage());
        }
        $this->listener->flushPendingLifecycles();

        $this->assertSame([['root']], $this->sentCalls());
    }

    private function executeFailing(Command $caller): void
    {
        try {
            $caller->executeCommand($this->job('failingJob', static function (): void {
                throw new RuntimeException('job failed');
            }));
        } catch (RuntimeException $exception) {
            // The caller carries on, as a worker does.
        }
    }

    /**
     * @return array<int, array<int, string>> The calls in each uploaded trace.
     */
    private function sentCalls(): array
    {
        return array_map(static function (string $body): array {
            return json_decode($body, true)['calls'];
        }, $this->http->bodies);
    }

    private function job(string $name, ?callable $work = null): Command
    {
        return $this->command(function () use ($name, $work): void {
            $this->extension->call($name);
            if ($work !== null) {
                $work();
            }
        });
    }

    private function command(callable $work): Command
    {
        $command = new class extends Command {
            /** @var callable */
            public $work;

            public function execute(Arguments $args, ConsoleIo $io)
            {
                ($this->work)($this);

                return 0;
            }
        };
        $command->work = $work;
        $this->commands[] = $command;

        return $command;
    }

    /**
     * Run a command the way `bin/cake <name>` does.
     */
    private function runCommand(string $name, callable $work): void
    {
        $command = $this->command(function (Command $command) use ($work): void {
            // "root" marks each run of the outer command when it is the profiled one.
            if ($command->getName() !== 'cake worker') {
                $this->extension->call('root');
            }
            $work($command);
        });

        $app = new class ($name, $command) implements ConsoleApplicationInterface {
            private string $name;

            private Command $command;

            public function __construct(string $name, Command $command)
            {
                $this->name = $name;
                $this->command = $command;
            }

            public function bootstrap(): void
            {
            }

            public function console(CommandCollection $commands): CommandCollection
            {
                return $commands->add($this->name, $this->command);
            }
        };

        (new CommandRunner($app))->run(['cake', $name], new ConsoleIo());
    }
}
