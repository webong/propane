<?php

use Webong\Propane\Queue\WorkermanQueueLaunch;

[, , $basePath, $payload] = $argv;
require $basePath.'/vendor/autoload.php';

WorkermanQueueLaunch::runMaster($basePath, $payload);
