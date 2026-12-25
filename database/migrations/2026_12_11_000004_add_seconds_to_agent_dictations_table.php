<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The length of an accepted recording (charged to the monthly quota) and the fingerprint of its file (idempotency check). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('agent_dictations', 'seconds')) {
            return;
        }

        Schema::table('agent_dictations', function (Blueprint $table) {
            $table->decimal('seconds', 10, 3)->nullable();
            $table->char('audio_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_dictations', function (Blueprint $table) {
            $table->dropColumn(['seconds', 'audio_sha256']);
        });
    }
};
