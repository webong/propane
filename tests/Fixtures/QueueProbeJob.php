<?php

namespace Webong\Propane\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Workerman\Worker;

final class QueueProbeJob implements ShouldQueue
{
    use InteractsWithQueue;

    public function __construct(private readonly string $probe, private readonly string $path) {}

    public function handle(): void
    {
        $scope = app('propane.test.queue-scope');
        $previousScope = $scope->probe ?? null;
        $scope->probe = $this->probe;

        if ($this->probe === 'retry' && $this->attempts() === 1) {
            file_put_contents($this->path.'.first-attempt', (string) getmypid());
            throw new RuntimeException('Retry the queue probe.');
        }

        if ($this->probe === 'drain') {
            touch($this->path.'.started');
            $deadline = hrtime(true) + 10_000_000_000;
            while (! is_file($this->path.'.release')) {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('The test did not release its running job.');
                }

                usleep(20_000);
                clearstatcache(true, $this->path.'.release');
            }
        }

        file_put_contents($this->path, json_encode([
            'pid' => getmypid(),
            'event_loop' => class_exists(Worker::class, false) ? Worker::$eventLoopClass : null,
            'attempts' => $this->attempts(),
            'connection' => $this->job->getConnectionName(),
            'queue' => $this->job->getQueue(),
            'previousScope' => $previousScope,
            'octaneTask' => app()->bound('propane.test.octane-task'),
        ], JSON_THROW_ON_ERROR));
    }
}
