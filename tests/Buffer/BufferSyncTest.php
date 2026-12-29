<?php

namespace Perfbase\CakePHP\Tests\Buffer;

use Cake\Http\Client\Response;
use Perfbase\CakePHP\Tests\TestApp\Console;
use Perfbase\CakePHP\Tests\TestApp\Database;
use Perfbase\CakePHP\Tests\TestApp\FakeSyncCommand;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

class BufferSyncTest extends BufferTestCase
{
    /** @var array<int, array<int, array{header: array<string, mixed>, payload: string}>> */
    private array $requests = [];

    /**
     * @dataProvider stores
     */
    public function testSendsOldestFirstInRequestsOfAHundred(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(250);
        $sent = null;
        $this->fakeIngest(null, function (RequestInterface $request) use (&$sent): void {
            $sent = $request;
        });

        $this->assertSame(0, $this->sync()['code']);

        $this->assertSame([100, 100, 50], array_map('count', $this->requests));
        $payloads = array_column(array_merge(...$this->requests), 'payload');
        $this->assertSame('trace-0', $payloads[0]);
        $this->assertSame('trace-249', $payloads[249]);
        $this->assertSame(['id', 'w', 'v', 't'], array_keys($this->requests[0][0]['header']));
        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame('https://ingest.test/v1/submit', (string)$sent->getUri());
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('Bearer test-key', $sent->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.perfbase.batch', $sent->getHeaderLine('Content-Type'));
    }

    /**
     * @dataProvider stores
     */
    public function testARequestHoldsAtMostSixteenMegabytes(string $mode): void
    {
        $this->prepare($mode);
        // The fake keeps every request and this test reads each back.
        ini_set('memory_limit', '512M');
        foreach (['a', 'b', 'c'] as $letter) {
            $this->buffer()->store(str_repeat($letter, 7 * 1048576), '1.0.0', 1);
        }
        $this->fakeIngest();

        $this->assertSame(0, $this->sync()['code']);
        $this->assertSame([2, 1], array_map('count', $this->requests));
    }

    public function testTheBulkRequestHasAMinuteAndTheSetTimeoutIsForConnecting(): void
    {
        $this->useDatabase();
        $this->configure([], ['proxy' => 'http://proxy.test:8080']);
        $this->seedTraces(1);
        $options = [];
        FakeSyncCommand::$ingest = function (RequestInterface $request, array $sent) use (&$options): Response {
            $options = $sent;

            return new Response(['HTTP/1.1 500 Server Error'], '');
        };

        $this->sync();

        $this->assertSame(60, $options['timeout']);
        $this->assertSame([CURLOPT_CONNECTTIMEOUT => 5], $options['curl']);
        $this->assertSame(['proxy' => 'http://proxy.test:8080'], $options['proxy']);
    }

    /**
     * @dataProvider stores
     */
    public function testNothingWaitingAndDryRun(string $mode): void
    {
        $this->prepare($mode);
        $this->fakeIngest();

        $this->assertSame(0, $this->sync()['code']);

        $this->seedTraces(2);
        $result = $this->sync(['--dry-run']);
        $this->assertSame(0, $result['code']);
        $this->assertStringContainsString('2 traces waiting (', $result['output']);
        $this->assertSame(2, $this->buffer()->count());
        $this->assertSame([], $this->requests);
    }

    public function testInSyncModeTheCommandsSayThereIsNothingToDo(): void
    {
        $this->useMode('sync');

        foreach (['sync', 'clear'] as $command) {
            $result = Console::run(['perfbase', $command]);
            $this->assertSame(0, $result['code']);
            $this->assertStringContainsString('sent at once', $result['output']);
        }
    }

    /**
     * @dataProvider stores
     */
    public function testEachTraceIsKeptOrDeletedByItsAnswer(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(8);
        // In order of the traces; null means the answer does not name it.
        $statuses = [202, 400, 413, 415, 422, 429, 503, null];
        $this->fakeIngest(function (array $trace) use ($statuses): ?int {
            return $statuses[(int)substr($trace['payload'], 6)];
        });

        $this->assertSame(0, $this->sync()['code']);

        $this->assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        $this->assertCount(4, $this->logs());
        $this->assertStringNotContainsString('trace-1', implode('', $this->logs()));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function outages(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            foreach (['no answer' => 0, 'server error' => 500, 'month full' => 429, 'key refused' => 401, 'forbidden' => 403] as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider outages
     */
    public function testRequestThatFailsKeepsEverythingAndStops(string $mode, int $status): void
    {
        $this->prepare($mode);
        $this->seedTraces(150);
        $calls = 0;
        FakeSyncCommand::$ingest = function () use ($status, &$calls): Response {
            $calls++;
            if ($status === 0) {
                throw new RuntimeException('Connection refused');
            }

            return new Response(["HTTP/1.1 $status Nope"], 'nope');
        };

        $this->assertSame(1, $this->sync()['code']);

        $this->assertSame(1, $calls);
        $this->assertCount(150, $this->waiting());
        $this->assertCount(1, $this->logs());
    }

    public function testAnswerThatTakesNoTraceStopsTheRun(): void
    {
        $this->useDatabase();
        $this->seedTraces(150);
        $this->fakeIngest(function (): int {
            return 429;
        });

        $this->assertSame(1, $this->sync()['code']);
        $this->assertCount(1, $this->requests);
        $this->assertCount(150, $this->waiting());
    }

    public function testAnswerWithoutResultsKeepsEverything(): void
    {
        $this->useDatabase();
        $this->seedTraces(2);
        FakeSyncCommand::$ingest = function (): Response {
            return new Response(['HTTP/1.1 200 OK'], '<html>hello</html>');
        };

        $this->assertSame(1, $this->sync()['code']);
        $this->assertCount(2, $this->waiting());
    }

    public function testWithoutAnApiKeyNothingIsSentOrLost(): void
    {
        $this->useDatabase();
        $this->seedTraces(2);
        $this->configure([], ['api_key' => null]);
        $this->fakeIngest();

        $result = $this->sync();

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('no API key', $result['output']);
        $this->assertSame([], $this->requests);
        $this->assertSame(2, $this->buffer()->count());
    }

    public function testADatabaseThatIsDownFailsWithoutDetails(): void
    {
        $this->useDatabase();
        Database::connection()->execute('DROP TABLE perfbase_traces');

        $result = $this->sync();

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('sending failed', $result['output']);
        $this->assertStringNotContainsString('SELECT', implode('', $this->logs()) . $result['output']);
    }

    /**
     * @dataProvider stores
     */
    public function testOldTracesAreDeletedUnsent(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(3);
        $this->fakeIngest();
        $this->configure(['max_age_hours' => 1]);

        if ($mode === 'database') {
            Database::connection()->execute(
                'UPDATE perfbase_traces SET created_at = ? WHERE id <= 2',
                [gmdate('Y-m-d\TH:i:s\Z', time() - 7200)]
            );
        } else {
            foreach (array_slice($this->files(), 0, 2) as $file) {
                rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
            }
        }

        $this->assertSame(0, $this->sync()['code']);

        $this->assertSame(['trace-2'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('deleted 2 traces', $this->logs()[0]);
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testDamagedRowsAreRemovedAndTheOthersSent(): void
    {
        $this->useDatabase();
        $this->seedTraces(4);
        $connection = Database::connection();
        $connection->execute("UPDATE perfbase_traces SET payload = '!!!' WHERE id = 1");
        $connection->execute('UPDATE perfbase_traces SET size = 999 WHERE id = 2');
        $connection->execute('UPDATE perfbase_traces SET wire_version = 0 WHERE id = 3');
        $this->fakeIngest();

        $this->assertSame(0, $this->sync()['code']);

        $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('removed 3 damaged', $this->logs()[0]);
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testDamagedFilesAreRemovedAndTheOthersSent(): void
    {
        $this->useMode('file');
        $this->seedTraces(4);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string)file_get_contents($files[2]), 0, -2));
        $this->fakeIngest();

        $this->assertSame(0, $this->sync()['code']);

        $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('removed 3 damaged', $this->logs()[0]);
        $this->assertSame([], $this->files());
    }

    /**
     * @dataProvider stores
     */
    public function testClaimOfADeadRunRunsOut(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(2);
        $this->buffer()->claim('dead');
        $this->fakeIngest();

        $this->assertSame(0, $this->sync()['code']);
        $this->assertSame([], $this->requests);

        if ($mode === 'database') {
            $until = (int)Database::connection()->execute('SELECT claimed_until FROM perfbase_traces')->fetchAll()[0][0];
            $this->assertEqualsWithDelta(time() + 120, $until, 5);
            Database::connection()->execute('UPDATE perfbase_traces SET claimed_until = ?', [time() - 1]);
        } else {
            foreach ($this->files() as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        }

        $this->assertSame(0, $this->sync()['code']);
        $this->assertCount(2, $this->requests[0]);
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider stores
     */
    public function testClearAsksUnlessForced(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(3);

        $result = Console::run(['perfbase', 'clear'], "n\n");
        $this->assertSame(0, $result['code']);
        $this->assertStringContainsString('Delete 3 waiting traces unsent?', $result['output']);
        $this->assertSame(3, $this->buffer()->count());

        $this->assertSame(0, Console::run(['perfbase', 'clear', '--force'])['code']);
        $this->assertSame(0, $this->buffer()->count());
    }

    private function seedTraces(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->buffer()->store("trace-$i", '1.0.0', 1);
        }
        $this->assertSame($count, $this->buffer()->count());
    }

    /**
     * @return array<int, string>
     */
    private function files(): array
    {
        return glob($this->directory . '/buffer/*.trace*') ?: [];
    }

    /**
     * @param array<int, string> $arguments
     * @return array{code: int, output: string}
     */
    private function sync(array $arguments = []): array
    {
        return Console::run(array_merge(['perfbase', 'sync'], $arguments));
    }

    private function fakeIngest(?callable $status = null, ?callable $see = null): void
    {
        FakeSyncCommand::$ingest = function (RequestInterface $request) use ($status, $see): Response {
            if ($see !== null) {
                $see($request);
            }
            $this->requests[] = $traces = self::parseBatch((string)$request->getBody());
            $results = [];
            foreach ($traces as $trace) {
                $code = $status === null ? 202 : $status($trace);
                if ($code !== null) {
                    $results[] = ['id' => $trace['header']['id'], 'status' => $code];
                }
            }

            return new Response(
                ['HTTP/1.1 200 OK', 'Content-Type: application/json'],
                (string)json_encode(['results' => $results])
            );
        };
    }
}
