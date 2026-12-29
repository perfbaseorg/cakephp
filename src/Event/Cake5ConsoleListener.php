<?php

namespace Perfbase\CakePHP\Event;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;

class Cake5ConsoleListener implements EventListenerInterface
{
    /**
     * A stack per command object, as a command can run itself.
     *
     * @var array<string, array<int, ConsoleCommandLifecycle>>
     */
    private array $activeLifecycles = [];

    private bool $shutdownRegistered = false;

    /**
     * @return array<string, string>
     */
    public function implementedEvents(): array
    {
        return [
            'Command.beforeExecute' => 'beforeExecute',
            'Command.afterExecute' => 'afterExecute',
        ];
    }

    /**
     * CakePHP passes the event data values as extra positional arguments
     * (`args`, `io`, ...), so read what is needed from the event itself.
     *
     * @param EventInterface<object> $event
     * @param mixed $args
     */
    public function beforeExecute(EventInterface $event, $args = null): void
    {
        $command = $event->getSubject();
        $identifier = spl_object_hash($command);
        $lifecycle = new ConsoleCommandLifecycle($command);
        $this->registerShutdownFlush();
        // Starting first also drops the profile of a command that threw.
        $lifecycle->startProfiling();
        $this->activeLifecycles[$identifier][] = $lifecycle;
    }

    /**
     * @param EventInterface<object> $event
     * @param mixed $args
     */
    public function afterExecute(EventInterface $event, $args = null): void
    {
        $command = $event->getSubject();
        $identifier = spl_object_hash($command);
        if (empty($this->activeLifecycles[$identifier])) {
            return;
        }

        $lifecycle = array_pop($this->activeLifecycles[$identifier]);

        $result = $event->getData('result');

        if (is_int($result)) {
            $lifecycle->setExitCode($result);
        } elseif ($result === null) {
            $lifecycle->setExitCode(0);
        }

        $lifecycle->stopProfiling();
        $this->dropFailedCommands();
    }

    /**
     * Finish traces for commands that never reached `Command.afterExecute`.
     *
     * CakePHP does not dispatch `Command.afterExecute` when a command throws
     * (including `abort()`), so those traces are completed at shutdown instead
     * of being lost.
     */
    public function flushPendingLifecycles(): void
    {
        $pending = array_reverse(array_merge([], ...array_values($this->activeLifecycles)));
        $this->activeLifecycles = [];

        foreach ($pending as $lifecycle) {
            try {
                $lifecycle->finishAtShutdown();
            } catch (\Throwable $exception) {
                // Never let profiling break shutdown.
            }
        }
    }

    /**
     * A command that has ended takes with it whatever it ran that threw.
     */
    private function dropFailedCommands(): void
    {
        foreach ($this->activeLifecycles as $identifier => $lifecycles) {
            $running = [];
            foreach ($lifecycles as $lifecycle) {
                if (!$lifecycle->abandonIfNotRunning()) {
                    $running[] = $lifecycle;
                }
            }

            if ($running === []) {
                unset($this->activeLifecycles[$identifier]);
            } else {
                $this->activeLifecycles[$identifier] = $running;
            }
        }
    }

    private function registerShutdownFlush(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;
        register_shutdown_function([$this, 'flushPendingLifecycles']);
    }
}
