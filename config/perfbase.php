<?php

use Perfbase\SDK\FeatureFlags;

return [
    'Perfbase' => [
        'enabled' => false,
        'debug' => false,
        'log_errors' => true,
        'api_key' => null,
        'api_url' => 'https://receiver.perfbase.com',
        'sample_rate' => 0.1,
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
            'console' => [],
        ],
    ],
];
