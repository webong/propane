<?php

namespace Webong\Propane\Scheduling;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\StreamOutput;

final class RunScheduledCommand implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly array $arguments) {}

    public function displayName(): string
    {
        return $this->arguments[0];
    }

    public function handle(Kernel $console): void
    {
        // Keep command output separate from the queue worker's JSON event stream.
        $input = new ArgvInput(['artisan', ...$this->arguments]);
        $input->setInteractive(false);
        $exitCode = $console->handle($input, new StreamOutput(STDERR));

        if ($exitCode !== 0) {
            throw new RuntimeException("Scheduled Artisan command [{$this->displayName()}] exited with code $exitCode.");
        }
    }
}
