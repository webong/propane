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

    public function __construct(private readonly string $plugin)
    {
        $this->process = new ForegroundProcess(storage_path("framework/propane/roadrunner-$plugin.json"));
    }

    public function start(
        array $options,
        string $rpc,
        string $environment,
        Closure $output,
        ?string $logLevel = null,
        array $workerEnvironment = [],
        ?Closure $shouldStop = null,
    ): int {
        return $this->process->run(
            fn () => $this->command($options, $rpc, $logLevel, $workerEnvironment !== []),
            ['APP_ENV' => $environment, 'APP_BASE_PATH' => base_path(), 'LARAVEL_OCTANE' => '1', ...$workerEnvironment],
            $output,
            ['rpc' => $rpc, 'consume' => $options['consume'] ?? []],
            $shouldStop,
        );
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

    private function command(array $options, string $rpc, ?string $logLevel, bool $artisanWorker): array
    {
        $binary = config('octane.roadrunner.binary');
        if ($binary) {
            $binary = str_starts_with($binary, '/') ? $binary : base_path($binary);
        } else {
            $binary = (new ExecutableFinder)->find('rr', null, [base_path()]);
        }

        if ($binary === null || ! is_executable($binary)) {
            throw new RuntimeException('The RoadRunner binary was not found. Set octane.roadrunner.binary in config/octane.php.');
        }

        $config = [
            'version' => '3',
            'rpc' => ['listen' => $rpc],
            'server' => [
                'command' => $this->workerCommand($artisanWorker),
                'relay' => 'pipes',
            ],
            $this->plugin => $options,
        ];

        foreach (['endure', 'logs'] as $section) {
            $value = config('octane.roadrunner.'.$section);
            if ($value !== null) {
                $config[$section] = $value;
            }
        }

        if ($logLevel !== null) {
            $config['logs']['level'] = $logLevel;
        }

        $directory = storage_path("framework/propane/roadrunner-{$this->plugin}");
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory, 0700);
        $path = $directory.'/.rr.yaml';
        $files->replace($path, Yaml::dump($config, 10, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE), 0600);

        return [$binary, '-w', base_path(), '-c', $path, 'serve'];
    }

    private function workerCommand(bool $artisanWorker): array
    {
        if ($artisanWorker) {
            return [PHP_BINARY, dirname(__DIR__, 2).'/bin/roadrunner-queue.php'];
        }

        return $this->plugin === 'http'
            ? [PHP_BINARY, config('octane.roadrunner.command', 'vendor/bin/roadrunner-worker')]
            : [PHP_BINARY, 'vendor/bin/rr-worker', 'start', '--laravel-path=.'];
    }
}
