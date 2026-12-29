<?php

namespace Perfbase\CakePHP\Lifecycle;

use Perfbase\CakePHP\Support\FilterMatcher;
use Perfbase\CakePHP\Support\SpanNaming;

class ConsoleCommandLifecycle extends AbstractCakeProfiler
{
    /**
     * @var object|string
     */
    private $command;

    /**
     * @param object|string $command
     */
    public function __construct($command)
    {
        $this->command = $command;

        parent::__construct(SpanNaming::forConsole($command));
    }

    protected function shouldProfile(): bool
    {
        if (empty($this->config['enabled']) || !$this->perfbase) {
            return false;
        }

        return FilterMatcher::passesConfigFilters(
            [SpanNaming::consoleAction($this->command)],
            'console'
        );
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
