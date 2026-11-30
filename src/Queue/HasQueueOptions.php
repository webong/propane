<?php

namespace Webong\Propane\Queue;

use Spiral\RoadRunner\Jobs\OptionsInterface;

interface HasQueueOptions
{
    public function queueOptions(): OptionsInterface;
}
