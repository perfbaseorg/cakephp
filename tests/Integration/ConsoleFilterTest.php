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
use Perfbase\CakePHP\PerfbasePlugin;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\InMemoryExtension;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use Perfbase\CakePHP\Tests\Helpers\QueuedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;

/**
 * Console filters against the names CakePHP's own runner gives commands
 * (`cake queue worker`).
 */
class ConsoleFilterTest extends TestCase
{
    private QueuedHttpClient $http;

    private ?Command $command = null;

    protected function setUp(): void
    {
        parent::setUp();

        // CakePHP 4 dispatches no command events.
        if (version_compare(Configure::version(), '5.0', '<')) {
            $this->markTestSkipped('Automatic command profiling needs CakePHP 5');
        }

        Configure::clear();
    }

    protected function tearDown(): void
    {
        if ($this->command instanceof EventListenerInterface) { // since CakePHP 5.3
            EventManager::instance()->off($this->command);
        }
        PerfbasePlugin::resetForTests();
        parent::tearDown();
    }

    /**
     * @dataProvider longRunningCommands
     */
    public function testLongRunningCommandIsNotProfiledByDefault(string $name): void
    {
        $this->assertSame([], $this->profiledActions($name));
    }

    /**
     * @return array<string, array{string}>
     */
    public function longRunningCommands(): array
    {
        return [
            'cakephp/queue and dereuromark/cakephp-queue' => ['queue worker'],
            'cakephp/queue short name' => ['worker'],
            'dereuromark/cakephp-queue runner' => ['queue run'],
            'development server' => ['server'],
            'REPL' => ['console'],
        ];
    }

    public function testNormalCommandIsProfiledByDefaultUnderItsFullName(): void
    {
        $this->assertSame(['cake cache clear'], $this->profiledActions('cache clear'));
    }

    /**
     * @dataProvider developerPatterns
     * @param array<string> $include
     * @param array<string> $exclude
     * @param array<string> $expected
     */
    public function testDeveloperPatterns(array $include, array $exclude, array $expected): void
    {
        $actions = $this->profiledActions('cache clear', [
            'include' => ['console' => $include],
            'exclude' => ['console' => $exclude],
        ]);

        $this->assertSame($expected, $actions);
    }

    /**
     * @return array<string, array{array<string>, array<string>, array<string>}>
     */
    public function developerPatterns(): array
    {
        return [
            'include with cake' => [['cake cache *'], [], ['cake cache clear']],
            'include without cake' => [['cache *'], [], ['cake cache clear']],
            'include regex with cake' => [['/^cake cache/'], [], ['cake cache clear']],
            'exclude with cake' => [['*'], ['cake cache clear'], []],
            'exclude without cake' => [['*'], ['cache clear'], []],
        ];
    }

    /**
     * Run a command the way `bin/cake <name>` does.
     *
     * @param array<string, mixed> $settings
     * @return array<int, string> The `action` of each uploaded trace.
     */
    private function profiledActions(string $name, array $settings = []): array
    {
        Configure::write('Perfbase', $settings + ['enabled' => true, 'api_key' => 'test-key', 'sample_rate' => 1.0]);
        (new PerfbasePlugin())->bootstrap(PerfbaseMockFactory::application());

        $config = Config::fromArray(['api_key' => 'test-key']);
        $this->http = new QueuedHttpClient();
        $client = new Perfbase($config, new InMemoryExtension(), new ApiClient($config, $this->http));
        PerfbaseLocator::setFactory(static function () use ($client): Perfbase {
            return $client;
        });

        $this->command = new class extends Command {
            public function execute(Arguments $args, ConsoleIo $io)
            {
                return 0;
            }
        };

        $app = new class ($name, $this->command) implements ConsoleApplicationInterface {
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

        $this->assertSame(0, (new CommandRunner($app))->run(['cake', $name], new ConsoleIo()));

        return array_map(static function (string $body): string {
            return json_decode($body, true)['attributes']['action'];
        }, $this->http->bodies);
    }
}
