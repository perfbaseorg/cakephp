<?php

namespace Perfbase\CakePHP\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Http\Client;
use Cake\Utility\Security;
use Laminas\Diactoros\Stream;
use Perfbase\CakePHP\Buffer\TraceBuffer;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\SDK\Config;
use RuntimeException;

/**
 * `bin/cake perfbase sync`: send the buffered traces in bulk. Never profiled.
 */
class PerfbaseSyncCommand extends Command
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    private ?ConsoleIo $console = null;

    public static function defaultName(): string
    {
        return 'perfbase sync';
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Send the buffered traces to Perfbase.')
            ->addOption('dry-run', ['boolean' => true, 'help' => 'Show what is waiting and send nothing.']);
    }

    /**
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io)
    {
        $this->console = $io;

        try {
            $problem = TraceBuffer::problem();
            if ($problem !== null) {
                return $this->failed($problem);
            }

            $buffer = TraceBuffer::make();
            if ($buffer === null) {
                $io->out('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return self::CODE_SUCCESS;
            }

            if ($args->getOption('dry-run')) {
                $io->out(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));

                return self::CODE_SUCCESS;
            }

            return $this->send($buffer);
        } catch (\Throwable $exception) {
            return $this->failed(sprintf('sending failed (%s), the traces are kept.', get_class($exception)));
        }
    }

    protected function sdkConfig(): Config
    {
        return Config::fromArray(PerfbaseConfig::sdkConfig());
    }

    protected function httpClient(): Client
    {
        return new Client();
    }

    private function send(TraceBuffer $buffer): int
    {
        if (empty(PerfbaseConfig::get()['api_key'])) {
            return $this->failed('no API key is set, the traces are kept.');
        }

        $config = $this->sdkConfig();
        $started = time();
        $token = bin2hex(Security::randomBytes(16));
        $sent = 0;

        $expired = $buffer->expire(time() - TraceBuffer::maxAgeSeconds());
        if ($expired > 0) {
            TraceBuffer::log(sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    TraceBuffer::log(sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                $done = $this->sendBatch($buffer, $config, $traces);
                if ($done === null) {
                    return self::CODE_ERROR;
                }
                $sent += $done;
            }
        } finally {
            // What was not accepted waits for the next run.
            $buffer->release($token);
            $buffer->renewCachedBytes();
        }

        $this->out(sprintf('Sent %d traces.', $sent));

        return self::CODE_SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return int|null Accepted traces, or null when the run has to stop
     */
    private function sendBatch(TraceBuffer $buffer, Config $config, array &$traces): ?int
    {
        $request = (new Client\Request(rtrim($config->getApiUrl(), '/') . '/v1/submit', 'POST', [
            'Authorization' => 'Bearer ' . $config->getApiKey(),
            'Content-Type' => 'application/vnd.perfbase.batch',
        ]))->withBody($this->body($traces));

        // The configured timeout is made for one trace: here it bounds the connecting only.
        $options = [
            'timeout' => self::UPLOAD_SECONDS,
            'redirect' => false,
            'curl' => defined('CURLOPT_CONNECTTIMEOUT') ? [CURLOPT_CONNECTTIMEOUT => $config->getTimeout()] : [],
        ];
        if ($config->getProxy() !== null) {
            $options['proxy'] = ['proxy' => $config->getProxy()];
        }

        try {
            $response = $this->httpClient()->send($request, $options);
            $status = $response->getStatusCode();
            $json = $status === 200 ? $response->getJson() : null;
        } catch (\Throwable $exception) {
            $this->failed('no answer from the ingest, the traces are kept.');

            return null;
        }

        $results = is_array($json) ? ($json['results'] ?? null) : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($status === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            $this->failed(sprintf('the ingest answered %d, the traces are kept.', $status));

            return null;
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $answer = $statuses[$trace['id']] ?? null;

            if ($answer === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($answer, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                TraceBuffer::log(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $answer));
            }
        }

        $buffer->delete(array_merge($accepted, $refused));

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            $this->failed('the ingest took no trace, they are kept.');

            return null;
        }

        return count($accepted);
    }

    /**
     * The request body, in a stream that goes to disk beyond 2 MB. Each payload
     * is let go once written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     */
    private function body(array &$traces): Stream
    {
        $resource = fopen('php://temp', 'w+b');
        if ($resource === false) {
            throw new RuntimeException('No room to build the request');
        }

        $body = new Stream($resource);
        $write = function (string $bytes) use ($resource): void {
            if (@fwrite($resource, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('No room to build the request');
            }
        };

        $write('PBB1');
        foreach ($traces as $i => $trace) {
            $header = (string)json_encode([
                'id' => $trace['id'],
                'w' => $trace['w'],
                'v' => $trace['v'],
                't' => $trace['t'],
            ]);
            $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
            $write($trace['payload']);
            unset($traces[$i]['payload'], $trace);
        }
        $body->rewind();

        return $body;
    }

    private function failed(string $message): int
    {
        TraceBuffer::log($message);
        if ($this->console !== null) {
            $this->console->err('Perfbase: ' . $message);
        }

        return self::CODE_ERROR;
    }

    private function out(string $message): void
    {
        if ($this->console !== null) {
            $this->console->out($message);
        }
    }
}
