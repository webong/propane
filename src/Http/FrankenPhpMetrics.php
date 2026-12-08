<?php

namespace Webong\Propane\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\FrankenPhp\ServerStateFile;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class FrankenPhpMetrics
{
    public function __construct(private readonly ServerStateFile $stateFile) {}

    public function recordWait(RequestReceived $event): void
    {
        $pool = $event->request->server('PROPANE_FRANKENPHP_POOL');
        $queuedAt = $event->request->server('PROPANE_FRANKENPHP_QUEUED_AT');
        if (! is_string($pool) || ! preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $pool)
            || ! is_string($queuedAt) || ! ctype_digit($queuedAt)) {
            return;
        }

        $wait = (int) floor(microtime(true) * 1000) - (int) $queuedAt;
        if ($wait < 0) {
            return;
        }

        $file = @fopen($this->waitPath($pool), 'c+');
        if ($file === false) {
            return;
        }

        try {
            if (! flock($file, LOCK_EX)) {
                return;
            }

            $pid = getmypid();
            [$count, $total, $max] = $this->readWait($file, $pid);
            rewind($file);
            if (ftruncate($file, 0)) {
                fwrite($file, sprintf('%d %d %d %d', $pid, $count + 1, $total + $wait, max($wait, $max)));
            }
        } finally {
            fclose($file);
        }
    }

    public function workers(bool $waitMetrics = false): array
    {
        $server = $this->stateFile->read();
        $state = $server['state'];
        $host = $state['adminHost'] ?? 'localhost';
        $port = filter_var($state['adminPort'] ?? 2019, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true) || $port === false) {
            return [];
        }
        $host = $host === '::1' ? '[::1]' : $host;

        try {
            $response = Http::timeout(1)->withoutRedirecting()->get("http://$host:$port/metrics");
        } catch (ConnectionException) {
            return [];
        }
        if (! $response->successful()) {
            return [];
        }

        preg_match_all(
            '/^frankenphp_(total_workers|ready_workers|busy_workers|worker_queue_depth|worker_restarts)\{worker="((?:[^"\\\\\r\n]|\\\\.)*)"\}[ \t]+(\d+)(?=[ \t]*$|[ \t])/m',
            $response->body(),
            $samples,
            PREG_SET_ORDER,
        );

        $workers = [];
        foreach ($samples as [, $metric, $name, $value]) {
            $workers[$name][$metric] = (int) $value;
        }
        ksort($workers, SORT_STRING);

        $rows = [];
        foreach ($workers as $name => $metrics) {
            $waiting = $metrics['worker_queue_depth'] ?? 0;
            // FrankenPHP’s busy counter includes requests waiting for a thread.
            $busy = max(0, ($metrics['busy_workers'] ?? 0) - $waiting);
            $rows[] = [
                OutputFormatter::escape(strtr((string) $name, ['\n' => ' ', '\"' => '"', '\\\\' => '\\'])),
                ($metrics['ready_workers'] ?? 0).'/'.($metrics['total_workers'] ?? 0),
                $busy,
                $waiting,
                $metrics['worker_restarts'] ?? 0,
                ...($waitMetrics ? $this->waitColumns((string) $name, (int) $server['masterProcessId']) : []),
            ];
        }

        return $rows;
    }

    private function waitColumns(string $pool, int $pid): array
    {
        $file = preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $pool) ? @fopen($this->waitPath($pool), 'r') : false;
        if ($file === false) {
            return ['-', '-'];
        }

        try {
            [$count, $total, $max] = flock($file, LOCK_SH) ? $this->readWait($file, $pid) : [0, 0, 0];

            return $count > 0 ? [sprintf('%.1f ms', $total / $count), $max.' ms'] : ['-', '-'];
        } finally {
            fclose($file);
        }
    }

    private function readWait($file, int $pid): array
    {
        $values = stream_get_contents($file, 100);
        if (! is_string($values) || ! preg_match('/\A(\d+) (\d+) (\d+) (\d+)\z/', $values, $parts)
            || (int) $parts[1] !== $pid) {
            return [0, 0, 0];
        }

        return [(int) $parts[2], (int) $parts[3], (int) $parts[4]];
    }

    private function waitPath(string $pool): string
    {
        return storage_path("framework/propane/frankenphp/wait-$pool");
    }
}
