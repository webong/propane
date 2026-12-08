<?php

namespace Webong\Propane\Tests;

final class ServiceProviderTest extends TestCase
{
    public function test_queue_only_app_leaves_add_on_commands_to_their_providers(): void
    {
        file_put_contents($this->appPath.'/composer.json', json_encode([
            'extra' => ['laravel' => ['dont-discover' => ['laravel/horizon', 'laravel/octane', 'roadrunner-php/laravel-bridge']]],
        ], JSON_THROW_ON_ERROR));

        $commands = $this->artisan('list', '--raw')->mustRun()->getOutput();

        $this->assertMatchesRegularExpression('/^queue:work\s/m', $commands);
        $this->assertDoesNotMatchRegularExpression('/^(horizon|octane)(:|\s)/m', $commands);

        $routes = $this->artisan('route:list', '--json')->mustRun()->getOutput();
        $this->assertStringNotContainsString('horizon.index', $routes);
        $this->assertStringNotContainsString('propane/queues', $routes);
    }

    public function test_providers_leave_native_command_routes_available(): void
    {
        $this->env['QUEUE_CONNECTION'] = 'redis';
        $nativeHorizon = $this->artisan('help', 'horizon')->mustRun()->getOutput();
        $this->assertStringContainsString('master supervisor', $nativeHorizon);

        $nativeOctane = $this->artisan('octane:status', '--server=roadrunner');
        $this->assertSame(1, $nativeOctane->run());
        $this->assertStringContainsString('Octane server is not running', $nativeOctane->getOutput());

        $nativeQueue = $this->artisan('queue:work', 'sync', '--once', '--sleep=0');
        $this->assertSame(0, $nativeQueue->run(), $nativeQueue->getOutput().$nativeQueue->getErrorOutput());
    }
}
