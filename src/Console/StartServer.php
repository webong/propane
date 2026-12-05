<?php

namespace Webong\Propane\Console;

use InvalidArgumentException;
use Laravel\Octane\Commands\StartCommand;
use RuntimeException;
use Webong\Propane\Http\FrankenPhpCaddyfile;
use Webong\Propane\Http\RoadRunnerServer;
use Webong\Propane\Http\WorkermanServer;

final class StartServer extends StartCommand
{
    use SelectsServer;

    private RoadRunnerServer | WorkermanServer | null $server = null;

    public function handle()
    {
        $this->server = $this->managedServer();
        if ($this->server === null) {
            return parent::handle();
        }

        $unsupported = ['admin-port', 'task-workers', 'rr-config', 'caddyfile', 'https', 'http-redirect', 'watch', 'poll'];
        if ($this->server instanceof WorkermanServer) {
            array_push($unsupported, 'rpc-host', 'rpc-port', 'log-level');
        }

        foreach ($unsupported as $option) {
            if ($this->option($option) !== null && $this->option($option) !== false) {
                $this->components->error("The --$option option is unavailable for the Propane-managed server.");

                return self::FAILURE;
            }
        }

        $arguments = [
            $this->getHost(),
            (string) $this->getPort(),
            (string) ($this->option('workers') ?? config('octane.workers', 'auto')),
            (string) ($this->option('max-requests') ?? config('octane.max_requests', 500)),
            fn ($type, $line) => $this->output->write($line),
        ];

        try {
            return $this->server instanceof RoadRunnerServer
                ? $this->server->start(...$arguments, rpcHost: $this->option('rpc-host'), rpcPort: $this->option('rpc-port'), logLevel: $this->option('log-level'))
                : $this->server->start(...$arguments);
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
        $settings = config('octane.frankenphp') ?? [];
        if ($settings === [] || $this->option('caddyfile')) {
            return parent::startFrankenPhpServer();
        }

        try {
            $path = app(FrankenPhpCaddyfile::class)->write($settings);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->input->setOption('caddyfile', $path);

        return parent::startFrankenPhpServer();
    }
}
