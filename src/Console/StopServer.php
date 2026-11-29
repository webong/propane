<?php

namespace Webong\Propane\Console;

use Laravel\Octane\Commands\StopCommand;

final class StopServer extends StopCommand
{
    use SelectsServer;

    public function handle()
    {
        $server = $this->managedServer();
        if ($server === null) {
            return parent::handle();
        }

        if (! $server->stop()) {
            $this->components->error('The Propane-managed server is stopped or did not exit in time.');

            return self::FAILURE;
        }

        $this->components->info('Octane shutdown requested.');

        return self::SUCCESS;
    }
}
