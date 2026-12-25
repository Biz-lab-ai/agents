<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The base url of an OpenAI-compatible provider. Guarded because the create
 * migration of newer installs may already have it.
 */
return new class extends Migration
{
    public function __construct()
    {
        $this->connection = config('packstub-agents.limits_connection');
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_providers', 'url')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->string('url', 255)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('agent_providers', 'url')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->dropColumn('url');
        });
    }
};
