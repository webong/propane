<?php

namespace Webong\Propane;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Horizon\Http\Controllers\DashboardStatsController;
use Laravel\Horizon\Http\Controllers\MasterSupervisorController;
use Laravel\Horizon\MasterSupervisorCommands\AddSupervisor;
use Laravel\Horizon\SupervisorFactory;
use Laravel\Octane\Commands as Octane;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Events\RequestReceived;
use Psr\Log\LoggerInterface;
use RoadRunner\PsrLogger\RpcLogger;
use Spiral\RoadRunnerLaravel\Logging\LoggerServiceProvider;
use Webong\Propane\Console\ReloadServer;
use Webong\Propane\Console\StartServer;
use Webong\Propane\Console\StatusServer;
use Webong\Propane\Console\StopServer;
use Webong\Propane\Console\WorkQueue;
use Webong\Propane\Horizon\AddRunnerSupervisor;
use Webong\Propane\Horizon\DashboardMasters;
use Webong\Propane\Horizon\DashboardStats;
use Webong\Propane\Horizon\RunnerStatus;
use Webong\Propane\Horizon\RunnerSupervisorFactory;
use Webong\Propane\Horizon\TrackJobs;
use Webong\Propane\Horizon\Workload;
use Webong\Propane\Http\FrankenPhpMetrics;
use Webong\Propane\Http\OctaneTaskDispatcher;
use Webong\Propane\Http\OctaneTaskPool;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\RoadRunnerConnector;
use Webong\Propane\Queue\WorkermanRedisNotifications;
use Webong\Propane\Scheduling\DispatchScheduledCommand;

final class PropaneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $taskSocket = getenv(OctaneTaskPool::SOCKET_ENV);
        if ($taskSocket !== false && getenv('RR_MODE') === 'http') {
            $this->app->instance(DispatchesTasks::class, new OctaneTaskDispatcher($taskSocket));
        }

        Event::macro('runner', function (
            string $runner,
            ?string $connection = null,
            ?string $queue = null,
        ): Event {
            return DispatchScheduledCommand::route($this, $runner, $connection, $queue);
        });

        $this->commands([DispatchScheduledCommand::class]);
    }

    public function boot(): void
    {
        if (function_exists('frankenphp_handle_request') && config('octane.frankenphp.wait_metrics') === true) {
            $this->app['events']->listen(RequestReceived::class, [FrankenPhpMetrics::class, 'recordWait']);
        }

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
        if ($hasWorkermanConnection && WorkermanRedisNotifications::available()) {
            $this->app['events']->listen(JobQueued::class, WorkermanRedisNotifications::queued(...));
        }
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
            if ($this->app->providerIsLoaded(HorizonServiceProvider::class)) {
                $this->app->extend(SupervisorFactory::class, static fn (SupervisorFactory $native) => new RunnerSupervisorFactory($native));
                if ($roadRunnerConnections !== []) {
                    $this->app->extend(AddSupervisor::class, static fn (AddSupervisor $native) => new AddRunnerSupervisor($native));
                }
            }
        }
    }
}
