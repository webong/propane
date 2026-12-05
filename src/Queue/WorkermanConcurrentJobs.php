<?php

namespace Webong\Propane\Queue;

use Closure;
use RuntimeException;
use Swoole\Runtime;
use Swoole\Thread;
use Swoole\Thread\Atomic;

final class WorkermanConcurrentJobs
{
    public static function launch(string $basePath, string $pauseFile, array $options, int $concurrency): never
    {
        // Start the thread supervisor outside Workerman's event loop, retaining the worker PID.
        $arguments = [
            dirname(__DIR__, 2).'/bin/workerman-queue-thread.php',
            $basePath, $pauseFile, json_encode($options, JSON_THROW_ON_ERROR), (string) $concurrency,
        ];
        if (! pcntl_sigprocmask(SIG_BLOCK, [SIGQUIT, SIGTERM, SIGINT], $previousMask)) {
            throw new RuntimeException('Unable to block shutdown signals while launching the queue threads.');
        }

        try {
            pcntl_exec(PHP_BINARY, $arguments);
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $previousMask);
        }

        throw new RuntimeException('Unable to launch the queue thread supervisor.');
    }

    public static function run(string $basePath, string $pauseFile, array $options, int $concurrency, Closure $stopping): int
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
            if (! pcntl_sigprocmask(SIG_BLOCK, [SIGQUIT, SIGTERM, SIGINT, SIGUSR2, SIGCONT], $previousMask)) {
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
