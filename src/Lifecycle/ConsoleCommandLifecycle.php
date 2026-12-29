<?php

namespace Perfbase\CakePHP\Lifecycle;

use Cake\Console\CommandInterface;
use Cake\Console\CommandRunner;
use Perfbase\CakePHP\Command\PerfbaseClearCommand;
use Perfbase\CakePHP\Command\PerfbaseShowCommand;
use Perfbase\CakePHP\Command\PerfbaseSyncCommand;
use Perfbase\CakePHP\Support\FilterMatcher;
use Perfbase\CakePHP\Support\SpanNaming;

class ConsoleCommandLifecycle extends AbstractCakeProfiler
{
    /**
     * @var object|string
     */
    private $command;

    /**
     * How many `run()` frames the command had on the call stack when profiling
     * started; 0 when it was not started from inside the command.
     */
    private int $runDepth = 0;

    /**
     * False for a command that other code ran: that code may have carried on
     * after the command threw, so an unfinished trace cannot be trusted.
     */
    private bool $sendIfUnfinished = true;

    /**
     * @param object|string $command
     */
    public function __construct($command)
    {
        $this->command = $command;

        parent::__construct(SpanNaming::forConsole($command));
    }

    public function startProfiling(): void
    {
        $this->runDepth = $this->countRunFrames();
        $this->sendIfUnfinished = $this->runDepth === 0 || $this->isRunByCommandRunner();

        parent::startProfiling();
    }

    /**
     * Drop this profile if its command threw and is gone from the call stack.
     *
     * @internal
     */
    public function abandonIfNotRunning(): bool
    {
        if ($this->isStillRunning()) {
            return false;
        }

        $this->abandon();

        return true;
    }

    /**
     * Finish a command that never reached `Command.afterExecute`, at shutdown.
     * Only one started by `bin/cake` itself is sent: nothing ran after it.
     *
     * @internal
     */
    public function finishAtShutdown(): void
    {
        if ($this->sendIfUnfinished) {
            $this->stopProfiling();

            return;
        }

        $this->abandon();
    }

    /**
     * CakePHP does not dispatch `Command.afterExecute` when a command throws,
     * but a command that is still running has its `run()` on the call stack.
     */
    protected function isStillRunning(?AbstractCakeProfiler $next = null): bool
    {
        if ($this->runDepth === 0) {
            return true;
        }

        // The same instance run again: deeper means it called itself.
        if ($next instanceof self && $next->command === $this->command) {
            return $next->runDepth > $this->runDepth;
        }

        return $this->countRunFrames() >= $this->runDepth;
    }

    private function countRunFrames(): int
    {
        $frames = 0;

        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'run' && ($frame['object'] ?? null) === $this->command) {
                $frames++;
            }
        }

        return $frames;
    }

    private function isRunByCommandRunner(): bool
    {
        $byRunner = false;

        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $object = $frame['object'] ?? null;

            if ($object instanceof CommandRunner) {
                $byRunner = true;
            } elseif ($object instanceof CommandInterface && $object !== $this->command) {
                return false;
            }
        }

        return $byRunner;
    }

    protected function shouldProfile(): bool
    {
        if (empty($this->config['enabled']) || !$this->perfbase) {
            return false;
        }

        // Sending or showing traces must not make new ones, whatever the filters say.
        if (
            $this->command instanceof PerfbaseSyncCommand
            || $this->command instanceof PerfbaseClearCommand
            || $this->command instanceof PerfbaseShowCommand
        ) {
            return false;
        }

        return FilterMatcher::passesConfigFilters($this->buildFilterComponents(), 'console');
    }

    /**
     * CakePHP's runner names a command `cake queue worker`; filters match it
     * with and without the leading `cake `.
     *
     * @return array<string>
     */
    private function buildFilterComponents(): array
    {
        $name = SpanNaming::consoleAction($this->command);

        return strncmp($name, 'cake ', 5) === 0 ? [$name, substr($name, 5)] : [$name];
    }

    protected function setDefaultAttributes(): void
    {
        parent::setDefaultAttributes();

        $this->setAttributes([
            'source' => 'console',
            'action' => SpanNaming::consoleAction($this->command),
            'environment' => $this->getEnvironment(),
            'app_version' => $this->getAppVersion(),
        ]);
    }
}
