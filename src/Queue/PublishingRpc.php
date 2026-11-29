<?php

namespace Webong\Propane\Queue;

use Spiral\Goridge\RPC\CodecInterface;
use Spiral\Goridge\RPC\RPCInterface;

final class PublishingRpc implements RPCInterface
{
    public function __construct(private readonly RPCInterface $rpc) {}

    public function withServicePrefix(string $service): RPCInterface
    {
        return new self($this->rpc->withServicePrefix($service));
    }

    public function withCodec(CodecInterface $codec): RPCInterface
    {
        return new self($this->rpc->withCodec($codec));
    }

    public function call(string $method, mixed $payload, mixed $options = null): mixed
    {
        // The bridge resumes an inactive pipeline on push. Propane's commands own that state.
        if ($method === 'jobs.Resume') {
            return null;
        }

        return $this->rpc->call($method, $payload, $options);
    }
}
