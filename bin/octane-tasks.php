<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\Exceptions\TaskExceptionResult;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;
use Webong\Propane\Http\OctaneTaskPool;

[, $basePath, $socket, $workers, $maxTasks] = $argv;
require $basePath.'/vendor/autoload.php';

$workers = (int) $workers;
$maxTasks = (int) $maxTasks;
$parent = posix_getppid();
$stopping = false;
$shutdownSignals = [SIGINT, SIGTERM, SIGQUIT, SIGUSR1, SIGUSR2];
pcntl_async_signals(true);
foreach ($shutdownSignals as $signal) {
    pcntl_signal($signal, static function () use (&$stopping): void {
        $stopping = true;
    }, restart_syscalls: false);
}

// The supervisor owns the listener. Children inherit it and accept one task at a time.
@unlink($socket);
$listener = stream_socket_server('unix://'.$socket, $code, $message);
if ($listener === false) {
    fwrite(STDERR, "Unable to listen for Octane tasks: $message\n");
    exit(1);
}

$master = getmypid();
$children = [];

try {
    while (! $stopping && posix_getppid() === $parent) {
        while (($exited = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            unset($children[$exited]);
        }

        while (! $stopping && count($children) < $workers) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork an Octane task worker.');
            }
            if ($pid === 0) {
                runOctaneTasks($basePath, $listener, $master, $maxTasks, $stopping, $shutdownSignals);
                exit(0);
            }

            $children[$pid] = true;
        }

        usleep(20_000);
    }
} finally {
    // A forked child must never tear down the shared socket or signal its siblings.
    if (getmypid() === $master) {
        fclose($listener);
        @unlink($socket);
        foreach (array_keys($children) as $pid) {
            posix_kill($pid, SIGTERM);
        }

        $deadline = hrtime(true) + 3_000_000_000;
        while ($children !== [] && hrtime(true) < $deadline) {
            $pid = pcntl_waitpid(-1, $status, WNOHANG);
            if ($pid > 0) {
                unset($children[$pid]);
            } else {
                usleep(20_000);
            }
        }

        foreach (array_keys($children) as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }
}

function runOctaneTasks(string $basePath, $listener, int $master, int $maxTasks, bool &$stopping, array $shutdownSignals): void
{
    pcntl_signal(SIGALRM, SIG_DFL);

    $worker = new Worker(new ApplicationFactory($basePath), new class implements Client
    {
        public function marshalRequest(RequestContext $context): array
        {
            throw new LogicException('An Octane task worker handles callbacks only.');
        }

        public function respond(RequestContext $context, OctaneResponse $response): void
        {
            throw new LogicException('An Octane task worker handles callbacks only.');
        }

        public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
        {
            throw $e;
        }
    });
    $worker->boot();

    try {
        $tasks = 0;
        while (! $stopping && ($maxTasks === 0 || $tasks < $maxTasks) && posix_getppid() === $master) {
            $connection = @stream_socket_accept($listener, 0.2);
            if ($connection === false) {
                continue;
            }

            $previousSignals = null;
            try {
                stream_set_timeout($connection, 3);
                $header = stream_get_contents($connection, 4);
                if (! is_string($header) || strlen($header) !== 4) {
                    continue;
                }

                $size = unpack('N', $header)[1] - 4;
                if ($size <= 9 || $size + 4 > OctaneTaskPool::MAX_MESSAGE_SIZE) {
                    continue;
                }

                $message = stream_get_contents($connection, $size);
                if (! is_string($message) || strlen($message) !== $size) {
                    continue;
                }

                ['deadline' => $deadline, 'reply' => $reply] = unpack('Jdeadline/Creply', $message);
                $remaining = $deadline - hrtime(true);
                if ($stopping || $remaining <= 0) {
                    continue;
                }

                $tasks++;
                // Let a task finish during the supervisor's grace period without interrupting its I/O.
                pcntl_sigprocmask(SIG_BLOCK, $shutdownSignals, $previousSignals);
                pcntl_alarm(min(2_147_483_647, (int) ceil($remaining / 1_000_000_000)));
                try {
                    $result = $worker->handleTask(unserialize(substr($message, 9)));
                    $response = $reply ? OctaneTaskPool::frame(serialize($result)) : '';
                    if (strlen($response) > OctaneTaskPool::MAX_MESSAGE_SIZE) {
                        throw new RuntimeException('The serialized Octane task result exceeds the 10 MiB message limit.');
                    }
                } catch (Throwable $exception) {
                    $response = $reply ? OctaneTaskPool::frame(serialize(TaskExceptionResult::from($exception))) : '';
                } finally {
                    $worker->operationReleased();
                }

                while ($response !== '' && ($sent = @fwrite($connection, $response)) > 0) {
                    $response = substr($response, $sent);
                }
            } finally {
                pcntl_alarm(0);
                fclose($connection);
                if ($previousSignals !== null) {
                    pcntl_sigprocmask(SIG_SETMASK, $previousSignals);
                }
            }
        }
    } finally {
        $worker->terminate();
    }
}
