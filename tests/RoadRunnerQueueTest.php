<?php

namespace Webong\Propane\Tests;

use Illuminate\Queue\SyncQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use RoadRunner\Jobs\DTO\V1\PushRequest;
use Spiral\Goridge\RPC\RPCInterface;
use Spiral\RoadRunner\Jobs\Jobs;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerQueue;

final class RoadRunnerQueueTest extends TestCase
{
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
            [RoadRunnerQueue::class, 'orders', 'sqs'],
            [SyncQueue::class, 'native', 'sqs'],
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
                'broker' => ['addr' => 'amqp://user:password@rabbitmq.example:5672/'],
            ], ['default' => ['addr' => 'amqp://user:password@rabbitmq.example:5672/']],
                ['connection' => 'default', 'queue' => ['name' => 'alerts', 'routing_key' => 'alerts', 'durable' => true]]],
            'amqp with named connections' => ['amqp', [
                'broker' => [
                    'main' => ['addr' => 'amqp://rabbitmq-a.example:5672/'],
                    'backup' => ['addr' => 'amqp://rabbitmq-b.example:5672/'],
                ],
                'config' => ['connection' => 'backup', 'exchange' => ['name' => 'laravel']],
                'pipelines' => ['alerts' => ['config' => ['priority' => 7, 'queue' => ['durable' => false]]]],
            ], [
                'main' => ['addr' => 'amqp://rabbitmq-a.example:5672/'],
                'backup' => ['addr' => 'amqp://rabbitmq-b.example:5672/'],
            ], [
                'queue' => ['name' => 'alerts', 'routing_key' => 'alerts', 'durable' => false],
                'connection' => 'backup',
                'exchange' => ['name' => 'laravel'],
            ]],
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

    public function test_queue_work_consumes_rabbitmq_jobs_with_laravel_retries(): void
    {
        $url = getenv('PROPANE_TEST_RABBITMQ_URL');
        if ($url === false) {
            $this->markTestSkipped('Set PROPANE_TEST_RABBITMQ_URL to run RoadRunner Jobs against RabbitMQ.');
        }
        $this->configureRoadRunnerBinary();
        // RabbitMQ keeps durable queues between runs, so each run uses its own queue.
        $queue = 'mail-'.substr(md5($this->appPath), 0, 12);
        $this->env['PROPANE_TEST_RR_DRIVER'] = 'rabbitmq';
        $this->env['PROPANE_TEST_RR_BROKER_ADDR'] = $url;
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->env['CACHE_STORE'] = 'array';
        $port = $this->freePort();
        $http = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $worker = $this->artisan('queue:work', 'roadrunner', '--queue='.$queue, '--tries=2', '--backoff=1', '--max-jobs=2');
        $http->start();
        $worker->start();

        try {
            $this->await($http, fn () => $this->request($port, 'ready'));
            $this->await($worker, fn () => $this->roadRunnerReady());
            $pipeline = Yaml::parseFile($this->roadRunnerConfigPath('jobs', 'roadrunner'))['jobs']['pipelines'][$queue];
            $this->assertSame(['name' => $queue, 'routing_key' => $queue, 'durable' => true], $pipeline['config']['queue']);
            $this->assertSame(['queued' => true], $this->request($port, 'dispatch', '/queue-probe/retry?queue='.$queue));
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());

            $retry = json_decode(file_get_contents($this->appPath.'/storage/retry'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(2, $retry['attempts']);
            $this->assertSame('roadrunner', $retry['connection']);
            $this->assertSame($queue, $retry['queue']);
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
        // After RoadRunner's BoltDB driver recovers a job, its listener can take seconds to stop.
        $this->env['PROPANE_TEST_RR_GRACE_PERIOD'] = '12s';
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
}
