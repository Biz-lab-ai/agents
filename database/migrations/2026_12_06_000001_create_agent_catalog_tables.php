<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The operator's catalog of AI providers (with their keys) and of the models
 * offered on each. Like agent_limits it is operator-wide, so in a
 * database-per-tenant app it belongs to the central database
 * (packstub-agents.limits_connection).
 */
return new class extends Migration
{
    public function __construct()
    {
        $this->connection = config('packstub-agents.limits_connection');
    }

    public function up(): void
    {
        Schema::connection($this->connection)->create('agent_providers', function (Blueprint $table) {
            $table->id();
            $table->string('driver', 20); // anthropic | openai | gemini | eleven
            $table->string('name');
            $table->text('key')->nullable(); // encrypted cast: its length is not predictable
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::connection($this->connection)->create('agent_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('agent_providers')->restrictOnDelete(); // a provider in use is not deleted with its models
            $table->string('picker', 40); // auto | fast | deep | an own name
            $table->string('label')->nullable();
            $table->string('model');
            $table->string('effort', 20)->nullable();
            $table->string('kind', 10)->default('text'); // text | stt
            $table->boolean('enabled')->default(true);
            // Prices per 1M tokens; per_minute is for speech-to-text.
            $table->decimal('price_input', 12, 6)->nullable();
            $table->decimal('price_output', 12, 6)->nullable();
            $table->decimal('price_cache_read', 12, 6)->nullable();
            $table->decimal('price_cache_write', 12, 6)->nullable();
            $table->decimal('price_per_minute', 12, 6)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            // AgentModels::catalog() keys the models by picker within a provider.
            $table->unique(['provider_id', 'picker']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('agent_models');
        Schema::connection($this->connection)->dropIfExists('agent_providers');
    }
};
