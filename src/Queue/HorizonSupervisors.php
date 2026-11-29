<?php

namespace Webong\Propane\Queue;

use Illuminate\Support\Str;

final class HorizonSupervisors
{
    public static function forEnvironment(string $environment): array
    {
        $plan = collect(config('horizon.environments', []))
            ->first(fn ($plan, $name) => Str::is($name, $environment), []);

        return array_replace_recursive(config('horizon.defaults', []), $plan);
    }
}
