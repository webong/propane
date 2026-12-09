# Propane

[![Tests](https://github.com/webong/propane/actions/workflows/tests.yml/badge.svg)](https://github.com/webong/propane/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/webong/propane?include_prereleases)](https://packagist.org/packages/webong/propane)
[![License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

Propane extends Laravel Octane with more ways to serve web procedures and run concurrent tasks. A web procedure is the work your Laravel app does for each incoming HTTP request. Use the same Octane commands, including `octane:start` and `octane:reload`.

- **FrankenPHP** lets you reserve workers for specific routes and see pool metrics in `octane:status`.
- **RoadRunner** gets HTTP configuration generated from `config/octane.php` and dedicated workers for `Octane::concurrently()`.
- **Workerman** adds an Octane HTTP server with configurable event loops such as Swoole, Swow, and Fiber, plus support for `Octane::concurrently()` and worker timers.

Run background jobs on RoadRunner or Workerman with Laravel’s `queue:work` and supervise those workers with Horizon. Workerman queue workers also support configurable event loops.

## Quick start

Install Propane with Octane and Workerman, then point Octane at Workerman.

```sh
composer require webong/propane laravel/octane workerman/workerman
```

```dotenv
OCTANE_SERVER=workerman
```

```sh
php artisan octane:start
```

Your app now serves web procedures on Workerman. `octane:status`, `octane:reload`, and `octane:stop` work as before.

To run background jobs on Workerman too, add `'runner' => 'workerman'` to a queue connection in `config/queue.php`. Then keep using `php artisan queue:work` or `php artisan horizon`. [Workerman queues](#workerman-queues)

## What Propane adds to Octane

| Feature | FrankenPHP | RoadRunner | Workerman |
| --- | --- | --- | --- |
| `octane:start`, `octane:status`, `octane:reload`, and `octane:stop` | ✓ | ✓ | ✓ New Octane server |
| Server configuration from Laravel config | Generated Caddyfile | Generated `.rr.yaml` | ✓ |
| Dedicated workers for slow routes | ✓ Route pools | — | — |
| Pool metrics in `octane:status` | ✓ Busy workers, waiting requests, and wait times | — | — |
| `Octane::concurrently()` | Runs tasks one after another, as in stock Octane | ✓ Task workers | ✓ Task workers |
| Event loops | — | — | Select, Event, Ev, Fiber, Swoole, and Swow |
| Worker timers | — | — | ✓ |
| Laravel cache store | — | ✓ RoadRunner KV on Laravel 13 | — |
| Jobs with `queue:work` and Horizon | — | ✓ Nine RoadRunner Jobs brokers | ✓ Your existing queue driver, such as Redis or database |
| `Schedule::command(...)->runner(...)` | — | ✓ | ✓ |

Swoole and OpenSwoole keep using Octane’s own server. Propane leaves their behavior unchanged.

## Known limitations

- Propane is early. Expect changes between `0.x` releases.
- Propane runs on Linux and macOS and needs PHP’s `pcntl` and `posix` extensions.
- Workerman buffers responses, including streamed responses and file downloads. Use a reverse proxy for TLS and static files.
- With coroutine event loops, each Workerman worker handles one Laravel request at a time.
- Workerman’s Swow event loop requires Swow 1.6. With Swow 2, Workerman doesn’t receive stop or reload signals. Don’t load Swow in a PHP runtime that uses the Fiber event loop.
- Running several Laravel jobs in one Workerman process needs a thread-safe PHP build and Swoole 6.2 with thread support.
- `Octane::concurrently()` task workers accept tasks and results up to 10 MiB, and they end overrunning tasks at whole-second resolution.
- Workerman Redis wake-ups require standalone Redis. Redis Cluster connections use Laravel’s polling.
- RoadRunner Jobs doesn’t run Laravel’s Redis queues. Use Workerman or Laravel’s worker for Redis.
- The RoadRunner cache store requires Laravel 13 because of the RoadRunner Laravel bridge. Other features support Laravel 12 and 13.

## Install

Propane requires Laravel 12 or 13 and PHP 8.3 or newer with `pcntl` and `posix` on Linux or macOS.

```sh
composer require webong/propane
```

Propane installs without a worker runtime. Add the packages for the drivers you use. Propane extends the commands from Octane and Horizon when the app installs those packages.

For HTTP, `octane:start` runs in the foreground. Use `octane:status`, `octane:reload`, and `octane:stop` to manage the server. Reloading restarts workers with the active configuration.

## FrankenPHP

### Procedures (HTTP)

Install Laravel Octane.

```sh
composer require laravel/octane:^2.26
```

Make the FrankenPHP binary available in the app directory or on `PATH` and set `OCTANE_SERVER=frankenphp`. Octane starts FrankenPHP and runs its Laravel HTTP workers.

Add the settings you need to `config/octane.php`.

```php
'frankenphp' => [
    'num_threads' => 2,
    'max_threads' => 12,
    'max_wait_time' => '2s',
    'metrics' => true,
    'wait_metrics' => true,
    'pools' => [
        'reports' => [
            'paths' => ['/reports', '/reports/*'],
            'workers' => 2,
            'max_threads' => 2,
        ],
    ],
],
```

```sh
php artisan octane:start --server=frankenphp --workers=4
php artisan octane:status --server=frankenphp
```

Propane writes `storage/framework/propane/frankenphp/Caddyfile` at startup when this configuration is present. An explicit `--caddyfile` takes precedence. Octane continues to control the default worker count and request limit. `num_threads` starts threads for requests outside the worker pools, and `max_threads` caps threads across the process. `max_wait_time` limits how long a request waits for a free PHP thread. `max_threads` also accepts `auto`. [FrankenPHP thread configuration](https://frankenphp.dev/docs/config/)

Each named pool reserves its own workers for the configured paths. Set the pool's optional `max_threads` to cap its concurrency. Include both `/reports` and `/reports/*` to cover the endpoint and its subpaths. Other Laravel requests go to Octane's default pool. With `metrics` enabled, `octane:status` reads the local Caddy admin endpoint and displays ready and busy workers, waiting HTTP requests, and worker restarts per pool. [FrankenPHP worker metrics](https://frankenphp.dev/docs/metrics/)

Enable `wait_metrics` alongside `metrics` to add average and maximum wait times per pool. Propane measures from Caddy's handoff to FrankenPHP until the request enters Octane. The figures cover requests that reached PHP since the server started.

## Workerman

### Procedures (HTTP)

Install Octane and Workerman.

```sh
composer require laravel/octane:^2.26 workerman/workerman:^5.2
```

Set `OCTANE_SERVER=workerman`. Use Octane settings and command options to set the host, port, worker count, and request limits.

```sh
php artisan octane:start --server=workerman
```

The Workerman adapter buffers responses, including streamed responses and file downloads. Use a reverse proxy for Workerman TLS and static assets.

#### Event loops

To choose the Workerman HTTP event loop, add this entry to `config/octane.php`.

```php
'workerman' => [
    'event_loop' => env('OCTANE_WORKERMAN_EVENT_LOOP', 'auto'),
],
```

| Event loop | Requirement |
| --- | --- |
| `auto` | Uses `event` when its PHP extension is loaded and `select` otherwise. |
| `select` | Uses PHP's built-in stream selection. |
| `event`, `ev`, `swoole` | Load the corresponding PHP extension in the CLI runtime. |
| `swow` | Load Swow 1.6 in the CLI runtime, for example with `pie install swow/swow-extension:~1.6.0`. |
| `fiber` | Install the `revolt/event-loop` Composer package. |

With coroutine event loops, each worker handles one Laravel request at a time to preserve Octane's request isolation. Rebuild Laravel's config cache if you use it, then stop and start Octane to apply a new event loop. [Workerman event loops](https://manual.workerman.net/doc/en/coroutine/coroutine.html)

If Xdebug crashes a Swoole worker in Sail, start Octane with `XDEBUG_MODE=off`.

#### Concurrent tasks

Start Workerman with a dedicated Octane task pool.

```sh
php artisan octane:start --server=workerman --task-workers=4
```

You can also set `task_workers` in `config/octane.php`. It defaults to `0`. Set it to `auto` to use the CPU count. Call Octane from your request as usual.

```php
use Laravel\Octane\Facades\Octane;

['users' => $users, 'teams' => $teams] = Octane::concurrently([
    'users' => static fn () => App\Models\User::count(),
    'teams' => static fn () => App\Models\Team::count(),
]);
```

Each task runs in a warm PHP process separate from the HTTP worker, using Octane's task lifecycle. Pass serializable values into closures and return serializable results. Each request to a task worker and its result have a 10 MiB limit. Task workers run one task at a time, recycle at the same limit as `--max-requests`, and reload with `octane:reload`. Workerman's `event_loop` setting continues to choose the HTTP event loop.

Swow can serve HTTP while the task pool runs in a separate PHP runtime. Propane disables Swow's stream hooks in the task runtime to keep the shared socket independent of the HTTP event loop.

`Octane::concurrently()` waits up to its usual deadline in milliseconds, including time spent waiting for a worker. When part of a batch completes, Octane returns `false` for each unfinished task. Expired tasks still waiting for a worker are skipped. An active task that overruns its deadline ends when its worker's process alarm fires, at whole-second resolution.

#### Worker timers

Add invokable classes and their intervals in seconds under `octane.workerman.timers`. Laravel resolves the handlers and injects their dependencies.

```php
'workerman' => [
    'timers' => [
        App\Timers\RefreshLocalState::class => 5,
    ],
],
```

Each HTTP worker registers its own timers and runs callbacks in its worker application. Coroutine loops skip ticks while the worker is handling a request or another timer. Busy synchronous loops delay timer callbacks. Keep callbacks short. Use scheduled commands for work that should follow Laravel's scheduler and queue lifecycle.

<a name="workerman-queues"></a>

### Queues (jobs)

Install Workerman to run Laravel queue workers under Workerman.

```sh
composer require workerman/workerman:^5.2
```

#### Start a worker with `queue:work`

Add `'runner' => 'workerman'` to an existing queue connection in `config/queue.php`. Keep that connection's Laravel driver, such as `redis` or `database`. Dispatch jobs to the connection as usual.

```php
'redis' => [
    'driver' => 'redis',
    'runner' => 'workerman',
    'event_loop' => env('WORKERMAN_QUEUE_EVENT_LOOP', 'select'),
    // Keep the existing Redis connection and queue settings.
],
```

```sh
php artisan queue:work redis --queue=mail,default --tries=3 --backoff=5
php artisan queue:work redis --once
```

Each command starts one foreground Workerman worker and exits when Laravel's worker exits. Laravel handles queue options, job events, retries, timeouts, and exit limits such as `--max-jobs` and `--stop-when-empty`. Horizon is optional.

`queue:work` and Horizon both read the optional `event_loop` setting from the queue connection. The default is `select`. Use `auto` to choose `event` when its PHP extension is loaded and `select` otherwise. You can also choose `event`, `ev`, `fiber`, `swoole`, or `swow` with the same [event loop requirements](#event-loops).

The default `concurrency` is `1`. Each PHP worker runs one job at a time with Laravel's process-level timeouts. To run ordinary Laravel jobs in parallel, start multiple `queue:work` processes or set `maxProcesses` on a Horizon supervisor. Rebuild Laravel's config cache if you use it, then restart the worker or Horizon to apply changes.

For a Workerman queue connection backed by standalone Redis, installing `workerman/redis-queue` lets new jobs wake idle workers. Propane enables this automatically and uses the existing Redis configuration. Dispatch jobs and start `queue:work` or Horizon as usual. Laravel still handles job storage, retries, timeouts, and recovery. [Workerman Redis Queue](https://manual.workerman.net/doc/en/components/workerman-redis-queue.html)

#### Start a worker pool with `horizon`

Install `laravel/horizon` to use supervisor settings and management commands.

```sh
composer require laravel/horizon:^5.0
```

Point a Horizon supervisor at the Workerman connection in `config/queue.php`. Horizon reads the supervisor's `connection` and Propane reads the runner from that connection.

```php
'environments' => [
    'production' => [
        'mail' => [
            'connection' => 'redis',
            'queue' => ['mail', 'default'],
            'maxProcesses' => 4,
        ],
    ],
],
```

Workerman starts a fixed number of workers for each Horizon supervisor using `maxProcesses` and that supervisor's `connection` and `queue` settings. The pool uses Laravel's worker for job execution, retries, failed-job logging, and recycling. Workerman honors `tries`, `backoff`, `timeout`, `memory`, `maxJobs`, `maxTime`, `sleep`, `rest`, and `force`.

```sh
php artisan horizon
php artisan horizon:status
php artisan horizon:pause
php artisan horizon:continue
php artisan horizon:terminate --wait
```

Horizon sends pause, continue, and termination commands to its supervisors. Workerman uses the supervisor's `sleep` setting to poll Redis so an idle worker can respond to lifecycle commands. Horizon uses Redis to store supervisor state.

#### Run Laravel jobs in the same process

Set `concurrency` above `1` on a Workerman queue connection. Use a thread-safe PHP CLI build (ZTS) and Swoole 6.2 or newer built with `--enable-swoole-thread`. Each thread boots its own Laravel application and processes jobs with the usual scoped bindings, facades, middleware, and queue events. Existing jobs keep their `handle()` methods.

```php
'fetch' => [
    'driver' => 'redis',
    'runner' => 'workerman',
    'connection' => 'default',
    'queue' => 'fetch',
    'retry_after' => 90,
    'concurrency' => 4,
],
```

The job's `$timeout` or the worker's `--timeout` sets a cooperative deadline for the handler and its middleware. Swoole can interrupt supported I/O. CPU-bound or unhooked calls can run until they return control. Leave `concurrency` at `1` for jobs that rely on Laravel's process-level timeout. Threads share process-wide settings such as the working directory and signals.

Run `php artisan queue:work fetch` or point a Horizon supervisor at the `fetch` connection. The limit applies to each PHP worker, so two Horizon processes with `concurrency` set to `4` can run up to eight jobs at once.

### Schedule / Console

Chain `->runner('workerman')` on an Artisan command in `routes/console.php` to queue each due run on Workerman. Propane uses Laravel's default queue connection when it uses Workerman, or the sole configured Workerman connection. Pass `connection` and `queue` to choose a destination explicitly.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:generate', ['--period' => 'daily'])
    ->dailyAt('03:00')
    ->runner('workerman');
```

Run Laravel's scheduler and start a worker for the selected queue through `queue:work` or Horizon. For the Workerman Redis connection above, `php artisan queue:work redis` serves its default queue. The worker runs the command without prompts, writes its output to stderr, and treats nonzero exit codes as job failures.

Schedule hooks and `withoutOverlapping()` apply to dispatch. Use a shared cache for `onOneServer()`. To prevent simultaneous command execution across workers, implement Laravel's `Isolatable` and include `--isolated` in the command arguments. [Laravel scheduling](https://laravel.com/php/docs/13.x/scheduling) · [Isolatable commands](https://laravel.com/php/docs/13.x/artisan#isolatable-commands)

## RoadRunner

Put the `rr` binary in the app directory or on `PATH`. You can also set its path in the configuration for each workload.

### Procedures (HTTP)

Install Octane and the RoadRunner PHP HTTP worker.

```sh
composer require laravel/octane:^2.26 roadrunner/http:^4.2
```

Set `OCTANE_SERVER=roadrunner`. Use Octane settings and command options to set the host, port, worker count, and request limits. Set `roadrunner.binary` in `config/octane.php` to choose the RoadRunner executable. Use `roadrunner.http` for RoadRunner-specific HTTP options such as middleware, static files, or RPC. Propane is tested with RoadRunner 3.3 and 2025.1. RoadRunner 3 runs HTTP middleware from left to right, so reverse a middleware list written for 2025.1.

```sh
php artisan octane:start --server=roadrunner
```

If you supply a custom RoadRunner worker via `octane.roadrunner.command`, `octane:reload` needs `roadrunner/goridge` for RPC. `roadrunner/http` normally installs it through its dependencies.

Propane generates the HTTP `.rr.yaml` in `storage/framework/propane/roadrunner-http` at startup.

#### Octane task workers

Start RoadRunner with its Service plugin available and enable the task pool.

```sh
php artisan octane:start --server=roadrunner --task-workers=4
```

`Octane::concurrently()` returns results to the HTTP request from warm task workers. The Service plugin supervises the pool and Propane reloads it with `octane:reload`. The Workerman [concurrent tasks](#concurrent-tasks) section describes the same closure format, deadlines, and partial results. [RoadRunner Service plugin](https://docs.roadrunner.dev/docs/plugins/service)

#### RoadRunner cache

Install the Laravel bridge to use RoadRunner KV through Laravel's cache API.

```sh
composer require roadrunner-php/laravel-bridge:^6.8
```

This cache store requires Laravel 13. The bridge’s store implements a cache method that Laravel 12 doesn’t have.

Add this entry under `stores` in `config/cache.php`.

```php
'roadrunner' => [
    'driver' => 'roadrunner',
],
```

Restart Octane to generate the `kv` section in the HTTP `.rr.yaml`.

```php
use Illuminate\Support\Facades\Cache;

Cache::store('roadrunner')->put('summary', $summary, 60);
```

Memory is the default. Workers use the same cache when they connect to the same RoadRunner RPC endpoint. A RoadRunner restart clears memory-backed entries. For a CLI process that needs this store, set `RR_RPC` to the HTTP server's RPC address. Use Redis when the cache must be shared across independent servers.

To use another RoadRunner KV backend, set `kv.driver` and `kv.config` on the cache store. The generated storage name follows the bridge's `roadrunner.cache.storage` setting and defaults to `cache`. [RoadRunner KV configuration](https://docs.roadrunner.dev/docs/key-value/overview-kv)

### Queues (jobs)

Install the RoadRunner Jobs package in each app that dispatches or consumes jobs.

```sh
composer require roadrunner/jobs:^4.9
```

In `config/queue.php`, set `runner` to `roadrunner` and choose a broker with `driver`. Set `QUEUE_CONNECTION` to the connection name. This example runs an in-memory queue.

```dotenv
QUEUE_CONNECTION=roadrunner
```

```php
'roadrunner' => [
    'driver' => 'memory',
    'runner' => 'roadrunner',
    'queue' => env('RR_QUEUE', 'default'),
    'binary' => env('RR_BINARY'),
    'lifecycle' => env('RR_QUEUE_LIFECYCLE', 'native'),
    'after_commit' => false,
],
```

Both queue commands use `roadrunner/jobs` for delivery and Laravel's worker for job execution, events, retries, and timeouts. The connection's `lifecycle` setting controls how the app is prepared for each job.

For SQS, keep the AWS settings in Laravel's queue connection. Propane turns these into RoadRunner's `sqs` settings and gives each generated pipeline an SQS queue name.

```php
'orders' => [
    'driver' => 'sqs',
    'runner' => 'roadrunner',
    'queue' => env('SQS_QUEUE', 'orders'),
    'suffix' => env('SQS_SUFFIX'),
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'token' => env('AWS_SESSION_TOKEN'),
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    'endpoint' => env('SQS_ENDPOINT'),
    'after_commit' => true,
],
```

`queue` is the logical Laravel queue name. SQS uses that name with `suffix` appended, or the explicit `config.queue` you provide. RoadRunner looks up the queue on the broker using its own AWS settings, including IAM credentials supplied to its process. [RoadRunner SQS configuration](https://docs.roadrunner.dev/docs/queues-and-jobs/sqs)

Propane generates a pipeline for the default queue and each queue selected by `queue:work --queue` or the matching Horizon supervisors. Add entries under `pipelines` to customize specific queues or declare extra queues for publishing. Each entry accepts RoadRunner's `driver` and `config` fields. The connection's optional `broker` array supplies RoadRunner's top-level settings for that driver, and its `config` array supplies shared pipeline settings. Per-queue `config` settings take precedence. [RoadRunner pipeline configuration](https://docs.roadrunner.dev/docs/queues-and-jobs/overview-queues)

| Driver | Settings in the Laravel connection |
| --- | --- |
| `memory` | No broker settings. Jobs are held in memory. |
| `boltdb` | Propane chooses a separate file per pipeline in the connection's generated configuration directory. Set `pipelines.<queue>.config.file` to retain an existing database path. |
| `sqs` | Use Laravel's AWS settings as above. `broker` can override them. |
| `nsq` | Set `broker.addr` for nsqd and optionally `config.channel`. Requires a RoadRunner binary with the NSQ Jobs plugin. |
| `nats` | Set `broker.addr` for JetStream. Use `config` for the stream and subject when they differ from the queue name. |
| `kafka` | Set `broker.brokers` and the pipeline's consumer settings. Propane publishes to the first configured consumer topic by default. Set `options.topic` for a different publish topic. |
| `rabbitmq` or `amqp` | Set the RabbitMQ DSN in `broker.addr`. Propane declares a durable queue for each Laravel queue, routed by its name. See the example below. [RoadRunner RabbitMQ configuration](https://docs.roadrunner.dev/docs/queues-and-jobs/amqp) |
| `beanstalk` | Set `host` and optional `port`, or provide `broker.addr`. Propane uses the Laravel queue name as the tube by default. |
| `google_pub_sub` | Set `config.project_id` and the Google Cloud or emulator endpoint in `broker`. Set `credentials` to an optional Application Default Credentials file path. [RoadRunner Google Pub/Sub configuration](https://docs.roadrunner.dev/docs/queues-and-jobs/google-pub-sub) |

Propane generates RoadRunner 3's RabbitMQ configuration. A single DSN becomes a connection named `default`:

```php
'rabbitmq' => [
    'driver' => 'rabbitmq',
    'runner' => 'roadrunner',
    'queue' => 'default',
    'broker' => ['addr' => env('RABBITMQ_URL', 'amqp://guest:guest@127.0.0.1:5672/')],
],
```

Each queue's name and routing key default to the Laravel queue name, and queues are durable because RabbitMQ 4 rejects RoadRunner's default non-durable queues. Settings under `config.queue` override these defaults one key at a time, so set `config.queue.durable` to `false` to keep an existing non-durable queue. `config.exchange` uses RoadRunner's defaults. To use several brokers, name each connection in `broker` and set `config.connection` on the connection or on a pipeline.

Redis queues use `driver => 'redis'` with Workerman or Laravel's native workers. RoadRunner's Redis plugin provides key-value storage. [RoadRunner Redis plugin](https://github.com/roadrunner-server/redis)

Set `rpc` on the queue connection to the same address in the producer and consumer apps. It defaults to `tcp://127.0.0.1:6002`. The queue connection also accepts `binary`, `logs`, and `endure`.

Implement `Webong\Propane\Queue\HasQueueOptions` to set RoadRunner publish options on an individual job.

#### Choose a queue lifecycle

| Lifecycle | Use it when | Tradeoff |
|---|---|---|
| `native` (default) | You want Laravel's standard queue worker lifecycle. | Boots the console kernel and clears scoped bindings between jobs. |
| `octane` | Your jobs benefit from Octane's per-task sandbox or listeners such as `TaskReceived` and `TaskTerminated`. | The upstream Laravel bridge loads Octane. Each job runs in a cloned application container and triggers Octane's task listeners. |

To use the Octane lifecycle, install the bridge and set `RR_QUEUE_LIFECYCLE=octane` in `.env`. The bridge also installs `roadrunner/jobs`.

```sh
composer require roadrunner-php/laravel-bridge:^6.8
```

The setting applies to both `queue:work` and `horizon` for the selected connection. You can run either lifecycle alongside an HTTP or gRPC process.

#### Start a worker with `queue:work`

```sh
php artisan queue:work roadrunner --queue=mail,default --tries=3 --backoff=5
php artisan queue:work roadrunner --once
php artisan queue:work roadrunner --stop-when-empty-for=10
```

You can omit the connection name when RoadRunner is the default queue connection. Propane starts `rr` in the foreground with one PHP worker. `--queue` selects RoadRunner pipelines, and their configured priorities determine delivery order. Connections without a Propane runner use Laravel's native `queue:work`.

- `--tries`, `--backoff`, `--timeout`, `--force`, `--memory`, and `--rest` apply to the Laravel worker. Job-specific retry and timeout settings take precedence. `--json` writes Laravel job events to stdout and sends RoadRunner logs to stderr.
- `--once`, `--max-jobs`, and `--max-time` stop the command. The job limit counts attempts, including retries. The time limit lets an active attempt finish.
- `--stop-when-empty` and, where available in Laravel, `--stop-when-empty-for` use the broker counts reported by RoadRunner. The accuracy of these counts depends on the pipeline driver. `--sleep` controls the empty wait and idle checks. Delayed jobs can become available after these commands exit. Use a persistent broker to keep jobs across RoadRunner restarts.

#### Start a worker pool with `horizon`

Install `laravel/horizon` in the app to use these commands with RoadRunner Jobs.

```sh
php artisan horizon
php artisan horizon:status
php artisan horizon:pause
php artisan horizon:continue
php artisan horizon:terminate --wait
```

Set the supervisor's `connection` to a RoadRunner connection in `config/horizon.php`. The app's `QUEUE_CONNECTION` can point elsewhere. Horizon can run its native Redis workers, Workerman, and RoadRunner in the same master.

RoadRunner starts one process per connection. Supervisors sharing that connection contribute their queues and their `maxProcesses` to a single fixed pool under the first supervisor's name. Assign each RoadRunner connection a distinct `rpc` address when running several on one host.

Choose either Horizon or a standalone `queue:work` for each RoadRunner connection. Horizon commands control the workers started by Horizon. Dispatching to a paused pipeline leaves it paused. Set RoadRunner's `endure.grace_period` to allow jobs to finish on shutdown. RoadRunner 2025.1 keeps an idle Jobs pool running until the grace period ends, so a standalone `queue:work` takes that long to exit. RoadRunner 3 stops it promptly. With BoltDB, keep it at 10 seconds or more: after a restart recovers an unacknowledged job, the BoltDB listener can take several seconds to stop.

Propane generates `.rr.yaml` for each queue connection in `storage/framework/propane/roadrunner-jobs/connection-<name>`. Generated HTTP and queue files use mode `0600` and are replaced at startup. After changing Laravel configuration, rebuild the config cache if you use one and restart the affected process.

### Schedule / Console

Chain `->runner('roadrunner')` on an Artisan command in `routes/console.php` to publish each due run as a RoadRunner job. Propane uses Laravel's default queue connection when it uses RoadRunner, or the sole configured RoadRunner connection. Pass `connection` and `queue` to select a connection and pipeline explicitly.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:send')
    ->dailyAt('04:00')
    ->runner('roadrunner', connection: 'roadrunner', queue: 'reports');
```

Run Laravel's scheduler and start the RoadRunner queue with `php artisan queue:work roadrunner --queue=reports` or Horizon so the Jobs RPC endpoint is available when the schedule publishes. The worker runs the command without prompts, writes its output to stderr, and treats nonzero exit codes as job failures. [RoadRunner Jobs](https://docs.roadrunner.dev/docs/queues-and-jobs/overview-queues)

Schedule hooks and `withoutOverlapping()` apply to publishing. Use a shared cache for `onOneServer()`. To prevent simultaneous command execution across workers, implement Laravel's `Isolatable` and include `--isolated` in the command arguments. [Laravel scheduling](https://laravel.com/php/docs/13.x/scheduling) · [Isolatable commands](https://laravel.com/php/docs/13.x/artisan#isolatable-commands)

## Queue dashboard

Install and configure Laravel Horizon, including its Redis connection, then open its normal dashboard. Database and RoadRunner jobs appear in Horizon's **Pending Jobs**, **Completed Jobs**, and **Failed Jobs** pages. Redis queues use Horizon's existing tracking. Horizon stores history and metrics in Redis even when jobs are delivered through another driver.

**Dashboard** shows pending workload for configured database queues and RoadRunner pipelines, plus Redis queues served by Workerman. Worker status comes from Propane runners visible to the web process on the same host, whether started with `horizon` or `queue:work`. Workerman displays configured worker slots. RoadRunner displays its live PHP worker count and shares that pool across its pipelines.

Job history begins when the integration observes a Laravel job being queued or executed. Use Horizon's `horizon:snapshot` schedule to collect chart data. [Laravel Horizon documentation](https://laravel.com/docs/13.x/horizon)

## Benchmarks

Short JSON requests with two PHP workers. Each value is the median of three trials.

| Server | Requests/s | p95 latency |
| --- | ---: | ---: |
| Octane · RoadRunner | 4,100 | 11.4 ms |
| Octane · FrankenPHP | 4,560 | 13.1 ms |
| Octane · Swoole 6.2.7 | 5,863 | 7.1 ms |
| Propane · Workerman on Swoole 6.2.7 | 6,719 | 6.8 ms |
| Propane · Workerman on Event | 6,897 | 6.3 ms |

FrankenPHP route pools protect fast routes from slow ones. With slow report requests filling every worker, a fast route’s p95 latency was 318 ms on a shared pool. Reserving one of four workers for reports brought it to 4.6 ms, while reports throughput fell from 37.3 to 9.7 requests/s. Splitting the workers two and two gave 5.0 ms and 19.0 reports/s.

Workerman timed out more fast requests than the other servers when slow requests filled its workers. These short trials ran on an Apple M3 Pro Linux VM, so measure your own workload before choosing a server. The [benchmark reports](benchmarks/README.md) include the full results, queue drain rates, worker scaling, and the load generators.

## Testing

```sh
composer install
PROPANE_TEST_RR=/path/to/rr PROPANE_TEST_REDIS_PORT=6379 composer test
```

The tests boot isolated Laravel apps. They cover request isolation, queue dispatch, worker recycling, retry, and graceful shutdown. Run one runtime with `composer test -- --testsuite Workerman`. The suites are `Workerman`, `RoadRunner`, `FrankenPHP`, and `Laravel`.

Tests that need a runtime or PHP extension that isn’t available are skipped. Set these variables to enable more of them.

| Variable | Enables |
| --- | --- |
| `PROPANE_TEST_RR` | RoadRunner HTTP, task worker, cache, and queue tests. Download the binary with `vendor/bin/rr get-binary`. |
| `PROPANE_TEST_RABBITMQ_URL` | RoadRunner Jobs against RabbitMQ, for example `amqp://guest:guest@127.0.0.1:5672/`. Requires `PROPANE_TEST_RR`. |
| `PROPANE_TEST_REDIS_PORT` | Redis queue and Horizon tests. Requires the `redis` PHP extension. |
| `PROPANE_TEST_FRANKENPHP` | FrankenPHP configuration, pool, and status tests. These tests use FrankenPHP 1.14. |

The Workerman event loop tests also run when the `event`, `ev`, `swoole`, or `swow` extension is loaded.

Check formatting and types before opening a pull request.

```sh
composer lint
composer analyse
```

## Contributing

Issues and pull requests are welcome. GitHub Actions runs the test suites for each supported PHP and Laravel version, plus FrankenPHP, Swoole, and Swow. [Open an issue](https://github.com/webong/propane/issues)

## License

Propane is open-source software licensed under the [MIT license](LICENSE).
