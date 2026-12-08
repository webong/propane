<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Throwable;
use Workerman\RedisQueue\Client;

/** @internal */
final class WorkermanRedisNotifications
{
    public function __construct(private readonly RedisQueue $queue) {}

    public static function available(): bool
    {
        return class_exists(Client::class);
    }

    public static function manages(array $definition): bool
    {
        return ($definition['driver'] ?? null) === 'redis' && ($definition['runner'] ?? null) === 'workerman';
    }

    public static function queued(JobQueued $event): void
    {
        $definition = config('queue.connections', [])[$event->connectionName] ?? [];
        if (! self::manages($definition) || $event->delay > 0) {
            return;
        }

        // The Laravel job is already stored. A notification failure must not fail dispatch.
        rescue(static function () use ($event): void {
            $queue = app('queue')->connection($event->connectionName);
            if ($queue instanceof RedisQueue) {
                (new self($queue))->publish($event->queue);
            }
        }, report: false);
    }

    private function publish($queue): void
    {
        $redis = $this->queue->getConnection();
        if ($redis instanceof PhpRedisClusterConnection || $redis instanceof PredisClusterConnection) {
            return;
        }

        $name = $this->name($queue);
        $key = Client::QUEUE_WAITING.$name;
        $redis->pipeline(static function ($pipeline) use ($name, $key): void {
            // Use Workerman's native message format with the application's existing Redis connection.
            $client = new class($pipeline) extends Client
            {
                public function __construct($pipeline)
                {
                    $this->_redisSend = $pipeline;
                }
            };
            $client->send($name, null);
            $pipeline->ltrim($key, 0, 63);
            $pipeline->expire($key, 60);
        });
    }

    public function wait(string $queues, float $seconds, Closure $interrupted): bool
    {
        $deadline = hrtime(true) / 1e9 + $seconds;
        try {
            $redis = $this->queue->getConnection();
            if ($redis instanceof PhpRedisClusterConnection || $redis instanceof PredisClusterConnection) {
                return false;
            }

            $keys = array_map(fn ($queue) => Client::QUEUE_WAITING.$this->name($queue), explode(',', $queues));
            while (($remaining = $deadline - hrtime(true) / 1e9) > 0 && ! $interrupted()) {
                if ($redis->brpop($keys, max(0.01, min(1.0, $remaining)))) {
                    break;
                }
            }

            return true;
        } catch (Throwable) {
            // Poll Laravel's durable queue when notifications are unavailable.
            return false;
        }
    }

    private function name($queue): string
    {
        return 'propane:'.$this->queue->getQueue($queue);
    }
}
