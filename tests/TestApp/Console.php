<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Console\CommandRunner;
use Cake\Console\ConsoleInput;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOutput;
use Cake\Log\Log;
use Cake\Routing\Router;

/**
 * Runs a command as `bin/cake` does.
 */
class Console
{
    /** What the last run printed, also when it threw. */
    public static string $output = '';

    /**
     * @param array<int, string> $arguments
     * @return array{code: int, output: string}
     */
    public static function run(array $arguments, string $input = ''): array
    {
        $files = [tempnam(TMP, 'out'), tempnam(TMP, 'err'), tempnam(TMP, 'in')];
        file_put_contents($files[2], $input);
        $io = new ConsoleIo(
            new ConsoleOutput($files[0]),
            new ConsoleOutput($files[1]),
            new ConsoleInput($files[2])
        );

        // As a booted application has it.
        Router::reload();

        $runner = new CommandRunner(new Application(__DIR__ . '/config'), 'cake');
        try {
            $code = $runner->run(array_merge(['cake'], $arguments), $io);
        } finally {
            // The console's own loggers point at this run's files.
            Log::drop('stdout');
            Log::drop('stderr');

            self::$output = file_get_contents($files[0]) . file_get_contents($files[1]);
            array_map('unlink', $files);
        }

        return ['code' => (int)$code, 'output' => self::$output];
    }
}
