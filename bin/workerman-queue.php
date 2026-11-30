<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\Events\Looping;
use Symfony\Component\Console\Output\ConsoleOutput;
use Webong\Propane\Queue\WorkermanJobs;
use Workerman\Events\Select;
use Workerman\Worker;

[, , $basePath, $pidFile, $pauseFile, $supervisors] = $argv;
require $basePath.'/vendor/autoload.php';

Worker::$pidFile = $pidFile;
Worker::$logFile = dirname($pidFile).'/workerman-jobs.log';
Worker::$eventLoopClass = Select::class;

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
    $worker->onWorkerStart = static function () use ($basePath, $pauseFile, $supervisor): void {
        $stopping = false;
        pcntl_async_signals(true);
        foreach ([SIGQUIT, SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, static function () use (&$stopping): void {
                $stopping = true;
            });
        }

        $app = require $basePath.'/bootstrap/app.php';
        $app['events']->listen(Looping::class, static function () use ($app, $pauseFile, &$stopping): ?bool {
            if ($stopping) {
                $app['queue.worker']->shouldQuit = true;

                return false;
            }

            clearstatcache(true, $pauseFile);

            return is_file($pauseFile) ? false : null;
        });

        $connection = $supervisor['options']['connection'];
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($connection): void {
            // Poll between jobs so an idle Redis worker can observe pause and shutdown.
            $path = 'queue.connections.'.$connection;
            if ($app['config']->get($path.'.driver') === 'redis') {
                $app['config']->set($path.'.block_for', null);
            }
        });

        $kernel = $app->make(Kernel::class);
        $app->instance(WorkermanJobs::WORKER_CONTEXT, true);
        $kernel->bootstrap();

        if ($stopping) {
            exit(0);
        }

        exit($kernel->call('queue:work', $supervisor['options'], new ConsoleOutput));
    };
}

Worker::runAll();
