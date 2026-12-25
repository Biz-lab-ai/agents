<?php

namespace Packstub\Agents\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Responses\AgentResponse;
use Packstub\Agents\Ai\Side\ClassifierAgent;
use Packstub\Agents\Ai\Side\DecisionAgent;
use Packstub\Agents\Ai\Side\GuardAgent;
use Packstub\Agents\Ai\Side\SummaryAgent;
use Packstub\Agents\Ai\Side\TitleAgent;
use Packstub\Agents\Models\AgentTurn;
use Throwable;

/**
 * Writes agent_side_calls: one row per side call (SideAgent::run) made while an assistant turn runs, from the SDK's
 * AgentPrompted event. A side agent called with no turn running writes nothing. A write that fails is reported and
 * never fails the call.
 */
class AgentSideCalls
{
    /** The kind of a side agent, by its base class (the site resolves Metered* subclasses). */
    private const KINDS = [
        TitleAgent::class => 'title',
        SummaryAgent::class => 'summary',
        ClassifierAgent::class => 'classifier',
        GuardAgent::class => 'guard',
        DecisionAgent::class => 'decision',
    ];

    public static function onPrompted(AgentPrompted $event): void
    {
        $turn = app(AgentToolLog::class)->turn();
        $agent = $event->prompt->agent;

        if ($turn === null) {
            return;
        }

        foreach (self::KINDS as $class => $kind) {
            if ($agent instanceof $class) {
                self::record($turn, $kind, $event->response);

                return;
            }
        }
    }

    /** One row for a recording recognized outside a turn: the decoded seconds and what they cost at the model's per-minute price. */
    public static function transcribed(?string $tenant, Model $participant, string $provider, string $model, float $seconds, float $perMinute): void
    {
        DB::table('agent_side_calls')->insert([
            'tenant' => $tenant,
            'participant_type' => $participant->getMorphClass(),
            'participant_id' => $participant->getKey(),
            'kind' => 'transcription',
            'provider' => $provider,
            'model' => $model,
            'invocation_id' => (string) Str::uuid(),
            'seconds' => round($seconds, 3),
            'cost' => round($perMinute * $seconds / 60, 6),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One row for this response of this turn; recorded again it stays one (UNIQUE invocation_id). */
    public static function record(AgentTurn $turn, string $kind, AgentResponse $response): void
    {
        try {
            $usage = $response->usage;

            DB::table('agent_side_calls')->insertOrIgnore([
                'tenant' => $turn->tenant,
                'participant_type' => $turn->participant_type,
                'participant_id' => $turn->participant_id,
                'conversation_id' => $turn->conversation_id,
                'kind' => $kind,
                'provider' => $response->meta->provider,
                'model' => $response->meta->model,
                'invocation_id' => $response->invocationId,
                'input_tokens' => $usage->inputTokens,
                'output_tokens' => $usage->outputTokens,
                'cache_read_tokens' => $usage->cacheReadInputTokens ?? 0,
                'cache_write_tokens' => $usage->cacheWriteInputTokens ?? 0,
                'cost' => AgentPricing::cost($response->meta->model, $usage->toArray()),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
