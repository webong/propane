<?php

namespace Webong\Propane\Tests;

use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker as LaravelWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Thread;
use Symfony\Component\Process\Process;
use Workerman\RedisQueue\Client as WorkermanRedisClient;

final class WorkermanQueueTest extends TestCase
{
    public static function workermanHorizonConnections(): array
    {
        $connections = [
            'database' => ['database', 'select', 'Select'],
            'redis' => ['redis', 'auto', null],
        ];
        foreach (self::workermanCoroutineEventLoops() as $name => [$loop, $class]) {
            $connections[$name] = ['database', $loop, $class];
        }

        return $connections;
    }

    #[DataProvider('workermanHorizonConnections')]
    public function test_workerman_runs_laravel_queues_through_horizon_commands(string $connection, string $loop, ?string $class): void
    {
        $this->requireHorizonRedis();
        $this->requireWorkermanEventLoop($loop);
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'] = $loop;
        $this->env['QUEUE_CONNECTION'] = $connection;
        $this->env['CACHE_STORE'] = 'file';
        $this->env['LOG_CHANNEL'] = 'single';
        if ($connection === 'database') {
            $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
            $this->env['DB_CONNECTION'] = 'sqlite';
            $this->env['DB_DATABASE'] = $this->appPath.'/queue.sqlite';
            touch($this->env['DB_DATABASE']);
            $this->artisan('make:queue-table')->mustRun();
            $this->artisan('migrate', '--force')->mustRun();
        } else {
            $this->env['PROPANE_TEST_REDIS_RUNNER'] = 'workerman';
            $this->env['REDIS_PREFIX'] = basename($this->appPath).':';
        }

        $this->artisan('config:cache')->mustRun();
        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master = $this->artisan('horizon');
        $http->start();
        $master->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $this->awaitHorizonSupervisors($master, $port, [$connection], 'running');
            $this->artisan('horizon:pause')->mustRun();
            $this->awaitHorizonSupervisors($master, $port, [$connection], 'paused');
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/first'));
            usleep(1_200_000);
            $this->assertFileDoesNotExist($this->appPath.'/storage/first');
            if (isset($this->env['REDIS_PORT'])) {
                $stats = $this->horizonJson($port, 'stats');
                $this->assertSame('paused', $stats['status']);
                $this->assertSame(1, $stats['pausedMasters']);
                $workload = array_column($this->horizonJson($port, 'workload'), null, 'name')[$connection.':default,mail'];
                $this->assertSame(1, $workload['length']);
                $this->assertSame(1, $workload['processes']);
            }

            $this->artisan('horizon:continue')->mustRun();
            $first = $this->readQueueProbe($master, 'first');
            $class ??= extension_loaded('event') ? 'Event' : 'Select';
            $this->assertSame('Workerman\\Events\\'.$class, $first['event_loop']);
            $this->assertSame($connection, $first['connection']);
            $this->assertStringEndsWith('mail', $first['queue']);
            $this->assertSame(1, $first['attempts']);

            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/retry'));
            $retry = $this->readQueueProbe($master, 'retry');
            $this->assertSame(2, $retry['attempts']);
            $this->assertStringContainsString('Retry the queue probe.', (string) @file_get_contents($this->appPath.'/storage/logs/laravel.log'));
            $this->assertNotSame($first['pid'], $retry['pid']);

            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/drain'));
            $this->await($master, fn () => is_file($this->appPath.'/storage/drain.started'));
            $stop = $this->artisan('horizon:terminate', '--wait');
            $stop->mustRun();
            $this->assertTrue($master->isRunning());
            touch($this->appPath.'/storage/drain.release');
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
            $this->assertFileExists($this->appPath.'/storage/drain');
            $this->assertSame(2, $this->artisan('horizon:status')->run());
        } finally {
            touch($this->appPath.'/storage/drain.release');
            if ($master->isRunning()) {
                $this->artisan('horizon:terminate')->run();
                $master->stop(5);
            }
            if ($http->isRunning()) {
                $this->artisan('octane:stop')->run();
                $http->stop(3);
            }
        }
    }

    #[DataProvider('workermanEventLoops')]
    public function test_workerman_queue_work_runs_and_exits_with_laravel_options_without_horizon(?string $loop, ?string $class): void
    {
        if ($loop !== null) {
            $this->requireWorkermanEventLoop($loop);
            $this->env['PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'] = $loop;
        }

        $this->env['QUEUE_CONNECTION'] = 'database';
        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['DB_CONNECTION'] = 'sqlite';
        $this->env['DB_DATABASE'] = $this->appPath.'/queue.sqlite';
        $this->env['CACHE_STORE'] = 'array';
        touch($this->env['DB_DATABASE']);
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));

        $commands = $this->artisan('list', '--raw')->mustRun()->getOutput();
        $this->assertDoesNotMatchRegularExpression('/^(horizon|octane)(:|\s)/m', $commands);
        $this->artisan('make:queue-table')->mustRun();
        $this->artisan('migrate', '--force')->mustRun();
        $this->artisan('config:cache')->mustRun();

        $publish = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            foreach (array_slice($argv, 1) as $probe) {
                $app['queue']->push(new Webong\Propane\Tests\Fixtures\QueueProbeJob($probe, $app->storagePath($probe)), queue: 'mail');
            }
            PHP;
        (new Process([PHP_BINARY, '-r', $publish, 'retry'], $this->appPath, $this->env))->mustRun();
        $worker = $this->artisan('queue:work', 'database', '--queue=mail', '--tries=2', '--max-jobs=2', '--json')->mustRun();
        $this->assertStringContainsString('Workerman', $worker->getErrorOutput());
        $this->assertStringContainsString('released_after_exception', $worker->getOutput());
        foreach (explode("\n", trim($worker->getOutput())) as $line) {
            $this->assertIsArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        }
        $probe = json_decode(file_get_contents($this->appPath.'/storage/retry'), true, flags: JSON_THROW_ON_ERROR);
        $class ??= $loop === 'auto' && extension_loaded('event') ? 'Event' : 'Select';
        $this->assertSame('Workerman\\Events\\'.$class, $probe['event_loop']);
        $this->assertSame('database', $probe['connection']);
        $this->assertSame('mail', $probe['queue']);
        $this->assertSame(2, $probe['attempts']);

        (new Process([PHP_BINARY, '-r', $publish, 'first', 'second'], $this->appPath, $this->env))->mustRun();
        $this->artisan('queue:work', '--queue=mail', '--once')->mustRun();
        $this->assertFileExists($this->appPath.'/storage/first');
        $this->assertFileDoesNotExist($this->appPath.'/storage/second');
        $this->artisan('queue:work', '--queue=mail', '--stop-when-empty', '--sleep=0')->mustRun();
        $this->assertFileExists($this->appPath.'/storage/second');

        $worker = $this->artisan('queue:work', '--sleep=0', '--memory=1');
        $this->assertSame(LaravelWorker::EXIT_MEMORY_LIMIT, $worker->run(), $worker->getErrorOutput());

        (new Process([PHP_BINARY, '-r', $publish, 'drain'], $this->appPath, $this->env))->mustRun();
        $worker = $this->artisan('queue:work', '--queue=mail', '--timeout=1', '--max-jobs=1', '--tries=1');
        $this->assertSame(128 + SIGKILL, $worker->run(), $worker->getOutput().$worker->getErrorOutput());
        $this->assertFileExists($this->appPath.'/storage/drain.started');
        $this->assertFileDoesNotExist($this->appPath.'/storage/drain');
    }

    public function test_workerman_queue_rejects_an_unknown_event_loop_at_startup(): void
    {
        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'] = 'invalid-loop';
        $worker = $this->artisan('queue:work', 'database', '--once');

        $this->assertSame(1, $worker->run());
        $this->assertStringContainsString('queue.connections.database.event_loop', $worker->getOutput());
    }

    public function test_workerman_queue_concurrency_requires_swoole_thread_support(): void
    {
        if (class_exists(Thread::class, false) && version_compare(phpversion('swoole'), '6.2.0', '>=')) {
            $this->markTestSkipped('This test needs PHP without Swoole thread support.');
        }

        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_CONCURRENCY'] = '2';
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'] = 'select';
        $worker = $this->artisan('queue:work', 'database', '--stop-when-empty');

        $this->assertSame(1, $worker->run());
        $this->assertStringContainsString('Swoole 6.2 or newer with thread support', $worker->getOutput());
    }

    public function test_workerman_concurrent_jobs_share_a_process_and_keep_separate_deadlines(): void
    {
        $this->requireSwooleThreads();
        $this->configureConcurrentQueue();
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));
        $this->artisan('config:cache')->mustRun();
        $this->publishConcurrentQueueProbes('slow', 'overlap', 'retry', 'ordinary');
        $worker = $this->artisan('queue:work', 'redis', '--tries=2', '--max-jobs=5', '--sleep=0', '--json')->mustRun();

        $slow = $this->readQueueProbe($worker, 'slow.failed');
        $overlap = $this->readQueueProbe($worker, 'overlap');
        $retry = $this->readQueueProbe($worker, 'retry');
        $this->assertSame(TimeoutExceededException::class, $slow['exception']);
        $this->assertSame($slow['pid'], $overlap['pid']);
        $this->assertLessThan($slow['at'], $overlap['started']);
        $this->assertGreaterThan($slow['at'], $overlap['finished']);
        $this->assertGreaterThanOrEqual($slow['at'], (int) file_get_contents($this->appPath.'/storage/retry.first-attempt'));
        $this->assertNull($overlap['previous']);
        $this->assertNull($retry['previous']);
        $this->assertSame('overlap', $overlap['state']);
        $this->assertSame('retry', $retry['state']);
        $this->assertSame('overlap', $overlap['facade']);
        $this->assertSame('overlap', $overlap['config']);
        $this->assertSame(2, $retry['attempts']);
        $this->assertFileDoesNotExist($this->appPath.'/storage/slow');
        $this->assertSame('redis', $this->readQueueProbe($worker, 'ordinary')['connection']);

        $this->publishConcurrentQueueProbes('once-first', 'once-second');
        $this->artisan('queue:work', 'redis', '--once')->mustRun();
        $this->assertFileExists($this->appPath.'/storage/once-first');
        $this->assertFileDoesNotExist($this->appPath.'/storage/once-second');
    }

    public function test_horizon_drains_concurrent_workerman_jobs(): void
    {
        $this->requireSwooleThreads();
        $this->configureConcurrentQueue();
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'] = 'swoole';
        $this->env['PROPANE_TEST_HORIZON_MAX_JOBS'] = '0';
        $this->env['CACHE_STORE'] = 'file';
        $master = $this->artisan('horizon');
        $this->publishConcurrentQueueProbes('slow', 'overlap');
        $master->start();

        try {
            $this->await($master, fn () => is_file($this->appPath.'/storage/overlap.started'));
            $this->artisan('horizon:terminate', '--wait')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
            $slow = $this->readQueueProbe($master, 'slow.failed');
            $overlap = $this->readQueueProbe($master, 'overlap');
            $this->assertSame($slow['pid'], $overlap['pid']);
            $this->assertLessThan($slow['at'], $overlap['started']);
        } finally {
            if ($master->isRunning()) {
                $this->artisan('horizon:terminate')->run();
                $master->stop(5);
            }
        }
    }

    protected function requireSwooleThreads(): void
    {
        if (! class_exists(Thread::class, false) || version_compare(phpversion('swoole'), '6.2.0', '<')) {
            $this->markTestSkipped('Use PHP with Zend Thread Safety and Swoole with thread support.');
        }
    }

    protected function configureConcurrentQueue(): void
    {
        if (! isset($this->env['REDIS_PORT'])) {
            $this->markTestSkipped('Set PROPANE_TEST_REDIS_PORT and enable phpredis to test concurrent Redis jobs.');
        }

        $this->env['QUEUE_CONNECTION'] = 'redis';
        $this->env['PROPANE_TEST_REDIS_RUNNER'] = 'workerman';
        $this->env['REDIS_PREFIX'] = basename($this->appPath).':';
        $this->env['PROPANE_TEST_WORKERMAN_QUEUE_CONCURRENCY'] = '2';
        $this->env['CACHE_STORE'] = 'array';
    }

    protected function publishConcurrentQueueProbes(string ...$names): void
    {
        $publish = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            foreach (array_slice($argv, 1) as $name) {
                $path = $app->storagePath($name);
                $job = $name === 'ordinary'
                    ? new Webong\Propane\Tests\Fixtures\QueueProbeJob($name, $path)
                    : new Webong\Propane\Tests\Fixtures\ConcurrentQueueProbeJob($name, $path, $name === 'slow' ? 3 : 10, $name === 'slow');
                $app['queue']->push($job);
            }
            PHP;
        (new Process([PHP_BINARY, '-r', $publish, ...$names], $this->appPath, $this->env))->mustRun();
    }

    public function test_workerman_redis_wakes_laravel_workers_without_changing_dispatch(): void
    {
        if (! isset($this->env['REDIS_PORT'])) {
            $this->markTestSkipped('Set PROPANE_TEST_REDIS_PORT and enable phpredis to test Workerman Redis notifications.');
        }

        $this->env['PROPANE_TEST_REDIS_RUNNER'] = 'workerman';
        $this->env['REDIS_PREFIX'] = basename($this->appPath).':';
        $this->env['REDIS_DB'] = '2';
        $this->env['CACHE_STORE'] = 'array';
        $redis = new \Redis;
        $redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int) $this->env['REDIS_PORT']);
        $redis->select(2);
        $key = $this->env['REDIS_PREFIX'].WorkermanRedisClient::QUEUE_WAITING.'propane:queues:mail';
        $this->artisan('config:cache')->mustRun();

        $publish = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $app['queue']->connection('redis')->push(
                new Webong\Propane\Tests\Fixtures\QueueProbeJob($argv[1], storage_path($argv[1])),
                queue: 'mail',
            );
            PHP;
        (new Process([PHP_BINARY, '-r', $publish, 'retry'], $this->appPath, $this->env))->mustRun();
        $notification = json_decode($redis->lIndex($key, 0), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('propane:queues:mail', $notification['queue']);
        $this->assertNull($notification['data']);
        $redis->del($key);

        $worker = $this->artisan('queue:work', 'redis', '--queue=default,mail', '--sleep=8', '--tries=2', '--max-jobs=3');
        $worker->start();

        try {
            $retry = $this->readQueueProbe($worker, 'retry');
            $this->assertSame(2, $retry['attempts']);
            $this->assertSame('redis', $retry['connection']);
            $this->await($worker, fn () => array_filter(
                $redis->client('list'),
                static fn ($client) => (int) $client['db'] === 2 && $client['cmd'] === 'brpop',
            ));

            $published = hrtime(true);
            (new Process([PHP_BINARY, '-r', $publish, 'ordinary'], $this->appPath, $this->env))->mustRun();
            $job = $this->readQueueProbe($worker, 'ordinary');
            $this->assertLessThan(5, (hrtime(true) - $published) / 1e9);
            $this->assertSame('mail', $job['queue']);
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(5, SIGTERM);
            }

            $redis->del($key, $this->env['REDIS_PREFIX'].'queues:mail:notify');
        }
    }

    public function test_queue_work_explains_why_redis_needs_a_laravel_worker(): void
    {
        $this->env['PROPANE_TEST_RR_DRIVER'] = 'redis';
        $worker = $this->artisan('queue:work');

        $this->assertSame(1, $worker->run());
        $this->assertStringContainsString('RoadRunner has no Redis Jobs driver.', $worker->getOutput());
    }
}
