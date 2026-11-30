<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Console\WorkCommand;
use Laravel\Octane\ApplicationFactory;
use Spiral\RoadRunner\Jobs\Consumer;
use Spiral\RoadRunnerLaravel\OctaneWorker;
use Symfony\Component\Console\Output\BufferedOutput;
use Webong\Propane\Queue\RoadRunnerWorkJob;
use Webong\Propane\Queue\RoadRunnerWorkSession;
use Webong\Propane\Queue\RoadRunnerWorkWorker;

$basePath = getenv('APP_BASE_PATH');
require $basePath.'/vendor/autoload.php';

$session = RoadRunnerWorkSession::fromEnvironment();
$options = $session->options;
$consumer = new Consumer;
$octane = new OctaneWorker(new ApplicationFactory($basePath));
$octane->boot();
$app = $octane->application();
$output = new BufferedOutput($session->verbosity);
$reporter = $app->make(WorkCommand::class);
$reporter->setLaravel($app);
$reporter->reportWorkerEvents($output, $session->json);

while ($task = $consumer->waitTask()) {
    if (! $options->force && $app->isDownForMaintenance()) {
        $task->withDelay(max(1, (int) $options->sleep))->requeue('The Laravel application is in maintenance mode.');
        sleep(max(1, (int) $options->sleep));

        continue;
    }

    if (! $session->beginAttempt()) {
        $task->withDelay(1)->requeue('The Laravel worker is stopping.');

        continue;
    }

    $job = null;
    $worker = null;
    $octane->handleTask(function () use ($task, $session, $options, &$job, &$worker): void {
        $app = app();
        $worker = new RoadRunnerWorkWorker($app['queue'], $app['events'], $app->make(ExceptionHandler::class), $app->isDownForMaintenance(...));
        $worker->setCache($app['cache.store'])->setName($options->name);
        $job = new RoadRunnerWorkJob($app, $task, $session->connection);
        $worker->processDelivery($job, $options);
    });

    if ($job === null || $worker === null) {
        $task->withDelay(1)->requeue('Laravel could not start the job attempt.');
        $session->finishAttempt($output->fetch(), processed: false);

        continue;
    }

    $job->settle();
    $memoryExit = $worker->memoryExceeded($options->memory) ? $worker::$memoryExceededExitCode ?? $worker::EXIT_MEMORY_LIMIT : null;
    $session->finishAttempt($output->fetch(), $memoryExit);

    if ($options->rest > 0 && $session->exitCode() === null) {
        $worker->sleep($options->rest);
    }
}
