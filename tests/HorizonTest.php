<?php

namespace Webong\Propane\Tests;

final class HorizonTest extends TestCase
{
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
}
