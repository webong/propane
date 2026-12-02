<?php

namespace Webong\Propane\Queue;

use Illuminate\Support\Str;

final class HorizonSupervisors
{
    public static function forEnvironment(string $environment): array
    {
        $plan = collect(config('horizon.environments', []))
            ->first(fn ($plan, $name) => Str::is($name, $environment));

        return $plan === null ? [] : array_replace_recursive(config('horizon.defaults', []), $plan);
    }

    public static function roadRunnerGroups(string $environment): array
    {
        $connections = config('queue.connections', []);
        $groups = [];
        foreach (self::forEnvironment($environment) as $name => $supervisor) {
            $connection = $supervisor['connection'] ?? null;
            $definition = $connections[$connection] ?? [];
            $workers = (int) ($supervisor['maxProcesses'] ?? $supervisor['processes'] ?? 1);
            if ($workers < 1 || ! RoadRunnerConnection::manages($definition)) {
                continue;
            }

            $queues = $supervisor['queue'] ?? $definition['queue'] ?? 'default';
            $groups[$connection][$name] = [
                'maxProcesses' => $workers,
                'queues' => is_array($queues) ? $queues : explode(',', $queues),
            ];
        }

        return $groups;
    }
}
