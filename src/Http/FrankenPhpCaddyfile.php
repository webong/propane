<?php

namespace Webong\Propane\Http;

use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;

final class FrankenPhpCaddyfile
{
    public function __construct(private readonly Filesystem $files) {}

    public function forStart(?string $explicitPath): ?string
    {
        $settings = config('octane.frankenphp') ?? [];

        return $settings === [] || $explicitPath ? null : $this->write($settings);
    }

    public function write(mixed $settings): string
    {
        if (! is_array($settings)) {
            throw new InvalidArgumentException('Set octane.frankenphp to an array.');
        }

        $threads = [];
        foreach (['num_threads', 'max_threads'] as $setting) {
            if (isset($settings[$setting])) {
                $value = $settings[$setting];
                $threads[] = $setting.' '.($setting === 'max_threads' && $value === 'auto'
                    ? 'auto'
                    : $this->positiveInteger($value, $setting));
            }
        }
        if (isset($settings['max_wait_time'])) {
            $wait = $settings['max_wait_time'];
            if (! is_string($wait) || ! preg_match('/\A(?:\d+(?:\.\d+)?(?:ms|s|m|h))+\z/', $wait)) {
                throw new InvalidArgumentException('Set octane.frankenphp.max_wait_time to a duration such as 2s.');
            }
            $threads[] = 'max_wait_time '.$wait;
        }

        $metrics = $settings['metrics'] ?? false;
        if (! is_bool($metrics)) {
            throw new InvalidArgumentException('Set octane.frankenphp.metrics to true or false.');
        }

        $waitMetrics = $settings['wait_metrics'] ?? false;
        if (! is_bool($waitMetrics) || ($waitMetrics && ! $metrics)) {
            throw new InvalidArgumentException('Set octane.frankenphp.wait_metrics to true only when metrics is enabled.');
        }

        $pools = $this->pools($settings['pools'] ?? [], $waitMetrics);
        $octane = InstalledVersions::getInstallPath('laravel/octane');
        $template = $octane.'/src/Commands/stubs/Caddyfile';
        if (! $this->files->isFile($template)) {
            throw new RuntimeException('Octane’s FrankenPHP Caddyfile was not found. Pass a custom --caddyfile.');
        }
        $template = $this->files->get($template);

        // Keep Octane's worker script, placeholders, logging, and static file routing.
        $config = str_replace("\tfrankenphp {", ($metrics ? "\tmetrics\n" : '')."\tfrankenphp {"
            .($threads === [] ? '' : "\n\t\t".implode("\n\t\t", $threads)), $template, $globalBlocks);
        $directive = '{$CADDY_SERVER_WORKER_DIRECTIVE}';
        $defaultEnv = $waitMetrics ? "\t\t\tenv PROPANE_FRANKENPHP_POOL default\n" : '';
        $config = str_replace("\t\t\t$directive", "\t\t\tname default\n".$defaultEnv."\t\t\t$directive", $config, $defaultWorkers);
        $waitEnv = $waitMetrics ? "\n\t\t\tenv PROPANE_FRANKENPHP_QUEUED_AT {time.now.unix_ms}" : '';
        $config = str_replace("\t\tphp_server {", "\t\tphp_server {".$waitEnv.$pools, $config, $httpBlocks);
        if ($globalBlocks !== 1 || $defaultWorkers !== 1 || $httpBlocks !== 1) {
            throw new RuntimeException('Propane could not adapt Octane’s FrankenPHP Caddyfile. Pass a custom --caddyfile.');
        }

        $directory = storage_path('framework/propane/frankenphp');
        $this->files->ensureDirectoryExists($directory, 0700);
        $path = $directory.'/Caddyfile';
        $this->files->replace($path, $config, 0600);

        return $path;
    }

    private function pools(mixed $pools, bool $waitMetrics): string
    {
        if (! is_array($pools)) {
            throw new InvalidArgumentException('Set octane.frankenphp.pools to an array of named pools.');
        }

        $config = '';
        foreach ($pools as $name => $pool) {
            if (! is_string($name) || $name === 'default' || ! preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $name)) {
                throw new InvalidArgumentException('Use a pool name starting with a letter and containing only letters, numbers, underscores or hyphens. The name default is reserved.');
            }

            $paths = $pool['paths'] ?? null;
            if (! is_array($paths) || $paths === []) {
                throw new InvalidArgumentException("Set octane.frankenphp.pools.$name.paths to a non-empty array.");
            }
            foreach ($paths as $path) {
                if (! is_string($path) || ! preg_match('#\A/[A-Za-z0-9/._%~-]*\*?\z#', $path)) {
                    throw new InvalidArgumentException("Set octane.frankenphp.pools.$name.paths to HTTP paths or prefixes such as /reports/*.");
                }
            }

            $workers = $this->positiveInteger($pool['workers'] ?? null, "pools.$name.workers");
            $limit = isset($pool['max_threads'])
                ? $this->positiveInteger($pool['max_threads'], "pools.$name.max_threads")
                : null;
            if ($limit !== null && $limit < $workers) {
                throw new InvalidArgumentException("Set octane.frankenphp.pools.$name.max_threads to at least its worker count.");
            }

            $matches = implode(' ', $paths);
            $worker = '{$APP_PUBLIC_PATH}/frankenphp-worker.php';
            $watch = '{$CADDY_SERVER_WATCH_DIRECTIVES}';
            $config .= "\n\t\t\tworker {\n\t\t\t\tfile \"$worker\"\n\t\t\t\tname $name"
                ."\n\t\t\t\tnum $workers"
                .($limit === null ? '' : "\n\t\t\t\tmax_threads $limit")
                .($waitMetrics ? "\n\t\t\t\tenv PROPANE_FRANKENPHP_POOL $name" : '')
                ."\n\t\t\t\tmatch $matches\n\t\t\t\t$watch\n\t\t\t}";
        }

        return $config;
    }

    private function positiveInteger(mixed $value, string $setting): int
    {
        $number = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($number === false) {
            throw new InvalidArgumentException("Set octane.frankenphp.$setting to a positive integer.");
        }

        return $number;
    }
}
