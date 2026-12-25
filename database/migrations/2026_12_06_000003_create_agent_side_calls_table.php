<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per side call of an assistant turn (title, summary, classifier, guard, decision), from the usage of the
 * provider's response. The turn's own answer is not here: agent_turns counts it. Lives next to agent_turns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_side_calls', function (Blueprint $table) {
            $table->id();
            $table->string('tenant')->nullable();
            $table->string('participant_type')->nullable();
            $table->unsignedBigInteger('participant_id')->nullable();
            $table->string('conversation_id', 36)->nullable();
            $table->string('kind', 20); // title | summary | classifier | guard | decision | transcription
            $table->string('provider', 32)->nullable();
            $table->string('model')->nullable();
            $table->string('invocation_id', 64)->unique(); // the same response written twice is one row
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cache_read_tokens')->default(0);
            $table->unsignedBigInteger('cache_write_tokens')->default(0);
            $table->decimal('seconds', 10, 3)->nullable();
            $table->decimal('cost', 12, 6)->nullable(); // in config pricing.currency; null when unknown
            $table->timestamps();

            $table->index(['tenant', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_side_calls');
    }
};
