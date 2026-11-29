# Propane

Run Laravel HTTP and queue workers on Workerman or RoadRunner. Choose your server in Octane, set your queue connection in Laravel, and tune workers with Horizon. Propane generates the RoadRunner configuration when the process starts.

## Install

Propane requires Laravel 13 and a PHP 8.3 or newer CLI with `pcntl` and `posix` on Linux or macOS.

```sh
composer require webong/propane:dev-main
```

To use a local checkout during development, configure a Composer path repository.

```sh
composer config repositories.propane path /path/to/propane
composer require webong/propane:@dev
```

Install an `rr` binary in the app directory or on `PATH` for RoadRunner. Its path can also be set in `config/octane.php` under `roadrunner.binary`.

## Run HTTP with Octane

Set `OCTANE_SERVER=workerman` or `OCTANE_SERVER=roadrunner`. Existing Octane settings and command options control the host, port, workers, and request limits. Use `roadrunner.http` in `config/octane.php` if you want to set RoadRunner-specific HTTP options such as middleware, static files, or RPC. Optional `roadrunner.logs` and `roadrunner.endure` settings apply to both RoadRunner processes.

```sh
php artisan octane:start
php artisan octane:status
php artisan octane:reload
php artisan octane:stop
```

`octane:start` runs in the foreground. `octane:reload` reloads the workers using the active configuration. The Workerman adapter buffers responses, including streamed responses and file downloads. Use a reverse proxy for Workerman TLS and static assets.

## Run Laravel queues with Workerman

Set `runner` in `config/horizon.php`, alongside your existing supervisor settings.

```php
'runner' => env('HORIZON_RUNNER'),
```

```dotenv
HORIZON_RUNNER=workerman
QUEUE_CONNECTION=redis
```

Use Laravel's Redis or database queue connection. Workerman starts a fixed number of workers for each Horizon supervisor using `maxProcesses` and that supervisor's `connection` and `queue` settings. Laravel's worker handles job execution, retries, failed-job logging, and recycling. Workerman honors `tries`, `backoff`, `timeout`, `memory`, `maxJobs`, `maxTime`, `sleep`, `rest`, and `force`.

```sh
php artisan horizon
php artisan horizon:status
php artisan horizon:pause
php artisan horizon:continue
php artisan horizon:terminate --wait
```

Pause and continue apply to this Workerman runner. Termination lets running jobs finish. Workerman polls Redis according to the supervisor's `sleep` setting, which defaults to one second, so an idle worker can respond to lifecycle commands.

## Run RoadRunner Jobs with Horizon commands

Set `QUEUE_CONNECTION=roadrunner` and add the connection to `config/queue.php`.

```php
'roadrunner' => [
    'driver' => 'roadrunner',
    'queue' => env('RR_QUEUE', 'default'),
    'after_commit' => false,
],
```

In local and testing environments, Propane can boot an in-memory pipeline for each queue right away. In other environments, declare the broker for each queue in the connection's `pipelines` array. Each entry uses the queue name as its key and contains RoadRunner's `driver` and `config` options. The connection's optional `rpc` value defaults to `tcp://127.0.0.1:6002`. Use the same address for the producer apps and the consumer process. [RoadRunner pipeline configuration](https://docs.roadrunner.dev/docs/queues-and-jobs/overview-queues)

```sh
php artisan horizon
php artisan horizon:status
php artisan horizon:pause
php artisan horizon:continue
php artisan horizon:terminate --wait
```

Horizon is optional for RoadRunner Jobs. Where `config/horizon.php` is present, Propane reads the `queue` and `maxProcesses` values from supervisors on the selected connection, including overrides for the current environment. Those queues share a fixed RoadRunner worker pool. Without a matching supervisor, the default queue gets one worker. The native Horizon supervisor is the default for Redis.

Pause and continue control the consumed pipelines. Dispatching to a paused pipeline through Propane leaves it paused. The Laravel queue connection's `shutdown_timeout` controls how long `horizon:terminate --wait` waits, with a default of 60 seconds. Allow more time than RoadRunner's `endure.grace_period`. If you are switching from Redis to RoadRunner Jobs, drain the existing Redis queues with their Redis workers.

## Generated configuration

Propane writes separate `.rr.yaml` files under `storage/framework/propane/roadrunner-http` and `storage/framework/propane/roadrunner-jobs`. These files are replaced on startup. After changing Laravel configuration, rebuild the Laravel config cache if you use one and restart the affected process.

## Queue visibility

A Propane dashboard can read pending, delayed, and reserved counts through Laravel’s queue connections. Workerman uses those same Redis or database connections, and RoadRunner exposes pipeline state through its Jobs API.

## Verify

```sh
composer install
PROPANE_TEST_RR=/path/to/rr PROPANE_TEST_REDIS_PORT=6379 composer test
```

The tests boot isolated Laravel apps. They cover request isolation, queue dispatch, worker recycling, retry, and graceful shutdown. Setting `PROPANE_TEST_RR` enables RoadRunner integration tests. Setting `PROPANE_TEST_REDIS_PORT` with phpredis enabled adds the Redis queue test against a local Redis instance.
