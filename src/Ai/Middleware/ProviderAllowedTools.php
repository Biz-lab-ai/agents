<?php

namespace Packstub\Agents\Ai\Middleware;

use Closure;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Providers\Tools\ProviderTool;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\ToolNameResolver;
use Packstub\Agents\Models\AgentProvider;
use stdClass;

/**
 * The owner chooses, per catalog provider, which actions its model may take
 * (agent_providers.tools: null = all the role allows, [] = none, a list = only
 * those). Each step is cut to what its own provider may take, so a failover
 * provider gets its own list. Providers from config are not narrowed, a catalog
 * provider whose row is gone may take no action, and provider-run tools
 * (web search, file search) are never cut. The row is read on every call, never
 * cached: a change in the admin is the next step's rule.
 */
class ProviderAllowedTools
{
    public function handle(PendingStep $step, Closure $next)
    {
        $allowed = self::allowedFor($step->provider);

        if ($allowed === null) {
            return $next($step);
        }

        $kept = array_filter($step->tools, fn ($tool) => $tool instanceof ProviderTool
            || in_array(ToolNameResolver::resolve($tool), $allowed, true));

        $offered = array_values(array_map(ToolNameResolver::resolve(...), array_filter($kept, fn ($tool) => ! $tool instanceof ProviderTool)));
        $messages = self::projectHistory($step->messages, $offered);

        if (count($kept) === count($step->tools) && $messages === $step->messages) {
            return $next($step);
        }

        return $next($step->withTools($kept)->withMessages($messages));
    }

    /**
     * A provider rejects a call of a tool it was not given in the request, and a
     * signed thinking block may not be cut out of the exchange it covers. So
     * everything up to the end of the last exchange that calls an action this step
     * does not offer goes as plain text, without replay blocks and call ids; the
     * rest goes as it came. Only what is sent changes, never the stored conversation.
     *
     * @param  array<array-key, Message>  $messages
     * @param  list<string>  $offered
     * @return list<Message>
     */
    protected static function projectHistory(array $messages, array $offered): array
    {
        $messages = array_values($messages);
        $border = null;

        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage
                && $message->toolCalls->contains(fn (ToolCall $call) => ! in_array($call->name, $offered, true))) {
                $border = $index;
            }
        }

        if ($border === null) {
            return $messages;
        }

        while (($messages[$border + 1] ?? null) instanceof ToolResultMessage) {
            $border++;
        }

        $result = [];

        foreach ($messages as $index => $message) {
            if ($index > $border) {
                $result[] = $message;
            } elseif ($message instanceof AssistantMessage) {
                $text = implode("\n", array_filter([
                    (string) $message->content,
                    ...$message->toolCalls->map(fn (ToolCall $call) => '[Earlier action '.$call->name.'('.self::json($call->arguments).')]')->all(),
                ], fn (string $line) => $line !== ''));

                if ($text !== '') {
                    $result[] = new AssistantMessage($text);
                }
            } elseif ($message instanceof ToolResultMessage) {
                $result[] = new UserMessage($message->toolResults->map(fn (ToolResult $result) => '[Earlier action '.$result->name.($result->successful() ? ' returned: ' : ' failed: ').$result->text().']')->implode("\n"));
            } else {
                $result[] = $message;
            }
        }

        return $result;
    }

    /** @param  array<array-key, mixed>  $arguments */
    protected static function json(array $arguments): string
    {
        return (string) json_encode($arguments === [] ? new stdClass : $arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Whether the provider's model may take the named action. */
    public static function permits(?string $provider, string $tool): bool
    {
        if ($provider === null) {
            return false;
        }

        $allowed = self::allowedFor($provider);

        return $allowed === null || in_array($tool, $allowed, true);
    }

    /** @return ?list<string> null = not narrowed */
    protected static function allowedFor(string $provider): ?array
    {
        if (! preg_match('/^agents-p(\d+)$/', $provider, $match)) {
            return null;
        }

        $row = AgentProvider::query()->find((int) $match[1]);

        return $row === null ? [] : $row->tools;
    }
}
