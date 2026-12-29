<?php

namespace Perfbase\CakePHP\Tests\Buffer;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Log\Log;
use Perfbase\CakePHP\Buffer\TraceBuffer;
use Perfbase\CakePHP\Command\PerfbaseClearCommand;
use Perfbase\CakePHP\Command\PerfbaseSyncCommand;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Tests\TestApp\Application;
use Perfbase\CakePHP\Tests\TestApp\Console;
use Perfbase\CakePHP\Tests\TestApp\Database;
use Perfbase\SDK\Exception\PerfbaseException;
use ReflectionProperty;
use RuntimeException;

class BufferStoreTest extends BufferTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['problemReported' => false, 'fullLoggedAt' => 0] as $name => $value) {
            $property = new ReflectionProperty(TraceBuffer::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $value);
        }
    }

    /**
     * @dataProvider stores
     */
    public function testFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->prepare($mode);

        $this->request('firstCall');

        $this->assertSame([], $this->sdkHttp->bodies);
        $this->assertSame([], $this->extension->calls);
        $traces = $this->waiting();
        $this->assertCount(1, $traces);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/', $traces[0]['id']);
        $this->assertSame(1, $traces[0]['w']);
        $this->assertSame('0.1.0', $traces[0]['v']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']);
        $data = json_decode($traces[0]['payload'], true);
        $this->assertSame(['firstCall'], $data['calls']);
        $this->assertSame('0', $data['attributes']['feature_flags']);
        $this->assertSame('200', $data['attributes']['http_status_code']);
    }

    /**
     * @dataProvider modes
     */
    public function testSecondRequestHoldsNothingOfTheFirst(string $mode): void
    {
        $this->prepare($mode);

        try {
            $this->request('firstCall', new RuntimeException('boom'));
        } catch (RuntimeException $expected) {
        }
        $this->request('secondCall');

        $second = json_decode(
            $mode === 'sync' ? $this->sdkHttp->bodies[1] : $this->waiting()[1]['payload'],
            true
        );
        $this->assertSame(['secondCall'], $second['calls']);
        $this->assertArrayNotHasKey('exception', $second['attributes']);
        $this->assertSame([], $this->extension->calls);
    }

    /**
     * @dataProvider modes
     */
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->prepare($mode);
        $this->sdkHttp->results = [new RuntimeException('network down')];

        try {
            $this->request('call', new RuntimeException('No account for markerA1@example.test, token tok_markerB2abc'));
        } catch (RuntimeException $expected) {
        }

        $stored = $mode === 'sync' ? $this->sdkHttp->bodies[0] : $this->waiting()[0]['payload'];
        $this->assertStringContainsString('RuntimeException', $stored);
        foreach (array_merge([$stored], $this->logs()) as $text) {
            $this->assertStringNotContainsString('markerA1', $text);
            $this->assertStringNotContainsString('markerB2', $text);
        }
    }

    public function testDatabaseThatFailsNeitherBreaksTheAppNorLogsTheTrace(): void
    {
        $this->useDatabase();
        Database::connection()->execute('DROP TABLE perfbase_traces');

        $response = $this->request('markerC3Call');

        $this->assertSame('ok', (string)$response->getBody());
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('trace could not be stored', $this->logs()[0]);
        $this->assertStringNotContainsString('markerC3', $this->logs()[0]);
        $this->assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), $this->logs()[0]);
        $this->assertSame([], $this->extension->calls);
    }

    public function testInDebugModeTheFailureIsThrownWithoutTheTrace(): void
    {
        $this->useDatabase();
        $this->configure([], ['debug' => true]);
        Database::connection()->execute('DROP TABLE perfbase_traces');

        try {
            $this->request('markerC3Call');
            $this->fail('Nothing was thrown');
        } catch (PerfbaseException $exception) {
            $this->assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), (string)$exception);
            $this->assertNull($exception->getPrevious());
        }
    }

    public function testFolderThatCannotBeWrittenDoesNotBreakTheApp(): void
    {
        file_put_contents($this->directory . '/a-file', '');
        $this->configure(['mode' => 'file', 'file' => ['path' => $this->directory . '/a-file/buffer']]);

        $response = $this->request('call');

        $this->assertSame('ok', (string)$response->getBody());
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('trace could not be stored', $this->logs()[0]);
    }

    /**
     * @dataProvider databases
     */
    public function testTraceIsStoredInsideAnOpenTransaction(string $backend): void
    {
        $this->useDatabase($backend);

        Database::connection()->transactional(function (): void {
            $this->request('call');
        });

        $this->assertFalse(Database::connection()->inTransaction());
        $this->assertSame(1, $this->buffer()->count());
    }

    /**
     * @dataProvider databases
     */
    public function testAFailedInsertLeavesTheTransactionOfTheAppUsable(string $backend): void
    {
        $this->useDatabase($backend);
        $connection = Database::connection();
        $connection->execute('DROP TABLE perfbase_traces');
        $connection->execute('CREATE TABLE app_orders (id integer)');

        $connection->transactional(function () use ($connection): void {
            $connection->execute('INSERT INTO app_orders VALUES (1)');
            $this->request('call');
            $connection->execute('INSERT INTO app_orders VALUES (2)');
        });

        $this->assertCount(2, $connection->execute('SELECT id FROM app_orders')->fetchAll());
        $this->assertStringContainsString('trace could not be stored', $this->logs()[0]);
    }

    /**
     * @dataProvider stores
     */
    public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void
    {
        $this->prepare($mode);
        $this->configure(['max_megabytes' => 0.00001]);

        $this->request('one');
        $this->request('two');

        $this->assertSame(0, $this->buffer()->count());
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('full', $this->logs()[0]);
    }

    public function testSizeIsNotAddedUpOnEveryRequest(): void
    {
        $this->useDatabase();
        $this->configure(['max_megabytes' => 1]);
        $this->request('one');

        // Were the rows added up again, this one would fill the buffer.
        Database::connection()->execute('UPDATE perfbase_traces SET size = 100000000');
        $this->request('two');

        $this->assertSame(2, $this->buffer()->count());
    }

    /**
     * @dataProvider stores
     */
    public function testCacheThatIsDownDoesNotMatter(string $mode): void
    {
        $this->prepare($mode);
        Cache::drop('default');

        $this->request('one');
        $this->assertSame(1, $this->buffer()->count());

        $this->configure(['max_megabytes' => 0.00001]);
        $this->request('two');
        $this->request('three');
        $this->assertSame(1, $this->buffer()->count());
        $this->assertCount(1, $this->logs());

        Cache::setConfig('default', ['className' => ArrayEngine::class]);
    }

    public function testFilesAreReadableByTheirOwnerOnly(): void
    {
        $this->useMode('file');
        $umask = umask(0);

        try {
            $this->request('one');
        } finally {
            umask($umask);
        }

        clearstatcache();
        $path = $this->directory . '/buffer';
        $files = glob($path . '/*.trace');
        $this->assertSame(0700, fileperms($path) & 0777);
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        $this->assertSame([], glob($path . '/*.tmp'));
    }

    /**
     * Set PERFBASE_TEST_TINY_DIR to a folder on a very small file system.
     */
    public function testRealFullDisk(): void
    {
        $tiny = getenv('PERFBASE_TEST_TINY_DIR');
        if (!$tiny) {
            $this->markTestSkipped('No small file system given.');
        }

        $this->configure(['mode' => 'file', 'file' => ['path' => $tiny . '/buffer']]);
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame('ok', (string)$this->request(str_repeat('x', 10000))->getBody());
        }

        $stored = $this->buffer()->count();
        $this->assertGreaterThan(0, $stored);
        $this->assertLessThan(40, $stored);
        $this->assertSame([], glob($tiny . '/buffer/*.tmp'));
        $this->assertCount($stored, $this->waiting());
        $this->assertNotEmpty($this->logs());
        $this->buffer()->clear();
    }

    public function testSyncSendsAsBefore(): void
    {
        $this->useDatabase();
        $this->useMode('sync');

        $this->request('firstCall');

        $this->assertCount(1, $this->sdkHttp->bodies);
        $this->assertNull(TraceBuffer::make());
        $this->assertSame([], Database::connection()->execute('SELECT id FROM perfbase_traces')->fetchAll());
        $this->assertSame([], glob($this->directory . '/buffer/*'));
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->useMode('carrier-pigeon');

        $this->request('one');
        $this->request('two');

        $this->assertCount(2, $this->sdkHttp->bodies);
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('sending.mode', $this->logs()[0]);
    }

    public function testSettingsFromBeforeSendingExistedKeepWorking(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
        ]);
        PerfbaseConfig::clearCache();
        $this->useFakes();

        $this->assertSame('sync', PerfbaseConfig::get()['sending']['mode']);
        $this->request('one');

        // And with the key emptied altogether.
        $this->configure([], ['sending' => null]);
        Configure::write('Perfbase.sending', null);
        PerfbaseConfig::clearCache();
        $this->useFakes();
        $this->request('two');

        $this->assertCount(2, $this->sdkHttp->bodies);
        $this->assertSame([], $this->logs());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badFolders(): array
    {
        return [
            'inside the web folder' => [WWW_ROOT . 'traces'],
            'the web folder itself' => [rtrim(WWW_ROOT, '/')],
            'relative' => ['traces'],
            'with dots' => [ROOT . '/var/../webroot/traces'],
            'not set' => [''],
        ];
    }

    /**
     * @dataProvider badFolders
     */
    public function testAFolderThatCannotBeUsedIsRefusedAndTracesAreSentAtOnce(string $path): void
    {
        $this->configure(['mode' => 'file', 'file' => ['path' => $path]]);

        $this->request('one');
        $this->request('two');

        $this->assertCount(2, $this->sdkHttp->bodies);
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('sending.file.path', $this->logs()[0]);
        $this->assertSame([], glob(WWW_ROOT . '*'));

        foreach (['sync', 'clear'] as $command) {
            $result = Console::run(['perfbase', $command]);
            $this->assertSame(1, $result['code']);
            $this->assertStringContainsString('sending.file.path', $result['output']);
        }
    }

    public function testALinkIntoTheWebFolderIsRefused(): void
    {
        symlink(rtrim(WWW_ROOT, '/'), $this->directory . '/link');
        $this->configure(['mode' => 'file', 'file' => ['path' => $this->directory . '/link/traces']]);

        $this->assertStringContainsString('web folder', (string)TraceBuffer::problem());
    }

    public function testTheMigrationCreatesTheTableAndTakesItAway(): void
    {
        $this->useDatabase();
        $this->assertContains('perfbase_traces', Database::connection()->getSchemaCollection()->listTables());

        $this->migrate('rollback');

        $this->assertNotContains('perfbase_traces', Database::connection()->getSchemaCollection()->listTables());
    }

    public function testTheTableNameCanBeChanged(): void
    {
        $this->configure(['database' => ['table' => 'waiting_traces']]);
        $this->useDatabase();

        $this->request('one');

        $this->assertContains('waiting_traces', Database::connection()->getSchemaCollection()->listTables());
        $this->assertSame(1, $this->buffer()->count());
    }

    public function testOwnCommandsAreNeverProfiled(): void
    {
        $this->useDatabase();
        Application::$commands = [];

        foreach ([new PerfbaseSyncCommand(), new PerfbaseClearCommand()] as $command) {
            $lifecycle = new ConsoleCommandLifecycle($command);
            $lifecycle->startProfiling();
            $this->extension->call('work');
            $lifecycle->stopProfiling();
        }
        $this->assertSame(0, $this->buffer()->count());

        // As bin/cake runs them: a trace of their own would be the next one waiting.
        $this->assertSame(0, Console::run(['perfbase', 'sync', '--dry-run'])['code']);
        $this->assertSame(0, Console::run(['perfbase', 'clear', '--force'])['code']);
        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame([], $this->sdkHttp->bodies);
    }
}
