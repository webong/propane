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
            $plan = new HorizonSupervisors($master->name, $master->environment ?? app()->environment());
            $followers = $plan->groupedFollowers();
            $master->supervisors = $master->supervisors
                ->reject(static fn ($supervisor) => in_array($supervisor->name, $followers, true))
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
