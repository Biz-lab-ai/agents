<?php

namespace Packstub\Agents\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One model the operator offers on a provider: where it sits in the picker,
 * what kind it is (text or speech-to-text), whether it is on, and its prices.
 */
class AgentModel extends Model
{
    public const array KINDS = ['text', 'stt'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'bool',
            'sort' => 'int',
        ];
    }

    public function getConnectionName(): ?string
    {
        return config('packstub-agents.limits_connection') ?: parent::getConnectionName();
    }

    /** @return BelongsTo<AgentProvider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AgentProvider::class, 'provider_id');
    }
}
