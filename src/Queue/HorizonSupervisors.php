<?php

namespace Webong\Propane\Queue;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;

final class HorizonSupervisors
{
    private array $groups = [];

    public function __construct(string $master, string $environment)
    {
        $connections = config('queue.connections', []);
        foreach (self::forEnvironment($environment, $master) as $supervisor) {
            $definition = $connections[$supervisor->connection] ?? [];
            if ($supervisor->maxProcesses > 0 && RoadRunnerConnection::manages($definition)) {
                $this->groups[$supervisor->connection][$supervisor->name] = $supervisor;
            }
        }
    }

    /** @return Collection<string, SupervisorOptions> */
    public static function forEnvironment(string $environment, string $master = ''): Collection
    {
        $plan = ProvisioningPlan::get($master);

        return collect($plan->parsed)->first(
            static fn ($supervisors, $name) => Str::is($name, $environment),
        ) ?? collect();
    }

    public function launchOptions(array $options): ?array
    {
        $group = $this->groups[$options['connection']] ?? [];
        if (count($group) < 2 || ! isset($group[$options['name']])) {
            return $options;
        }
        if ($options['name'] !== array_key_first($group)) {
            return null;
        }

        $options['maxProcesses'] = array_sum(array_column($group, 'maxProcesses'));
        $queues = [];
        foreach ($group as $member) {
            array_push($queues, ...explode(',', $member->queue));
        }
        $options['queue'] = implode(',', array_unique($queues));

        return $options;
    }

    /** @return list<string> */
    public function groupedFollowers(): array
    {
        $followers = [];
        foreach ($this->groups as $group) {
            array_push($followers, ...array_slice(array_keys($group), 1));
        }

        return $followers;
    }
}
