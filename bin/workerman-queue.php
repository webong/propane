<?php

use Webong\Propane\Queue\WorkermanConcurrentJobs;
use Webong\Propane\Queue\WorkermanQueueApplication;
use Workerman\Events;
use Workerman\Worker;

[, , $basePath, $pidFile, $pauseFile, $supervisors] = $argv;
require $basePath.'/vendor/autoload.php';

Worker::$pidFile = $pidFile;
Worker::$logFile = dirname($pidFile).'/workerman-jobs.log';

if (($argv[6] ?? null) === '1') {
    // Propagate Laravel's exit status when the standalone worker exits.
    $exitCode = 0;
    Worker::$outputStream = STDERR;
    Worker::$onWorkerExit = static function (Worker $worker, int $status) use (&$exitCode): void {
        $exitCode = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + pcntl_wtermsig($status);
        Worker::stopAll();
    };
    Worker::$onMasterStop = static function () use (&$exitCode): never {
        exit($exitCode);
    };
}

foreach (json_decode($supervisors, true, flags: JSON_THROW_ON_ERROR) as $supervisor) {
    $worker = new Worker;
    $worker->name = 'Propane queue '.$supervisor['name'];
    $worker->count = $supervisor['workers'];
    $worker->eventLoop = $argv[7] ?? null;
    $concurrency = $supervisor['concurrency'] ?? 1;
    $worker->onWorkerStart = static function () use ($basePath, $pauseFile, $supervisor, $concurrency): void {
        if ($concurrency > 1) {
            WorkermanConcurrentJobs::launch($basePath, $pauseFile, $supervisor['options'], $concurrency);
        }

        $stopping = false;
        // Laravel handles these signals while a job or the queue poll is running.
        $loop = Worker::getEventLoop();
        foreach ([SIGQUIT, SIGTERM, SIGINT, SIGUSR2] as $signal) {
            $loop->offSignal($signal);
        }
        pcntl_async_signals(true);
        foreach ([SIGQUIT, SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, static function () use (&$stopping): void {
                $stopping = true;
            });
        }

        $shouldStop = static function () use (&$stopping): bool {
            return $stopping;
        };
        $status = WorkermanQueueApplication::run($basePath, $pauseFile, $supervisor['options'], $shouldStop);

        if ($loop instanceof Events\Swoole || $loop instanceof Events\Swow) {
            // In these loops exit() inside a coroutine does not exit the PHP worker.
            if ($status !== 0) {
                register_shutdown_function(static fn () => exit($status));
            }
            Worker::stopAll();

            return;
        }

        exit($status);
    };
}

Worker::runAll();
