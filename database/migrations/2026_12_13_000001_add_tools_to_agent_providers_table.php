<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which actions of the assistant a provider row's model may take (null = every action the role allows, [] = none). */
return new class extends Migration
{
    public function __construct()
    {
        $connection = config('packstub-agents.limits_connection');
        $this->connection = is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_providers', 'tools')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->json('tools')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('agent_providers', 'tools')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->dropColumn('tools');
        });
    }
};
