<?php

namespace Perfbase\CakePHP\Tests\Buffer;

use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Tests\TestApp\Database;
use RuntimeException;

/**
 * `perfbase sync` in real processes against a real HTTP server, with CakePHP's
 * own Http client. SQLite and files always; MySQL and PostgreSQL when given.
 */
class BufferProcessTest extends BufferTestCase
{
    /** @var array<int, resource> */
    private array $processes = [];

    private string $ingest = '';

    private int $port = 0;

    private string $backend = 'sqlite';

    /** @return array<string, array{string}> */
    public static function backends(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'file' => ['file']];
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }

        parent::tearDown();
    }

    /**
     * @dataProvider backends
     */
    public function testBytesArriveAsStored(string $backend): void
    {
        $this->useBackend($backend);
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
        }
        $this->startIngest();

        $this->assertSame(0, $this->finish($this->startSync('key-one')));

        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('PBB1', $requests[0]['magic']);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('/v1/submit', $requests[0]['path']);
        $this->assertSame('Bearer key-one', $requests[0]['authorization']);
        $this->assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
        $this->assertSame(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
        $header = $requests[0]['traces'][0]['header'];
        $this->assertSame(['id', 'w', 'v', 't'], array_keys($header));
        $this->assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testTwoRunsAtOnceNeverSendATraceTwice(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(1500);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '100');
        // One server process, so it takes one request at a time; the runs still overlap.
        $gate = $this->directory . '/go';
        $first = $this->startSync('key-one', $gate);
        $second = $this->startSync('key-two', $gate);
        $this->waitFor(function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        $this->assertSame(0, $this->finish($first));
        $this->assertSame(0, $this->finish($second));
        // A run stops after 50 seconds, which a slow machine can reach.
        for ($i = 0; $i < 5 && $this->buffer()->count() > 0; $i++) {
            $this->assertSame(0, $this->finish($this->startSync('key-three')));
        }

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        unset($senders['Bearer key-three']);
        $this->assertCount(2, $senders, 'Both runs must have sent something.');
        $this->assertCount(1500, $ids);
        $this->assertCount(1500, array_unique($ids));
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testARunKilledWhileSendingLosesNothing(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(150);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '20000');

        $victim = $this->startSync('key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        proc_terminate($victim, 9);
        $this->finish($victim);

        $this->assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        proc_terminate($this->processes[0], 9);
        $this->startIngest();
        unlink($this->ingest . '/delay');

        // The claim of the dead run still holds: only the other 50 are free.
        $this->assertSame(0, $this->finish($this->startSync('key-two')));
        $this->assertSame(100, $this->buffer()->count());

        if ($backend === 'file') {
            foreach (glob($this->directory . '/buffer/*.claim-*') ?: [] as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        } else {
            Database::connection()->execute('UPDATE perfbase_traces SET claimed_until = ?', [time() - 1]);
        }

        $this->assertSame(0, $this->finish($this->startSync('key-three')));
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testIngestThatIsAwayKeepsEverything(string $backend): void
    {
        $this->useBackend($backend);
        $this->buffer()->store('trace', '1.0.0', 1);
        $this->port = $this->freePort();

        $this->assertSame(1, $this->finish($this->startSync('key-one')));

        $this->assertSame(['trace'], array_column($this->waiting(), 'payload'));
    }

    /**
     * A process of its own, so that only sending is measured.
     *
     * @dataProvider backends
     */
    public function testSendingAFullRequestHoldsEachPayloadOnce(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(100, function (): string {
            return random_bytes(160 * 1024);
        });
        $this->startIngest();

        $this->assertSame(0, $this->finish($this->startSync('key-one')));

        $this->assertCount(100, $this->requests()[0]['traces']);
        $log = (string) file_get_contents($this->directory . '/key-one.log');
        $this->assertSame(1, preg_match('/peak=(\d+)/', $log, $match), $log);
        if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
            fwrite(STDERR, sprintf("\n%s: peak %.1f MB\n", $backend, $match[1] / 1048576));
        }
        // 16 MB of payloads, held once: the body goes to disk as it is built.
        $this->assertLessThan(36 * 1048576, (int) $match[1]);
    }

    /**
     * The ingest limits the whole body, not the payloads in it.
     *
     * @dataProvider backends
     */
    public function testTheFramingCountsTowardsTheSizeOfARequest(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }
        $this->startIngest();

        $this->assertSame(0, $this->finish($this->startSync('key-one')));

        $requests = $this->requests();
        $this->assertCount(2, $requests);
        $sent = [];
        foreach ($requests as $request) {
            $sent = array_merge($sent, array_column($request['traces'], 'sha1'));
        }
        $this->assertEqualsCanonicalizing(array_map('sha1', $payloads), $sent);
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider backends
     */
    public function testATraceTooLargeForAnyRequestDoesNotBlockTheOthers(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        usleep(2000);
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);
        $this->startIngest();

        $this->assertSame(0, $this->finish($this->startSync('key-one')));

        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertEqualsCanonicalizing([sha1('second'), sha1('third')], array_column($requests[0]['traces'], 'sha1'));
        $this->assertSame(0, $this->buffer()->count());
        $this->assertMatchesRegularExpression(
            '/log: warning: Perfbase: the ingest refused trace [0-9a-f-]{36} \(413\), it is deleted\./',
            (string) file_get_contents($this->directory . '/key-one.log')
        );
    }

    /** One transaction, as a commit for each row is slow on a busy machine. */
    private function seedTraces(int $count, ?callable $payload = null): void
    {
        $store = function () use ($count, $payload): void {
            for ($i = 0; $i < $count; $i++) {
                $this->buffer()->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
            }
        };
        $this->backend === 'file' ? $store() : Database::connection()->transactional($store);
        $this->assertSame($count, $this->buffer()->count());
    }

    private function useBackend(string $backend): void
    {
        $this->backend = $backend;
        if ($backend === 'file') {
            $this->useMode('file');
            return;
        }

        $this->useDatabase($backend);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private function startIngest(): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[0] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @return resource */
    private function startSync(string $apiKey, string $gate = '')
    {
        $config = [
            'database' => $this->backend === 'file' ? null : Database::config($this->backend, $this->directory),
            'perfbase' => ['api_key' => $apiKey, 'api_url' => "http://127.0.0.1:$this->port"] + PerfbaseConfig::get(),
        ];

        return $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'memory_limit=' . (getenv('PERFBASE_TEST_WORKER_MEMORY') ?: '128M'), __DIR__ . '/../fixtures/worker.php'],
            ['PERFBASE_WORKER' => (string) json_encode($config), 'PERFBASE_WORKER_GATE' => $gate],
            $apiKey
        );
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    private function start(array $command, array $environment, string $name)
    {
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0700);
        }
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    /** @param resource $process */
    private function finish($process): int
    {
        $code = -1;
        $this->waitFor(function () use ($process, &$code): bool {
            $status = proc_get_status($process);
            $code = $status['exitcode'];

            return !$status['running'];
        });

        return $code;
    }

    private function waitFor(callable $condition): void
    {
        $until = microtime(true) + 90;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                $this->fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }
}
