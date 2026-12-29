<?php

namespace Perfbase\CakePHP\Tests\Buffer;

use Cake\Core\Configure;
use Perfbase\CakePHP\Support\TraceText;
use Perfbase\CakePHP\Tests\TestApp\Application;
use Perfbase\CakePHP\Tests\TestApp\Console;
use Perfbase\CakePHP\Tests\TestApp\ImportCommand;
use Perfbase\CakePHP\Tests\TestApp\MailCommand;
use Perfbase\CakePHP\Tests\TestApp\PlainCommand;

class ShowCommandTest extends BufferTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ImportCommand::$extension = $this->extension;
        Application::$commands += [
            'orders import' => ImportCommand::class,
            'orders plain' => PlainCommand::class,
            'orders mail' => MailCommand::class,
        ];
    }

    protected function tearDown(): void
    {
        ImportCommand::$extension = null;
        parent::tearDown();
    }

    /**
     * @dataProvider modes
     */
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->prepare($mode);
        $this->configure([], ['sample_rate' => 0.0]);

        $result = $this->show(['--run=orders import --limit=5']);

        $this->assertSame(3, $result['code'], 'The status of the command itself');
        $this->assertStringContainsString("imported\n", $result['output']);
        $this->assertStringContainsString('calls: import of 5', $result['output']);
        $this->assertStringContainsString('  action: cake orders import', $result['output']);
        $this->assertStringContainsString('  exit_code: 3', $result['output']);
        $this->assertSame(1, substr_count($result['output'], 'attributes:'), 'show itself is not recorded');
        $this->assertSame([], $this->sdkHttp->bodies, 'Nothing is sent');
        if ($mode !== 'sync') {
            $this->assertSame(0, $this->buffer()->count(), 'Nothing is kept');
        }
        $this->assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
    }

    public function testAQuotedValueStaysOneValue(): void
    {
        $result = $this->show(['--run=orders import --limit="5 or 6"']);

        $this->assertStringContainsString('calls: import of 5 or 6', $result['output']);
    }

    public function testACommandThatOnlyTheContainerCanBuildRuns(): void
    {
        $result = $this->show(['--run=orders mail']);

        $this->assertSame(0, $result['code'], $result['output']);
        $this->assertStringContainsString('calls: mail to the mailbox', $result['output']);
    }

    public function testACommandThatAbortsStillHasItsTrace(): void
    {
        $result = $this->show(['--run=orders import --then=abort']);

        $this->assertSame(4, $result['code']);
        $this->assertStringContainsString('calls: import of', $result['output']);
    }

    public function testAPlainCommandIsRecordedAsBinCakeRecordsIt(): void
    {
        $result = $this->show(['--run=orders plain']);

        if (version_compare(Configure::version(), '5.0.0', '>=')) {
            $this->assertSame(5, $result['code']);
            $this->assertStringContainsString('calls: plain work', $result['output']);
        } else {
            $this->assertSame(1, $result['code']);
            $this->assertStringContainsString('ProfiledCommand', $result['output']);
        }
        $this->assertSame([], $this->sdkHttp->bodies);
    }

    public function testACommandThatIsLeftOutIsNamedAsSuch(): void
    {
        $this->configure([], ['exclude' => ['console' => ['orders *']]]);

        $result = $this->show(['--run=orders import']);

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Nothing was recorded', $result['output']);
    }

    public function testAnUnknownCommandIsNamed(): void
    {
        $result = $this->show(['--run=orders export']);

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Unknown command `orders export`', $result['output']);
    }

    public function testACommandThatThrowsIsPrintedAndLeavesNothingBehind(): void
    {
        $this->useMode('sync');

        try {
            $this->show(['--run=orders import --then=throw']);
            $this->fail('The exception of the command is passed on');
        } catch (\RuntimeException $exception) {
            $this->assertSame('the import broke', $exception->getMessage());
        }

        $this->assertStringContainsString('calls: import of', Console::$output);
        $this->assertStringContainsString('  exception: RuntimeException', Console::$output);
        $this->assertSame([], $this->sdkHttp->bodies);
        $this->assertSame([], $this->extension->calls);

        $this->request('call of the next request');
        $this->assertCount(1, $this->sdkHttp->bodies);
        $this->assertStringContainsString('call of the next request', $this->sdkHttp->bodies[0]);
        $this->assertStringNotContainsString('import of', $this->sdkHttp->bodies[0]);
    }

    public function testTracesAreSentAgainAfterwards(): void
    {
        $this->useMode('sync');
        $this->show(['--run=orders import']);
        $this->request('call of the next request');

        $this->assertCount(1, $this->sdkHttp->bodies);
        $this->assertStringContainsString('call of the next request', $this->sdkHttp->bodies[0]);
    }

    /**
     * @dataProvider stores
     */
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->prepare($mode);
        $this->assertStringContainsString('No trace is waiting', $this->show()['output']);

        $this->request('older call');
        usleep(2000);
        $this->request('newer call');

        $result = $this->show();
        $this->assertSame(0, $result['code']);
        $this->assertStringContainsString('newer call', $result['output']);
        $this->assertStringNotContainsString('older call', $result['output']);
        $this->assertSame(2, $this->buffer()->count());
        $this->assertCount(2, $this->waiting(), 'Unclaimed and undamaged');
    }

    /**
     * @dataProvider databases
     */
    public function testTheNewestOfLargeTracesOnEveryDatabase(string $backend): void
    {
        $this->useMode('database');
        $this->useDatabase($backend);
        foreach (['a', 'b', 'c'] as $letter) {
            $this->buffer()->store(str_repeat($letter, 3 * 1048576), '1.0.0', 1);
        }

        $this->assertSame(str_repeat('c', 3 * 1048576), $this->buffer()->newest());
        $this->assertSame(3, $this->buffer()->count());
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->useMode('sync');

        $result = $this->show();

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('--run=', $result['output']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        // This process's output is PHPUnit's channel, and PHP 8.6 prints deprecations into it.
        ini_set('display_errors', '0');

        $result = $this->show(['--run=orders import'], false);

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Update it', $result['output']);
        $this->assertStringNotContainsString('imported', $result['output']);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            $this->markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        $this->assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        $this->assertStringContainsString('calls of "real":', $text);
        $this->assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        $this->assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }

    public function testTextThatLooksLikeAColourTagIsPrintedAsItIs(): void
    {
        $this->useMode('file');
        $this->buffer()->store('{"formatVersion":2,"attributes":{"action":"<info>x</info>"}}', '1.0.0', 1);

        $this->assertStringContainsString('  action: <info>x</info>', $this->show()['output']);
    }

    /**
     * @param array<int, string> $arguments
     * @return array{code: int, output: string}
     */
    private function show(array $arguments = [], bool $withDecoder = true): array
    {
        $GLOBALS['perfbase_test_no_decoder'] = !$withDecoder;
        require_once dirname(__DIR__) . '/fixtures/decode.php';

        return Console::run(array_merge(['perfbase', 'show'], $arguments));
    }
}
