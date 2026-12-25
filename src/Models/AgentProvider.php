<?php

namespace Packstub\Agents\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Throwable;

/**
 * One AI provider the operator configured: its driver, its key (encrypted at
 * rest, never serialized) and whether it may be used.
 *
 * @property ?list<string> $abilities
 * @property ?list<string> $tools
 * @property ?string $region
 */
class AgentProvider extends Model
{
    public const array DRIVERS = ['anthropic', 'openai', 'azure', 'bedrock', 'gemini', 'xai', 'deepseek', 'groq', 'mistral', 'openrouter', 'cohere', 'ollama', 'openai-compatible', 'eleven'];

    /** Drivers that need no key. */
    public const array KEYLESS = ['ollama'];

    /** Drivers that need an endpoint url. */
    public const array NEEDS_URL = ['openai-compatible', 'ollama', 'azure'];

    /** The site's own AI tasks on this provider: texts and speech to text. */
    public const string SITE_TEXT = 'site_text';

    public const string SITE_STT = 'site_stt';

    public const array ABILITIES = ['chat', 'dictation', self::SITE_TEXT, self::SITE_STT];

    /** The laravel/ai contract a provider class implements for each ability. */
    private const array CONTRACTS = [
        'chat' => TextProvider::class,
        'dictation' => TranscriptionProvider::class,
        self::SITE_TEXT => TextProvider::class,
        self::SITE_STT => TranscriptionProvider::class,
    ];

    protected $guarded = [];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return [
            'key' => 'encrypted',
            'enabled' => 'bool',
            'paid_confirmed_at' => 'datetime',
            'abilities' => 'array',
            'tools' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // A forged form value is never stored.
        static::saving(function (self $provider): void {
            if ($provider->abilities !== null) {
                $provider->abilities = array_values(array_intersect($provider->abilities, self::ABILITIES));
            }

            if ($provider->tools !== null) {
                $provider->tools = array_values(array_unique(array_filter($provider->tools, fn ($name) => is_string($name) && $name !== '')));
            }

            // The key is encrypted, so a blank one would be stored as cipher text the ready() scope takes for a key.
            if (blank($provider->key)) {
                $provider->key = null;
            }
        });
    }

    /** @return list<string> */
    public static function drivers(): array
    {
        $extra = array_filter((array) config('packstub-agents.extra_drivers', []), is_string(...));

        return array_values(array_unique([...self::DRIVERS, ...$extra]));
    }

    /** Whether the laravel/ai provider class of the driver implements the contract of the ability. */
    public static function supports(string $driver, string $ability): bool
    {
        $contract = self::CONTRACTS[$ability] ?? null;

        if ($contract === null) {
            return false;
        }

        try {
            return Ai::build([
                'name' => 'agents-probe-'.$driver,
                'driver' => $driver,
                'key' => 'probe',
                'url' => 'https://probe.invalid',
            ]) instanceof $contract;
        } catch (Throwable) {
            return false;
        }
    }

    public function allows(string $ability): bool
    {
        return self::supports($this->driver, $ability)
            && ($this->abilities === null || in_array($ability, $this->abilities, true));
    }

    public function isReady(): bool
    {
        return $this->enabled
            && (filled($this->key) || in_array($this->driver, self::KEYLESS, true))
            && (filled($this->url) || ! in_array($this->driver, self::NEEDS_URL, true));
    }

    /**
     * Enabled and keyed, the endpoint left unchecked: the catalog keeps a row without its url so the turn names it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConfigured(Builder $query): Builder
    {
        return $query->where('enabled', true)->where(function (Builder $query): void {
            $query->where(function (Builder $query): void {
                $query->whereNotNull('key')->where('key', '!=', '');
            })->orWhereIn('driver', self::KEYLESS);
        });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReady(Builder $query): Builder
    {
        return $query->configured()->where(function (Builder $query): void {
            $query->where(function (Builder $query): void {
                $query->whereNotNull('url')->where('url', '!=', '');
            })->orWhereNotIn('driver', self::NEEDS_URL);
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function sdkConfig(array $extra = []): array
    {
        return array_filter([
            'driver' => $this->driver,
            'key' => $this->key,
            'url' => $this->url,
            'region' => $this->region,
        ], filled(...)) + $extra;
    }

    /** The key for display: only its last four characters, and none of it when it is short. */
    public function maskedKey(): ?string
    {
        $key = $this->key;

        if (blank($key)) {
            return null;
        }

        return '••••'.(strlen($key) >= 12 ? substr($key, -4) : '');
    }

    public function getConnectionName(): ?string
    {
        return config('packstub-agents.limits_connection') ?: parent::getConnectionName();
    }

    /** @return HasMany<AgentModel, $this> */
    public function models(): HasMany
    {
        return $this->hasMany(AgentModel::class, 'provider_id');
    }
}
