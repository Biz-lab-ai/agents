<?php

namespace Packstub\Agents\Listeners;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\ProviderFailedOver;

/** One warning per provider switch; the exception message may carry the provider's reply, so only its class is logged. */
class LogProviderFailover
{
    public function handle(ProviderFailedOver $event): void
    {
        Log::warning('AI provider failed over', [
            'provider' => $event->provider->name(),
            'model' => $event->model,
            'reason' => class_basename($event->exception),
        ] + ($event instanceof AgentFailedOver ? ['invocation_id' => $event->invocationId] : []));
    }
}
