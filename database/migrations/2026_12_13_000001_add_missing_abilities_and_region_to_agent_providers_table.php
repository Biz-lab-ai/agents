<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Finishes 2026_12_12_000003 where it stopped after one column: adds only the missing ones. */
return new class extends Migration
{
    public function __construct()
    {
        $connection = config('packstub-agents.limits_connection');
        $this->connection = is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        // Each column on its own: MariaDB adds them in separate ALTER statements, so a failed run can leave just one.
        $schema = Schema::connection($this->connection);
        $abilities = ! $schema->hasColumn('agent_providers', 'abilities');
        $region = ! $schema->hasColumn('agent_providers', 'region');
        if (! $abilities && ! $region) {
            return;
        }

        $schema->table('agent_providers', function (Blueprint $table) use ($abilities, $region) {
            if ($abilities) {
                $table->json('abilities')->nullable();
            }
            if ($region) {
                $table->string('region', 50)->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $columns = array_values(array_filter(['abilities', 'region'], fn (string $column) => $schema->hasColumn('agent_providers', $column)));
        if ($columns === []) {
            return;
        }

        $schema->table('agent_providers', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
    }
};
