<?php

namespace Webong\Propane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

final class WorkermanHttpTest extends TestCase
{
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

    public function test_workerman_stops_gracefully_with_idle_clients_and_retained_connections(): void
    {
        $this->keepExceptionArguments();
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master->start();

        try {
            $this->await($master, fn () => $this->request($port, 'ready'));
            $this->assertSame(['retained' => true], $this->request($port, 'retained', '/retain-exception'));

            $idle = stream_socket_client("tcp://127.0.0.1:$port");
            $this->assertIsResource($idle);
            stream_set_timeout($idle, 5);
            fwrite($idle, "GET /probe?value=idle HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: keep-alive\r\n\r\n");
            $this->assertStringStartsWith('HTTP/1.1 200 ', (string) fgets($idle));

            $started = hrtime(true);
            $stop = $this->artisan('octane:stop');
            $this->assertSame(0, $stop->run(), $stop->getOutput().$stop->getErrorOutput());
            $this->assertSame(0, $master->wait());
            $this->assertLessThan(5, (hrtime(true) - $started) / 1e9);

            stream_get_contents($idle);
            $this->assertTrue(feof($idle));
            fclose($idle);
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

    #[DataProvider('workermanCoroutineEventLoops')]
    public function test_workerman_finishes_an_active_request_before_a_graceful_stop(string $loop, string $class): void
    {
        $this->requireWorkermanEventLoop($loop);
        $this->env['PROPANE_TEST_WORKERMAN_EVENT_LOOP'] = $loop;
        $this->keepExceptionArguments();
        $port = $this->freePort();
        $master = $this->artisan('octane:start', '--port='.$port, '--workers=1');
        $master->start();
        $held = null;

        try {
            $this->await($master, fn () => $this->request($port, 'ready'));
            $this->assertSame(['retained' => true], $this->request($port, 'retained', '/retain-exception'));
            $held = $this->sendProbe($port, 'held', hold: true);
            $this->await($master, fn () => is_file($this->appPath.'/storage/probe.waiting'));

            $stop = $this->artisan('octane:stop');
            $stop->start();
            usleep(300_000);
            $this->assertTrue($master->isRunning());
            touch($this->appPath.'/storage/probe.release');

            $this->assertSame('held', $this->readProbe($held)['value']);
            $this->assertSame(0, $stop->wait(), $stop->getOutput().$stop->getErrorOutput());
            $this->assertSame(0, $master->wait());
        } finally {
            touch($this->appPath.'/storage/probe.release');
            if (is_resource($held)) {
                fclose($held);
            }
            if ($master->isRunning()) {
                $this->artisan('octane:stop')->run();
                $master->stop(3);
            }
        }
    }

    /**
     * Keeps call arguments in exception traces so a retained trace references the Workerman
     * connection, as PHP's development configuration does.
     */
    private function keepExceptionArguments(): void
    {
        $ini = $this->appPath.'/ini';
        mkdir($ini);
        file_put_contents($ini.'/propane.ini', "zend.exception_ignore_args=0\n");
        $this->env['PHP_INI_SCAN_DIR'] = PATH_SEPARATOR.$ini;
    }

    public function test_workerman_rejects_roadrunner_start_options(): void
    {
        $server = $this->artisan('octane:start', '--server=workerman', '--rpc-port='.$this->freePort());

        $this->assertSame(1, $server->run());
        $this->assertStringContainsString('The --rpc-port option is unavailable', $server->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/framework/propane/workerman.json');
    }
}
