<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\WorkerOptions;
use Laravel\Octane\ApplicationFactory;
use Spiral\RoadRunner\Jobs\Consumer;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Spiral\RoadRunnerLaravel\OctaneWorker;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Webong\Propane\Queue\RoadRunnerWorkJob;
use Webong\Propane\Queue\RoadRunnerWorkSession;
use Webong\Propane\Queue\RoadRunnerWorkWorker;

$basePath = getenv('APP_BASE_PATH');
require $basePath.'/vendor/autoload.php';

$session = getenv('PROPANE_ROADRUNNER_QUEUE_WORK') === false ? null : RoadRunnerWorkSession::fromEnvironment();
$options = $session?->options ?? new WorkerOptions(timeout: 0, force: true);
$consumer = new Consumer;
$octane = getenv('PROPANE_ROADRUNNER_QUEUE_LIFECYCLE') === 'octane'
    ? new OctaneWorker(new ApplicationFactory($basePath))
    : null;
if ($octane === null) {
    $app = require $basePath.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
} else {
    $octane->boot();
    $app = $octane->application();
}

$connection = $session?->connection ?? (getenv('PROPANE_ROADRUNNER_QUEUE_CONNECTION') ?: $app['config']->get('queue.default'));
$worker = new RoadRunnerWorkWorker($app['queue.worker'], resetScope: $octane === null);
$worker->setCache($app['cache.store'])->setName($options->name);
$output = new BufferedOutput($session?->verbosity ?? OutputInterface::VERBOSITY_QUIET);
$reporter = $app->make(WorkCommand::class);
$reporter->setLaravel($app);
$reporter->reportWorkerEvents($output, $session?->json ?? false);

$execute = static function (ReceivedTaskInterface $task) use ($connection, $worker, $options): RoadRunnerWorkJob {
    $job = new RoadRunnerWorkJob(app(), $task, $connection);
    $worker->processDelivery($job, $options);

    return $job;
};

try {
    while ($task = $consumer->waitTask()) {
        if (! $options->force && $app->isDownForMaintenance()) {
            $task->withDelay(max(1, (int) $options->sleep))->requeue('The Laravel application is in maintenance mode.');
            sleep(max(1, (int) $options->sleep));

            continue;
        }

        if ($session !== null && ! $session->beginAttempt()) {
            $task->withDelay(1)->requeue('The Laravel worker is stopping.');

            continue;
        }

        if ($octane === null) {
            $job = $execute($task);
        } else {
            $job = null;
            $octane->handleTask(static function () use ($execute, $task, &$job): void {
                $job = $execute($task);
            });
        }

        if ($job === null) {
            $task->withDelay(1)->requeue('The Octane task lifecycle did not complete Laravel job execution.');
        } else {
            $job->settle();
        }

        unset($job);
        $octane?->operationReleased();

        if ($session !== null) {
            $memoryExit = $worker->memoryExceeded($options->memory) ? $worker::$memoryExceededExitCode ?? $worker::EXIT_MEMORY_LIMIT : null;
            $session->finishAttempt($output->fetch(), $memoryExit);
        }

        if ($options->rest > 0 && $session?->exitCode() === null) {
            $worker->sleep($options->rest);
        }
    }
} finally {
    $octane?->terminate();
}
