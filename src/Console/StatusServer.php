<?php

namespace Webong\Propane\Console;

use Laravel\Octane\Commands\StatusCommand;

final class StatusServer extends StatusCommand
{
    use SelectsServer;

    public function handle()
    {
        $server = $this->managedServer();
        if ($server === null) {
            return parent::handle();
        }

        if (! $server->running()) {
            $this->components->error('Octane server is not running.');

            return self::FAILURE;
        }

        $this->components->info('Octane server is running.');

        return self::SUCCESS;
    }
}
