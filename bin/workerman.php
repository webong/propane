<?php

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker as OctaneWorker;
use Webong\Propane\Http\OctaneTaskDispatcher;
use Webong\Propane\Http\OctaneTaskPool;
use Webong\Propane\Http\WorkermanClient;
use Webong\Propane\Workerman\WorkerTimers;
use Workerman\Connection\TcpConnection;
use Workerman\Coroutine\Channel;
use Workerman\Events;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;
use Workerman\Worker;

[, , $basePath, $pidFile, $address, $workers, $maxRequests, $eventLoop, $taskWorkers] = $argv;
require $basePath.'/vendor/autoload.php';

Worker::$pidFile = $pidFile;
Worker::$logFile = dirname($pidFile).'/workerman.log';
$maxRequests = (int) $maxRequests;
$applications = new ApplicationFactory($basePath);
$tasks = $taskWorkers > 0 ? new OctaneTaskPool((int) $taskWorkers, $maxRequests) : null;
$master = getmypid();
if ($tasks !== null) {
    $taskSupervisor = new Worker;
    $taskSupervisor->name = 'Propane Task Supervisor';
    $taskSupervisor->eventLoop = Events\Select::class;
    $taskSupervisor->onWorkerStart = static function () use ($tasks, $basePath): void {
        $arguments = $tasks->command($basePath);
        $php = array_shift($arguments);
        pcntl_exec($php, $arguments);

        throw new RuntimeException('Unable to launch the Octane task supervisor.');
    };
    Worker::$onMasterStop = $tasks->close(...);
}

$server = new Worker('http://'.$address);
$server->name = 'Propane HTTP';
$server->count = (int) $workers;
$server->eventLoop = $eventLoop ?: null;

$client = new WorkermanClient;
$octane = new OctaneWorker($applications, $client);
$requests = 0;
$requestLock = null;
$stopping = false;

$release = static function () use ($octane, &$requestLock, &$stopping): void {
    if ($requestLock !== null && $stopping) {
        try {
            $octane->terminate();
        } finally {
            // Closing keeps queued items, so release the slot first for the graceful stop check.
            $requestLock->pop();
            $requestLock->close();
        }
    } else {
        $requestLock?->pop();
    }
};

$server->onWorkerStart = static function () use ($octane, $tasks, $release, &$requestLock, &$stopping): void {
    // Octane switches the process-wide container and facades for the current request.
    $requestLock = match (Worker::$eventLoopClass) {
        Events\Fiber::class, Events\Swoole::class, Events\Swow::class => new Channel(1),
        default => null,
    };
    $octane->boot($tasks === null ? [] : [DispatchesTasks::class => new OctaneTaskDispatcher($tasks->socket())]);
    WorkerTimers::start($octane->application(), static function (Closure $callback) use ($release, &$requestLock, &$stopping): void {
        if ($stopping || $requestLock?->length() || $requestLock?->push(true) === false) {
            return;
        }

        try {
            $callback();
        } catch (Throwable $exception) {
            report($exception);
        } finally {
            $release();
        }
    });
};

$server->onWorkerStop = static function (Worker $worker) use ($octane, &$requestLock, &$stopping): void {
    $stopping = true;
    // A coroutine request can still be finishing when Workerman starts shutdown.
    if (! $requestLock?->length()) {
        $octane->terminate();
    }

    if (Worker::getGracefulStop()) {
        // Workerman's graceful stop waits until every connection object is destroyed. An
        // exception trace retained after a request can keep one alive, and idle keep-alive
        // clients never disconnect, so exit once the active request finishes instead.
        Timer::repeat(0.01, static function () use ($worker, &$requestLock): void {
            if ($requestLock?->length()) {
                return;
            }

            foreach ($worker->connections as $connection) {
                $connection->close();
            }

            if ($worker->connections === []) {
                Worker::$globalEvent?->stop();
                try {
                    exit(0);
                } catch (Throwable) {
                    // Swoole reports exit() as an exception inside its event loop.
                }
            }
        });
    }
};

$server->onMessage = static function (TcpConnection $connection, Request $request) use ($client, $octane, $release, &$requests, $maxRequests, &$requestLock, &$stopping): void {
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
        $release();
        if ($recycle && ! $stopping) {
            Worker::stopAll();
        }
    }
};

try {
    Worker::runAll();
} finally {
    if (getmypid() === $master) {
        $tasks?->close();
    }
}
