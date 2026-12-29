<?php

namespace Perfbase\CakePHP\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\CommandCollection;
use Cake\Console\CommandCollectionAwareInterface;
use Cake\Console\CommandFactory;
use Cake\Console\CommandInterface;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Console\ConsoleOutput;
use Cake\Console\Exception\StopException;
use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Event\EventDispatcherInterface;
use Cake\Event\EventListenerInterface;
use Cake\Utility\Inflector;
use Perfbase\CakePHP\Buffer\TraceBuffer;
use Perfbase\CakePHP\Lifecycle\AbstractCakeProfiler;
use Perfbase\CakePHP\Support\TraceText;

/**
 * `bin/cake perfbase show`: print what a trace holds, send nothing. Never profiled.
 */
class PerfbaseShowCommand extends Command implements CommandCollectionAwareInterface
{
    /**
     * The application's container, so that `--run` builds a command as `bin/cake` does.
     *
     * @internal
     */
    public static ?ContainerInterface $container = null;

    private ?CommandCollection $commands = null;

    public static function defaultName(): string
    {
        return 'perfbase show';
    }

    public function setCommandCollection(CommandCollection $commands): void
    {
        $this->commands = $commands;
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Print what a trace holds, without sending it.')
            ->addOption('run', ['help' => 'Run this command, print its trace and send nothing.']);
    }

    /**
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io)
    {
        if (!function_exists('perfbase_decode')) {
            $io->err('The installed Perfbase extension cannot print traces. Update it, then try again.');

            return self::CODE_ERROR;
        }

        $line = (string)$args->getOption('run');

        return $line === '' ? $this->showNewest($io) : $this->showRun($line, $io);
    }

    private function showNewest(ConsoleIo $io): int
    {
        try {
            $buffer = TraceBuffer::make();
            if ($buffer === null) {
                $io->err('Traces are sent at once, so none is waiting. Name a command: perfbase show --run="..."');

                return self::CODE_ERROR;
            }

            $newest = $buffer->newest();
        } catch (\Throwable $exception) {
            $io->err(sprintf('Perfbase: the traces could not be read (%s).', TraceBuffer::reason($exception)));

            return self::CODE_ERROR;
        }

        if ($newest === null) {
            $io->out('No trace is waiting.');

            return self::CODE_SUCCESS;
        }

        return $this->printTraces([$newest], $io) ? self::CODE_SUCCESS : self::CODE_ERROR;
    }

    private function showRun(string $line, ConsoleIo $io): int
    {
        $arguments = self::split($line);
        $name = $this->takeName($arguments);
        if ($name === null) {
            $io->err(sprintf('Unknown command `%s`.', $line));

            return self::CODE_ERROR;
        }

        $status = self::CODE_SUCCESS;
        $failure = null;
        // The command may make this run quiet; its trace is printed all the same.
        $level = $io->level();

        $traces = AbstractCakeProfiler::capture(function () use ($name, $arguments, $io, &$status, &$failure): void {
            try {
                $status = $this->runNamed($name, $arguments, $io);
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
        });
        $io->level($level);

        if (!$this->printTraces($traces, $io)) {
            $status = self::CODE_ERROR;
        } elseif ($traces === []) {
            $hint = version_compare(Configure::version(), '5.0.0', '>=')
                ? ''
                : ' On CakePHP 4 a command is recorded only when it extends ProfiledCommand.';
            $io->err('Nothing was recorded. See "enabled", "include" and "exclude" in config/perfbase.php.' . $hint);
            $status = self::CODE_ERROR;
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $status;
    }

    /**
     * Run a command in this process, as CakePHP's runner does.
     *
     * @param array<int, string> $arguments
     */
    private function runNamed(string $name, array $arguments, ConsoleIo $io): int
    {
        /** @var CommandCollection $commands */
        $commands = $this->commands;
        $command = $commands->get($name);
        if (is_string($command)) {
            $command = (new CommandFactory(self::$container))->create($command);
        }

        /** @var CommandInterface $command */
        $command->setName($this->getRootName() . ' ' . $name);
        if ($command instanceof CommandCollectionAwareInterface) {
            $command->setCommandCollection($commands);
        }
        // CakePHP 5 sends a command's events through the application's event manager.
        if ($this instanceof EventDispatcherInterface && $command instanceof EventDispatcherInterface) {
            if ($command instanceof EventListenerInterface) {
                $this->getEventManager()->on($command);
            }
            $command->setEventManager($this->getEventManager());
        }

        try {
            $result = $command->run($arguments, $io);
        } catch (StopException $exception) {
            $result = $exception->getCode();
        }

        if ($result === null) {
            return self::CODE_SUCCESS;
        }

        return $result >= 0 && $result <= 255 ? $result : self::CODE_ERROR;
    }

    /**
     * Take the command's name, up to three words long, off the front.
     *
     * @param array<int, string> $arguments
     */
    private function takeName(array &$arguments): ?string
    {
        if ($this->commands === null || $arguments === []) {
            return null;
        }

        for ($words = min(3, count($arguments)); $words > 0; $words--) {
            $name = implode(' ', array_slice($arguments, 0, $words));
            if (!$this->commands->has($name) && $words === 1) {
                $name = Inflector::underscore($name);
            }
            if ($this->commands->has($name)) {
                $arguments = array_slice($arguments, $words);

                return $name;
            }
        }

        return null;
    }

    /**
     * The words of a command line, with quotes as a shell reads them.
     *
     * @return array<int, string>
     */
    private static function split(string $line): array
    {
        preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $line, $matches);

        return array_map(function (string $word): string {
            return (string)preg_replace('/"([^"]*)"|\'([^\']*)\'/', '$1$2', $word);
        }, $matches[0]);
    }

    /**
     * @param array<int, string> $traces
     */
    private function printTraces(array $traces, ConsoleIo $io): bool
    {
        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                $io->err('The trace is damaged.');

                return false;
            }

            // Raw: a trace may hold what looks like a colour tag.
            $io->setOutputAs(ConsoleOutput::RAW);
            foreach (TraceText::lines($trace) as $line) {
                $io->out($line);
            }
        }

        return true;
    }
}
