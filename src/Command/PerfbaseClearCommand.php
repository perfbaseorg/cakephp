<?php

namespace Perfbase\CakePHP\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Perfbase\CakePHP\Buffer\TraceBuffer;

/**
 * `bin/cake perfbase clear`: delete what is waiting. Never profiled.
 */
class PerfbaseClearCommand extends Command
{
    public static function defaultName(): string
    {
        return 'perfbase clear';
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Delete the buffered traces without sending them.')
            ->addOption('force', ['boolean' => true, 'help' => 'Do not ask first.']);
    }

    /**
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io)
    {
        try {
            $problem = TraceBuffer::problem();
            if ($problem !== null) {
                $io->err('Perfbase: ' . $problem);

                return self::CODE_ERROR;
            }

            $buffer = TraceBuffer::make();
            if ($buffer === null) {
                $io->out('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return self::CODE_SUCCESS;
            }

            $waiting = $buffer->count();

            if (
                $waiting === 0
                || (!$args->getOption('force')
                    && $io->askChoice("Delete $waiting waiting traces unsent?", ['y', 'n'], 'n') !== 'y')
            ) {
                $io->out('Nothing was deleted.');

                return self::CODE_SUCCESS;
            }

            $io->out(sprintf('Deleted %d traces.', $buffer->clear()));
            $buffer->renewCachedBytes();

            return self::CODE_SUCCESS;
        } catch (\Throwable $exception) {
            $io->err(sprintf('Perfbase: the traces could not be deleted (%s).', get_class($exception)));

            return self::CODE_ERROR;
        }
    }
}
