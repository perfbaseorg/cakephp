<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Perfbase\CakePHP\Command\ProfiledCommand;
use Perfbase\CakePHP\Tests\Helpers\InMemoryExtension;
use RuntimeException;

/**
 * Recorded on every CakePHP: by ProfiledCommand, and on 5 by its events too.
 */
class ImportCommand extends ProfiledCommand
{
    public static ?InMemoryExtension $extension = null;

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser->addOption('limit')->addOption('then');
    }

    public function execute(Arguments $args, ConsoleIo $io)
    {
        self::$extension->call('import of ' . $args->getOption('limit'));
        $io->out('imported');
        if ($args->getOption('then') === 'throw') {
            throw new RuntimeException('the import broke');
        }
        if ($args->getOption('then') === 'abort') {
            $this->abort(4);
        }

        return 3;
    }
}
