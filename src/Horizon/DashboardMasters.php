<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Http\Controllers\MasterSupervisorController;
use Webong\Propane\Queue\HorizonSupervisors;

final class DashboardMasters extends MasterSupervisorController
{
    public function __construct(private readonly RunnerStatus $status)
    {
        parent::__construct();
    }

    public function index(MasterSupervisorRepository $masters, SupervisorRepository $supervisors)
    {
        $rows = parent::index($masters, $supervisors);

        foreach ($rows as $master) {
            $groups = HorizonSupervisors::roadRunnerGroups($master->environment ?? app()->environment());
            $grouped = collect($groups)
                ->flatMap(fn ($group) => array_slice(array_keys($group), 1))
                ->map(fn ($name) => $master->name.':'.$name);
            $master->supervisors = $master->supervisors
                ->reject(fn ($supervisor) => $grouped->containsStrict($supervisor->name))
                ->values();
        }

        foreach ($this->status->runners() as $name => $runner) {
            if ($runner['supervisor'] !== null) {
                $masterName = substr($runner['supervisor'], 0, strrpos($runner['supervisor'], ':'));
                $supervisor = $rows->get($masterName)?->supervisors->firstWhere('name', $runner['supervisor']);
                $pool = $runner['supervisors'][0];
                if ($supervisor !== null) {
                    $supervisor->processes = [$pool['connection'].':'.$pool['queues'] => $pool['workers']];
                }

                continue;
            }

            $rows->put($name, (object) [
                'name' => $name,
                'pid' => $runner['pid'],
                'status' => $runner['status'],
                'supervisors' => array_map(static fn (array $pool): object => (object) [
                    'name' => $name.':'.$pool['name'],
                    'master' => $name,
                    'status' => $runner['status'],
                    'processes' => [$pool['connection'].':'.$pool['queues'] => $pool['workers']],
                    'options' => ['connection' => $pool['connection'], 'queue' => $pool['queues'], 'balance' => null],
                ], $runner['supervisors']),
            ]);
        }

        return $rows->sortKeys();
    }
}
