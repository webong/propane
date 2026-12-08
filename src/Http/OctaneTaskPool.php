<?php

namespace Webong\Propane\Http;

use RuntimeException;

final class OctaneTaskPool
{
    public const MAX_MESSAGE_SIZE = 10 * 1024 * 1024;

    public const SOCKET_ENV = 'PROPANE_OCTANE_TASK_SOCKET';

    private readonly string $directory;

    public function __construct(private readonly int $workers, private readonly int $maxTasks)
    {
        $temp = sys_get_temp_dir();
        // Leave room for the Unix socket name and for RoadRunner's whitespace-split command.
        if (strlen($temp) > 68 || preg_match('/\s/', $temp)) {
            $temp = '/tmp';
        }
        $this->directory = $temp.'/propane-'.bin2hex(random_bytes(8));
        if (! mkdir($this->directory, 0700)) {
            throw new RuntimeException('Unable to create the private Octane task socket directory.');
        }
    }

    public function socket(): string
    {
        return $this->directory.'/tasks.sock';
    }

    public function command(string $basePath): array
    {
        return [
            PHP_BINARY, '-d', 'swow.enable=0', dirname(__DIR__, 2).'/bin/octane-tasks.php',
            $basePath, $this->socket(), (string) $this->workers, (string) $this->maxTasks,
        ];
    }

    public function close(): void
    {
        @unlink($this->socket());
        @unlink($this->directory.'/launch');
        @rmdir($this->directory);
    }

    public function serviceCommand(string $basePath): string
    {
        // Older RoadRunner Service plugins split the command on spaces, including quoted paths.
        $path = $this->directory.'/launch';
        $command = implode(' ', array_map('escapeshellarg', $this->command($basePath)));
        if (file_put_contents($path, "#!/bin/sh\nexec $command\n") === false) {
            throw new RuntimeException('Unable to write the RoadRunner task supervisor launcher.');
        }

        return '/bin/sh '.$path;
    }

    public static function frame(string $payload): string
    {
        return pack('N', 4 + strlen($payload)).$payload;
    }
}
