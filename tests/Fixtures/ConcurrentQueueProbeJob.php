<?php

namespace Webong\Propane\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use stdClass;
use Throwable;

final class ConcurrentQueueProbeJob implements ShouldQueue
{
    use InteractsWithQueue;

    public function __construct(
        private readonly string $name,
        private readonly string $path,
        public int $timeout,
        public bool $failOnTimeout = false,
    ) {}

    public function handle(stdClass $state): void
    {
        $previous = $state->name ?? null;
        $state->name = $this->name;
        Config::set('propane.test.job', $this->name);
        $startedAt = hrtime(true);
        file_put_contents($this->path.'.started', (string) $startedAt);

        if ($this->name === 'retry' && $this->attempts() === 1) {
            file_put_contents($this->path.'.first-attempt', (string) $startedAt);
            usleep(100_000);
            throw new RuntimeException('Retry the concurrent job.');
        }

        if ($this->name === 'overlap') {
            $otherJob = dirname($this->path).'/slow.failed';
            while (! is_file($otherJob)) {
                usleep(20_000);
                clearstatcache(true, $otherJob);
            }
        } else {
            usleep($this->name === 'slow' ? 5_000_000 : 50_000);
        }

        file_put_contents($this->path, json_encode([
            'pid' => getmypid(),
            'started' => $startedAt,
            'finished' => hrtime(true),
            'previous' => $previous,
            'state' => app('propane.test.queue-scope')->name,
            'facade' => Config::get('propane.test.job'),
            'config' => config('propane.test.job'),
            'attempts' => $this->attempts(),
        ], JSON_THROW_ON_ERROR));
    }

    public function failed(Throwable $exception): void
    {
        file_put_contents($this->path.'.failed', json_encode([
            'pid' => getmypid(),
            'at' => hrtime(true),
            'exception' => $exception::class,
        ], JSON_THROW_ON_ERROR));
    }
}
