<?php

use Swoole\Thread;
use Webong\Propane\Queue\WorkermanQueueLaunch;

$arguments = Thread::getArguments();
$basePath = $arguments[0] ?? $argv[1];
require $basePath.'/vendor/autoload.php';

exit(WorkermanQueueLaunch::runThreadEntry($argv, $arguments));
