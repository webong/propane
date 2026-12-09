<?php

namespace Webong\Propane\Tests;

final class RoadRunnerHttpTest extends TestCase
{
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
        $cache = $this->roadRunnerCacheSupported();
        if ($cache) {
            $this->env['PROPANE_TEST_RR_CACHE'] = 'roadrunner';
        }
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
            if ($cache) {
                $this->assertSame(null, $this->request($port, 'shared', '/cache')['previous']);
                $this->assertSame(['shared'], $taskRequest('cache')['results']);
            }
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
        if (! $this->roadRunnerCacheSupported()) {
            $this->markTestSkipped('The RoadRunner bridge cache store requires Laravel 13.');
        }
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
            // RoadRunner needs a map here, which parsing alone can't tell apart from an empty list.
            $this->assertMatchesRegularExpression('/config: \{\s*\}/', file_get_contents($this->roadRunnerConfigPath('http')));

            $this->artisan('octane:stop', '--server=roadrunner')->mustRun();
            $this->assertSame(0, $master->wait(), $master->getOutput().$master->getErrorOutput());
        } finally {
            if ($master->isRunning()) {
                $this->artisan('octane:stop', '--server=roadrunner')->run();
                $master->stop(5);
            }
        }
    }
}
