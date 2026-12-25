<?php

namespace Packstub\Agents\Listeners;

use Laravel\Ai\Events\StartingStep;
use Packstub\Agents\Ai\Agent;
use Packstub\Agents\Ai\Side\SideAgent;
use Packstub\Agents\Exceptions\TurnRefused;
use Packstub\Agents\Support\ProviderPolicy;

/** The last check before every step of an assistant agent: the provider it is about to call must pass the policy. */
class EnforceProviderPolicy
{
    public function handle(StartingStep $event): void
    {
        if (! $event->agent instanceof Agent && ! $event->agent instanceof SideAgent) {
            return;
        }

        if (($refusal = ProviderPolicy::refusal($event->provider)) !== null) {
            throw new TurnRefused($refusal);
        }
    }
}
