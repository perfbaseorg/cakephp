<?php

use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\SDK\FeatureFlags;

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
