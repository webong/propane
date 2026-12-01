<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\QueueManager;
use InvalidArgumentException;
use Spiral\Goridge\RPC\Codec\ProtobufCodec;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Jobs;

final class RoadRunnerConnector implements ConnectorInterface
{
    public function __construct(private readonly ?Closure $native = null) {}

    /** @param array<string, array> $connections */
    public static function register(QueueManager $manager, array $connections): void
    {
        // Laravel exposes connector registration, but keeps the existing factories protected.
        // Keep those factories lazy so the same driver can still use its native connector.
        $factories = (function (): array {
            return $this->connectors;
        })->call($manager);

        foreach (array_unique(array_column($connections, 'driver')) as $driver) {
            $native = $factories[$driver] ?? null;
            $manager->extend($driver, static fn () => new self($native));
        }
    }

    public function connect(array $config): Queue
    {
        if (! RoadRunnerConnection::manages($config)) {
            $native = $this->native ?? throw new InvalidArgumentException("No connector for [{$config['driver']}].");

            return $native()->connect($config);
        }

        $connection = new RoadRunnerConnection($config);
        $connection->driver();
        RoadRunnerJobs::ensureInstalled();

        $queue = $config['queue'] ?? 'default';
        $options = $config['options'] ?? [];
        if (! is_string($queue) || $queue === '' || ! is_array($options)) {
            throw new InvalidArgumentException('The RoadRunner connection requires a queue name and accepts an options array.');
        }

        $rpc = RPC::create(RoadRunnerJobs::rpcAddress($config), new ProtobufCodec);

        return new RoadRunnerQueue(new Jobs($rpc), $rpc, $queue, $options, $config['after_commit'] ?? false, $connection);
    }
}
