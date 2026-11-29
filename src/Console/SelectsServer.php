<?php

namespace Webong\Propane\Console;

use Laravel\Octane\RoadRunner\ServerProcessInspector;
use Laravel\Octane\RoadRunner\ServerStateFile;
use Webong\Propane\Http\RoadRunnerServer;
use Webong\Propane\Http\WorkermanServer;

trait SelectsServer
{
    private function managedServer(): RoadRunnerServer | WorkermanServer | null
    {
        $server = (isset($this->input) ? $this->option('server') : null) ?: config('octane.server');

        return match ($server) {
            'workerman' => app(WorkermanServer::class),
            'roadrunner' => $this->managedRoadRunner(),
            default => null,
        };
    }

    private function managedRoadRunner(): ?RoadRunnerServer
    {
        $server = app(RoadRunnerServer::class);

        if ($server->running()) {
            return $server;
        }

        $explicitConfig = isset($this->input) && $this->hasOption('rr-config') && $this->option('rr-config');
        $nativeState = app(ServerStateFile::class)->read()['state'];
        if ($explicitConfig || (isset($nativeState['rpcPort']) && app(ServerProcessInspector::class)->serverIsRunning())) {
            return null;
        }

        return $server;
    }
}
