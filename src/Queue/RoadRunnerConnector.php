<?php

namespace Webong\Propane\Queue;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Connectors\ConnectorInterface;
use InvalidArgumentException;
use Spiral\Goridge\RPC\Codec\ProtobufCodec;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Jobs\Jobs;
use Spiral\RoadRunnerLaravel\Queue\RoadRunnerQueue;

final class RoadRunnerConnector implements ConnectorInterface
{
    public function connect(array $config): Queue
    {
        $queue = $config['queue'] ?? null;
        $options = $config['options'] ?? [];
        if (! is_string($queue) || $queue === '' || ! is_array($options)) {
            throw new InvalidArgumentException('The RoadRunner connection requires a queue name and accepts an options array.');
        }

        $rpc = RPC::create(RoadRunnerJobs::rpcAddress($config), new ProtobufCodec);

        return new RoadRunnerQueue(new Jobs(new PublishingRpc($rpc)), $rpc, $queue, $options);
    }
}
