<?php

require dirname(__DIR__) . '/vendor/autoload.php';

if (!ini_get('date.timezone')) {
    date_default_timezone_set('UTC');
}

// The paths an application has. CONFIG is left to the tests that need it.
$root = sys_get_temp_dir() . '/perfbase-cake-app-' . getmypid();
if (!is_dir($root . '/webroot')) {
    mkdir($root . '/webroot', 0700, true);
    mkdir($root . '/tmp', 0700);
}
define('ROOT', $root);
define('APP', $root . '/src/');
define('WWW_ROOT', $root . '/webroot/');
define('TMP', $root . '/tmp/');
define('CACHE', TMP . 'cache/');
define('LOGS', $root . '/logs/');
