<?php

use Swoole\Thread;
use Webong\Propane\Queue\WorkermanConcurrentJobs;
use Webong\Propane\Queue\WorkermanQueueApplication;

$arguments = Thread::getArguments();
if ($arguments === null) {
    [, $basePath, $pauseFile, $encodedOptions, $concurrency] = $argv;
    $stopping = false;
    pcntl_async_signals(false);
    $signals = [SIGQUIT, SIGTERM, SIGINT];
    foreach ($signals as $signal) {
        pcntl_signal($signal, static function () use (&$stopping): void {
            $stopping = true;
        }, false);
    }
    pcntl_sigprocmask(SIG_UNBLOCK, $signals);
} else {
    [$basePath, $pauseFile, $encodedOptions, $stop, $entered] = $arguments;
    $entered->set(1);
}

require $basePath.'/vendor/autoload.php';
$options = json_decode($encodedOptions, true, flags: JSON_THROW_ON_ERROR);

if ($arguments === null) {
    pcntl_signal_dispatch();
    $shouldStop = static function () use (&$stopping): bool {
        return $stopping;
    };
    exit($shouldStop() ? 0 : WorkermanConcurrentJobs::run($basePath, $pauseFile, $options, (int) $concurrency, $shouldStop));
}

$status = 1;
Swoole\Coroutine\run(static function () use (&$status, $basePath, $pauseFile, $options, $stop): void {
    $status = WorkermanQueueApplication::run(
        $basePath, $pauseFile, $options, static fn () => $stop->get() !== 0, threaded: true,
    );
});
exit($status);
