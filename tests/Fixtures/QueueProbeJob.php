<?php

namespace Webong\Propane\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class QueueProbeJob implements ShouldQueue
{
    use InteractsWithQueue;

    public function __construct(private readonly string $probe, private readonly string $path) {}

    public function handle(): void
    {
        if ($this->probe === 'retry' && $this->attempts() === 1) {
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
            'attempts' => $this->attempts(),
            'connection' => $this->job->getConnectionName(),
            'queue' => $this->job->getQueue(),
        ], JSON_THROW_ON_ERROR));
    }
}
