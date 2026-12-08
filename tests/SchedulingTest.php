<?php

namespace Webong\Propane\Tests;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;

final class SchedulingTest extends TestCase
{
    public function test_selected_scheduled_commands_run_on_workerman(): void
    {
        $this->env['QUEUE_CONNECTION'] = 'roadrunner';
        $this->env['PROPANE_TEST_DATABASE_RUNNER'] = 'workerman';
        $this->env['DB_CONNECTION'] = 'sqlite';
        $this->env['DB_DATABASE'] = $this->appPath.'/queue.sqlite';
        $this->env['CACHE_STORE'] = 'array';
        touch($this->env['DB_DATABASE']);
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/routes');
        file_put_contents($this->appPath.'/routes/console.php', <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Artisan;
            use Illuminate\Support\Facades\Schedule;
            use Workerman\Worker;

            Artisan::command('propane:test-scheduled {probe} {--label=} {--fail}', function (string $probe): int {
                file_put_contents(storage_path($probe), json_encode([
                    'event_loop' => class_exists(Worker::class, false) ? Worker::$eventLoopClass : null,
                    'label' => $this->option('label'),
                    'interactive' => $this->input->isInteractive(),
                ], JSON_THROW_ON_ERROR));
                $this->line("Executed $probe");

                return $this->option('fail') ? 9 : 0;
            });

            Schedule::command('propane:test-scheduled', ['native'])->everyMinute();
            Schedule::command('propane:test-scheduled', ['queued', '--label' => "Today's report"])
                ->everyMinute()->runner('workerman')->name('queued-command')->onOneServer();
            Schedule::command('propane:test-scheduled', ['failure', '--fail'])
                ->runner('workerman', connection: 'database', queue: 'commands')->everyMinute()->name('failing-command');
            PHP);

        $this->artisan('make:queue-table')->mustRun();
        $this->artisan('migrate', '--force')->mustRun();
        $this->artisan('config:cache')->mustRun();
        $scheduler = $this->artisan('schedule:run')->mustRun();
        $this->assertFileExists($this->appPath.'/storage/native', $scheduler->getOutput());
        $this->assertFileDoesNotExist($this->appPath.'/storage/queued');
        $this->assertFileDoesNotExist($this->appPath.'/storage/failure');

        $worker = $this->artisan('queue:work', 'database', '--queue=default,commands', '--max-jobs=2', '--tries=1', '--sleep=0', '--json')->mustRun();
        $this->assertSame([
            'event_loop' => 'Workerman\\Events\\Select',
            'label' => "Today's report",
            'interactive' => false,
        ], $this->readQueueProbe($worker, 'queued'));
        $this->assertSame('Workerman\\Events\\Select', $this->readQueueProbe($worker, 'failure')['event_loop']);
        $this->assertStringContainsString('"status":"success"', $worker->getOutput());
        $this->assertStringContainsString('"status":"failed"', $worker->getOutput());
        $this->assertStringContainsString('exited with code 9', $worker->getOutput().$worker->getErrorOutput());
        $this->assertStringContainsString('Executed queued', $worker->getErrorOutput());
    }

    #[DataProvider('roadRunnerLifecycles')]
    public function test_selected_scheduled_commands_run_as_roadrunner_jobs(string $lifecycle): void
    {
        $this->configureRoadRunnerBinary();
        $this->env['QUEUE_CONNECTION'] = 'roadrunner';
        $this->env['PROPANE_TEST_RR_JOBS_RPC'] = 'tcp://127.0.0.1:'.$this->freePort();
        $this->env['PROPANE_TEST_RR_LIFECYCLE'] = $lifecycle;
        $this->env['CACHE_STORE'] = 'array';
        $optionalProviders = ['laravel/horizon'];
        if ($lifecycle === 'native') {
            array_push($optionalProviders, 'laravel/octane', 'roadrunner-php/laravel-bridge');
        }
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => $optionalProviders]],
        ], JSON_THROW_ON_ERROR));
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/routes');
        file_put_contents($this->appPath.'/routes/console.php', <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Artisan;
            use Illuminate\Support\Facades\Schedule;

            Artisan::command('propane:test-scheduled {probe} {--label=} {--fail}', function (string $probe): int {
                file_put_contents(storage_path($probe), json_encode([
                    'connection' => getenv('PROPANE_ROADRUNNER_QUEUE_CONNECTION'),
                    'label' => $this->option('label'),
                    'octane' => app()->bound('propane.test.octane-task'),
                ], JSON_THROW_ON_ERROR));

                return $this->option('fail') ? 9 : 0;
            });

            Schedule::command('propane:test-scheduled', ['queued', '--label' => "Today's report"])
                ->everyMinute()->runner('roadrunner');
            Schedule::command('propane:test-scheduled', ['failure', '--fail'])
                ->runner('roadrunner', connection: 'roadrunner', queue: 'commands')->everyMinute();
            PHP);

        $this->artisan('config:cache')->mustRun();
        $worker = $this->artisan('queue:work', 'roadrunner', '--queue=default,commands', '--max-jobs=2', '--tries=1', '--sleep=0', '--json');
        $worker->start();

        try {
            $this->await($worker, fn () => $this->roadRunnerReady());
            $scheduler = $this->artisan('schedule:run')->mustRun();
            $this->assertStringNotContainsString('FAIL', $scheduler->getOutput());
            $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
            $this->assertSame([
                'connection' => 'roadrunner',
                'label' => "Today's report",
                'octane' => $lifecycle === 'octane',
            ], $this->readQueueProbe($worker, 'queued'));
            $this->assertSame('roadrunner', $this->readQueueProbe($worker, 'failure')['connection']);
            $this->assertStringContainsString('"status":"success"', $worker->getOutput());
            $this->assertStringContainsString('"status":"failed"', $worker->getOutput());
            $this->assertStringContainsString('exited with code 9', $worker->getOutput().$worker->getErrorOutput());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(5);
            }
        }
    }
}
