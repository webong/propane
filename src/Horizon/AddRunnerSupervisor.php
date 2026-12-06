<?php

namespace Webong\Propane\Horizon;

use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\AddSupervisor;
use Webong\Propane\Queue\HorizonSupervisors;

final class AddRunnerSupervisor extends AddSupervisor
{
    public function __construct(private readonly AddSupervisor $native) {}

    public function process(MasterSupervisor $master, array $options)
    {
        $plan = new HorizonSupervisors($master->name, $master->environment ?? app()->environment());
        if (($launch = $plan->launchOptions($options)) !== null) {
            $this->native->process($master, $launch);
        }
    }
}
