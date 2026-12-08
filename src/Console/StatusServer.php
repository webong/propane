<?php

namespace Webong\Propane\Console;

use Laravel\Octane\Commands\StatusCommand;
use Webong\Propane\Http\FrankenPhpMetrics;

final class StatusServer extends StatusCommand
{
    use SelectsServer;

    public function handle()
    {
        $server = $this->managedServer();
        if ($server === null) {
            $result = parent::handle();
            if ((int) $result === self::SUCCESS
                && $this->selectedServer() === 'frankenphp'
                && config('octane.frankenphp.metrics') === true) {
                $wait = config('octane.frankenphp.wait_metrics') === true;
                $workers = app(FrankenPhpMetrics::class)->workers($wait);
                if ($workers === []) {
                    $this->components->warn('FrankenPHP worker metrics are unavailable.');
                } else {
                    $this->table(['Pool', 'Ready', 'Busy', 'Waiting', 'Restarts', ...($wait ? ['Avg wait', 'Max wait'] : [])], $workers);
                }
            }

            return $result;
        }

        if (! $server->running()) {
            $this->components->error('Octane server is not running.');

            return self::FAILURE;
        }

        $this->components->info('Octane server is running.');

        return self::SUCCESS;
    }
}
