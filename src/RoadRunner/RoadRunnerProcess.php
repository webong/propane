<?php

namespace Webong\Propane\RoadRunner;

use Closure;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Yaml\Yaml;
use Webong\Propane\Process\ForegroundProcess;

final class RoadRunnerProcess
{
    private readonly ForegroundProcess $process;

    public function __construct(private readonly string $plugin, private readonly ?string $connection = null)
    {
        $statePath = $connection === null
            ? storage_path("framework/propane/roadrunner-$plugin.json")
            : $this->directory().'/process.json';
        $this->process = new ForegroundProcess($statePath);
    }

    public function directory(): string
    {
        $directory = storage_path("framework/propane/roadrunner-$this->plugin");

        return $this->connection === null ? $directory : $directory.'/connection-'.rawurlencode($this->connection);
    }

    public function start(
        array $options,
        string $rpc,
        string $environment,
        Closure $output,
        array $runtime,
        ?string $logLevel = null,
        array $workerEnvironment = [],
        ?Closure $shouldStop = null,
        array $metadata = [],
        array $pluginSections = [],
        ?Closure $monitor = null,
    ): int {
        return $this->process->run(
            fn () => $this->command($options, $rpc, $runtime, $logLevel, $pluginSections),
            [
                'APP_ENV' => $environment,
                'APP_BASE_PATH' => base_path(),
                'LARAVEL_OCTANE' => $this->plugin === 'http' ? '1' : false,
                ...$workerEnvironment,
            ],
            $output,
            ['rpc' => $rpc, 'consume' => $options['consume'] ?? []] + $metadata,
            $shouldStop,
            $monitor,
        );
    }

    public function state(): ?array
    {
        return $this->process->state();
    }

    public function rpc(): ?string
    {
        return $this->process->state()['metadata']['rpc'] ?? null;
    }

    public function consuming(): array
    {
        return $this->process->state()['metadata']['consume'] ?? [];
    }

    public function stop(int $wait): bool
    {
        return $this->process->stop(SIGTERM, $wait);
    }

    public function stopChild(): void
    {
        $this->process->stopChild(SIGTERM);
    }

    private function command(array $options, string $rpc, array $runtime, ?string $logLevel, array $pluginSections): array
    {
        $binary = $runtime['binary'] ?? null;
        if ($binary) {
            $binary = str_starts_with($binary, '/') ? $binary : base_path($binary);
        } else {
            $binary = (new ExecutableFinder)->find('rr', null, [base_path()]);
        }

        if ($binary === null || ! is_executable($binary)) {
            $setting = $this->plugin === 'http' ? 'octane.roadrunner.binary' : 'binary on the RoadRunner queue connection';
            throw new RuntimeException("The RoadRunner binary was not found. Set $setting or install rr on PATH.");
        }

        $config = [
            'version' => '3',
            'rpc' => ['listen' => $rpc],
            'server' => [
                'command' => [PHP_BINARY, $runtime['command']],
                'relay' => 'pipes',
            ],
            ...$pluginSections,
            $this->plugin => $options,
        ];

        foreach (['endure', 'logs'] as $section) {
            if (isset($runtime[$section])) {
                $config[$section] = $runtime[$section];
            }
        }

        if ($logLevel !== null) {
            $config['logs']['level'] = $logLevel;
        }

        $directory = $this->directory();
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory, 0700);
        $path = $directory.'/.rr.yaml';
        $files->replace($path, Yaml::dump($config, 10, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE), 0600);

        return [$binary, '-w', base_path(), '-c', $path, 'serve'];
    }
}
