<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Webong\Propane\PropaneServiceProvider;
use Webong\Propane\Tests\Fixtures\QueueProbeJob;
use Webong\Propane\Tests\Fixtures\RecordJob;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([PropaneServiceProvider::class])
    ->withRouting(using: static function (): void {
        Route::match(['GET', 'POST'], '/probe', static function (Request $request): array {
            $previous = app()->bound('propane.test.request') ? app('propane.test.request') : null;
            app()->instance('propane.test.request', $request->input('value'));

            return ['pid' => getmypid(), 'value' => $request->input('value'), 'previous' => $previous];
        });

        Route::post('/enqueue', static function (): array {
            Queue::push(new RecordJob(storage_path('completed')));

            return ['queued' => true];
        });

        Route::post('/enqueue-delayed', static function (): array {
            $job = Queue::later(now()->addSeconds(30), new RecordJob(storage_path('delayed')));

            return ['queued' => is_string($job), 'delayed' => Queue::delayedSize()];
        });

        Route::post('/queue-probe/{probe}', static function (string $probe): array {
            Queue::push(new QueueProbeJob($probe, storage_path($probe)), queue: 'mail');

            return ['queued' => true];
        });
    })->withExceptions()->create();
