<?php

/*
 * A second process for the tests: the test application with the settings and the
 * database of PERFBASE_WORKER (JSON), running `perfbase sync`.
 */

require __DIR__ . '/../bootstrap.php';

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Log\Log;
use Perfbase\CakePHP\Command\PerfbaseSyncCommand;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Tests\TestApp\Application;
use Perfbase\CakePHP\Tests\TestApp\Console;
use Perfbase\CakePHP\Tests\TestApp\Database;
use Perfbase\SDK\Config;

$worker = json_decode((string)getenv('PERFBASE_WORKER'), true);
Configure::write('App.encoding', 'UTF-8');
Configure::write('Perfbase', $worker['perfbase']);
if ($worker['database'] !== null) {
    Database::use($worker['database']);
}
Cache::setConfig('default', ['className' => ArrayEngine::class]);

// The SDK only takes https; the test ingest speaks plain http.
class WorkerSyncCommand extends PerfbaseSyncCommand
{
    protected function sdkConfig(): Config
    {
        $config = Mockery::mock(Config::class);
        $config->allows('getApiUrl')->andReturns(PerfbaseConfig::get()['api_url']);
        $config->allows('getApiKey')->andReturns(PerfbaseConfig::get()['api_key']);
        $config->allows('getTimeout')->andReturns(60);
        $config->allows('getProxy')->andReturns(null);

        return $config;
    }
}
Application::$commands = ['perfbase sync' => WorkerSyncCommand::class];

$before = 0;
Application::$afterBootstrap = static function () use (&$before): void {
    Log::setConfig('print', ['className' => 'Cake\Log\Engine\ArrayLog']);

    // Booting takes long enough for one run to finish before the next has begun.
    $gate = getenv('PERFBASE_WORKER_GATE');
    if ($gate) {
        touch($gate . '-' . getmypid());
        for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
            usleep(10000);
            clearstatcache();
        }
    }
    $before = memory_get_usage();
};

$result = Console::run(['perfbase', 'sync']);
// What sending needed on top of the booted app.
$peak = memory_get_peak_usage() - $before;
echo $result['output'];
foreach (Log::engine('print')->read() as $line) {
    echo 'log: ' . $line . "\n";
}
echo 'peak=' . $peak . "\n";
exit($result['code']);
