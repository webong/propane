<?php

namespace Webong\Propane\Horizon;

use Webong\Propane\Queue\RoadRunnerConnection;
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

        foreach (config('queue.connections', []) as $connection => $definition) {
            if (RoadRunnerConnection::manages($definition)) {
                $runner = rescue(fn () => (new RoadRunnerJobs($connection))->runningPool(), report: false);
                if ($runner !== null) {
                    $runners['RoadRunner '.$runner['pid']] = $runner;
                }
            }
        }

        return $runners;
    }
}
