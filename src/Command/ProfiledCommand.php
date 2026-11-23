<?php

namespace Perfbase\CakePHP\Command;

use Cake\Command\Command;
use Cake\Console\ConsoleIo;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;

abstract class ProfiledCommand extends Command
{
    /**
     * @param array<int, string> $argv
     * @return int|null
     * @throws \Throwable
     */
    public function run(array $argv, ConsoleIo $io): ?int
    {
        $lifecycle = new ConsoleCommandLifecycle($this);
        $lifecycle->startProfiling();

        try {
            $result = parent::run($argv, $io);
        } catch (\Throwable $exception) {
            // Record the command's exception and rethrow it, never a profiling one.
            try {
                $lifecycle->setException($exception->getMessage());
                $lifecycle->stopProfiling();
            } catch (\Throwable $profilingError) {
                // Only reachable in debug mode; the command's exception wins.
            }

            throw $exception;
        }

        if (is_int($result)) {
            $lifecycle->setExitCode($result);
        } elseif ($result === null) {
            $lifecycle->setExitCode(0);
        }

        $lifecycle->stopProfiling();

        return $result;
    }
}
