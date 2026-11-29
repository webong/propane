<?php

namespace Webong\Propane\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Spiral\RoadRunner\Jobs\Exception\JobsException;
use Webong\Propane\Queue\QueueRunner;

final class ManageJobs extends Command
{
    public function __construct(string $signature, string $description)
    {
        $this->signature = $signature;
        $this->description = $description;
        parent::__construct();
    }

    public function handle(QueueRunner $jobs): int
    {
        try {
            return match ($this->getName()) {
                'horizon' => $this->start($jobs),
                'horizon:status' => $this->status($jobs),
                'horizon:pause' => $this->setPaused($jobs, true),
                'horizon:continue' => $this->setPaused($jobs, false),
                'horizon:terminate' => $this->stop($jobs),
            };
        } catch (JobsException | RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function start(QueueRunner $jobs): int
    {
        $this->trap([SIGTERM, SIGINT, SIGHUP], $jobs->stopChild(...));

        return $jobs->start(
            $this->option('environment') ?? config('horizon.env') ?? $this->laravel->environment(),
            fn ($type, $line) => $this->output->write($line),
        );
    }

    private function status(QueueRunner $jobs): int
    {
        $this->table(['Queue', 'Status'], $jobs->status());

        return self::SUCCESS;
    }

    private function setPaused(QueueRunner $jobs, bool $paused): int
    {
        $jobs->setPaused($paused);
        $this->components->info($paused ? 'Queue runner paused.' : 'Queue runner resumed.');

        return self::SUCCESS;
    }

    private function stop(QueueRunner $jobs): int
    {
        if (! $jobs->stop($this->option('wait'))) {
            $this->components->error('The queue runner is stopped or did not exit in time.');

            return self::FAILURE;
        }

        $this->components->info('Termination signal sent to the queue runner.');

        return self::SUCCESS;
    }
}
