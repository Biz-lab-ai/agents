<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a provider row may do (null = everything its driver can) and, for Bedrock, its AWS region. */
return new class extends Migration
{
    public function __construct()
    {
        $connection = config('packstub-agents.limits_connection');
        $this->connection = is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasColumn('agent_providers', 'abilities')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->json('abilities')->nullable();
            $table->string('region', 50)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('agent_providers', 'abilities')) {
            return;
        }

        Schema::connection($this->connection)->table('agent_providers', function (Blueprint $table) {
            $table->dropColumn(['abilities', 'region']);
        });
    }
};
