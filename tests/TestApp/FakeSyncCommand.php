<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Http\Client;
use Cake\Http\Client\AdapterInterface;
use Cake\Http\Client\Response;
use Perfbase\CakePHP\Command\PerfbaseSyncCommand;
use Psr\Http\Message\RequestInterface;

/**
 * `perfbase sync` with a scripted ingest behind CakePHP's Http client.
 */
class FakeSyncCommand extends PerfbaseSyncCommand
{
    /** @var (callable(RequestInterface, array<string, mixed>): Response)|null */
    public static $ingest = null;

    protected function httpClient(): Client
    {
        $adapter = new class implements AdapterInterface {
            public function send(RequestInterface $request, array $options): array
            {
                return [call_user_func(FakeSyncCommand::$ingest, $request, $options)];
            }
        };

        return new Client(['adapter' => $adapter]);
    }
}
