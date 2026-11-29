<?php

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker as OctaneWorker;
use Webong\Propane\Http\WorkermanClient;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

[, , $basePath, $pidFile, $address, $workers, $maxRequests] = $argv;
require $basePath.'/vendor/autoload.php';

Worker::$pidFile = $pidFile;
Worker::$logFile = dirname($pidFile).'/workerman.log';
$server = new Worker('http://'.$address);
$server->name = 'Propane HTTP';
$server->count = (int) $workers;

$client = new WorkermanClient;
$octane = new OctaneWorker(new ApplicationFactory($basePath), $client);
$requests = 0;
$server->onWorkerStart = static function () use ($octane): void {
    $octane->boot();
};
$server->onWorkerStop = $octane->terminate(...);
$server->onMessage = static function (TcpConnection $connection, Request $request) use ($client, $octane, &$requests, $maxRequests): void {
    $recycle = ++$requests >= (int) $maxRequests;
    $context = new RequestContext([
        'connection' => $connection,
        'request' => $request,
        'recycle' => $recycle,
    ]);

    try {
        [$illuminateRequest, $context] = $client->marshalRequest($context);
        $octane->handle($illuminateRequest, $context);
    } finally {
        $octane->operationReleased();
        if ($recycle) {
            Worker::stopAll();
        }
    }
};

Worker::runAll();
