<?php

namespace Webong\Propane\Http;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunnerLaravel\Cache\CacheServiceProvider;
use Webong\Propane\RoadRunner\RoadRunnerProcess;

final class RoadRunnerServer implements ManagedOctaneServer
{
    private const TASK_SERVICE = 'propane-tasks';

    private readonly RoadRunnerProcess $process;

    public function __construct()
    {
        $this->process = new RoadRunnerProcess('http');
    }

    public function start(OctaneStartOptions $start, Closure $output): int
    {
        $start->rejectUnsupported();
        $options = config('octane.roadrunner.http') ?? [];
        if (! is_array($options)) {
            throw new InvalidArgumentException('Define octane.roadrunner.http as an array in config/octane.php.');
        }

        $middleware = config('octane.roadrunner.http_middleware', 'static');
        $options += ['middleware' => explode(',', $middleware), 'pool' => []];
        $options['address'] = $this->address($start->host, $start->port);
        if (in_array('static', $options['middleware'], true)) {
            $options['static'] = ($options['static'] ?? []) + ['dir' => public_path(), 'forbid' => ['.php', '.htaccess']];
        }
        $options['pool']['num_workers'] = $start->workers === 'auto' ? 0 : $this->count($start->workers, 'workers');
        $options['pool']['max_jobs'] = $this->count($start->maxRequests, 'max-requests');
        $options['pool']['supervisor']['exec_ttl'] = config('octane.max_execution_time', 30).'s';

        $rpc = $options['rpc'] ?? 'tcp://127.0.0.1:6001';
        unset($options['rpc']);
        $rpcHost = $start->option('rpc-host');
        $rpcPort = $start->option('rpc-port');
        if ($rpcHost !== null || $rpcPort !== null) {
            $address = parse_url($rpc);
            $rpc = 'tcp://'.$this->address($rpcHost ?? $address['host'] ?? '127.0.0.1', $rpcPort ?? (string) ($address['port'] ?? 6001));
        }

        $runtime = config('octane.roadrunner') ?? [];
        $runtime['command'] ??= 'vendor/bin/roadrunner-worker';
        if ($runtime['command'] === 'vendor/bin/roadrunner-worker' && ! class_exists(PSR7Worker::class)) {
            throw new RuntimeException('Install roadrunner/http to serve HTTP with RoadRunner and Octane.');
        }

        $sections = $this->cacheSections();
        $taskWorkers = $start->taskWorkers();
        $tasks = $taskWorkers > 0 ? new OctaneTaskPool($taskWorkers, $options['pool']['max_jobs']) : null;

        try {
            if ($tasks !== null) {
                $sections['service'][self::TASK_SERVICE] = [
                    'command' => $tasks->serviceCommand(base_path()),
                    'remain_after_exit' => true,
                    'restart_sec' => 1,
                    'timeout_stop_sec' => 5,
                    'env' => ['RR_RPC' => $rpc],
                ];
            }

            return $this->process->start(
                $options,
                $rpc,
                app()->environment(),
                $output,
                $runtime,
                $start->option('log-level'),
                workerEnvironment: $tasks === null ? [] : [OctaneTaskPool::SOCKET_ENV => $tasks->socket()],
                metadata: ['task_pool' => $tasks !== null],
                pluginSections: $sections,
            );
        } finally {
            $tasks?->close();
        }
    }

    public function running(): bool
    {
        return $this->process->rpc() !== null;
    }

    public function reload(): bool
    {
        $state = $this->process->state();
        $address = $state['metadata']['rpc'] ?? null;
        if ($address === null) {
            return false;
        }

        if (! class_exists(RPC::class)) {
            throw new RuntimeException('Install roadrunner/goridge to reload the RoadRunner HTTP worker pool.');
        }

        $rpc = RPC::create($address);
        if (($state['metadata']['task_pool'] ?? false)
            && ($rpc->call('service.Restart', ['name' => self::TASK_SERVICE])['ok'] ?? false) !== true) {
            throw new RuntimeException('RoadRunner did not restart the Octane task pool.');
        }
        if ($rpc->call('resetter.Reset', 'http') !== true) {
            throw new RuntimeException('RoadRunner did not confirm the HTTP pool reset.');
        }

        return true;
    }

    public function stop(): bool
    {
        return $this->process->stop(0);
    }

    public function stopChild(): void
    {
        $this->process->stopChild();
    }

    private function cacheSections(): array
    {
        if (config('cache.stores.roadrunner.driver') !== 'roadrunner') {
            return [];
        }

        if (! app()->providerIsLoaded(CacheServiceProvider::class)) {
            throw new RuntimeException('Enable the cache service provider from roadrunner-php/laravel-bridge to use the RoadRunner cache store.');
        }

        $storage = config('roadrunner.cache.storage', 'cache');
        $kv = config('cache.stores.roadrunner.kv', ['driver' => 'memory']);
        if (! is_string($storage) || trim($storage) === ''
            || ! is_array($kv) || ! is_string($kv['driver'] ?? null) || trim($kv['driver']) === ''
            || (array_key_exists('config', $kv) && ! is_array($kv['config']))) {
            throw new InvalidArgumentException('Define a RoadRunner KV driver and optional config array in cache.stores.roadrunner.kv, and a non-empty roadrunner.cache.storage name.');
        }

        if (($kv['config'] ?? []) === []) {
            $kv['config'] = (object) [];
        }

        return ['kv' => [$storage => $kv]];
    }

    private function address(string $host, string $port): string
    {
        if ($host === '' || filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            throw new InvalidArgumentException('RoadRunner requires a host and a valid port.');
        }

        $host = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;

        return "$host:$port";
    }

    private function count(string $value, string $setting): int
    {
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($count === false) {
            throw new InvalidArgumentException("RoadRunner $setting must be a non-negative integer.");
        }

        return $count;
    }
}
