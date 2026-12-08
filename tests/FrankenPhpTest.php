<?php

namespace Webong\Propane\Tests;

final class FrankenPhpTest extends TestCase
{
    public function test_frankenphp_rejects_invalid_generated_configuration(): void
    {
        $this->env['PROPANE_TEST_FRANKENPHP_CONFIG'] = json_encode(['max_wait_time' => "2s\nmetrics"], JSON_THROW_ON_ERROR);
        $server = $this->artisan('octane:start', '--server=frankenphp', '--port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('octane.frankenphp.max_wait_time', $server->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/framework/propane/frankenphp/Caddyfile');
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

    protected function configureFrankenPhpBinary(): void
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
}
