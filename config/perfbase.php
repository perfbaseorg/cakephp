<?php

use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\SDK\FeatureFlags;

// CakePHP's env() is only there when the application loads the global functions.
$env = static function (string $name, $default = null) {
    if (function_exists('env')) {
        return env($name, $default);
    }

    $value = getenv($name);

    return $value === false ? $default : $value;
};

return [
    'Perfbase' => [
        'enabled' => false,
        'debug' => false,
        'log_errors' => true,
        'api_key' => null,
        'api_url' => 'https://ingress.perfbase.cloud',
        'sample_rate' => 0.1,
        'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
        'timeout' => 10,
        'proxy' => null,
        'flags' => FeatureFlags::DefaultFlags,
        'environment' => 'production',
        'app_version' => '',
        // How traces leave: see "Sending" in the README.
        'sending' => [
            // sync (at once), database or file (kept, and sent by `bin/cake perfbase sync`).
            'mode' => $env('PERFBASE_SENDING', 'sync'),
            // A full buffer drops new traces.
            'max_megabytes' => $env('PERFBASE_BUFFER_MAX_MB', 100),
            // Older traces are deleted unsent.
            'max_age_hours' => $env('PERFBASE_BUFFER_MAX_HOURS', 24),
            'database' => [
                // The name of a datasource; `default` when empty.
                'connection' => $env('PERFBASE_BUFFER_CONNECTION'),
                'table' => 'perfbase_traces',
            ],
            'file' => [
                // A folder outside the web folder.
                'path' => defined('ROOT') ? ROOT . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'perfbase' : null,
            ],
        ],
        'include' => [
            'http' => ['*'],
            'console' => ['*'],
        ],
        'exclude' => [
            'http' => [],
            // Long-running workers, the dev server and the REPL are never profiled
            // as one endless trace: 'queue worker', 'worker', 'queue run', 'server', 'console'.
            'console' => PerfbaseConfig::LONG_RUNNING_COMMANDS,
        ],
    ],
];
