<?php

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker as OctaneWorker;
use Webong\Propane\Http\WorkermanClient;
use Workerman\Connection\TcpConnection;
use Workerman\Coroutine\Channel;
use Workerman\Events;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

[, , $basePath, $pidFile, $address, $workers, $maxRequests] = $argv;
require $basePath.'/vendor/autoload.php';

Worker::$pidFile = $pidFile;
Worker::$logFile = dirname($pidFile).'/workerman.log';
$server = new Worker('http://'.$address);
$server->name = 'Propane HTTP';
$server->count = (int) $workers;
$server->eventLoop = $argv[7] ?? null;

$client = new WorkermanClient;
$octane = new OctaneWorker(new ApplicationFactory($basePath), $client);
$maxRequests = (int) $maxRequests;
$requests = 0;
$requestLock = null;
$stopping = false;

$server->onWorkerStart = static function () use ($octane, &$requestLock): void {
    // Octane switches the process-wide container and facades for the current request.
    $requestLock = match (Worker::$eventLoopClass) {
        Events\Fiber::class, Events\Swoole::class, Events\Swow::class => new Channel(1),
        default => null,
    };
    $octane->boot();
};

$server->onWorkerStop = static function () use ($octane, &$requestLock, &$stopping): void {
    $stopping = true;
    // A coroutine request can still be finishing when Workerman starts shutdown.
    if (! $requestLock?->length()) {
        $octane->terminate();
    }
};

$server->onMessage = static function (TcpConnection $connection, Request $request) use ($client, $octane, &$requests, $maxRequests, &$requestLock, &$stopping): void {
    if ($stopping || $requestLock?->push(true) === false) {
        $connection->close();

        return;
    }

    $recycle = false;
    try {
        if ($requestLock !== null && ($stopping || $requests >= $maxRequests
            || $connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED)) {
            $connection->close();

            return;
        }

        $recycle = ++$requests >= $maxRequests;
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
        }
    } finally {
        if ($requestLock !== null && $stopping) {
            try {
                $octane->terminate();
            } finally {
                $requestLock->close();
            }
        } else {
            $requestLock?->pop();
        }

        if ($recycle && ! $stopping) {
            Worker::stopAll();
        }
    }
};

Worker::runAll();
