<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who confirmed a provider key as paid, when, and the fingerprint of that key (a changed key is not confirmed). */
return new class extends Migration
{
    public function __construct()
    {
        $connection = config('packstub-agents.limits_connection');
        $this->connection = is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_providers', 'paid_key_sha256')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->timestamp('paid_confirmed_at')->nullable();
            $table->unsignedBigInteger('paid_confirmed_by')->nullable();
            $table->char('paid_key_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('agent_providers', 'paid_key_sha256')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->dropColumn(['paid_confirmed_at', 'paid_confirmed_by', 'paid_key_sha256']);
        });
    }
};
