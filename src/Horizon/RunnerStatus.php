<?php

namespace Webong\Propane\Horizon;

use Webong\Propane\Queue\RoadRunnerJobs;
use Webong\Propane\Queue\WorkermanJobs;

final class RunnerStatus
{
    public function runners(): array
    {
        $runners = [];
        foreach (WorkermanJobs::runningPools() as $runner) {
            $runners['Workerman '.$runner['pid']] = $runner;
        }

        $roadRunner = rescue(fn () => (new RoadRunnerJobs)->runningPool());
        if ($roadRunner !== null) {
            $runners['RoadRunner '.$roadRunner['pid']] = $roadRunner;
        }

        return $runners;
    }
}
