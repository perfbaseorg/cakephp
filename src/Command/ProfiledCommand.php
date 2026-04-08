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

            if (is_int($result)) {
                $lifecycle->setExitCode($result);
            } elseif ($result === null) {
                $lifecycle->setExitCode(0);
            }

            return $result;
        } catch (\Throwable $exception) {
            $lifecycle->setException($exception->getMessage());
            throw $exception;
        } finally {
            $lifecycle->stopProfiling();
        }
    }
}
