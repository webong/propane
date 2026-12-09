<?php

namespace Webong\Propane\Tests;

use Closure;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Revolt\EventLoop;
use Spiral\Goridge\Exception\GoridgeException;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Exception\JobsException;
use Spiral\RoadRunner\Jobs\Jobs;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

abstract class TestCase extends BaseTestCase
{
    protected string $appPath;

    /** @var list<Process> */
    private array $processes = [];

    protected array $env = [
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
            $this->killAppProcesses();
            unlink($this->appPath.'/vendor');
            (new Filesystem)->deleteDirectory($this->appPath);
        }
    }

    /**
     * Servers and workers outlive an Artisan parent that a failed test stopped, so find
     * every process still running inside this test's app directory and kill it.
     */
    private function killAppProcesses(): void
    {
        $root = realpath($this->appPath);
        if ($root === false) {
            return;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $pids = array_filter(
                $this->processWorkingDirectories(),
                static fn (string $directory, int $pid) => $pid !== getmypid()
                    && ($directory === $root || str_starts_with($directory, $root.'/')),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($pids === []) {
                return;
            }

            foreach (array_keys($pids) as $pid) {
                posix_kill($pid, SIGKILL);
            }
            usleep(100_000);
        }
    }

    /**
     * @return array<int, string>
     */
    private function processWorkingDirectories(): array
    {
        $directories = [];
        if (PHP_OS_FAMILY === 'Linux') {
            foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $process) {
                if (($directory = @readlink($process.'/cwd')) !== false) {
                    $directories[(int) basename($process)] = $directory;
                }
            }

            return $directories;
        }

        $lsof = new Process(['lsof', '-nP', '-a', '-d', 'cwd', '-u', (string) posix_getuid(), '-Fpn']);
        $lsof->run();
        $pid = null;
        foreach (explode("\n", $lsof->getOutput()) as $line) {
            if (str_starts_with($line, 'p')) {
                $pid = (int) substr($line, 1);
            } elseif (str_starts_with($line, 'n') && $pid !== null) {
                $directories[$pid] = substr($line, 1);
            }
        }

        return $directories;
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

    protected function requireWorkermanEventLoop(string $loop): void
    {
        if ($loop === 'fiber' && ! class_exists(EventLoop::class)) {
            $this->markTestSkipped('Install revolt/event-loop to test the Workerman fiber event loop.');
        }
        if (in_array($loop, ['event', 'ev', 'swoole', 'swow'], true) && ! extension_loaded($loop)) {
            $this->markTestSkipped("Load the PHP $loop extension to test its Workerman event loop.");
        }
    }

    public static function roadRunnerLifecycles(): array
    {
        return [
            'native' => ['native'],
            'octane' => ['octane'],
        ];
    }

    protected function readQueueProbe(Process $master, string $probe): array
    {
        $body = $this->await($master, fn () => @file_get_contents($this->appPath.'/storage/'.$probe));

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function sendProbe(int $port, string $value, bool $hold = false, string $path = '/probe')
    {
        $socket = stream_socket_client("tcp://127.0.0.1:$port");
        $this->assertIsResource($socket);
        stream_set_timeout($socket, 5);
        $query = http_build_query(['value' => $value, 'hold' => $hold]);
        fwrite($socket, "GET $path?$query HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        return $socket;
    }

    protected function readProbe($socket): array
    {
        $response = stream_get_contents($socket);
        $this->assertIsString($response);
        $this->assertStringStartsWith('HTTP/1.1 200 ', $response, $response);

        return json_decode(explode("\r\n\r\n", $response, 2)[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The RoadRunner bridge's cache store overrides Store::touch(), which Laravel 13 added.
     */
    protected function roadRunnerCacheSupported(): bool
    {
        return method_exists(Store::class, 'touch');
    }

    protected function requireHorizonRedis(): void
    {
        if (! isset($this->env['REDIS_PORT'])) {
            $this->markTestSkipped('Set PROPANE_TEST_REDIS_PORT and enable phpredis to run Horizon.');
        }
    }

    protected function roadRunnerReady(): bool
    {
        try {
            $rpc = RPC::create($this->env['PROPANE_TEST_RR_JOBS_RPC']);
            $jobs = new Jobs($rpc);

            return iterator_to_array($jobs) !== [];
        } catch (GoridgeException|JobsException) {
            return false;
        }
    }

    protected function awaitHorizonSupervisors(Process $master, int $port, array $connections, string $status): array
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

    protected function configureRoadRunnerBinary(): void
    {
        $binary = getenv('PROPANE_TEST_RR');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('Set PROPANE_TEST_RR to the RoadRunner binary to run this test.');
        }

        $this->env['PROPANE_TEST_RR_BINARY'] = $binary;
    }

    protected function roadRunnerConfigPath(string $plugin, string $connection = 'roadrunner', string $file = '.rr.yaml'): string
    {
        $directory = $this->appPath.'/storage/framework/propane/roadrunner-'.$plugin;

        return ($plugin === 'jobs' ? $directory.'/connection-'.rawurlencode($connection) : $directory).'/'.$file;
    }

    protected function generatedConfig(string $plugin, string $connection = 'roadrunner'): array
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

    protected function artisan(string ...$arguments): Process
    {
        return $this->processes[] = new Process([PHP_BINARY, 'artisan', ...$arguments], $this->appPath, $this->env, timeout: 55);
    }

    /**
     * Symfony only reads a background process's pipes when it is polled. A server whose
     * output nobody reads blocks once the pipe fills, so read every started process.
     */
    protected function drainOutput(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isStarted() && ! $process->isTerminated()) {
                $process->isRunning();
            }
        }
    }

    protected function freePort(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);

        return (int) substr(strrchr($address, ':'), 1);
    }

    protected function request(int $port, string $value, string $path = '/probe', float $timeout = 0.5): ?array
    {
        $this->drainOutput();
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nConnection: close",
            'content' => json_encode(['value' => $value]),
            'timeout' => $timeout,
        ]]);
        $body = @file_get_contents("http://127.0.0.1:$port$path", context: $context);

        return $body === false ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function horizonJson(int $port, string $endpoint): array
    {
        [$body, $headers] = $this->horizonRequest($port, 'api/'.$endpoint);
        $this->assertStringContainsString('200 OK', $headers[0], substr(strip_tags($body), 0, 600));

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function retryHorizonJob(string $id): void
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

    protected function horizonRequest(int $port, string $path, bool $authorized = true): ?array
    {
        $this->drainOutput();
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

    protected function await(Process $process, Closure $read): mixed
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $this->drainOutput();
            if ($value = $read()) {
                return $value;
            }

            usleep(50_000);
        } while ($process->isRunning() && hrtime(true) < $deadline);

        $this->fail($process->getOutput().$process->getErrorOutput());
    }
}
