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
     * @param EventInterface<object> $event
     * @param mixed $args
     */
    public function beforeExecute(EventInterface $event, $args = null): void
    {
        $command = $event->getSubject();
        $identifier = spl_object_hash($command);
        $lifecycle = new ConsoleCommandLifecycle($command);
        $this->activeLifecycles[$identifier] = $lifecycle;
        $lifecycle->startProfiling();
    }

    /**
     * @param EventInterface<object> $event
     * @param mixed $args
     * @param mixed $result
     */
    public function afterExecute(EventInterface $event, $args = null, $result = null): void
    {
        $command = $event->getSubject();
        $identifier = spl_object_hash($command);
        if (!isset($this->activeLifecycles[$identifier])) {
            return;
        }

        $lifecycle = $this->activeLifecycles[$identifier];
        unset($this->activeLifecycles[$identifier]);

        if (is_int($result)) {
            $lifecycle->setExitCode($result);
        } elseif ($result === null) {
            $lifecycle->setExitCode(0);
        }

        $lifecycle->stopProfiling();
    }
}
