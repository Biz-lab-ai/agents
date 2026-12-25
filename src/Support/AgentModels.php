<?php

namespace Packstub\Agents\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\AiManager;
use Laravel\Ai\Enums\Lab;
use Packstub\Agents\Ai\WorkspaceCredentials;
use Packstub\Agents\Exceptions\TurnRefused;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Http\Controllers\DictationController;
use Packstub\Agents\Models\AgentLimit;
use Packstub\Agents\Models\AgentModel;
use Packstub\Agents\Models\AgentProvider;

/**
 * Which provider and model a turn runs on.
 *
 * Provider: the workspace's own (the credentials callback on AgentsPlugin)
 * or the platform default (AGENT_PROVIDER + the key in config/ai.php).
 * Model: the picker next to the composer (the auto / fast / deep entries,
 * shown by model name), remembered in the session, defaulting to the
 * workspace's preferred entry. The picker lists the catalog of that provider;
 * an entry may name another provider to run on, so one picker can offer
 * Claude and Gemini side by side.
 */
class AgentModels
{
    public const string SESSION_KEY = 'packstub-agents.model';

    /** The provider name ('anthropic', 'openai', …) this workspace runs on: the picker's catalog is its list. */
    public static function provider(): string
    {
        $own = self::credentials();

        return $own?->provider && $own->apiKey ? $own->provider : (string) config('packstub-agents.provider', 'anthropic');
    }

    /** True when some picker entry has a key to run on (the workspace's own or the platform's) and the workspace is not switched off. */
    public static function enabled(): bool
    {
        if (Agents::tenant() && ! AgentLimits::effective()['enabled']) {
            return false;
        }

        if (self::catalogSet()) {
            // Many entries share one provider: check each provider once, stopping at the first allowed one.
            return self::allowed()->with('provider')->get()->pluck('provider')->unique('id')->contains(fn (?AgentProvider $provider) => $provider?->allows('chat') && ProviderPolicy::refusalForRow($provider) === null);
        }

        if (config('packstub-agents.enabled') !== null) {
            return filter_var(config('packstub-agents.enabled'), FILTER_VALIDATE_BOOL);
        }

        return filled(self::credentials()?->apiKey) || collect(self::catalog())->contains(fn (array $m) => self::hasPlatformKey($m['provider']));
    }

    /**
     * Why the assistant cannot be used here, in words for the person, or null when it can: switched off for them or
     * for their workspace by an operator, switched off in config, or no provider key yet.
     */
    public static function unavailable(): ?string
    {
        if (self::enabled()) {
            return null;
        }

        $name = ['name' => Agents::name()];

        if (Agents::tenant() && ! AgentLimits::effective()['enabled']) {
            $own = ($id = auth()->id()) !== null
                && AgentLimit::query()->where('scope', 'user')->where('scope_id', (string) $id)->where('enabled', false)->exists();

            return $own ? __(':name is switched off for your account.', $name) : __(':name is switched off for this workspace.', $name);
        }

        if (! self::catalogSet() && config('packstub-agents.enabled') !== null) {
            return __(':name is switched off.', $name);
        }

        return __(':name is not connected to an AI provider yet.', $name);
    }

    /** @return array<string, string> key => label */
    public static function options(): array
    {
        return self::labels(self::catalog());
    }

    /**
     * The picker's options grouped by the provider they run on, the picker's own provider first: more than one group
     * means the select shows them under provider headings.
     *
     * @return array<string, array<string, string>> provider => [key => label]
     */
    public static function groups(): array
    {
        $catalog = self::catalog();
        $labels = self::labels($catalog);

        return collect($catalog)
            ->groupBy('provider', preserveKeys: true)
            ->sortBy(fn ($entries, string $provider) => $provider === self::provider() ? 0 : 1)
            ->map(fn ($entries) => $entries->map(fn (array $m, string $key) => $labels[$key])->all())
            ->all();
    }

    /**
     * What the picker calls each entry: its label, or for a null label the name of the model it runs ("Claude Opus 5",
     * "Gemini 3.5 Flash Lite"); a second unlabelled entry on the same model carries its key to tell them apart
     * ("Claude Opus 5 · Deep").
     *
     * @param  array<string, array{label: ?string, provider: string, model: ?string, effort: ?string}>  $catalog
     * @return array<string, string> key => label
     */
    protected static function labels(array $catalog): array
    {
        $labels = [];
        $shown = [];

        foreach ($catalog as $key => $m) {
            if ($m['label'] !== null) {
                $labels[$key] = $m['label'];

                continue;
            }

            try {
                $model = $m['model'] ?: self::defaultModel($m['provider'], $key);
            } catch (\Throwable) {
                $labels[$key] = Str::headline($key);

                continue;
            }

            $name = self::modelName($model);
            $labels[$key] = isset($shown[$m['provider'].'/'.$model]) ? $name.' · '.Str::headline($key) : $name;
            $shown[$m['provider'].'/'.$model] = true;
        }

        return $labels;
    }

    /**
     * A model id as a person would say it: claude-haiku-4-5 → Claude Haiku 4.5, gemini-3.5-flash-lite → Gemini 3.5
     * Flash Lite, gpt-5-mini → GPT-5 Mini, grok-4.6 → Grok 4.6, qwen3.5:0.8b → Qwen3.5 0.8b; a vendor prefix
     * (openai/gpt-5 on OpenRouter) and a trailing date (-20250929) are dropped.
     */
    public static function modelName(string $model): string
    {
        $model = Str::afterLast($model, '/');
        $model = preg_replace('/[-@]\d{8}$/', '', $model) ?? $model;

        $words = [];
        foreach (preg_split('/[-:]/', $model) as $i => $part) {
            $numeric = $part !== '' && preg_match('/^\d+(\.\d+)?$/', $part) === 1;
            $previous = $words === [] ? null : $words[array_key_last($words)];

            if ($numeric && $previous !== null && preg_match('/^\d+$/', $previous) === 1) {
                $words[array_key_last($words)] = $previous.'.'.$part; // claude-haiku-4-5 → 4.5
            } elseif ($numeric && $previous === 'GPT') {
                $words[array_key_last($words)] = 'GPT-'.$part; // OpenAI's own spelling
            } elseif (strtolower($part) === 'gpt') {
                $words[] = 'GPT';
            } elseif ($i === 0 && preg_match('/^o\d+$/', $part) === 1) {
                $words[] = $part; // o4-mini keeps OpenAI's lowercase
            } else {
                $words[] = $numeric ? $part : ucfirst($part);
            }
        }

        return implode(' ', $words);
    }

    public static function current(): string
    {
        $catalog = self::catalog();
        $key = session(self::SESSION_KEY) ?? self::credentials()?->model ?? 'auto';

        return array_key_exists($key, $catalog) ? $key : (string) array_key_first($catalog);
    }

    public static function remember(string $key): void
    {
        if (array_key_exists($key, self::catalog())) {
            session([self::SESSION_KEY => $key]);
        }
    }

    /**
     * Resolve a picker key to what the prompt needs, and put the workspace's
     * own key in place for this request when it has one. `providers` is the
     * ordered provider => model list the turn runs on: the entry's provider
     * first, then the failover providers with the same picker key on their
     * own catalog — laravel/ai moves down the list when one refuses the turn.
     *
     * @return array{provider: string, model: string, effort: ?string, providers: array<string, string>}
     */
    public static function resolve(?string $key = null): array
    {
        $catalog = self::catalog();
        $key ??= self::current();

        if ($rows = self::operatorRows($key)) {
            $refusals = [];

            foreach ($rows as $row) {
                $refusals[$row->provider_id] ??= ProviderPolicy::refusalForRow($row->provider);
            }

            $allowed = array_values(array_filter($rows, fn (AgentModel $row) => $refusals[$row->provider_id] === null));

            return $allowed !== [] ? self::buildOperatorChain($allowed) : throw new TurnRefused((string) $refusals[$rows[0]->provider_id]);
        }

        // A set catalog never falls back to config or the SDK's default model.
        if (self::catalogSet()) {
            throw new TurnRefused(__('No model is available for this choice. Pick another model.'));
        }

        $entry = $catalog[$key] ?? reset($catalog) ?: ['provider' => self::provider(), 'model' => null, 'effort' => null];
        $provider = $entry['provider'];

        self::applyWorkspaceKey($provider);

        $model = $entry['model'] ?: self::defaultModel($provider, $key);

        $providers = [(self::workspaceProvider($provider) ?? $provider) => $model];
        foreach (self::failover($key) as $fallback) {
            $providers[$fallback] = self::modelFor($fallback, $key);
        }

        $kept = [];
        $first = null;

        foreach ($providers as $name => $providerModel) {
            $refusal = ProviderPolicy::refusal(app(AiManager::class)->textProvider($name));
            $first ??= $refusal;

            if ($refusal === null) {
                $kept[$name] = $providerModel;
            }
        }

        if ($kept === []) {
            throw new TurnRefused((string) $first);
        }

        return ['provider' => array_key_first($kept), 'model' => reset($kept), 'effort' => $entry['effort'] ?? null, 'providers' => $kept];
    }

    /** The catalog is set once the operator has made a provider: from then on config gives no model. */
    protected static function catalogSet(): bool
    {
        return AgentProvider::query()->where(function (Builder $query): void {
            $query->whereNotNull('key')->orWhereIn('driver', AgentProvider::KEYLESS);
        })->exists() || AgentModel::query()->exists();
    }

    /**
     * The voice chain dictation runs on: enabled priced speech-to-text steps on ready providers allowed to dictate, in operator order,
     * one provider once, at most MAX_STEPS. Each provider is built under 'agents-p<provider_id>'.
     *
     * @return array{providers: array<string, string>, rows: array<string, AgentModel>} both keyed by provider name; providers map to the model
     */
    public static function speechToTextChain(): array
    {
        $chain = ['providers' => [], 'rows' => []];

        $rows = AgentModel::query()
            ->where('kind', 'stt')
            ->where('enabled', true)
            ->whereNotNull('price_per_minute')
            ->whereHas('provider', fn ($q) => $q->ready())
            ->with('provider')
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->filter(fn (AgentModel $row) => $row->provider?->allows('dictation') && ProviderPolicy::refusalForRow($row->provider) === null)
            ->unique('provider_id')
            ->take(DictationController::MAX_STEPS);

        foreach ($rows as $row) {
            if (($provider = $row->provider) === null) {
                continue;
            }

            $name = 'agents-p'.$row->provider_id;

            Ai::build($provider->sdkConfig(['name' => $name, 'models' => ['transcription' => ['default' => $row->model]]]));

            $chain['providers'][$name] = $row->model;
            $chain['rows'][$name] = $row;
        }

        return $chain;
    }

    /**
     * Allowed models: enabled text models with both prices on configured providers.
     *
     * @return Builder<AgentModel>
     */
    protected static function allowed(): Builder
    {
        return AgentModel::query()
            ->where('kind', 'text')
            ->where('enabled', true)
            ->whereNotNull('price_input')
            ->whereNotNull('price_output')
            ->whereHas('provider', fn ($q) => $q->configured());
    }

    /**
     * The operator's catalog rows of a picker key in run order: allowed models.
     *
     * @return array<int, AgentModel>
     */
    protected static function operatorRows(string $key): array
    {
        return self::allowed()
            ->with('provider')
            ->where('picker', $key)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            // A missing url is left to resolve(), which says "Endpoint is not set" instead of "no model".
            ->filter(fn (AgentModel $row) => (bool) $row->provider?->allows('chat'))
            ->values()
            ->all();
    }

    /**
     * Build every provider of the turn from the catalog under its steady name; config is not written.
     *
     * @param  array<int, AgentModel>  $rows
     * @return array{provider: string, model: string, effort: ?string, providers: array<string, string>}
     */
    protected static function buildOperatorChain(array $rows): array
    {
        $providers = [];

        foreach ($rows as $row) {
            $name = 'agents-p'.$row->provider_id;

            if (isset($providers[$name]) || ! $row->provider) {
                continue;
            }

            $cheapest = self::allowed()
                ->where('provider_id', $row->provider_id)
                ->orderBy('price_input')
                ->orderBy('sort')
                ->orderBy('id')
                ->value('model');

            Ai::build($row->provider->sdkConfig(['name' => $name, 'models' => ['text' => ['default' => $row->model, 'smartest' => $row->model, 'cheapest' => $cheapest]]]));

            $providers[$name] = $row->model;
        }

        $first = array_key_first($providers);

        return ['provider' => (string) $first, 'model' => (string) reset($providers), 'effort' => $rows[0]->effort, 'providers' => $providers];
    }

    /**
     * The providers a picker entry falls back to, in order: the entry's own `failover` list or config `failover`,
     * kept to those with a key in config/ai.php, the provider the entry runs on left out. A workspace on its own
     * key stays on it — a fallback would run on the platform's.
     *
     * @return list<string>
     */
    public static function failover(?string $key = null): array
    {
        $own = self::credentials();

        if ($own?->provider && $own->apiKey) {
            return [];
        }

        $entry = self::catalog()[$key ?? self::current()] ?? null;
        $provider = $entry['provider'] ?? self::provider();
        $list = array_key_exists('failover', $entry ?? []) ? $entry['failover'] : config('packstub-agents.failover', []);

        return collect((array) $list)
            ->filter(fn ($name) => is_string($name) && $name !== '' && $name !== $provider && self::hasPlatformKey($name))
            ->unique()
            ->values()
            ->all();
    }

    /** How a provider is called in the UI ('openai' → OpenAI). */
    public static function providerLabel(string $provider): string
    {
        return match ($provider) {
            'anthropic' => 'Anthropic',
            'openai' => 'OpenAI',
            'gemini' => 'Gemini',
            'xai' => 'xAI',
            'openrouter' => 'OpenRouter',
            'deepseek' => 'DeepSeek',
            default => ucfirst($provider),
        };
    }

    /** The model a picker key maps to on a given provider, without touching keys or session. */
    public static function modelFor(string $provider, ?string $key = null): string
    {
        $key ??= self::current();

        return (self::entry($provider, $key)['model'] ?? null) ?: self::defaultModel($provider, $key);
    }

    /** What a null model means on a provider: its cheapest model for the fast key, its smartest for any other, as laravel/ai knows them. */
    protected static function defaultModel(string $provider, string $key): string
    {
        $textProvider = app(AiManager::class)->textProvider($provider);

        return $key === 'fast' ? $textProvider->cheapestTextModel() : $textProvider->smartestTextModel();
    }

    /**
     * The entry a picker key runs on a given provider: the picked one when it runs there (a Gemini entry on the
     * Anthropic picker), else the same key on that provider's own catalog (a failover), else nothing.
     *
     * @return array{label: ?string, provider: string, model: ?string, effort: ?string}|null
     */
    public static function entry(string $provider, string $key): ?array
    {
        $picked = self::catalog()[$key] ?? null;
        if ($picked && $picked['provider'] === $provider) {
            return $picked;
        }

        $own = self::catalog($provider)[$key] ?? null;

        return $own && $own['provider'] === $provider ? $own : null;
    }

    /**
     * The entries listed under a provider, each saying which provider it runs on (its own unless it names another),
     * kept to those that can run: an entry on another provider needs that provider's key in config/ai.php, and a
     * workspace on its own key sees only the entries of its provider — anything else would run on the platform's key.
     *
     * @return array<string, array{label: ?string, provider: string, model: ?string, effort: ?string}>
     */
    public static function catalog(?string $provider = null): array
    {
        $provider ??= self::provider();
        $models = config('packstub-agents.models', []);
        $own = self::credentials();
        $ownProvider = $own?->provider && $own->apiKey ? $own->provider : null;

        return collect($models[$provider] ?? self::genericCatalog())
            ->map(fn (array $m) => $m + ['label' => null, 'provider' => $provider, 'model' => null, 'effort' => null])
            ->filter(fn (array $m) => $ownProvider
                ? $m['provider'] === $ownProvider
                : ($m['provider'] === $provider || self::hasPlatformKey($m['provider'])))
            ->all();
    }

    /**
     * A provider without entries in config (Ollama, OpenRouter, Mistral, Groq…): its smartest model as auto and its
     * cheapest as fast, as laravel/ai knows them, shown by name, with no effort since the knob differs per provider.
     *
     * @return array<string, array{label: ?string, model: ?string, effort: ?string}>
     */
    protected static function genericCatalog(): array
    {
        return [
            'auto' => ['label' => null, 'model' => null, 'effort' => null],
            'fast' => ['label' => null, 'model' => null, 'effort' => null],
        ];
    }

    /** Provider name → Lab enum, for providerOptions() checks. */
    public static function lab(string $provider): ?Lab
    {
        return Lab::tryFrom($provider);
    }

    protected static function hasPlatformKey(string $provider): bool
    {
        return filled(self::platformKey($provider));
    }

    /** The provider key the app was configured with, kept aside once a workspace key replaces it in config. */
    protected static function platformKey(string $provider): mixed
    {
        return config("packstub-agents.platform_keys.{$provider}", config("ai.providers.{$provider}.key"));
    }

    /** The workspace's own key runs on an on-demand provider of its own and never goes into config. */
    protected static function workspaceProvider(string $provider): ?string
    {
        $own = self::credentials();

        if (! $own?->apiKey || $own->provider !== $provider) {
            return null;
        }

        Ai::build(array_filter([
            'name' => "{$provider}-workspace",
            'driver' => config("ai.providers.{$provider}.driver") ?? $provider,
            'key' => $own->apiKey,
            'url' => config("ai.providers.{$provider}.url"),
            'models' => config("ai.providers.{$provider}.models"),
        ], fn ($value) => $value !== null));

        return "{$provider}-workspace";
    }

    protected static function applyWorkspaceKey(string $provider): void
    {
        // Config outlives the request in a queue worker: every provider gets its platform key back (failover providers too).
        $providers = array_unique([$provider, ...array_keys((array) config('packstub-agents.platform_keys', []))]);

        foreach ($providers as $name) {
            $platform = self::platformKey($name);
            $key = $platform;

            if (config("ai.providers.{$name}.key") !== $key) {
                config([
                    "packstub-agents.platform_keys.{$name}" => $platform,
                    "ai.providers.{$name}.key" => $key,
                ]);
                app(AiManager::class)->forgetInstance($name);
            }
        }
    }

    protected static function credentials(): ?WorkspaceCredentials
    {
        return Agents::tenant() ? Agents::credentials() : null;
    }
}
