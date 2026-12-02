<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\Http\Controllers\DashboardStatsController;

final class DashboardStats extends DashboardStatsController
{
    public function __construct(private readonly RunnerStatus $status)
    {
        parent::__construct();
    }

    public function index()
    {
        $stats = parent::index();

        foreach ($this->status->runners() as $runner) {
            $stats['processes'] += array_sum(array_column($runner['supervisors'], 'workers'));
            if ($runner['supervisor'] !== null) {
                continue;
            }

            $stats['pausedMasters'] += (int) ($runner['status'] === 'paused');
            if ($stats['status'] !== 'running') {
                $stats['status'] = $runner['status'];
            }
        }

        return $stats;
    }
}
