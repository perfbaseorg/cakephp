<?php

namespace Perfbase\CakePHP\Lifecycle;

/**
 * Reserved for a future Cake queue integration.
 *
 * The class exists so the package structure already has a stable extension
 * point for queue lifecycle support, but queue profiling is intentionally
 * not wired in v1.
 *
 * @internal
 */
class QueueJobLifecycle extends AbstractCakeProfiler
{
    public function __construct()
    {
        parent::__construct('queue.future');
    }

    protected function shouldProfile(): bool
    {
        return false;
    }
}
