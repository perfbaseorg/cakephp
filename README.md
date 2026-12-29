<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for CakePHP</h3>
<p align="center">
  CakePHP integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/cakephp"><img src="https://img.shields.io/packagist/v/perfbase/cakephp" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/cakephp/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/cakephp" alt="License"></a>
  <a href="https://github.com/perfbaseorg/cakephp/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/cakephp/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/cakephp-4.4--5.x-blue" alt="CakePHP Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It wires CakePHP HTTP requests and command lifecycles into the shared SDK and leaves payload construction and extension handling to `perfbase/php-sdk`. Traces are sent by the SDK as they finish, or, if you choose so, kept and sent in bulk by this package (see [Sending](#sending)).

## What it profiles

- HTTP requests on CakePHP `4.4+` and `5.x`
- CakePHP 5 console commands through command lifecycle events
- CakePHP 4 console commands when they extend `ProfiledCommand`

Out of scope in `v1`:

- Queue profiling

## Requirements

- PHP `7.4` to `8.6` (CakePHP 4 runs on PHP `7.4`–`8.3`; CakePHP 5 needs PHP `8.1+`, `8.2+` from 5.4)
- CakePHP `^4.4 || ^5.0`
- `ext-json`
- `perfbase/php-sdk ^1.11`
- The native Perfbase PHP extension in the host runtime if you want traces to be collected

The package fails open when the extension is unavailable. Your CakePHP application keeps running, but no Perfbase trace data is collected until the extension is installed and loaded.

If your application wants manual custom spans outside the automatic HTTP and console integration, depend on and use [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk) directly. This package does not add a separate Cake-specific manual tracing API.

## Installation

Install the package from Packagist:

```bash
composer require perfbase/cakephp:^1.0
```

Install the Perfbase PHP extension if it is not already available:

```bash
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

Restart PHP-FPM, RoadRunner workers, Swoole workers, or your web server after installing the extension.

Load the plugin in your application:

```php
use Cake\Http\BaseApplication;
use Perfbase\CakePHP\PerfbasePlugin;

class Application extends BaseApplication
{
    public function bootstrap(): void
    {
        parent::bootstrap();

        $this->addPlugin(PerfbasePlugin::class);
    }
}
```

Once the plugin is loaded:

- HTTP profiling is enabled automatically through plugin middleware
- CakePHP 5 command profiling is enabled automatically through command events
- CakePHP 4 command profiling is available by extending `ProfiledCommand`

CakePHP 4 does not get automatic command profiling. That path is CakePHP 5 only.

## Quick start

Create `config/perfbase.php` in your application:

```php
<?php

use Perfbase\SDK\FeatureFlags;

return [
    'Perfbase' => [
        'enabled' => true,
        'api_key' => env('PERFBASE_API_KEY'),
        'sample_rate' => 0.1,
        'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
        'flags' => FeatureFlags::DefaultFlags,
        'environment' => env('APP_ENV', 'production'),
        'app_version' => env('APP_VERSION', ''),
    ],
];
```

Set your API key in the environment:

```bash
export PERFBASE_API_KEY=your-api-key-here
```

Start with a sample rate like `0.1` or lower in production, then tune based on traffic and overhead.

## Configuration model

The plugin ships defaults in [`config/perfbase.php`](config/perfbase.php).

Configuration is resolved in this order:

1. Package defaults
2. Application `config/perfbase.php` if present
3. Existing `Configure::write('Perfbase', ...)` values

That means explicit runtime configuration wins over file-based configuration.

### Supported configuration

```php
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
        'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags,
        'environment' => 'production',
        'app_version' => '',
        'sending' => [
            'mode' => 'sync',           // PERFBASE_SENDING: sync, database or file
            'max_megabytes' => 100,     // PERFBASE_BUFFER_MAX_MB
            'max_age_hours' => 24,      // PERFBASE_BUFFER_MAX_HOURS
            'database' => [
                'connection' => null,   // PERFBASE_BUFFER_CONNECTION; `default` when empty
                'table' => 'perfbase_traces',
            ],
            'file' => [
                'path' => ROOT . DS . 'var' . DS . 'perfbase',
            ],
        ],
        'include' => [
            'http' => ['*'],
            'console' => ['*'],
        ],
        'exclude' => [
            'http' => [],
            'console' => ['queue worker', 'worker', 'queue run', 'server', 'console'],
        ],
    ],
];
```

Nested settings are merged with the defaults, but lists (filters, `profile_http_status_codes`) replace the default list as a whole. If you set `exclude.console`, include the long-running commands you still want excluded.

### Core settings

| Setting | Default | Purpose |
| --- | --- | --- |
| `enabled` | `false` | Global on/off switch |
| `debug` | `false` | Re-throw profiling failures instead of failing open |
| `log_errors` | `true` | Log profiling failures when debug is off |
| `api_key` | `null` | Perfbase API key |
| `api_url` | `https://ingress.perfbase.cloud` | Receiver base URL |
| `sample_rate` | `0.1` | Sampling rate from `0.0` to `1.0` |
| `profile_http_status_codes` | `[...range(200, 299), ...range(500, 599)]` | HTTP response codes that should be submitted |
| `timeout` | `10` | Submission timeout in seconds |
| `proxy` | `null` | Optional outbound proxy (`http`, `https`, `socks5` or `socks5h` URL) |
| `flags` | `FeatureFlags::DefaultFlags` | Perfbase extension feature flags |
| `environment` | `production` | Trace environment tag |
| `app_version` | `''` | Application version tag |

Values read from `env()` arrive as strings. The plugin trims them and converts numeric strings for `timeout` and `flags`; empty strings fall back to the defaults (`api_url`, `timeout`, `flags`) or `null` (`api_key`, `proxy`). `api_url` must use HTTPS. An invalid SDK configuration disables profiling (and is logged when `log_errors` is on) rather than breaking the application.

`profile_http_status_codes` is configured in CakePHP config rather than an environment variable. The default `[...range(200, 299), ...range(500, 599)]` submits successful responses and server errors, while dropping common noisy client responses such as `404`. Add codes like `404` if you want to keep them.

### Runtime config

If you want to override settings programmatically, do it before the plugin uses the config:

```php
use Cake\Core\Configure;

Configure::write('Perfbase', [
    'enabled' => true,
    'api_key' => env('PERFBASE_API_KEY'),
    'sample_rate' => 1.0,
]);
```

## Sending

| Mode | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `bin/cake perfbase sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `var/perfbase`; `bin/cake perfbase sync` sends them | Requests should wait for one local file write only, and you want no database writes |

Set the mode with `PERFBASE_SENDING`, or in `config/perfbase.php`:

```php
'Perfbase' => [
    'sending' => ['mode' => 'file'],
],
```

For `database`, you need [cakephp/migrations](https://github.com/cakephp/migrations) with its plugin loaded. Make the table once:

```bash
bin/cake migrations migrate -p Perfbase/CakePHP
# For a connection other than `default` (PERFBASE_BUFFER_CONNECTION):
bin/cake migrations migrate -p Perfbase/CakePHP -c traces
```

CakePHP has no scheduler, so add a cron line for `database` and `file`:

```cron
* * * * * cd /path/to/app && bin/cake perfbase sync >> /dev/null 2>&1
```

- `bin/cake perfbase sync --dry-run` shows how much is waiting.
- `bin/cake perfbase clear` deletes what is waiting. It asks first; `--force` does not.
- `bin/cake perfbase show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run the cron line as the same user as your app. Each server has its own folder and needs its own cron line. Set `sending.file.path` to use another folder; one inside the web folder is refused and traces are sent at once.
- With `database`, a connection of its own keeps traces out of your app's transactions. On the app's connection, a trace saved inside a transaction is lost if the app rolls it back.
- The `perfbase` commands are never profiled.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is checked about every 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- A run stops after 50 seconds. A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.

## Show what is sent

`bin/cake perfbase show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
bin/cake perfbase show --run="orders import --limit=5"   # run a command and print its trace
bin/cake perfbase show                                   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. On CakePHP 4 it records only commands that extend `ProfiledCommand`. It needs an extension that has `perfbase_decode()`.

## Feature flags

The plugin passes feature flags straight through to the Perfbase extension via the shared SDK.

Examples:

```php
use Perfbase\SDK\FeatureFlags;

'flags' => FeatureFlags::DefaultFlags;
'flags' => FeatureFlags::AllFlags;
'flags' => FeatureFlags::TrackCpuTime | FeatureFlags::TrackPdo;
```

- `DefaultFlags` (the default): everything except `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList`.
- `AllFlags` (`0`): the extension's default set, i.e. everything except the opt-in `UsePreciseClock`, `TrackCpuTime` and `TrackProcessList`.
- A mask of only opt-in flags (`UsePreciseClock`, `TrackCpuTime`, `TrackProcessList`) adds them to the extension's default set; any other mask enables exactly the flags named.

Available flags: `UsePreciseClock`, `TrackCpuTime`, `TrackMemoryAllocation`, `TrackExceptions`, `TrackFileCompilation`, `TrackPdo`, `TrackMongodb`, `TrackElasticsearch`, `TrackCaches`, `TrackHttp`, `TrackMail`, `TrackFileOperations`, `TrackProc`, `TrackProcessList`, `TrackErrors`, `TrackMagicMethods`, `TrackOpcache`, `TrackStreams` (PHP 8.6+), `TrackHost`. `TrackHost` describes the server: host name, kernel, processors, memory and disks. See the [PHP SDK README](https://github.com/perfbaseorg/php-sdk#available-feature-flags) for what each one records.

## Filters

The package supports include and exclude filters for `http` and `console` contexts.

```php
return [
    'Perfbase' => [
        'include' => [
            'http' => ['GET /users/*', 'POST /checkout'],
            'console' => ['migrations *', 'cache clear*'],
        ],
        'exclude' => [
            'http' => ['GET /health*', '/metrics'],
            'console' => ['queue worker', 'worker', 'queue run', 'server', 'console', 'i18n *'],
        ],
    ],
];
```

Supported pattern styles:

- `*` or `.*` to match all
- glob patterns such as `GET /admin/*`
- regular expressions such as `/^POST \/checkout/`

Console filters match the command name with or without the leading `cake `: `cache clear` and `cake cache clear` both work. The recorded `action` is the name CakePHP reports, `cake cache clear`.

### Long-running commands

Queue workers, the development server and the REPL run until they are stopped, so profiling them as one command would produce a trace that never ends. These commands are excluded by default:

- `queue worker` (cakephp/queue and dereuromark/cakephp-queue)
- `worker` (cakephp/queue's short name for `queue worker`)
- `queue run` (dereuromark/cakephp-queue)
- `server` (CakePHP's built-in development server)
- `console` (the interactive REPL)

Add other daemons your application runs to `exclude.console`. Individual queue jobs are not profiled in `v1`.

The HTTP lifecycle matches against normalized identifiers, not just the raw URL. It prefers route-derived action names and falls back to stable controller/action or path identifiers when needed.

## How it behaves

### HTTP requests

HTTP profiling is provided by [`PerfbaseMiddleware`](src/PerfbaseMiddleware.php). The middleware finishes the trace on both the success and exception paths and attaches response or exception data before submission. It always returns the application's response or rethrows the application's own exception; a profiling failure never replaces either.

By default, only responses with a status code in `profile_http_status_codes` are submitted. The shipped default is `[...range(200, 299), ...range(500, 599)]`.

Recorded attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when the request `identity` attribute exposes a scalar identifier
- `exception` when the request throws (the exception class name, never its message)
- `environment`
- `app_version`
- `hostname`
- `php_version`

Each request uses the stable span name `http`. The route-derived request name is recorded in the `action` attribute.

`http_url` is the full request URL including the query string, because the query often identifies the operation (`/ajax?method=example`). It is passed through the SDK's `UrlSanitizer`, which replaces the values of credential-looking parameters (`token`, `password`, `api_key`, `signature`, `nonce`, session IDs, `email`, and similar) with `REDACTED` and drops user info and the fragment. The `action` attribute never contains the query string.

### CakePHP 5 console commands

CakePHP 5 command profiling is automatic once the plugin is loaded. The plugin registers [`Cake5ConsoleListener`](src/Event/Cake5ConsoleListener.php) with the global event manager and tracks active command lifecycles by command object hash. A command run from inside a profiled request or command (`executeCommand()`) is part of the outer trace rather than a separate one.

CakePHP does not dispatch `Command.afterExecute` when a command throws (including `abort()`). A command started by `bin/cake` is then sent when the process shuts down, without an `exit_code` or `exception` attribute. A command that other code ran (for example through `executeCommand()`) and that threw is discarded, not sent: when the next command starts, when a calling command ends, or at shutdown.

Recorded attributes include:

- `source=console`
- `action`
- `exit_code`
- `exception` when present (`ProfiledCommand` only; the class name, never the message)
- `environment`
- `app_version`
- `hostname`
- `php_version`

Each command uses the stable span name `cli`. The command name is recorded in the `action` attribute. Earlier releases named this span `artisan`.

### CakePHP 4 console commands

CakePHP 4 does not expose the same global command lifecycle events as CakePHP 5. Command profiling is therefore opt-in. Extend [`ProfiledCommand`](src/Command/ProfiledCommand.php):

```php
namespace App\Command;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Perfbase\CakePHP\Command\ProfiledCommand;

class ExampleCommand extends ProfiledCommand
{
    public function execute(Arguments $args, ConsoleIo $io)
    {
        $io->out('Perfbase command profiling is active.');

        return static::CODE_SUCCESS;
    }
}
```

## Failure behavior

This package is designed to fail open:

- if the extension is unavailable, profiling is skipped
- if Perfbase submission fails, or the SDK throws while finishing a trace, the host application continues
- if `debug` is `true`, profiling exceptions are rethrown to make failures visible during development, except when the request or command already failed: the application's own exception is always the one rethrown

In `sync` mode submission is delegated to the shared SDK, and a trace whose upload fails is discarded, so it never becomes part of the next one. In `database` and `file` mode it stays in the buffer for the next run (see [Sending](#sending)).

## Example production setup

For a low-overhead production baseline:

```php
<?php

use Perfbase\SDK\FeatureFlags;

return [
    'Perfbase' => [
        'enabled' => true,
        'api_key' => env('PERFBASE_API_KEY'),
        'sample_rate' => 0.02,
        'timeout' => 5,
        'flags' => FeatureFlags::TrackPdo | FeatureFlags::TrackHttp,
        'environment' => env('APP_ENV', 'production'),
        'app_version' => env('APP_VERSION', ''),
        'exclude' => [
            'http' => ['GET /health*', '/metrics'],
        ],
    ],
];
```

A mask containing regular flags is exact, so of the optional features this enables only database query and outbound HTTP tracking. That gives you a useful production trace stream with conservative overhead.

## Troubleshooting

### The extension is unavailable

Check that the extension is loaded:

```bash
php -m | grep perfbase
php --ini
```

If needed, reinstall it:

```bash
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

Restart any long-lived PHP workers afterwards.

### No traces are appearing

Check these first:

- the plugin is loaded
- profiling is enabled
- the API key is present
- the extension is loaded
- the current request or command is allowed by your filters
- the sample rate is not set too low

### Overhead is higher than expected

To reduce overhead:

- lower `sample_rate`
- avoid `UsePreciseClock` when using a custom flag mask
- disable feature flags you do not need
- narrow include filters or widen excludes

## Development

Useful commands:

```bash
composer install
composer run phpstan
composer run test
composer run lint
```

Tests do not need the native extension; the SDK is mocked through `PerfbaseLocator::setFactory()`.

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/cakephp/issues](https://github.com/perfbaseorg/cakephp/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
