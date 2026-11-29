<?php

namespace Webong\Propane\Console;

use Laravel\Octane\Commands\ReloadCommand;

final class ReloadServer extends ReloadCommand
{
    use SelectsServer;

    public function handle()
    {
        $server = $this->managedServer();
        if ($server === null) {
            return parent::handle();
        }

        if (! $server->reload()) {
            $this->components->error('The Propane-managed server is not running or could not be signalled.');

            return self::FAILURE;
        }

        $this->components->info('Reloading Octane workers.');

        return self::SUCCESS;
    }
}
