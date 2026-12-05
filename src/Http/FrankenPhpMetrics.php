<?php

namespace Webong\Propane\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Octane\FrankenPhp\ServerStateFile;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class FrankenPhpMetrics
{
    public function __construct(private readonly ServerStateFile $stateFile) {}

    public function workers(): array
    {
        $state = $this->stateFile->read()['state'];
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
            ];
        }

        return $rows;
    }
}
