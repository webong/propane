<?php

namespace Webong\Propane\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Webong\Propane\Queue\HorizonSupervisors;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerQueue;

final class Workload implements WorkloadRepository
{
    public function __construct(
        private readonly WorkloadRepository $native,
        private readonly QueueFactory $queues,
        private readonly MetricsRepository $metrics,
        private readonly RunnerStatus $status,
    ) {}

    public function get()
    {
        $rows = $this->native->get();
        $pools = collect($this->status->runners())->pluck('supervisors')->collapse()->groupBy('connection');
        $supervisors = collect(HorizonSupervisors::forEnvironment(app()->environment()));

        foreach (config('queue.connections', []) as $connection => $definition) {
            $driver = $definition['driver'] ?? null;
            if (! RoadRunnerConnection::manages($definition) && $driver !== 'database' && ! ($driver === 'redis' && $pools->has($connection))) {
                continue;
            }

            $active = $pools->get($connection, collect());
            $configured = $supervisors->where('connection', $connection)->pluck('queue');
            $names = $active->pluck('queues')->merge($configured)->prepend($definition['queue'] ?? 'default')
                ->flatMap(static fn ($queue) => is_array($queue) ? $queue : explode(',', (string) $queue))
                ->map(static fn ($queue) => trim($queue))->filter(static fn ($queue) => $queue !== '')->unique();

            $counts = rescue(function () use ($connection, $names): array {
                $backend = $this->queues->connection($connection);
                if ($backend instanceof RoadRunnerQueue) {
                    return array_map(static fn (array $count): int => $count['pending'], $backend->pipelineCounts());
                }

                return $names->mapWithKeys(static fn (string $queue): array => [$queue => $backend->pendingSize($queue)])->all();
            }, []);
            if ($counts === []) {
                continue;
            }

            $workers = $active->sum('workers');
            $queues = [];
            foreach ($counts as $name => $length) {
                $wait = $length > 0 && $workers > 0 ? (int) round($length * $this->metrics->runtimeForQueue($name) / ($workers * 1000)) : 0;
                $queues[] = ['name' => (string) $name, 'length' => $length, 'wait' => $wait];
            }

            $rows[] = [
                'name' => $connection.':'.implode(',', array_keys($counts)),
                'length' => array_sum($counts),
                'processes' => $workers,
                'wait' => array_sum(array_column($queues, 'wait')),
                'split_queues' => count($queues) > 1 ? $queues : null,
            ];
        }

        return $rows;
    }
}
