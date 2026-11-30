<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Connectors\ConnectorInterface;
use InvalidArgumentException;
use Spiral\Goridge\RPC\Codec\ProtobufCodec;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Jobs;

final class RoadRunnerConnector implements ConnectorInterface
{
    public function connect(array $config): Queue
    {
        RoadRunnerJobs::ensureInstalled();

        $queue = $config['queue'] ?? null;
        $options = $config['options'] ?? [];
        if (! is_string($queue) || $queue === '' || ! is_array($options)) {
            throw new InvalidArgumentException('The RoadRunner connection requires a queue name and accepts an options array.');
        }

        $rpc = RPC::create(RoadRunnerJobs::rpcAddress($config), new ProtobufCodec);

        return new RoadRunnerQueue(new Jobs($rpc), $rpc, $queue, $options, $config['after_commit'] ?? false);
    }
}
