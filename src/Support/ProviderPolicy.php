<?php

namespace Packstub\Agents\Support;

use ErrorException;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Providers\Provider;
use LogicException;
use Packstub\Agents\Models\AgentProvider;

/**
 * When the assistant may not use a provider: no key (unless its driver needs none), no endpoint where its driver has no
 * default, a header that sends another key. Where the data goes is shown (region), never refused.
 */
class ProviderPolicy
{
    /** The url the SDK calls for a driver when none is set. */
    public const array DEFAULT_URLS = [
        'openai' => 'https://api.openai.com/v1',
        'anthropic' => 'https://api.anthropic.com/v1',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta/',
        'xai' => 'https://api.x.ai/v1',
        'deepseek' => 'https://api.deepseek.com/v1',
        'eleven' => 'https://api.elevenlabs.io/v1',
    ];

    /** Known receivers: host => region, a label for the operator. */
    public const array ENDPOINTS = [
        'api.openai.com' => 'USA',
        'api.anthropic.com' => 'USA',
        'api.x.ai' => 'USA',
        'api.elevenlabs.io' => 'USA',
        'generativelanguage.googleapis.com' => 'Google, any country',
        'dashscope-intl.aliyuncs.com' => 'Singapore',
        'api.cartesia.ai' => 'USA',
        'api.z.ai' => 'Singapore',
        'api.deepseek.com' => 'China',
        'dashscope.aliyuncs.com' => 'China',
        'open.bigmodel.cn' => 'China',
    ];

    /** Headers that carry the key: the SDK merges configured headers over its own, so they may not be set. */
    public const array AUTH_HEADERS = ['authorization', 'x-api-key', 'x-goog-api-key', 'api-key'];

    /** The normalized host a provider of this driver calls, null when unknown. */
    public static function host(string $driver, ?string $url): ?string
    {
        $host = parse_url((string) ($url ?? (self::DEFAULT_URLS[$driver] ?? '')), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? rtrim(strtolower($host), '.') : null;
    }

    /** @return array{host: ?string, key: ?string, error: ?string} */
    public static function identity(TextProvider|\Laravel\Ai\Contracts\Providers\Provider $provider): array
    {
        if (! $provider instanceof Provider) {
            return ['host' => null, 'key' => null, 'error' => __('Endpoint is not set')];
        }

        $config = $provider->additionalConfiguration();
        $host = self::host($provider->driver(), $config['url'] ?? null);
        $headers = $config['headers'] ?? [];

        if (! is_array($headers) || array_intersect(array_map(fn ($name) => strtolower((string) $name), array_keys($headers)), self::AUTH_HEADERS) !== []) {
            return ['host' => $host, 'key' => null, 'error' => __('Authentication header override is not allowed')];
        }

        try {
            $key = $provider->providerCredentials()['key'] ?? null;
        } catch (LogicException|ErrorException) {
            $key = null;
        }

        $key = is_string($key) && $key !== '' ? $key : null;

        if ($key === null && ! in_array($provider->driver(), AgentProvider::KEYLESS, true)) {
            return ['host' => $host, 'key' => null, 'error' => __('API key is not set')];
        }

        return ['host' => $host, 'key' => $key, 'error' => null];
    }

    /** Why a turn may not run on this provider, null when it may. */
    public static function refusal(TextProvider|\Laravel\Ai\Contracts\Providers\Provider $provider): ?string
    {
        $identity = self::identity($provider);

        if ($identity['error'] !== null) {
            return $identity['error'];
        }

        if ($identity['host'] === null && in_array($provider->driver(), AgentProvider::NEEDS_URL, true)) {
            return __('Endpoint is not set');
        }

        return null;
    }

    /** Where the data goes, a label for the operator. */
    public static function regionLabel(string $driver, ?string $url): string
    {
        return __(self::ENDPOINTS[self::host($driver, $url) ?? ''] ?? 'Unknown');
    }

    /** A mark for the operator that the Google key is a confirmed paid one, never a refusal. */
    public static function googleKeyPaid(?string $key): bool
    {
        return filled($key) && in_array(hash('sha256', $key), self::paidGoogleKeys(), true);
    }

    public static function refusalForRow(?AgentProvider $row): ?string
    {
        if ($row === null || (blank($row->key) && ! in_array($row->driver, AgentProvider::KEYLESS, true))) {
            return __('API key is not set');
        }

        return self::refusal(Ai::build($row->sdkConfig()));
    }

    /** @return list<string> */
    private static function paidGoogleKeys(): array
    {
        return array_values(array_unique([
            ...AgentProvider::query()->whereNotNull('paid_confirmed_at')->whereNotNull('paid_key_sha256')->pluck('paid_key_sha256')->all(),
            ...(array) config('packstub-agents.gemini_paid_keys', []),
        ]));
    }
}
