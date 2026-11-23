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
     * The console lifecycle currently being profiled. Commands started from
     * inside another command (`executeCommand()`, or a `ProfiledCommand` that
     * is also seen by the console listener) share the outer trace instead of
     * starting a second span with the same name, which the SDK rejects and
     * which would otherwise end and submit the outer trace early.
     */
    private static ?ConsoleCommandLifecycle $active = null;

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
        if (self::$active !== null && self::$active !== $this) {
            return;
        }

        parent::startProfiling();

        if ($this->started && !$this->stopped) {
            self::$active = $this;
        }
    }

    public function stopProfiling(): void
    {
        try {
            parent::stopProfiling();
        } finally {
            if (self::$active === $this) {
                self::$active = null;
            }
        }
    }

    /**
     * @internal
     */
    public static function resetActive(): void
    {
        self::$active = null;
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
