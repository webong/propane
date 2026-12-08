<?php

namespace Webong\Propane\Tests;

use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker as LaravelWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RoadRunner\Jobs\DTO\V1\PushRequest;
use Spiral\Goridge\Exception\GoridgeException;
use Spiral\Goridge\RPC\RPC;
use Spiral\Goridge\RPC\RPCInterface;
use Spiral\RoadRunner\Jobs\Exception\JobsException;
use Spiral\RoadRunner\Jobs\Jobs;
use Swoole\Thread;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerQueue;
use Workerman\RedisQueue\Client as WorkermanRedisClient;

final class RuntimeTest extends TestCase
{
    private string $appPath;

    private array $env = [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'true',
        'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'OCTANE_SERVER' => 'workerman',
        'SESSION_DRIVER' => 'array',
    ];

    protected function setUp(): void
    {
        $this->appPath = sys_get_temp_dir().'/propane-test-'.bin2hex(random_bytes(8));
        $files = new Filesystem;
        $files->copyDirectory(__DIR__.'/Fixtures/app', $this->appPath);
        $files->ensureDirectoryExists($this->appPath.'/bootstrap/cache');
        $files->ensureDirectoryExists($this->appPath.'/storage/framework/views');
        $files->ensureDirectoryExists($this->appPath.'/storage/logs');
        $files->ensureDirectoryExists($this->appPath.'/public');
        symlink(dirname(__DIR__).'/vendor', $this->appPath.'/vendor');

        if (($redisPort = getenv('PROPANE_TEST_REDIS_PORT')) !== false && extension_loaded('redis')) {
            $this->env['REDIS_PORT'] = $redisPort;
            $this->env['HORIZON_PREFIX'] = basename($this->appPath).':horizon:';
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->appPath)) {
            unlink($this->appPath.'/vendor');
            (new Filesystem)->deleteDirectory($this->appPath);
        }
    }

    public static function workermanEventLoops(): array
    {
        return [
            'default' => [null, null],
            'auto' => ['auto', null],
            'select' => ['select', 'Select'],
            'event' => ['event', 'Event'],
            'ev' => ['ev', 'Ev'],
            ...self::workermanCoroutineEventLoops(),
        ];
    }

    public static function workermanCoroutineEventLoops(): array
    {
        return [
            'fiber' => ['fiber', 'Fiber'],
            'swoole' => ['swoole', 'Swoole'],
            'swow' => ['swow', 'Swow'],
        ];
    }

    #[DataProvider('workermanEventLoops')]
    public function test_workerman_handles_requests_and_recycles_through_octane_commands(?string $loop, ?string $class): void
    {
        if ($loop !== null) {
            $this->requireWorkermanEventLoop($loop);
            $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = $loop;
            $this->artisan('config:cache')->mustRun();
        }

        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1', '--max-requests=3');
        $master->start();

        try {
            $first = $this->await($master, fn () => $this->request($port, 'first'));
            $this->assertSame('first', $first['value']);
            if ($class !== null) {
                $this->assertSame('Workerman\\Events\\'.$class, $first['event_loop']);
            }
            $this->artisan('octane:status')->mustRun();
            $duplicate = $this->artisan('octane:start', '--port='.$port, '--workers=1');
            $this->assertSame(1, $duplicate->run());
            $this->assertStringContainsString('already running', $duplicate->getOutput());

            $second = $this->request($port, 'second');
            $this->assertSame($first['pid'], $second['pid']);
            $this->assertNull($second['previous']);
            $this->assertSame('second', $second['value']);
            $this->assertSame($first['pid'], $this->request($port, 'third')['pid']);

            $recycled = $this->await($master, function () use ($port, $first) {
                $response = $this->request($port, 'recycled');

                return isset($response['pid']) && $response['pid'] !== $first['pid'] ? $response : null;
            });

            $this->artisan('octane:reload')->mustRun();
            $this->await($master, function () use ($port, $recycled) {
                $response = $this->request($port, 'reloaded');

                return isset($response['pid']) && $response['pid'] !== $recycled['pid'] ? $response : null;
            });

            $this->artisan('octane:stop')->mustRun();
            $this->assertSame(0, $master->wait());
            $this->assertSame(1, $this->artisan('octane:status')->run());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(3);
            }
        }
    }

    public function test_workerman_rejects_an_unknown_event_loop_at_startup(): void
    {
        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = 'unknown';
        $server = $this->artisan('octane:start', '--port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('octane.workerman.event_loop', $server->getOutput());
    }

    public function test_workerman_runs_config_cached_timers_once_per_http_worker(): void
    {
        $this->env['PROPANE_TEST_WORKERMAN_TIMERS'] = '1';
        $this->artisan('config:cache')->mustRun();
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=2', '--task-workers=1');
        $master->start();

        try {
            $timers = $this->await($master, function () {
                $files = glob($this->appPath.'/storage/timer-*');

                return count($files) === 2 && collect($files)->every(
                    static fn (string $file) => substr_count(file_get_contents($file), "tick\n") >= 2
                ) ? $files : null;
            });
            $this->assertCount(2, $timers);
            $this->assertContains($this->appPath.'/storage/timer-'.$this->request($port, 'ready')['pid'], $timers);

            $this->artisan('octane:reload')->mustRun();
            $this->await($master, fn () => count(glob($this->appPath.'/storage/timer-*')) === 4);
            $this->assertNotContains($this->appPath.'/storage/timer-'.$this->request($port, 'reloaded')['pid'], $timers);
            $this->artisan('octane:stop')->mustRun();
            $this->assertSame(0, $master->wait());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(5);
            }
        }
    }

    #[DataProvider('workermanCoroutineEventLoops')]
    public function test_workerman_skips_timer_ticks_while_a_request_is_yielding(string $loop, string $class): void
    {
        $this->requireWorkermanEventLoop($loop);
        $this->env['PROPANE_TEST_WORKERMAN_TIMERS'] = '1';
        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = $loop;
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master->start();
        $held = null;

        try {
            $probe = $this->await($master, fn () => $this->request($port, 'ready'));
            $this->assertSame('Workerman\\Events\\'.$class, $probe['event_loop']);
            $ticks = $this->appPath.'/storage/timer-'.$probe['pid'];
            $this->await($master, static fn () => is_file($ticks));

            $held = $this->sendProbe($port, 'held', hold: true);
            $this->await($master, fn () => is_file($this->appPath.'/storage/probe.waiting'));
            $before = file_get_contents($ticks);
            usleep(125_000);
            $this->assertSame($before, file_get_contents($ticks));

            touch($this->appPath.'/storage/probe.release');
            $this->assertSame('held', $this->readProbe($held)['value']);
            $this->await($master, static fn () => file_get_contents($ticks) !== $before);
        } finally {
            touch($this->appPath.'/storage/probe.release');
            if (is_resource($held)) {
                fclose($held);
            }
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(5);
            }
        }
    }

    public static function workermanTaskEventLoops(): array
    {
        return ['select' => ['select', 'Select'], ...self::workermanCoroutineEventLoops()];
    }

    #[DataProvider('workermanTaskEventLoops')]
    public function test_workerman_dispatches_octane_tasks_in_warm_isolated_processes(string $loop, string $class): void
    {
        $this->requireWorkermanEventLoop($loop);
        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = $loop;
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1', '--task-workers=2', '--max-requests=30');
        $taskRequest = fn (string $operation, string $value = '') => $this->request($port, $value, '/tasks/'.$operation, timeout: 4);
        $master->start();

        try {
            $probe = $this->await($master, fn () => $this->request($port, 'task-pool'));
            $this->assertSame('Workerman\\Events\\'.$class, $probe['event_loop']);
            $first = $this->await($master, fn () => $taskRequest('pair', 'one'));
            $second = $taskRequest('pair', 'two');
            $this->assertSame('http-request', $second['scope']);
            $workers = array_column($first['results'], 0);
            $this->assertCount(2, array_unique($workers));
            $this->assertNotContains($first['pid'], $workers);
            $this->assertEqualsCanonicalizing($workers, array_column($second['results'], 0));
            foreach ($second['results'] as [$pid, $previous, $received]) {
                $this->assertNull($previous);
                $this->assertTrue($received);
            }

            $this->assertSame([3 => null, 'false' => false], $taskRequest('values')['results']);
            $this->assertSame([250_000, str_repeat('x', 256_000)], $taskRequest('large', str_repeat('z', 250_000))['results']);
            $this->assertSame(['error' => 'LogicException', 'message' => 'task failed'], $taskRequest('error'));
            $this->assertSame(['timeout' => true], $taskRequest('timeout'));
            $timedOutPid = (int) file_get_contents($this->appPath.'/storage/timed-out-task');
            $this->assertContains($timedOutPid, $workers);
            $this->await($master, static fn () => ! posix_kill($timedOutPid, 0));

            $replacement = $this->await($master, static function () use ($taskRequest) {
                $response = $taskRequest('pair', bin2hex(random_bytes(4)));

                return isset($response['results']) && is_array($response['results']['first'])
                    && is_array($response['results']['second']) ? $response : null;
            });
            $this->assertNotContains($timedOutPid, array_column($replacement['results'], 0));
            $this->assertSame([3 => null, 'false' => false], $taskRequest('values')['results']);
            $this->assertSame(['slow' => false, 'fast' => 42], $taskRequest('partial')['results']);
            $this->assertSame(['dispatched' => true], $taskRequest('dispatch'));
            $this->await($master, fn () => is_file($this->appPath.'/storage/dispatched-task'));

            $this->artisan('octane:stop')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(5);
            }
        }
    }

    public function test_workerman_reports_a_missing_event_loop_extension(): void
    {
        if (extension_loaded('ev')) {
            $this->markTestSkipped('This test needs the PHP ev extension to be absent.');
        }

        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = 'ev';
        $server = $this->artisan('octane:start', '--port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('requires the PHP ev extension', $server->getOutput());
    }

    #[DataProvider('workermanCoroutineEventLoops')]
    public function test_workerman_serializes_yielding_octane_requests(string $loop, string $class): void
    {
        $this->requireWorkermanEventLoop($loop);
        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = $loop;
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master->start();
        $first = $second = null;

        try {
            $this->await($master, fn () => $this->request($port, 'ready'));
            $first = $this->sendProbe($port, 'first', hold: true);
            $this->await($master, fn () => is_file($this->appPath.'/storage/probe.waiting'));
            $second = $this->sendProbe($port, 'second');
            $read = [$second];
            $write = $except = null;
            $this->assertSame(0, stream_select($read, $write, $except, 0, 200_000));
            touch($this->appPath.'/storage/probe.release');

            $held = $this->readProbe($first);
            $next = $this->readProbe($second);
            $this->assertSame('Workerman\\Events\\'.$class, $held['event_loop']);
            $this->assertSame('first', $held['value']);
            $this->assertSame('second', $next['value']);
            $this->assertNull($next['previous']);
            $this->assertSame($held['pid'], $next['pid']);
        } finally {
            touch($this->appPath.'/storage/probe.release');
            foreach ([$first, $second] as $socket) {
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(3);
            }
        }
    }

    private function requireWorkermanEventLoop(string $loop): void
    {
        if ($loop === 'fiber' && ! class_exists(EventLoop::class)) {
            $this->markTestSkipped('Install revolt/event-loop to test the Workerman fiber event loop.');
        }
        if (in_array($loop, ['event', 'ev', 'swoole', 'swow'], true) && ! extension_loaded($loop)) {
            $this->markTestSkipped("Load the PHP $loop extension to test its Workerman event loop.");
        }
    }

    private function sendProbe(int $port, string $value, bool $hold = false, string $path = '/probe')
    {
        $socket = stream_socket_client("tcp://127.0.0.1:$port");
        $this->assertIsResource($socket);
        stream_set_timeout($socket, 5);
        $query = http_build_query(['value' => $value, 'hold' => $hold]);
        fwrite($socket, "GET $path?$query HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        return $socket;
    }

    private function readProbe($socket): array
    {
        $response = stream_get_contents($socket);
        $this->assertIsString($response);
        $this->assertStringStartsWith('HTTP/1.1 200 ', $response, $response);

        return json_decode(explode("\r\n\r\n", $response, 2)[1], true, flags: JSON_THROW_ON_ERROR);
    }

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

    private function readQueueProbe(Process $master, string $probe): array
    {
        $body = $this->await($master, fn () => @file_get_contents($this->appPath.'/storage/'.$probe));

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_selected_scheduled_commands_run_on_workerman(): void
    {
        $this->env['QUEUE_CONNECTION'] = 'roadrunner';
        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['DB_CONNECTION'] = 'sqlite';
        $this->env['DB_DATABASE'] = $this->appPath.'/queue.sqlite';
        $this->env['CACHE_STORE'] = 'array';
        touch($this->env['DB_DATABASE']);
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/routes');
        file_put_contents($this->appPath.'/routes/console.php', <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Artisan;
            use Illuminate\Support\Facades\Schedule;
            use Workerman\Worker;

            Artisan::command('propane:test-scheduled {probe} {--label=} {--fail}', function (string $probe): int {
                file_put_contents(storage_path($probe), json_encode([
                    'event_loop' => class_exists(Worker::class, false) ? Worker::$eventLoopClass : null,
                    'label' => $this->option('label'),
                    'interactive' => $this->input->isInteractive(),
                ], JSON_THROW_ON_ERROR));
                $this->line("Executed $probe");

                return $this->option('fail') ? 9 : 0;
            });

            Schedule::command('propane:test-scheduled', ['native'])->everyMinute();
            Schedule::command('propane:test-scheduled', ['queued', '--label' => "Today's report"])
                ->everyMinute()->runner('workerman')->name('queued-command')->onOneServer();
            Schedule::command('propane:test-scheduled', ['failure', '--fail'])
                ->runner('workerman', connection: 'database', queue: 'commands')->everyMinute()->name('failing-command');
            PHP);

        $this->artisan('make:queue-table')->mustRun();
        $this->artisan('migrate', '--force')->mustRun();
        $this->artisan('config:cache')->mustRun();
        $scheduler = $this->artisan('schedule:run')->mustRun();
        $this->assertFileExists($this->appPath.'/storage/native', $scheduler->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/queued');
        $this->assertFileDoesNotExist($this->appPath.'/storage/failure');

        $worker = $this->artisan('queue:work', 'database', '--queue=default,commands', '--max-jobs=2', '--tries=1', '--sleep=0', '--json')->mustRun();
        $this->assertSame([
            'event_loop' => 'Workerman\\Events\\Select',
            'label' => "Today's report",
            'interactive' => false,
        ], $this->readQueueProbe($worker, 'queued'));
        $this->assertSame('Workerman\\Events\\Select', $this->readQueueProbe($worker, 'failure')['event_loop']);
        $this->assertStringContainsString('"status":"success"', $worker->getOutput());
        $this->assertStringContainsString('"status":"failed"', $worker->getOutput());
        $this->assertStringContainsString('exited with code 9', $worker->getOutput().$worker->getErrorOutput());
        $this->assertStringContainsString('Executed queued', $worker->getErrorOutput());
    }

    #[DataProvider('roadRunnerLifecycles')]
    public function test_selected_scheduled_commands_run_as_roadrunner_jobs(string $lifecycle): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['QUEUE_CONNECTION'] = 'roadrunner';
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->env['PROPANE_TEST_RR_LIFECYCLE'] = $lifecycle;
        $this->env['CACHE_STORE'] = 'array';
        $optionalProviders = ['laravel/horizon'];
        if ($lifecycle === 'native') {
            array_push($optionalProviders, 'laravel/octane', 'roadrunner-php/laravel-bridge');
        }
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => $optionalProviders]],
        ], JSON_THROW_ON_ERROR));
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/routes');
        file_put_contents($this->appPath.'/routes/console.php', <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Artisan;
            use Illuminate\Support\Facades\Schedule;

            Artisan::command('propane:test-scheduled {probe} {--label=} {--fail}', function (string $probe): int {
                file_put_contents(storage_path($probe), json_encode([
                    'connection' => getenv('PROPANE_ROADRUNNER_QUEUE_CONNECTION'),
                    'label' => $this->option('label'),
                    'octane' => app()->bound('propane.test.octane-task'),
                ], JSON_THROW_ON_ERROR));

                return $this->option('fail') ? 9 : 0;
            });

            Schedule::command('propane:test-scheduled', ['queued', '--label' => "Today's report"])
                ->everyMinute()->runner('roadrunner');
            Schedule::command('propane:test-scheduled', ['failure', '--fail'])
                ->runner('roadrunner', connection: 'roadrunner', queue: 'commands')->everyMinute();
            PHP);

        $this->artisan('config:cache')->mustRun();
        $worker = $this->artisan('queue:work', 'roadrunner', '--queue=default,commands', '--max-jobs=2', '--tries=1', '--sleep=0', '--json');
        $worker->start();

        try {
            $this->await($worker, fn () => $this->roadRunnerReady());
            $scheduler = $this->artisan('schedule:run')->mustRun();
            $this->assertStringNotContainsString('FAIL', $scheduler->getOutput());
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
            $this->assertSame([
                'connection' => 'roadrunner',
                'label' => "Today's report",
                'octane' => $lifecycle === 'octane',
            ], $this->readQueueProbe($worker, 'queued'));
            $this->assertSame('roadrunner', $this->readQueueProbe($worker, 'failure')['connection']);
            $this->assertStringContainsString('"status":"success"', $worker->getOutput());
            $this->assertStringContainsString('"status":"failed"', $worker->getOutput());
            $this->assertStringContainsString('exited with code 9', $worker->getOutput().$worker->getErrorOutput());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(5);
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

    private function requireSwooleThreads(): void
    {
        if (! class_exists(Thread::class, false) || version_compare(phpversion('swoole'), '6.2.0', '<')) {
            $this->markTestSkipped('Use PHP with Zend Thread Safety and Swoole with thread support.');
        }
    }

    private function configureConcurrentQueue(): void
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

    private function publishConcurrentQueueProbes(string ...$names): void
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

    public function test_native_horizon_pages_track_workerman_database_jobs(): void
    {
        if (! isset($this->env['REDIS_PORT'])) {
            $this->markTestSkipped('Set PROPANE_TEST_REDIS_PORT to exercise Horizon’s Redis repositories.');
        }

        $this->env['QUEUE_CONNECTION'] = 'database';
        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['PROPANE_TEST_FAILED_JOBS'] = 'database-uuids';
        $this->env['PROPANE_TEST_HORIZON_PATH'] = 'operations/queues';
        $this->env['PROPANE_TEST_HORIZON_DOMAIN'] = '127.0.0.1';
        $this->env['DB_CONNECTION'] = 'sqlite';
        $this->env['DB_DATABASE'] = $this->appPath.'/queue.sqlite';
        $this->env['CACHE_STORE'] = 'array';
        touch($this->env['DB_DATABASE']);

        $this->artisan('make:queue-table')->mustRun();
        $this->artisan('make:queue-failed-table')->mustRun();
        $this->artisan('migrate', '--force')->mustRun();
        $this->artisan('config:cache')->mustRun();
        $this->artisan('route:cache')->mustRun();

        $port = $this->freePort();
        $http = $this->artisan('serve', '--host=127.0.0.1', '--port='.$port);
        $worker = $this->artisan('queue:work', 'database', '--queue=mail', '--tries=1', '--max-jobs=2');
        $http->start();

        try {
            [$home, $headers] = $this->await($http, fn () => $this->horizonRequest($port, 'dashboard'));
            $this->assertStringContainsString('200 OK', $headers[0]);
            $this->assertStringContainsString('<router-view></router-view>', $home);
            $this->assertStringNotContainsString('panel=propane-queues', $home);

            [, $headers] = $this->horizonRequest($port, 'api/jobs/pending', authorized: false);
            $this->assertStringContainsString('403 Forbidden', $headers[0]);

            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/drain'));
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/retry'));
            $pending = $this->horizonJson($port, 'jobs/pending');
            $this->assertSame(2, $pending['total']);
            $this->assertSame(['database', 'database'], array_column($pending['jobs'], 'connection'));
            $this->assertSame(['mail', 'mail'], array_column($pending['jobs'], 'queue'));

            $worker->start();
            $this->await($worker, fn () => is_file($this->appPath.'/storage/drain.started'));
            $stats = $this->horizonJson($port, 'stats');
            $this->assertSame('running', $stats['status']);
            $this->assertSame(1, $stats['processes']);
            $master = array_values($this->horizonJson($port, 'masters'))[0];
            $this->assertStringStartsWith('Workerman ', $master['name']);
            $this->assertSame('mail', $master['supervisors'][0]['options']['queue']);
            $workload = array_column($this->horizonJson($port, 'workload'), null, 'name')['database:default,mail'];
            $this->assertSame(1, $workload['length']);
            $this->assertSame(1, $workload['processes']);

            touch($this->appPath.'/storage/drain.release');
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
            $this->assertSame(0, $this->horizonJson($port, 'jobs/pending')['total']);
            $completed = $this->horizonJson($port, 'jobs/completed');
            $this->assertSame(1, $completed['total']);
            $this->assertSame('completed', $completed['jobs'][0]['status']);
            $failed = $this->horizonJson($port, 'jobs/failed');
            $this->assertSame(1, $failed['total']);
            $this->assertSame('failed', $failed['jobs'][0]['status']);
            $this->assertStringContainsString('Retry the queue probe.', $failed['jobs'][0]['exception']);
            $this->assertSame('inactive', $this->horizonJson($port, 'stats')['status']);

            $this->artisan('horizon:snapshot')->mustRun();
            $metrics = $this->horizonJson($port, 'metrics/queues/mail');
            $this->assertSame(1, $metrics[0]['throughput']);

            $failedId = $failed['jobs'][0]['id'];
            $this->retryHorizonJob($failedId);
            $workload = array_column($this->horizonJson($port, 'workload'), null, 'name')['database:default,mail'];
            $this->assertSame(1, $workload['length']);
            $this->artisan('queue:work', 'database', '--queue=mail', '--tries=1', '--once')->mustRun();
            $retried = $this->horizonJson($port, 'jobs/failed/'.$failedId);
            $this->assertSame('failed', $retried['retried_by'][0]['status']);
        } finally {
            touch($this->appPath.'/storage/drain.release');
            $worker->stop(5);
            $http->stop(5);
        }
    }

    public function test_frankenphp_rejects_invalid_generated_configuration(): void
    {
        $this->env['PROPANE_TEST_FRANKENPHP_CONFIG'] = json_encode(['max_wait_time' => "2s\nmetrics"], JSON_THROW_ON_ERROR);
        $server = $this->artisan('octane:start', '--server=frankenphp', '--port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('octane.frankenphp.max_wait_time', $server->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/framework/propane/frankenphp/Caddyfile');
    }

    public function test_workerman_rejects_roadrunner_start_options(): void
    {
        $server = $this->artisan('octane:start', '--server=workerman', '--rpc-port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('The --rpc-port option is unavailable', $server->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/framework/propane/workerman.json');
    }

    public function test_frankenphp_runs_generated_pools_through_octane_commands(): void
    {
        $this->configureFrankenPhpBinary();
        file_put_contents($this->appPath.'/public/example.txt', "static\n");
        $this->env['OCTANE_SERVER'] = 'frankenphp';
        $this->env['PROPANE_TEST_FRANKENPHP_CONFIG'] = json_encode([
            'num_threads' => 1,
            'max_threads' => 4,
            'max_wait_time' => '4s',
            'metrics' => true,
            'wait_metrics' => true,
            'pools' => [
                'reports' => ['paths' => ['/probe/reports', '/probe/reports/*'], 'workers' => 1, 'max_threads' => 1],
            ],
        ], JSON_THROW_ON_ERROR);

        $port = $this->freePort();
        $adminPort = $this->freePort();
        $this->artisan('config:cache')->mustRun();
        $server = $this->artisan('octane:start', '--port='.$port, '--admin-port='.$adminPort, '--workers=1');
        $server->start();
        $held = $waiting = null;

        try {
            $this->await($server, fn () => $this->request($port, 'ready'));
            $config = $this->appPath.'/storage/framework/propane/frankenphp/Caddyfile';
            $this->assertFileExists($config);
            $this->assertSame(0600, fileperms($config) & 0777);
            $this->assertStringContainsString('max_threads 4', file_get_contents($config));
            $this->assertSame("static\n", file_get_contents("http://127.0.0.1:$port/example.txt"));

            $held = $this->sendProbe($port, 'held', hold: true, path: '/probe/reports');
            $this->await($server, fn () => is_file($this->appPath.'/storage/probe.waiting'));
            $waiting = $this->sendProbe($port, 'waiting', path: '/probe/reports');

            $status = $this->artisan('octane:status')->mustRun()->getOutput();
            $this->assertMatchesRegularExpression('/reports\s+\|\s+1\/1\s+\|\s+1\s+\|\s+1\s+\|/', $status);
            $this->assertSame('fast', $this->request($port, 'fast')['value'] ?? null);
            usleep(125_000);
            touch($this->appPath.'/storage/probe.release');
            $this->assertSame('held', $this->readProbe($held)['value']);
            $this->assertSame('waiting', $this->readProbe($waiting)['value']);
            $status = $this->artisan('octane:status')->mustRun()->getOutput();
            $this->assertMatchesRegularExpression('/reports\s+\|.*\|\s+\d+\.\d+ ms\s+\|\s+(\d{3,}) ms\s+\|/', $status);

            $this->artisan('octane:reload')->mustRun();
            $this->await($server, fn () => $this->request($port, 'reloaded'));
            $this->artisan('octane:stop')->mustRun();
            $this->assertSame(0, $server->wait(), $server->getOutput().$server->getErrorOutput());
        } finally {
            touch($this->appPath.'/storage/probe.release');
            foreach ([$held, $waiting] as $socket) {
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }
            if ($server->isRunning()) {
                $this->artisan('octane:stop')->run();
                $server->stop(5);
            }
        }
    }

    public function test_frankenphp_uses_an_explicit_caddyfile(): void
    {
        $this->configureFrankenPhpBinary();
        $this->env['OCTANE_SERVER'] = 'frankenphp';
        $this->env['PROPANE_TEST_FRANKENPHP_CONFIG'] = json_encode(['max_wait_time' => 'invalid'], JSON_THROW_ON_ERROR);
        $config = $this->appPath.'/Caddyfile';
        copy(dirname(__DIR__).'/vendor/laravel/octane/src/Commands/stubs/Caddyfile', $config);
        $port = $this->freePort();
        $server = $this->artisan('octane:start', '--port='.$port, '--admin-port='.$this->freePort(), '--workers=1', '--caddyfile='.$config);
        $server->start();

        try {
            $response = $this->await($server, fn () => $this->request($port, 'custom'));
            $this->assertSame('custom', $response['value']);
            $this->assertFileDoesNotExist($this->appPath.'/storage/framework/propane/frankenphp/Caddyfile');
        } finally {
            if ($server->isRunning()) {
                $this->artisan('octane:stop')->run();
                $server->stop(5);
            }
        }
    }

    private function configureFrankenPhpBinary(): void
    {
        $binary = getenv('PROPANE_TEST_FRANKENPHP');
        if (! $binary || ! is_executable($binary)) {
            $this->markTestSkipped('Set PROPANE_TEST_FRANKENPHP to a FrankenPHP executable.');
        }

        symlink($binary, $this->appPath.'/frankenphp');
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));
    }

    public function test_roadrunner_serves_http_with_yaml_generated_from_octane_config(): void
    {
        $this->configureRoadRunnerBinary();
        $port = $this->freePort();
        $this->env['PROPANE_TEST_HTTP_PORT'] = (string) $port;
        $this->env['PROPANE_TEST_RR_HTTP_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $rpcPort = $this->freePort();
        $master = $this->artisan('octane:start', '--server=roadrunner', '--workers=1', '--rpc-port='.$rpcPort);
        $master->start();

        try {
            $first = $this->await($master, fn () => $this->request($port, 'first'));
            $this->assertSame('first', $first['value']);
            $yaml = $this->generatedConfig('http');
            $this->assertSame("127.0.0.1:$port", $yaml['http']['address']);
            $this->assertSame(1, $yaml['http']['pool']['num_workers']);
            $this->assertSame(30, $yaml['http']['pool']['max_jobs']);
            $this->assertSame('15s', $yaml['http']['pool']['supervisor']['exec_ttl']);
            $this->assertSame('5s', $yaml['http']['pool']['allocate_timeout']);
            $this->assertSame([], $yaml['http']['middleware']);
            $this->assertSame('tcp://127.0.0.1:'.$rpcPort, $yaml['rpc']['listen']);
            $this->assertArrayNotHasKey('jobs', $yaml);
            $this->assertArrayNotHasKey('kv', $yaml);

            $duplicate = $this->artisan('octane:start', '--server=roadrunner', '--port='.$this->freePort());
            $this->assertSame(1, $duplicate->run());
            $this->assertStringContainsString('already running', $duplicate->getOutput());
            $this->assertSame($yaml, $this->generatedConfig('http'));

            $second = $this->request($port, 'second');
            $this->assertSame($first['pid'], $second['pid']);
            $this->assertNull($second['previous']);

            $this->artisan('octane:status', '--server=roadrunner')->mustRun();
            $this->artisan('octane:reload', '--server=roadrunner')->mustRun();
            $this->await($master, function () use ($port, $first) {
                $response = $this->request($port, 'reloaded');

                return isset($response['pid']) && $response['pid'] !== $first['pid'] ? $response : null;
            });
            $this->artisan('octane:stop', '--server=roadrunner')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop', '--server=roadrunner')->run();
                $master->stop(5);
            }
        }
    }

    public function test_roadrunner_dispatches_octane_tasks_in_a_separate_pool(): void
    {
        $this->configureRoadRunnerBinary();
        $port = $this->freePort();
        $this->env['OCTANE_SERVER'] = 'roadrunner';
        $this->env['PROPANE_TEST_RR_CACHE'] = 'roadrunner';
        $this->env['PROPANE_TEST_RR_HTTP_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1', '--task-workers=2');
        $master->start();
        $taskRequest = fn (string $operation, string $value = '') => $this->request($port, $value, '/tasks/'.$operation, timeout: 4);

        try {
            $this->await($master, fn () => $this->request($port, 'ready'));
            $pair = $taskRequest('pair', 'rr');
            $this->assertSame('http-request', $pair['scope']);
            $workers = array_column($pair['results'], 0);
            $this->assertCount(2, array_unique($workers));
            $this->assertNotContains($pair['pid'], $workers);
            $this->assertSame([3 => null, 'false' => false], $taskRequest('values')['results']);
            $this->assertSame(null, $this->request($port, 'shared', '/cache')['previous']);
            $this->assertSame(['shared'], $taskRequest('cache')['results']);
            $this->assertSame(['timeout' => true], $taskRequest('timeout'));
            $timedOutPid = (int) file_get_contents($this->appPath.'/storage/timed-out-task');
            $this->await($master, static fn () => ! posix_kill($timedOutPid, 0));
            $this->await($master, static function () use ($taskRequest) {
                $response = $taskRequest('pair', bin2hex(random_bytes(4)));

                return isset($response['results']) && is_array($response['results']['first'])
                    && is_array($response['results']['second']) ? $response : null;
            });
            $this->assertSame(['slow' => false, 'fast' => 42], $taskRequest('partial')['results']);

            $this->assertSame(['dispatched' => true], $taskRequest('dispatch'));
            $this->await($master, fn () => is_file($this->appPath.'/storage/dispatched-task'));
            $this->artisan('octane:reload')->mustRun();
            $fresh = $taskRequest('pair', 'rr-reloaded');
            $this->assertCount(2, array_unique(array_column($fresh['results'], 0)));
            $this->assertSame([], array_intersect($workers, array_column($fresh['results'], 0)));
            $this->artisan('octane:stop')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
            foreach (array_column($fresh['results'], 0) as $pid) {
                $this->assertFalse(posix_kill($pid, 0));
            }
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(5);
            }
        }
    }

    public function test_roadrunner_uses_octane_for_an_explicit_configuration(): void
    {
        $this->configureRoadRunnerBinary();
        symlink($this->env['PROPANE_TEST_RR_BINARY'], $this->appPath.'/rr');
        $port = $this->freePort();
        $config = $this->appPath.'/custom.yaml';
        file_put_contents($config, "version: '3'\nhttp:\n  address: 127.0.0.1:$port\n");
        $server = $this->artisan(
            'octane:start', '--server=roadrunner', '--port='.$port, '--workers=1',
            '--rpc-port='.$this->freePort(), '--rr-config='.$config,
        );
        $server->start();

        try {
            $this->assertSame('native', $this->await($server, fn () => $this->request($port, 'native'))['value']);
            $this->assertFileDoesNotExist($this->roadRunnerConfigPath('http'));
            $this->artisan('octane:status', '--server=roadrunner')->mustRun();
            $this->artisan('octane:stop', '--server=roadrunner')->mustRun();
            $this->assertSame(0, $server->wait(), $server->getOutput().$server->getErrorOutput());
        } finally {
            if ($server->isRunning()) {
                $this->artisan('octane:stop', '--server=roadrunner')->run();
                $server->stop(5);
            }
        }
    }

    public function test_roadrunner_generates_kv_for_the_laravel_cache_store(): void
    {
        $this->configureRoadRunnerBinary();
        $port = $this->freePort();
        $this->env['PROPANE_TEST_RR_CACHE'] = 'roadrunner';
        $master = $this->artisan(
            'octane:start', '--server=roadrunner', '--port='.$port, '--workers=1',
            '--rpc-port='.$this->freePort(), '--max-requests=1',
        );
        $master->start();

        try {
            $first = $this->await($master, fn () => $this->request($port, 'shared-value', '/cache'));
            $this->assertNull($first['previous']);
            $second = $this->await($master, fn () => $this->request($port, 'second-value', '/cache'));
            $this->assertNotSame($first['pid'], $second['pid']);
            $this->assertSame('shared-value', $second['previous']);
            $this->assertSame(['cache' => ['driver' => 'memory', 'config' => []]], $this->generatedConfig('http')['kv']);
            $this->assertStringContainsString('config: {}', file_get_contents($this->roadRunnerConfigPath('http')));

            $this->artisan('octane:stop', '--server=roadrunner')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop', '--server=roadrunner')->run();
                $master->stop(5);
            }
        }
    }

    public static function roadRunnerLifecycles(): array
    {
        return [
            'native' => ['native'],
            'octane' => ['octane'],
        ];
    }

    #[DataProvider('roadRunnerLifecycles')]
    public function test_roadrunner_processes_jobs_through_horizon_commands(string $lifecycle): void
    {
        $this->configureRoadRunnerBinary();
        $this->requireHorizonRedis();
        $this->env['QUEUE_CONNECTION'] = 'sync';
        $this->env['CACHE_STORE'] = 'file';
        $this->env['PROPANE_TEST_HORIZON_CONNECTION'] = 'roadrunner';
        $port = $this->freePort();
        $this->env['PROPANE_TEST_HTTP_PORT'] = (string) $port;
        $this->env['OCTANE_SERVER'] = 'roadrunner';
        $this->env['PROPANE_TEST_RR_LIFECYCLE'] = $lifecycle;
        $httpRpc = $this->freePort();
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->artisan('config:cache')->mustRun();
        $http = $this->artisan('octane:start', '--workers=1', '--rpc-port='.$httpRpc);
        $master = $this->artisan('horizon');
        $http->start();
        $master->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $this->awaitHorizonSupervisors($master, $port, ['roadrunner'], 'running');
            $yaml = $this->generatedConfig('jobs');
            $this->assertSame($this->env['PROPANE_TEST_RR_JOBS_RPC'], $yaml['rpc']['listen']);
            $this->assertSame(['default', 'mail'], $yaml['jobs']['consume']);
            $this->assertSame('memory', $yaml['jobs']['pipelines']['default']['driver']);
            $this->assertSame('memory', $yaml['jobs']['pipelines']['mail']['driver']);
            $this->assertSame(2, $yaml['jobs']['pool']['num_workers']);
            $this->assertArrayNotHasKey('http', $yaml);
            $this->artisan('horizon:pause')->mustRun();
            $this->awaitHorizonSupervisors($master, $port, ['roadrunner'], 'paused');
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/enqueue?connection=roadrunner'));
            $this->awaitHorizonSupervisors($master, $port, ['roadrunner'], 'paused');
            $this->assertFileDoesNotExist($this->appPath.'/storage/completed');
            $this->artisan('horizon:continue')->mustRun();
            $this->awaitHorizonSupervisors($master, $port, ['roadrunner'], 'running');
            $this->assertSame('processed', $this->await($master, fn () => @file_get_contents($this->appPath.'/storage/completed')));
            $this->assertSame(['queued' => true, 'delayed' => 1], $this->request($port, 'dispatch', '/enqueue-delayed?connection=roadrunner'));
            if (isset($this->env['REDIS_PORT'])) {
                $completed = $this->await($master, fn () => $this->horizonJson($port, 'jobs/completed')['jobs'] ?: null);
                $this->assertSame('roadrunner', $completed[0]['connection']);
                $pending = $this->horizonJson($port, 'jobs/pending');
                $this->assertSame(1, $pending['total']);
                $this->assertSame('default', $pending['jobs'][0]['queue']);
                $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/retry?connection=roadrunner'));
                $failed = $this->await($master, fn () => $this->horizonJson($port, 'jobs/failed')['jobs'] ?: null);
                $this->assertSame('roadrunner', $failed[0]['connection']);
                $this->assertSame('mail', $failed[0]['queue']);
                $stats = $this->horizonJson($port, 'stats');
                $this->assertSame('running', $stats['status']);
                $this->assertSame(2, $stats['processes']);
                $rows = $this->horizonJson($port, 'workload');
                $workload = current(array_filter($rows, static fn (array $row): bool => str_starts_with($row['name'], 'roadrunner:')));
                $this->assertSame(2, $workload['processes']);
                $this->assertContains('publish-only', array_column($workload['split_queues'], 'name'));
                $this->assertContains('default', $this->horizonJson($port, 'metrics/queues'));

                $failedId = $failed[0]['id'];
                $this->artisan('horizon:pause')->mustRun();
                $this->awaitHorizonSupervisors($master, $port, ['roadrunner'], 'paused');
                $this->retryHorizonJob($failedId);
                $retry = $this->horizonJson($port, 'jobs/failed/'.$failedId)['retried_by'][0];
                $this->assertSame('pending', $retry['status']);
                $this->assertSame('paused', $this->horizonJson($port, 'stats')['status']);
                $this->artisan('horizon:continue')->mustRun();
                $this->await($master, fn () => $this->horizonJson($port, 'jobs/failed/'.$failedId)['retried_by'][0]['status'] === 'failed');
                $retried = $this->horizonJson($port, 'jobs/failed/'.$retry['id']);
                $this->assertSame('roadrunner', $retried['connection']);
                $this->assertSame('mail', $retried['queue']);
            }
            $this->artisan('horizon:terminate')->mustRun();
            $terminate = $this->artisan('horizon:terminate', '--wait');
            $this->assertSame(0, $terminate->run(), $terminate->getOutput().$master->getOutput().$master->getErrorOutput());
            $this->assertSame(0, $master->wait());
            $this->assertSame($lifecycle === 'octane', is_file($this->appPath.'/storage/octane-task-terminated'));
            $this->assertSame(2, $this->artisan('horizon:status')->run());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('horizon:terminate')->run();
                $master->stop(5);
            }
            if ($http->isRunning()) {
                $this->artisan('octane:stop', '--server=roadrunner')->run();
                $http->wait();
            }
        }
    }

    public function test_horizon_runs_native_workerman_and_two_roadrunner_connections_together(): void
    {
        $this->configureRoadRunnerBinary();
        $this->requireHorizonRedis();
        $this->env['QUEUE_CONNECTION'] = 'sync';
        $this->env['CACHE_STORE'] = 'file';
        $this->env['REDIS_PREFIX'] = basename($this->appPath).':';
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $billingRpc = 'tcp://127.0.0.1:'.$this->freePort();
        $connections = [
            'default' => 'sync',
            'connections' => [
                'redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'mail'],
                'notifications' => [
                    'driver' => 'redis', 'runner' => 'workerman', 'connection' => 'default', 'queue' => 'notifications',
                ],
                'orders' => [
                    'driver' => 'memory', 'runner' => 'roadrunner', 'queue' => 'default',
                    'rpc' => $this->env['PROPANE_TEST_RR_JOBS_RPC'], 'binary' => $this->env['PROPANE_TEST_RR_BINARY'],
                ],
                'billing' => [
                    'driver' => 'memory', 'runner' => 'roadrunner', 'queue' => 'mail',
                    'rpc' => $billingRpc, 'binary' => $this->env['PROPANE_TEST_RR_BINARY'],
                ],
            ],
        ];
        $supervisors = [
            'native' => ['connection' => 'redis', 'queue' => ['mail']],
            'notifications' => ['connection' => 'notifications', 'queue' => ['notifications']],
            'orders-disabled' => ['connection' => 'orders', 'queue' => ['disabled'], 'max_processes' => 0],
            'orders' => ['connection' => 'orders', 'queue' => ['default'], 'max_processes' => 2],
            'orders-mail' => ['connection' => 'orders', 'queue' => ['mail'], 'maxProcesses' => 1],
            'billing' => ['connection' => 'billing', 'queue' => ['mail']],
        ];
        file_put_contents($this->appPath.'/config/queue.php', '<?php return '.var_export($connections, true).';');
        $horizon = ['defaults' => ['orders' => ['max_processes' => 4]], 'environments' => ['test*' => $supervisors]];
        file_put_contents($this->appPath.'/config/horizon.php', '<?php return '.var_export($horizon, true).';');
        $this->artisan('config:cache')->mustRun();

        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master = $this->artisan('horizon');
        $http->start();
        $master->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $names = ['redis', 'notifications', 'orders', 'billing'];
            $running = $this->awaitHorizonSupervisors($master, $port, $names, 'running');
            $this->assertSame(3, array_sum($running['orders']['processes']));
            $masters = $this->horizonJson($port, 'masters');
            $this->assertCount(1, $masters);
            $this->assertCount(4, array_values($masters)[0]['supervisors']);
            $this->assertSame(6, $this->horizonJson($port, 'stats')['processes']);
            $this->assertSame(['default', 'mail'], $this->generatedConfig('jobs', 'orders')['jobs']['consume']);
            $this->assertSame($billingRpc, $this->generatedConfig('jobs', 'billing')['rpc']['listen']);

            $this->artisan('horizon:pause')->mustRun();
            $this->awaitHorizonSupervisors($master, $port, $names, 'paused');
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/first?connection=orders'));
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/second?connection=billing'));
            $this->assertFileDoesNotExist($this->appPath.'/storage/first');
            $this->assertFileDoesNotExist($this->appPath.'/storage/second');

            $this->artisan('horizon:continue')->mustRun();
            $this->assertSame('orders', $this->readQueueProbe($master, 'first')['connection']);
            $this->assertSame('billing', $this->readQueueProbe($master, 'second')['connection']);
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/native?connection=redis'));
            $this->assertSame('redis', $this->readQueueProbe($master, 'native')['connection']);
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/workerman?connection=notifications&queue=notifications'));
            $this->assertSame('notifications', $this->readQueueProbe($master, 'workerman')['connection']);

            $this->artisan('horizon:terminate', '--wait')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getErrorOutput());
            $this->assertFileDoesNotExist($this->roadRunnerConfigPath('jobs', 'orders', 'process.json'));
            $this->assertFileDoesNotExist($this->roadRunnerConfigPath('jobs', 'billing', 'process.json'));
        } finally {
            if ($master->isRunning()) {
                $this->artisan('horizon:terminate')->run();
                $master->stop(5);
            }
            if ($http->isRunning()) {
                $this->artisan('octane:stop')->run();
                $http->stop(5);
            }
        }
    }

    public function test_queue_only_app_leaves_add_on_commands_to_their_providers(): void
    {
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));

        $commands = $this->artisan('list', '--raw')->mustRun()->getOutput();

        $this->assertMatchesRegularExpression('/^queue:work\s/m', $commands);
        $this->assertDoesNotMatchRegularExpression('/^(horizon|octane)(:|\s)/m', $commands);

        $routes = $this->artisan('route:list', '--json')->mustRun()->getOutput();
        $this->assertStringNotContainsString('horizon.index', $routes);
        $this->assertStringNotContainsString('propane/queues', $routes);
    }

    public function test_providers_leave_native_command_routes_available(): void
    {
        $this->env['QUEUE_CONNECTION'] = 'redis';
        $nativeHorizon = $this->artisan('help', 'horizon')->mustRun()->getOutput();
        $this->assertStringContainsString('master supervisor', $nativeHorizon);

        $nativeOctane = $this->artisan('octane:status', '--server=roadrunner');
        $this->assertSame(1, $nativeOctane->run());
        $this->assertStringContainsString('Octane server is not running', $nativeOctane->getOutput());

        $nativeQueue = $this->artisan('queue:work', 'sync', '--once', '--sleep=0');
        $this->assertSame(0, $nativeQueue->run(), $nativeQueue->getOutput().$nativeQueue->getErrorOutput());
    }

    public function test_queue_manager_resolves_road_runner_and_native_connections_with_the_same_driver(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->booting(function () use ($app) {
                $app['config']->set('queue.connections.orders', ['driver' => 'sqs', 'runner' => 'roadrunner']);
                $app['config']->set('queue.connections.native', ['driver' => 'sqs']);
                $app['queue']->extend('sqs', static fn () => new Illuminate\Queue\Connectors\SyncConnector);
            });
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $orders = Illuminate\Support\Facades\Queue::connection('orders');
            $native = Illuminate\Support\Facades\Queue::connection('native');
            echo json_encode([
                [$orders::class, $orders->getConnectionName(), config('queue.connections.orders.driver')],
                [$native::class, $native->getConnectionName(), config('queue.connections.native.driver')],
            ], JSON_THROW_ON_ERROR);
            PHP;

        $process = new Process([PHP_BINARY, '-r', $script], $this->appPath, $this->env);
        $this->assertSame([
            [\Webong\Propane\Queue\RoadRunnerQueue::class, 'orders', 'sqs'],
            [\Illuminate\Queue\SyncQueue::class, 'native', 'sqs'],
        ], json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function roadRunnerBrokers(): array
    {
        return [
            'sqs' => ['sqs', [
                'key' => 'fixture-key', 'secret' => 'fixture-secret', 'region' => 'us-west-2', 'token' => 'fixture-token',
                'suffix' => '.fifo', 'broker' => ['endpoint' => 'http://sqs.example:9324'],
            ], ['key' => 'fixture-key', 'secret' => 'fixture-secret', 'region' => 'us-west-2',
                'session_token' => 'fixture-token', 'endpoint' => 'http://sqs.example:9324',
            ], ['queue' => 'alerts.fifo']],
            'nsq' => ['nsq', ['broker' => ['addr' => 'nsq.example:4150'], 'config' => ['channel' => 'workers']],
                ['addr' => 'nsq.example:4150'], ['topic' => 'alerts', 'channel' => 'workers']],
            'nats' => ['nats', ['broker' => ['addr' => 'nats://nats.example:4222']],
                ['addr' => 'nats://nats.example:4222'], ['subject' => 'alerts', 'stream' => 'alerts']],
            'kafka' => ['kafka', ['broker' => ['brokers' => ['kafka.example:9092']]],
                ['brokers' => ['kafka.example:9092']], ['consumer_options' => ['topics' => ['alerts']]]],
            'rabbitmq' => ['amqp', [
                'driver' => 'rabbitmq',
                'broker' => ['main' => ['addr' => 'amqp://user:password@rabbitmq.example:5672/']],
                'config' => ['connection' => 'main', 'queue' => ['name' => 'alerts', 'routing_key' => 'alerts']],
            ], ['main' => ['addr' => 'amqp://user:password@rabbitmq.example:5672/']],
                ['connection' => 'main', 'queue' => ['name' => 'alerts', 'routing_key' => 'alerts']]],
            'beanstalk' => ['beanstalk', ['host' => 'beanstalk.example', 'port' => 11301],
                ['addr' => 'tcp://beanstalk.example:11301'], ['tube' => 'alerts']],
            'google_pub_sub' => ['google_pub_sub', [
                'broker' => ['endpoint' => 'emulator.example:8085', 'insecure' => true], 'config' => ['project_id' => 'fixture'],
            ], ['endpoint' => 'emulator.example:8085', 'insecure' => true], ['topic' => 'alerts', 'project_id' => 'fixture']],
        ];
    }

    /** The executable stub isolates YAML generation from the external brokers. */
    #[DataProvider('roadRunnerBrokers')]
    public function test_queue_work_generates_road_runner_broker_configuration(
        string $driver,
        array $settings,
        array $broker,
        array $pipeline,
    ): void {
        $this->env['APP_ENV'] = 'production';
        $definition = $settings + [
            'driver' => $driver,
            'runner' => 'roadrunner',
            'queue' => 'orders',
            'binary' => '/usr/bin/true',
            'pipelines' => ['alerts' => ['config' => ['priority' => 7]]],
        ];
        $config = ['default' => 'orders', 'connections' => ['orders' => $definition]];
        file_put_contents($this->appPath.'/config/queue.php', '<?php return '.var_export($config, true).';');

        $this->artisan('queue:work', 'orders', '--queue=alerts')->mustRun();
        $yaml = $this->generatedConfig('jobs', 'orders');

        $this->assertSame($broker, $yaml[$driver]);
        $this->assertSame(['alerts'], $yaml['jobs']['consume']);
        $this->assertSame(['orders', 'alerts'], array_keys($yaml['jobs']['pipelines']));
        $this->assertSame([
            'driver' => $driver,
            'config' => $pipeline + ['priority' => 7],
        ], $yaml['jobs']['pipelines']['alerts']);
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
        $redis->connect('127.0.0.1', (int) $this->env['REDIS_PORT']);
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

    public static function kafkaPipelineDefinitions(): array
    {
        $selected = ['consumer_options' => ['topics' => ['alerts-live']]];

        return [
            'connection defaults' => [['config' => $selected]],
            'named pipeline overrides connection defaults' => [[
                'config' => ['consumer_options' => ['topics' => ['ignored']]],
                'pipelines' => ['alerts' => ['config' => $selected]],
            ]],
        ];
    }

    #[DataProvider('kafkaPipelineDefinitions')]
    public function test_kafka_dispatch_uses_the_topic_from_the_generated_pipeline(array $definition): void
    {
        $this->env['APP_ENV'] = 'production';
        $definition += ['driver' => 'kafka', 'runner' => 'roadrunner', 'queue' => 'alerts', 'binary' => '/usr/bin/true'];
        $config = ['default' => 'orders', 'connections' => ['orders' => $definition]];
        file_put_contents($this->appPath.'/config/queue.php', '<?php return '.var_export($config, true).';');

        $this->artisan('queue:work', 'orders')->mustRun();
        $pipeline = $this->generatedConfig('jobs', 'orders')['jobs']['pipelines']['alerts'];
        $this->assertSame(['alerts-live'], $pipeline['config']['consumer_options']['topics']);

        $topics = [];
        $rpc = $this->createMock(RPCInterface::class);
        $rpc->method('withCodec')->willReturnSelf();
        $rpc->expects($this->exactly(2))->method('call')->with('jobs.Push', $this->isInstanceOf(PushRequest::class))
            ->willReturnCallback(static function (string $method, PushRequest $request) use (&$topics): void {
                $topics[] = $request->getJob()->getOptions()->getTopic();
            });
        $queue = new RoadRunnerQueue(new Jobs($rpc), $rpc, 'alerts', [], false, new RoadRunnerConnection($definition));
        $queue->pushRaw('{"displayName":"probe"}');
        $queue->pushRaw('{"displayName":"probe"}', options: ['topic' => 'alerts-override']);

        $this->assertSame(['alerts-live', 'alerts-override'], $topics);
    }

    #[DataProvider('roadRunnerLifecycles')]
    public function test_queue_work_consumes_selected_roadrunner_jobs_with_laravel_retries(string $lifecycle): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['PROPANE_TEST_RR_LIFECYCLE'] = $lifecycle;
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->env['CACHE_STORE'] = 'array';
        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $worker = $this->artisan('queue:work', 'roadrunner', '--queue=mail', '--tries=2', '--backoff=1', '--max-jobs=2', '--json');
        $http->start();
        $worker->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $this->await($worker, fn () => $this->roadRunnerReady());
            $yaml = Yaml::parseFile($this->roadRunnerConfigPath('jobs', 'roadrunner'));
            $this->assertSame(['mail'], $yaml['jobs']['consume']);
            $this->assertSame(1, $yaml['jobs']['pool']['num_workers']);
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/enqueue'));
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/retry'));
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());

            $retry = json_decode(file_get_contents($this->appPath.'/storage/retry'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(2, $retry['attempts']);
            $this->assertSame((int) file_get_contents($this->appPath.'/storage/retry.first-attempt'), $retry['pid']);
            $this->assertNull($retry['previousScope']);
            $this->assertSame($lifecycle === 'octane', $retry['octaneTask']);
            $this->assertSame($lifecycle === 'octane', is_file($this->appPath.'/storage/octane-task-terminated'));
            $this->assertSame('roadrunner', $retry['connection']);
            $this->assertSame('mail', $retry['queue']);
            $this->assertFileDoesNotExist($this->appPath.'/storage/completed');
            $events = array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($worker->getOutput())));
            $this->assertSame(['starting', 'released_after_exception', 'starting', 'success'], array_column($events, 'status'));
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(5);
            }
            $this->artisan('octane:stop')->mustRun();
            $http->stop(5);
        }
    }

    public function test_queue_work_stops_roadrunner_on_an_empty_queue(): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $worker = $this->artisan('queue:work', '--stop-when-empty', '--sleep=0');

        $this->assertSame(0, $worker->run(), $worker->getOutput().$worker->getErrorOutput());
        $this->assertFileDoesNotExist($this->roadRunnerConfigPath('jobs', 'roadrunner', 'process.json'));
    }

    public function test_queue_work_once_leaves_subsequent_roadrunner_jobs_for_the_next_run(): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->env['PROPANE_TEST_RR_DRIVER'] = 'boltdb';
        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $worker = $this->artisan('queue:work', '--queue=mail', '--once', '--sleep=5');
        $http->start();
        $worker->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $this->await($worker, fn () => $this->roadRunnerReady());
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/drain'));
            $this->await($worker, fn () => is_file($this->appPath.'/storage/drain.started'));
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/second'));
            touch($this->appPath.'/storage/drain.release');
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
            $this->assertFileExists($this->appPath.'/storage/drain');
            $this->assertFileDoesNotExist($this->appPath.'/storage/second');

            $next = $this->artisan('queue:work', '--queue=mail', '--stop-when-empty-for=2', '--sleep=0');
            $this->assertSame(0, $next->run(), $next->getOutput().$next->getErrorOutput());
            $this->assertFileExists($this->appPath.'/storage/second');
        } finally {
            touch($this->appPath.'/storage/drain.release');
            if ($worker->isRunning()) {
                $worker->stop(5);
            }
            $this->artisan('octane:stop')->mustRun();
            $http->stop(5);
        }
    }

    public static function roadRunnerTimeLimits(): array
    {
        return [
            'finish the active job' => [['--max-time=3'], true],
            'fail a timed-out job' => [['--timeout=1', '--max-jobs=1'], false],
        ];
    }

    #[DataProvider('roadRunnerTimeLimits')]
    public function test_queue_work_honors_roadrunner_time_limits(array $limits, bool $shouldFinish): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $http->start();
        $worker = $this->artisan('queue:work', '--queue=mail', '--json', ...$limits);

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $worker->start();
            $this->await($worker, fn () => $this->roadRunnerReady());
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/drain'));
            $this->await($worker, fn () => is_file($this->appPath.'/storage/drain.started'));
            if ($shouldFinish) {
                usleep(3_100_000);
                $this->assertTrue($worker->isRunning());
                touch($this->appPath.'/storage/drain.release');
            }

            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
            if ($shouldFinish) {
                $this->assertFileExists($this->appPath.'/storage/drain');
            } else {
                $this->assertFileDoesNotExist($this->appPath.'/storage/drain');
                $this->assertStringContainsString('"status":"failed"', $worker->getOutput());
                $this->assertStringContainsString('TimeoutExceededException', $worker->getOutput());
            }
        } finally {
            touch($this->appPath.'/storage/drain.release');
            if ($worker->isRunning()) {
                $worker->stop(5);
            }
            $this->artisan('octane:stop')->mustRun();
            $http->stop(5);
        }
    }

    private function requireHorizonRedis(): void
    {
        if (! isset($this->env['REDIS_PORT'])) {
            $this->markTestSkipped('Set PROPANE_TEST_REDIS_PORT and enable phpredis to run Horizon.');
        }
    }

    private function roadRunnerReady(): bool
    {
        try {
            $rpc = RPC::create($this->env['PROPANE_TEST_RR_JOBS_RPC']);
            $jobs = new Jobs($rpc);

            return iterator_to_array($jobs) !== [];
        } catch (GoridgeException | JobsException) {
            return false;
        }
    }

    private function awaitHorizonSupervisors(Process $master, int $port, array $connections, string $status): array
    {
        return $this->await($master, function () use ($port, $connections, $status) {
            $supervisors = array_column(array_merge(...array_column($this->horizonJson($port, 'masters'), 'supervisors')), null, 'name');
            $active = [];
            foreach ($supervisors as $supervisor) {
                $connection = $supervisor['options']['connection'] ?? null;
                if ($supervisor['status'] === $status && array_sum($supervisor['processes']) > 0) {
                    $active[$connection] = $supervisor;
                }
            }

            return array_diff($connections, array_keys($active)) === [] ? $active : null;
        });
    }

    private function configureRoadRunnerBinary(): void
    {
        $binary = getenv('PROPANE_TEST_RR');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('Set PROPANE_TEST_RR to the RoadRunner binary to run this test.');
        }

        $this->env['PROPANE_TEST_RR_BINARY'] = $binary;
    }

    private function roadRunnerConfigPath(string $plugin, string $connection = 'roadrunner', string $file = '.rr.yaml'): string
    {
        $directory = $this->appPath.'/storage/framework/propane/roadrunner-'.$plugin;

        return ($plugin === 'jobs' ? $directory.'/connection-'.rawurlencode($connection) : $directory).'/'.$file;
    }

    private function generatedConfig(string $plugin, string $connection = 'roadrunner'): array
    {
        $this->assertFileDoesNotExist($this->appPath.'/.rr.yaml');
        $path = $this->roadRunnerConfigPath($plugin, $connection);
        $this->assertSame(0600, fileperms($path) & 0777);
        $config = Yaml::parseFile($path);
        $this->assertSame('3', $config['version']);
        $worker = $plugin === 'http'
            ? [PHP_BINARY, 'vendor/bin/roadrunner-worker']
            : [PHP_BINARY, dirname(__DIR__).'/bin/roadrunner-queue.php'];
        $this->assertSame($worker, $config['server']['command']);

        return $config;
    }

    private function artisan(string ...$arguments): Process
    {
        return new Process([PHP_BINARY, 'artisan', ...$arguments], $this->appPath, $this->env, timeout: 55);
    }

    private function freePort(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);

        return (int) substr(strrchr($address, ':'), 1);
    }

    private function request(int $port, string $value, string $path = '/probe', float $timeout = 0.5): ?array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nConnection: close",
            'content' => json_encode(['value' => $value]),
            'timeout' => $timeout,
        ]]);
        $body = @file_get_contents("http://127.0.0.1:$port$path", context: $context);

        return $body === false ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function horizonJson(int $port, string $endpoint): array
    {
        [$body, $headers] = $this->horizonRequest($port, 'api/'.$endpoint);
        $this->assertStringContainsString('200 OK', $headers[0], substr(strip_tags($body), 0, 600));

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function retryHorizonJob(string $id): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $request = Illuminate\Http\Request::create($argv[1], 'POST', server: ['HTTP_X_PROPANE_TEST' => 'show-dashboard']);
            $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
            if ($response->getStatusCode() !== 200) {
                fwrite(STDERR, 'Unexpected retry status: '.$response->getStatusCode());
                exit(1);
            }
            PHP;
        $prefix = $this->env['PROPANE_TEST_HORIZON_PATH'] ?? 'horizon';
        (new Process([PHP_BINARY, '-r', $script, 'http://127.0.0.1/'.$prefix.'/api/jobs/retry/'.$id], $this->appPath, $this->env))->mustRun();
    }

    private function horizonRequest(int $port, string $path, bool $authorized = true): ?array
    {
        $headers = $authorized ? "Connection: close\r\nX-Propane-Test: show-dashboard" : 'Connection: close';
        $context = stream_context_create(['http' => ['header' => $headers, 'ignore_errors' => true, 'timeout' => 2]]);
        $prefix = $this->env['PROPANE_TEST_HORIZON_PATH'] ?? 'horizon';
        $stream = @fopen("http://127.0.0.1:$port/$prefix/$path", 'r', context: $context);
        if ($stream === false) {
            return null;
        }

        try {
            return [stream_get_contents($stream), stream_get_meta_data($stream)['wrapper_data']];
        } finally {
            fclose($stream);
        }
    }

    private function await(Process $process, Closure $read): mixed
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            if ($value = $read()) {
                return $value;
            }

            usleep(50_000);
        } while ($process->isRunning() && hrtime(true) < $deadline);

        $this->fail($process->getOutput().$process->getErrorOutput());
    }
}
