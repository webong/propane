<?php

namespace Webong\Propane\Scheduling;

use Illuminate\Console\Application;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\ProcessUtils;
use InvalidArgumentException;
use Webong\Propane\Queue\RoadRunnerConnection;
use Webong\Propane\Queue\WorkermanJobs;

final class DispatchScheduledCommand extends Command
{
    private const NAME = 'propane:schedule-dispatch';

    private const RUNNERS = ['workerman', 'roadrunner'];

    protected $signature = self::NAME.' {runner} {--connection=} {--queue=} {commandArguments*}';

    protected $description = 'Dispatch a scheduled Artisan command to a Propane queue runner';

    protected $hidden = true;

    public static function route(Event $event, string $runner, ?string $connection, ?string $queue): Event
    {
        $prefix = Application::formatCommandString('');
        if (! is_string($event->command) || ! str_starts_with($event->command, $prefix)) {
            throw new InvalidArgumentException('Assign a runner to an Artisan command defined with Schedule::command().');
        }

        $arguments = substr($event->command, strlen($prefix));
        if (str_starts_with($arguments.' ', self::NAME.' ')) {
            throw new InvalidArgumentException('This scheduled command already has a runner.');
        }

        $connection = self::queueConnection($runner, $connection);
        $dispatch = Application::formatCommandString(self::NAME.' '.$runner)
            .' '.ProcessUtils::escapeArgument('--connection='.$connection);
        if ($queue !== null) {
            $dispatch .= ' '.ProcessUtils::escapeArgument('--queue='.$queue);
        }

        // Let Laravel's scheduler shell expand the original arguments before queueing their argv values.
        $event->description ??= $arguments;
        $event->command = $dispatch.' -- '.$arguments;

        return $event;
    }

    public function handle(Dispatcher $bus): int
    {
        $connection = self::queueConnection($this->argument('runner'), $this->option('connection'));
        $bus->dispatch((new RunScheduledCommand($this->argument('commandArguments')))
            ->onConnection($connection)->onQueue($this->option('queue')));

        return self::SUCCESS;
    }

    private static function queueConnection(string $runner, ?string $connection): string
    {
        if (! in_array($runner, self::RUNNERS, true)) {
            $supported = implode(', ', self::RUNNERS);
            throw new InvalidArgumentException("Unsupported scheduled command runner [$runner]. Use one of [$supported].");
        }

        $connections = config('queue.connections', []);
        if ($connection === null) {
            $default = config('queue.default');
            if (($connections[$default]['runner'] ?? null) === $runner) {
                $connection = $default;
            } else {
                $names = array_keys(array_filter($connections, static fn ($options) => ($options['runner'] ?? null) === $runner));
                if ($names === []) {
                    throw new InvalidArgumentException("Configure a queue connection with runner [$runner] before assigning it to a scheduled command.");
                }
                if (count($names) > 1) {
                    throw new InvalidArgumentException("Multiple queue connections use runner [$runner]. Specify which connection to use for the scheduled command.");
                }

                $connection = (string) $names[0];
            }
        }

        if (! $connection || ($connections[$connection]['runner'] ?? null) !== $runner) {
            throw new InvalidArgumentException("Queue connection [$connection] must be configured with runner [$runner].");
        }

        if ($runner === 'workerman') {
            WorkermanJobs::ensureWorkerConnection($connection);
        } else {
            (new RoadRunnerConnection($connections[$connection]))->driver();
        }

        return $connection;
    }
}
