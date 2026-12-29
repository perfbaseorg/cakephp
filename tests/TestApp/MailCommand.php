<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Perfbase\CakePHP\Command\ProfiledCommand;

/**
 * Only the application's container can build it.
 */
class MailCommand extends ProfiledCommand
{
    private Mailbox $mailbox;

    public function __construct(Mailbox $mailbox)
    {
        parent::__construct();
        $this->mailbox = $mailbox;
    }

    public function execute(Arguments $args, ConsoleIo $io)
    {
        ImportCommand::$extension->call('mail to ' . $this->mailbox->name);

        return 0;
    }
}
