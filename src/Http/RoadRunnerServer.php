<?php

namespace Webong\Propane\Http;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Http\PSR7Worker;
use Webong\Propane\RoadRunner\RoadRunnerProcess;

final class RoadRunnerServer implements ManagedOctaneServer
{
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

        return $this->process->start($options, $rpc, app()->environment(), $output, $runtime, $start->option('log-level'));
    }

    public function running(): bool
    {
        return $this->process->rpc() !== null;
    }

    public function reload(): bool
    {
        $rpc = $this->process->rpc();
        if ($rpc === null) {
            return false;
        }

        if (! class_exists(RPC::class)) {
            throw new RuntimeException('Install roadrunner/goridge to reload the RoadRunner HTTP worker pool.');
        }

        if (RPC::create($rpc)->call('resetter.Reset', 'http') !== true) {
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
