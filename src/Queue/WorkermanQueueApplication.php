<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\Looping;
use Symfony\Component\Console\Output\ConsoleOutput;

final class WorkermanQueueApplication
{
    public static function run(string $basePath, string $pauseFile, array $options, Closure $stopping, bool $threaded = false): int
    {
        $app = require $basePath.'/bootstrap/app.php';
        $app['events']->listen(Looping::class, static function () use ($app, $pauseFile, $stopping): ?bool {
            if ($stopping()) {
                $app['queue.worker']->shouldQuit = true;

                return false;
            }

            clearstatcache(true, $pauseFile);

            return is_file($pauseFile) ? false : null;
        });

        $connection = $options['connection'];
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

        if ($threaded) {
            $app->extend('queue.worker', static fn ($worker) => new WorkermanConcurrentWorker($worker, $stopping));
            $app->bind(CallQueuedHandler::class, WorkermanConcurrentHandler::class);
        }

        return $stopping() ? 0 : $kernel->call('queue:work', $options, new ConsoleOutput);
    }
}
