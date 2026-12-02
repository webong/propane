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
        $group = HorizonSupervisors::roadRunnerGroups($master->environment ?? app()->environment())[$options['connection']] ?? [];
        if (count($group) > 1) {
            $leader = array_key_first($group);
            if ($options['name'] !== $master->name.':'.$leader) {
                return;
            }

            $options['maxProcesses'] = array_sum(array_column($group, 'maxProcesses'));
            $options['queue'] = implode(',', array_unique(array_merge(...array_column($group, 'queues'))));
        }

        $this->native->process($master, $options);
    }
}
