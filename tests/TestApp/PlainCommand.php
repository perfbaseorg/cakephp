<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

/**
 * Recorded on CakePHP 5 only, by its events.
 */
class PlainCommand extends Command
{
    public function execute(Arguments $args, ConsoleIo $io)
    {
        ImportCommand::$extension->call('plain work');
        $this->abort(5);
    }
}
