<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A monthly voice input limit per workspace, in minutes (null = the config default applies). */
return new class extends Migration
{
    public function __construct()
    {
        $this->connection = config('packstub-agents.limits_connection');
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_limits', 'dictation_minutes_per_month')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_limits', function (Blueprint $table) {
            $table->unsignedInteger('dictation_minutes_per_month')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('agent_limits', function (Blueprint $table) {
            $table->dropColumn('dictation_minutes_per_month');
        });
    }
};
