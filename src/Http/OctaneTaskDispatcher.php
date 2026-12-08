<?php

namespace Webong\Propane\Http;

use Closure;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Exceptions\TaskExceptionResult;
use Laravel\Octane\Exceptions\TaskTimeoutException;
use Laravel\Octane\Swoole\TaskResult;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;

final class OctaneTaskDispatcher implements DispatchesTasks
{
    public function __construct(private readonly string $socket) {}

    public function resolve(array $tasks, int $waitMilliseconds = 3000): array
    {
        $replies = $this->exchange($tasks, $waitMilliseconds, reply: true);
        if ($tasks !== [] && $replies === []) {
            throw TaskTimeoutException::after($waitMilliseconds);
        }

        foreach ($tasks as $key => $task) {
            if (! isset($replies[$key])) {
                $tasks[$key] = false;

                continue;
            }

            $result = unserialize($replies[$key]);
            if ($result instanceof TaskExceptionResult) {
                throw $result->getOriginal();
            }
            if (! $result instanceof TaskResult) {
                throw new RuntimeException('The Octane task worker returned an invalid result.');
            }

            $tasks[$key] = $result->result;
        }

        return $tasks;
    }

    public function dispatch(array $tasks): void
    {
        $this->exchange($tasks, max(1, (int) config('octane.max_execution_time', 30)) * 1000, reply: false);
    }

    private function exchange(array $tasks, int $waitMilliseconds, bool $reply): array
    {
        $deadline = hrtime(true) + $waitMilliseconds * 1_000_000;
        $messages = [];
        foreach ($tasks as $key => $task) {
            $messages[$key] = OctaneTaskPool::frame(pack('JC', $deadline, $reply ? 1 : 0).serialize(
                $task instanceof Closure ? new SerializableClosure($task) : $task
            ));

            if (strlen($messages[$key]) > OctaneTaskPool::MAX_MESSAGE_SIZE) {
                throw new RuntimeException('The serialized Octane task exceeds the 10 MiB message limit.');
            }
        }

        $streams = $keys = $outgoing = $incoming = $replies = [];

        try {
            foreach ($messages as $key => $message) {
                $stream = $this->connect($deadline, $waitMilliseconds);

                stream_set_blocking($stream, false);
                $id = (int) $stream;
                $streams[$id] = $stream;
                $keys[$id] = $key;
                $incoming[$id] = '';
                $sent = $this->write($stream, $message);
                if ($sent < strlen($message)) {
                    $outgoing[$id] = substr($message, $sent);
                } elseif (! $reply) {
                    fclose($stream);
                    unset($streams[$id]);
                }
            }
            unset($messages);

            while ($streams !== []) {
                $read = array_diff_key($streams, $outgoing);
                $write = array_intersect_key($streams, $outgoing);
                $except = null;
                $micros = (int) ceil(($deadline - hrtime(true)) / 1000);
                if ($micros <= 0) {
                    throw TaskTimeoutException::after($waitMilliseconds);
                }

                $ready = @stream_select($read, $write, $except, intdiv($micros, 1_000_000), $micros % 1_000_000);
                if ($ready === 0) {
                    throw TaskTimeoutException::after($waitMilliseconds);
                }
                if ($ready === false) {
                    throw new RuntimeException('Unable to wait for the Octane task pool.');
                }

                foreach ($write as $stream) {
                    $id = (int) $stream;
                    $sent = $this->write($stream, $outgoing[$id]);

                    if ($sent === strlen($outgoing[$id])) {
                        unset($outgoing[$id]);
                        if (! $reply) {
                            fclose($stream);
                            unset($streams[$id]);
                        }
                    } elseif ($sent > 0) {
                        $outgoing[$id] = substr($outgoing[$id], $sent);
                    }
                }

                foreach ($read as $stream) {
                    $id = (int) $stream;
                    $chunk = @fread($stream, 65536);
                    if ($chunk === false) {
                        throw new RuntimeException('Unable to read the Octane task result.');
                    }

                    $incoming[$id] .= $chunk;
                    $size = strlen($incoming[$id]) >= 4 ? unpack('N', $incoming[$id])[1] : 0;
                    if ($size > OctaneTaskPool::MAX_MESSAGE_SIZE || strlen($incoming[$id]) > OctaneTaskPool::MAX_MESSAGE_SIZE) {
                        throw new RuntimeException('The serialized Octane task result exceeds the 10 MiB message limit.');
                    }

                    if ($size > 4 && strlen($incoming[$id]) === $size) {
                        $replies[$keys[$id]] = substr($incoming[$id], 4);
                        fclose($stream);
                        unset($streams[$id], $incoming[$id]);
                    } elseif (feof($stream)) {
                        if (hrtime(true) >= $deadline) {
                            continue;
                        }

                        throw new RuntimeException('The Octane task worker disconnected before returning a result.');
                    }
                }
            }

            return $replies;
        } catch (TaskTimeoutException $exception) {
            if (! $reply) {
                throw $exception;
            }

            return $replies;
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    private function connect(int $deadline, int $waitMilliseconds)
    {
        while (($seconds = ($deadline - hrtime(true)) / 1_000_000_000) > 0) {
            $stream = @stream_socket_client('unix://'.$this->socket, $code, $error, timeout: $seconds);
            if ($stream !== false) {
                return $stream;
            }

            // The socket may be between listeners during a server startup or reload.
            if (! in_array($code, [2, 61, 111], true) && hrtime(true) < $deadline) {
                throw new RuntimeException("Unable to connect to the Octane task pool: $error");
            }

            usleep(min(5000, (int) ($seconds * 1_000_000)));
        }

        throw TaskTimeoutException::after($waitMilliseconds);
    }

    private function write($stream, string $message): int
    {
        $sent = @fwrite($stream, $message);
        if ($sent === false || ($sent === 0 && feof($stream))) {
            throw new RuntimeException('Unable to send a task to the Octane task pool.');
        }

        return $sent;
    }
}
