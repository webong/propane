<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Webong\Propane\PropaneServiceProvider;
use Webong\Propane\Tests\Fixtures\QueueProbeJob;
use Webong\Propane\Tests\Fixtures\RecordJob;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withProviders([PropaneServiceProvider::class])
    ->withRouting(using: static function (): void {
        Route::match(['GET', 'POST'], '/probe', static function (Request $request): array {
            $previous = app()->bound('propane.test.request') ? app('propane.test.request') : null;
            app()->instance('propane.test.request', $request->input('value'));

            return ['pid' => getmypid(), 'value' => $request->input('value'), 'previous' => $previous];
        });

        Route::post('/enqueue', static function (Request $request): array {
            Queue::connection($request->query('connection'))->push(new RecordJob(storage_path('completed')));

            return ['queued' => true];
        });

        Route::post('/enqueue-delayed', static function (Request $request): array {
            $queue = Queue::connection($request->query('connection'));
            $job = $queue->later(now()->addSeconds(30), new RecordJob(storage_path('delayed')));

            return ['queued' => is_string($job), 'delayed' => $queue->delayedSize()];
        });

        Route::post('/queue-probe/{probe}', static function (Request $request, string $probe): array {
            Queue::connection($request->query('connection'))->push(
                new QueueProbeJob($probe, storage_path($probe)),
                queue: $request->query('queue', 'mail'),
            );

            return ['queued' => true];
        });
    })->withMiddleware()->withExceptions()->create();

$app->scoped('propane.test.queue-scope', static fn () => new \stdClass);

$app->booted(static function () use ($app): void {
    if ($app->providerIsLoaded(HorizonServiceProvider::class)) {
        Horizon::auth(static fn (Request $request): bool => $request->header('X-Propane-Test') === 'show-dashboard');
    }

    $app['events']->listen(TaskReceived::class, static function (TaskReceived $event): void {
        $event->sandbox->instance('propane.test.octane-task', true);
    });
    $app['events']->listen(TaskTerminated::class, static function (TaskTerminated $event): void {
        touch($event->sandbox->storagePath('octane-task-terminated'));
    });
});

return $app;
