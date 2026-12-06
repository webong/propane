<?php

namespace Webong\Propane\Console;

use InvalidArgumentException;
use Laravel\Octane\Commands\StartCommand;
use RuntimeException;
use Webong\Propane\Http\FrankenPhpCaddyfile;
use Webong\Propane\Http\ManagedOctaneServer;
use Webong\Propane\Http\OctaneStartOptions;

final class StartServer extends StartCommand
{
    use SelectsServer;

    private ?ManagedOctaneServer $server = null;

    public function handle()
    {
        $this->server = $this->managedServer();
        if ($this->server === null) {
            return parent::handle();
        }

        $options = new OctaneStartOptions(
            $this->getHost(),
            (string) $this->getPort(),
            (string) ($this->option('workers') ?? config('octane.workers', 'auto')),
            (string) ($this->option('max-requests') ?? config('octane.max_requests', 500)),
            $this->input->getOptions(),
        );

        try {
            return $this->server->start($options, fn ($type, $line) => $this->output->write($line));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if ($this->server === null && $this->managedServer() === null) {
            return parent::handleSignal($signal, $previousExitCode);
        }

        $this->server?->stopChild();

        return false;
    }

    protected function startFrankenPhpServer()
    {
        try {
            $path = app(FrankenPhpCaddyfile::class)->forStart($this->option('caddyfile'));
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($path !== null) {
            $this->input->setOption('caddyfile', $path);
        }

        return parent::startFrankenPhpServer();
    }
}
