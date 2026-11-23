<?php

namespace Perfbase\CakePHP\Event;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Perfbase\CakePHP\Lifecycle\ConsoleCommandLifecycle;

class Cake5ConsoleListener implements EventListenerInterface
{
    /**
     * @var array<string, ConsoleCommandLifecycle>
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
        $this->activeLifecycles[$identifier] = $lifecycle;
        $this->registerShutdownFlush();
        $lifecycle->startProfiling();
    }

    /**
     * @param EventInterface<object> $event
     * @param mixed $args
     */
    public function afterExecute(EventInterface $event, $args = null): void
    {
        $command = $event->getSubject();
        $identifier = spl_object_hash($command);
        if (!isset($this->activeLifecycles[$identifier])) {
            return;
        }

        $lifecycle = $this->activeLifecycles[$identifier];
        unset($this->activeLifecycles[$identifier]);

        $result = $event->getData('result');

        if (is_int($result)) {
            $lifecycle->setExitCode($result);
        } elseif ($result === null) {
            $lifecycle->setExitCode(0);
        }

        $lifecycle->stopProfiling();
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
        $pending = array_reverse($this->activeLifecycles);
        $this->activeLifecycles = [];

        foreach ($pending as $lifecycle) {
            try {
                $lifecycle->stopProfiling();
            } catch (\Throwable $exception) {
                // Never let profiling break shutdown.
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
