<?php

namespace Webong\Propane\Console;

use Illuminate\Console\OutputStyle;
use Illuminate\Queue\Console\WorkCommand;
use RuntimeException;
use Spiral\RoadRunner\Jobs\Exception\JobsException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;
use Webong\Propane\Queue\RoadRunnerJobs;
use Webong\Propane\Queue\RoadRunnerWorkSession;

final class WorkQueue extends WorkCommand
{
    public function handle()
    {
        $connection = $this->argument('connection') ?: config('queue.default');
        if ((config('queue.connections', [])[$connection]['driver'] ?? null) !== 'roadrunner') {
            return parent::handle();
        }

        if ($this->option('once') && $this->downForMaintenance()) {
            $this->worker->sleep($this->option('sleep'));

            return self::SUCCESS;
        }

        $queues = array_values(array_unique(array_map('trim', explode(',', $this->getQueue($connection)))));
        if (in_array('', $queues, true)) {
            $this->components->error('Queue names must not be empty.');

            return self::FAILURE;
        }

        $session = null;
        try {
            $json = $this->outputUsingJson();
            $session = RoadRunnerWorkSession::create($connection, $queues, $this->gatherWorkerOptions(), $this->option('once'), $json, $this->output);
            $jobs = new RoadRunnerJobs($connection);
            $this->trap([SIGTERM, SIGINT, SIGHUP], $jobs->stopChild(...));
            $runtimeOutput = $json ? $this->output->getErrorStyle() : $this->output;

            $exit = $jobs->start(
                $this->laravel->environment(),
                fn ($type, $line) => $runtimeOutput->write($line, false, OutputInterface::OUTPUT_RAW),
                $session,
            );

            return $exit === self::SUCCESS ? $session->exitCode() ?? $exit : $exit;
        } catch (JobsException | RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $session?->close();
        }
    }

    public function reportWorkerEvents(OutputInterface $output, bool $json): void
    {
        $this->input = new ArrayInput(['--json' => $json], $this->getDefinition());
        $this->output = new OutputStyle($this->input, $output);
        $this->listenForEvents();
    }
}
