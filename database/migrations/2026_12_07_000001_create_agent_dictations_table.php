<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per dictation request of the microphone button (the Idempotency-Key), so a repeat is one recognition call.
 * The recognized text is not here: it sits in the cache for 600 s.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_dictations', function (Blueprint $table) {
            $table->id();
            $table->string('tenant', 64)->default(''); // '' without a tenant: a NULL would never collide in the unique index
            $table->string('participant_type', 191);
            $table->unsignedBigInteger('participant_id');
            $table->uuid('idempotency_key');
            $table->string('status', 10); // pending | done | failed
            $table->timestamps();

            $table->unique(['tenant', 'participant_type', 'participant_id', 'idempotency_key'], 'agent_dictations_request_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_dictations');
    }
};
