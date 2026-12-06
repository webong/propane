<?php

namespace Webong\Propane\Queue;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Swoole\Runtime;
use Swoole\Thread;
use Swoole\Thread\Atomic;
use Webong\Propane\Workerman\EventLoop;
use Workerman\Events;
use Workerman\Worker;

final class WorkermanQueueLaunch
{
    private const SHUTDOWN_SIGNALS = [SIGQUIT, SIGTERM, SIGINT];

    public static function command(array $options, array $pool, string $directory, string $pauseFile, bool $standalone): array
    {
        $connection = $pool['connection'];
        $definition = config('queue.connections', [])[$connection];
        $configuredConcurrency = $definition['concurrency'] ?? 1;
        $concurrency = filter_var($configuredConcurrency, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($concurrency === false || is_bool($configuredConcurrency)) {
            throw new InvalidArgumentException("Set queue.connections.$connection.concurrency to a positive integer.");
        }

        $concurrency = empty($options['--once']) ? $concurrency : 1;
        $eventLoopName = $definition['event_loop'] ?? 'select';
        if ($concurrency > 1 && (! class_exists(Thread::class, false) || version_compare(phpversion('swoole'), '6.2.0', '<'))) {
            throw new RuntimeException('Concurrent Workerman queues require PHP with Zend Thread Safety and Swoole 6.2 or newer with thread support.');
        }
        if ($concurrency > 1 && $eventLoopName === 'swow') {
            throw new InvalidArgumentException("The Swow event loop cannot run Swoole threads. Check queue.connections.$connection.event_loop.");
        }

        $launch = [
            'pidFile' => $directory.'/workerman-jobs.pid',
            'pauseFile' => $pauseFile,
            'standalone' => $standalone,
            'name' => $pool['name'],
            'workers' => $pool['workers'],
            'concurrency' => $concurrency,
            'options' => $options,
            'eventLoop' => EventLoop::resolve($eventLoopName, "queue.connections.$connection.event_loop"),
        ];

        return [PHP_BINARY, dirname(__DIR__, 2).'/bin/workerman-queue.php', 'start', base_path(), json_encode($launch, JSON_THROW_ON_ERROR)];
    }

    public static function runMaster(string $basePath, string $payload): void
    {
        $launch = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        Worker::$pidFile = $launch['pidFile'];
        Worker::$logFile = dirname($launch['pidFile']).'/workerman-jobs.log';

        if ($launch['standalone']) {
            // Propagate Laravel's exit status when the standalone worker exits.
            $exitCode = 0;
            Worker::$outputStream = STDERR;
            Worker::$onWorkerExit = static function (Worker $worker, int $status) use (&$exitCode): void {
                $exitCode = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + pcntl_wtermsig($status);
                Worker::stopAll();
            };
            Worker::$onMasterStop = static function () use (&$exitCode): never {
                exit($exitCode);
            };
        }

        $worker = new Worker;
        $worker->name = 'Propane queue '.$launch['name'];
        $worker->count = $launch['workers'];
        $worker->eventLoop = $launch['eventLoop'];
        $worker->onWorkerStart = static function () use ($basePath, $launch): void {
            if ($launch['concurrency'] > 1) {
                self::replaceWorker($basePath, $launch['pauseFile'], $launch['options'], $launch['concurrency']);
            }

            // Laravel handles these signals while a job or the queue poll is running.
            $loop = Worker::getEventLoop();
            foreach ([...self::SHUTDOWN_SIGNALS, SIGUSR2] as $signal) {
                $loop->offSignal($signal);
            }
            $shouldStop = self::stopOnSignal(async: true);
            $status = WorkermanQueueApplication::run($basePath, $launch['pauseFile'], $launch['options'], $shouldStop);

            if ($loop instanceof Events\Swoole || $loop instanceof Events\Swow) {
                // In these loops exit() inside a coroutine does not exit the PHP worker.
                if ($status !== 0) {
                    register_shutdown_function(static fn () => exit($status));
                }
                Worker::stopAll();

                return;
            }

            exit($status);
        };

        Worker::runAll();
    }

    public static function runThreadEntry(array $argv, ?array $threadArguments): int
    {
        if ($threadArguments === null) {
            [, $basePath, $pauseFile, $payload, $concurrency] = $argv;
            $shouldStop = self::stopOnSignal(async: false);
            pcntl_sigprocmask(SIG_UNBLOCK, self::SHUTDOWN_SIGNALS);
            pcntl_signal_dispatch();
            $options = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

            return $shouldStop() ? 0 : self::superviseThreads($basePath, $pauseFile, $options, (int) $concurrency, $shouldStop);
        }

        [$basePath, $pauseFile, $payload, $stop, $entered] = $threadArguments;
        $entered->set(1);
        $options = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $status = 1;
        \Swoole\Coroutine\run(static function () use (&$status, $basePath, $pauseFile, $options, $stop): void {
            $status = WorkermanQueueApplication::run(
                $basePath, $pauseFile, $options, static fn () => $stop->get() !== 0, threaded: true,
            );
        });

        return $status;
    }

    private static function stopOnSignal(bool $async): Closure
    {
        $stopping = false;
        pcntl_async_signals($async);
        foreach (self::SHUTDOWN_SIGNALS as $signal) {
            pcntl_signal($signal, static function () use (&$stopping): void {
                $stopping = true;
            }, $async);
        }

        return static function () use (&$stopping): bool {
            return $stopping;
        };
    }

    private static function replaceWorker(string $basePath, string $pauseFile, array $options, int $concurrency): never
    {
        // Start the thread supervisor outside Workerman's event loop, retaining the worker PID.
        $arguments = [
            dirname(__DIR__, 2).'/bin/workerman-queue-thread.php',
            $basePath, $pauseFile, json_encode($options, JSON_THROW_ON_ERROR), (string) $concurrency,
        ];
        if (! pcntl_sigprocmask(SIG_BLOCK, self::SHUTDOWN_SIGNALS, $previousMask)) {
            throw new RuntimeException('Unable to block shutdown signals while launching the queue threads.');
        }

        try {
            pcntl_exec(PHP_BINARY, $arguments);
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $previousMask);
        }

        throw new RuntimeException('Unable to launch the queue thread supervisor.');
    }

    private static function superviseThreads(string $basePath, string $pauseFile, array $options, int $concurrency, Closure $stopping): int
    {
        if (! Runtime::enableCoroutine(SWOOLE_HOOK_ALL)) {
            throw new RuntimeException('Unable to enable Swoole I/O hooks before starting the queue threads.');
        }

        $stop = new Atomic(0);
        $threads = [];
        $status = 0;
        $maxJobs = (int) ($options['--max-jobs'] ?? 0);
        $count = $maxJobs > 0 ? min($concurrency, $maxJobs) : $concurrency;

        try {
            // Thread creation inherits the signal mask. Workerman owns shutdown signals.
            if (! pcntl_sigprocmask(SIG_BLOCK, [...self::SHUTDOWN_SIGNALS, SIGUSR2, SIGCONT], $previousMask)) {
                throw new RuntimeException('Unable to block worker signals while starting the queue threads.');
            }

            try {
                for ($index = 0; $index < $count; $index++) {
                    if ($stopping()) {
                        break;
                    }

                    $threadOptions = $options;
                    if ($maxJobs > 0) {
                        $threadOptions['--max-jobs'] = intdiv($maxJobs, $count) + (int) ($index < $maxJobs % $count);
                    }

                    $entered = new Atomic(0);
                    $threads[$index] = [
                        new Thread(
                            dirname(__DIR__, 2).'/bin/workerman-queue-thread.php',
                            $basePath, $pauseFile, json_encode($threadOptions, JSON_THROW_ON_ERROR), $stop, $entered,
                        ),
                        $entered,
                    ];
                }
            } finally {
                pcntl_sigprocmask(SIG_SETMASK, $previousMask);
            }

            while ($threads !== []) {
                pcntl_signal_dispatch();
                if ($stopping() || $status !== 0) {
                    $stop->set(1);
                }

                foreach ($threads as $index => [$thread, $entered]) {
                    // isAlive() is also false before the new thread enters its PHP runtime.
                    if (! $thread->isAlive() && ($entered->get() !== 0 || $thread->getExitStatus() !== 0)) {
                        $thread->join();
                        $status = $status ?: $thread->getExitStatus();
                        unset($threads[$index]);
                    }
                }

                if ($threads !== []) {
                    usleep(20_000);
                }
            }
        } finally {
            $stop->set(1);
            foreach ($threads as [$thread]) {
                $thread->join();
            }
        }

        return $status;
    }
}
