<?php

namespace Webong\Propane;

use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Console as Horizon;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Horizon\Http\Controllers\DashboardStatsController;
use Laravel\Horizon\Http\Controllers\MasterSupervisorController;
use Laravel\Octane\Commands as Octane;
use Psr\Log\LoggerInterface;
use RoadRunner\PsrLogger\RpcLogger;
use Spiral\RoadRunnerLaravel\Logging\LoggerServiceProvider;
use Webong\Propane\Console\ManageJobs;
use Webong\Propane\Console\ReloadServer;
use Webong\Propane\Console\StartServer;
use Webong\Propane\Console\StatusServer;
use Webong\Propane\Console\StopServer;
use Webong\Propane\Console\WorkQueue;
use Webong\Propane\Horizon\DashboardMasters;
use Webong\Propane\Horizon\DashboardStats;
use Webong\Propane\Horizon\RunnerStatus;
use Webong\Propane\Horizon\TrackJobs;
use Webong\Propane\Horizon\Workload;
use Webong\Propane\Queue\QueueRunner;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerConnector;
use Webong\Propane\Queue\RoadRunnerJobs;
use Webong\Propane\Queue\WorkermanJobs;

final class PropaneServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(function (): void {
            if ($this->app->providerIsLoaded(HorizonServiceProvider::class)) {
                $this->app->singleton(TrackJobs::class);
                $this->app['events']->subscribe(TrackJobs::class);
                $this->app->extend(WorkloadRepository::class, static fn ($native, $app) => new Workload(
                    $native,
                    $app['queue'],
                    $app->make(MetricsRepository::class),
                    $app->make(RunnerStatus::class),
                ));
                $this->app->extend(DashboardStatsController::class, static fn ($native, $app) => $native::class === DashboardStatsController::class
                    ? $app->make(DashboardStats::class) : $native);
                $this->app->extend(MasterSupervisorController::class, static fn ($native, $app) => $native::class === MasterSupervisorController::class
                    ? $app->make(DashboardMasters::class) : $native);
            }
        });

        if ($this->app->providerIsLoaded(LoggerServiceProvider::class) && ! Env::get('RR_MODE') && ! Env::get('RR_RPC')) {
            $this->app->extend(LoggerInterface::class, static fn (LoggerInterface $logger, $app) => $logger instanceof RpcLogger ? $app->make('log') : $logger);
        }

        $connections = config('queue.connections', []);
        $roadRunnerConnections = array_filter($connections, RoadRunnerConnection::manages(...));
        $hasWorkermanConnection = in_array('workerman', array_column($connections, 'runner'), true);
        if ($roadRunnerConnections !== []) {
            $this->app->booted(fn () => RoadRunnerConnector::register($this->app->make(QueueManager::class), $roadRunnerConnections));
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        if (class_exists(Octane\StartCommand::class)) {
            $this->app->bind(Octane\StartCommand::class, StartServer::class);
            $this->app->bind(Octane\ReloadCommand::class, ReloadServer::class);
            $this->app->bind(Octane\StatusCommand::class, StatusServer::class);
            $this->app->bind(Octane\StopCommand::class, StopServer::class);
        }
        if ($roadRunnerConnections !== [] || $hasWorkermanConnection) {
            $this->app->extend(WorkCommand::class, static fn ($command, $app) => new WorkQueue($app['queue.worker'], $app['cache.store']));
        }

        if (! class_exists(Horizon\HorizonCommand::class)) {
            return;
        }

        $defaultConnection = $connections[config('queue.default')] ?? [];
        $horizonRunner = config('horizon.runner') ?? ($defaultConnection['runner'] ?? null);
        if ($horizonRunner === 'workerman') {
            $this->app->bind(QueueRunner::class, WorkermanJobs::class);
            $this->bindHorizonCommands('Workerman');
        } elseif (RoadRunnerJobs::managesDefaultConnection()) {
            $this->app->bind(QueueRunner::class, RoadRunnerJobs::class);
            $this->bindHorizonCommands('RoadRunner Jobs');
        }
    }

    private function bindHorizonCommands(string $runner): void
    {
        $commands = [
            Horizon\HorizonCommand::class => ['horizon {--environment= : The environment name}', "Start $runner in the foreground"],
            Horizon\StatusCommand::class => ['horizon:status', "Show $runner queue status"],
            Horizon\PauseCommand::class => ['horizon:pause', "Pause $runner queues"],
            Horizon\ContinueCommand::class => ['horizon:continue', "Resume $runner queues"],
            Horizon\TerminateCommand::class => ['horizon:terminate {--wait : Wait for all workers to terminate}', "Terminate $runner"],
        ];

        foreach ($commands as $command => [$signature, $description]) {
            $this->app->bind($command, static fn () => new ManageJobs($signature, $description));
        }
    }
}
