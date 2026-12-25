<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog price columns of an agent model: weight is the cost against the base model, unit_tokens is how many
 * tokens one STT second is worth. Both empty means the model is not offered to site AI tasks. Guarded because
 * the create migration of newer installs may already have them.
 */
return new class extends Migration
{
    public function __construct()
    {
        $connection = config('packstub-agents.limits_connection');
        $this->connection = is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_models', 'weight')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_models', function (Blueprint $table) {
            $table->decimal('weight', 8, 4)->nullable();
            $table->unsignedInteger('unit_tokens')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('agent_models', 'weight')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_models', function (Blueprint $table) {
            $table->dropColumn(['weight', 'unit_tokens']);
        });
    }
};
