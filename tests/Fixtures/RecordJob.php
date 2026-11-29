<?php

namespace Webong\Propane\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;

final class RecordJob implements ShouldQueue
{
    public function __construct(private readonly string $file) {}

    public function handle(): void
    {
        file_put_contents($this->file, 'processed');
    }
}
