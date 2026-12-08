<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Exceptions\TaskException;
use Laravel\Octane\Exceptions\TaskTimeoutException;
use Laravel\Octane\Facades\Octane;
use Webong\Propane\PropaneServiceProvider;
use Webong\Propane\Tests\Fixtures\QueueProbeJob;
use Webong\Propane\Tests\Fixtures\RecordJob;
use Workerman\Timer;
use Workerman\Worker;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withProviders([PropaneServiceProvider::class])
    ->withRouting(using: static function (): void {
        Route::match(['GET', 'POST'], '/probe/{pool?}', static function (Request $request): array {
            $previous = app()->bound('propane.test.request') ? app('propane.test.request') : null;
            app()->instance('propane.test.request', $request->input('value'));

            if ($request->boolean('hold')) {
                touch(storage_path('probe.waiting'));
                $release = storage_path('probe.release');
                $deadline = hrtime(true) + 5_000_000_000;
                while (! is_file($release)) {
                    if (hrtime(true) >= $deadline) {
                        throw new RuntimeException('The request probe did not receive its release signal.');
                    }
                    Timer::sleep(0.01);
                    clearstatcache(true, $release);
                }
            }

            return [
                'pid' => getmypid(),
                'value' => app('propane.test.request'),
                'previous' => $previous,
                'event_loop' => Worker::$eventLoopClass,
            ];
        });

        Route::post('/retain-exception', static function (): array {
            // Simulates an exception kept after the request, such as one held by an error reporter.
            try {
                throw new RuntimeException('Retained by the test.');
            } catch (RuntimeException $exception) {
                $GLOBALS['propane_test_retained_exception'] = $exception;
            }

            return ['retained' => true];
        });

        Route::post('/tasks/{operation}', static function (Request $request, string $operation): array {
            if ($operation === 'dispatch') {
                Octane::tasks()->dispatch([static fn () => touch(storage_path('dispatched-task'))]);

                return ['dispatched' => true];
            }

            app()->instance('propane.test.task-scope', 'http-request');
            $probe = static function (string $name, string $other): Closure {
                return static function () use ($name, $other): array {
                    $previous = app()->bound('propane.test.task-scope') ? app('propane.test.task-scope') : null;
                    app()->instance('propane.test.task-scope', $name);

                    touch(storage_path($name));
                    $deadline = hrtime(true) + 2_000_000_000;
                    while (! is_file(storage_path($other))) {
                        if (hrtime(true) >= $deadline) {
                            throw new RuntimeException('The other task did not run concurrently.');
                        }
                        usleep(2_000);
                        clearstatcache();
                    }

                    return [getmypid(), $previous, app('propane.test.octane-task')];
                };
            };

            try {
                $value = $request->input('value');
                $results = match ($operation) {
                    'pair' => Octane::concurrently([
                        'first' => $probe($value.'-first', $value.'-second'),
                        'second' => $probe($value.'-second', $value.'-first'),
                    ]),
                    'values' => Octane::concurrently([
                        3 => static fn () => null,
                        'false' => static fn () => false,
                    ]),
                    'large' => Octane::concurrently([
                        static fn () => strlen($value),
                        static fn () => str_repeat('x', 256_000),
                    ]),
                    'error' => Octane::concurrently([static fn () => throw new LogicException('task failed')]),
                    'cache' => Octane::concurrently([static fn () => Cache::store('roadrunner')->get('probe')]),
                    'partial' => Octane::concurrently([
                        'slow' => static fn () => usleep(250_000),
                        'fast' => static fn () => 42,
                    ], 75),
                    'timeout' => Octane::concurrently([static function (): void {
                        file_put_contents(storage_path('timed-out-task'), getmypid());
                        sleep(30);
                    }], 75),
                };
            } catch (TaskException $exception) {
                return ['error' => $exception->getClass(), 'message' => $exception->getMessage()];
            } catch (TaskTimeoutException) {
                return ['timeout' => true];
            }

            return ['pid' => getmypid(), 'scope' => app('propane.test.task-scope'), 'results' => $results];
        });

        Route::post('/cache', static function (Request $request): array {
            $cache = Cache::store('roadrunner');
            $previous = $cache->get('probe');
            if ($request->input('value') !== null) {
                $cache->put('probe', $request->input('value'), 60);
            }

            return ['pid' => getmypid(), 'previous' => $previous];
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
    }, commands: dirname(__DIR__).'/routes/console.php')->withMiddleware()->withExceptions()->create();

$app->scoped('propane.test.queue-scope', static fn () => new stdClass);
$app->alias('propane.test.queue-scope', stdClass::class);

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
