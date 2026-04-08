<?php

namespace Perfbase\CakePHP\Support;

trait ErrorHandler
{
    /**
     * @param array<string, mixed> $config
     * @throws \Throwable
     */
    protected function handleProfilingError(\Throwable $exception, array $config, string $context): void
    {
        if (!empty($config['debug'])) {
            throw $exception;
        }

        if (!array_key_exists('log_errors', $config) || $config['log_errors']) {
            error_log(sprintf('Perfbase profiling error in %s: %s', $context, $exception->getMessage()));
        }
    }
}
