<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Http\Controllers\MasterSupervisorController;

final class DashboardMasters extends MasterSupervisorController
{
    public function __construct(private readonly RunnerStatus $status)
    {
        parent::__construct();
    }

    public function index(MasterSupervisorRepository $masters, SupervisorRepository $supervisors)
    {
        $rows = parent::index($masters, $supervisors);

        foreach ($this->status->runners() as $name => $runner) {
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
