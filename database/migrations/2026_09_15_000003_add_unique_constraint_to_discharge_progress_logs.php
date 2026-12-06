<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('discharge_progress_logs')) {
            // 1. Safely deduplicate existing client_event_id records keeping the earliest inserted record
            DB::statement("
                DELETE FROM discharge_progress_logs a
                USING discharge_progress_logs b
                WHERE a.id > b.id
                  AND a.client_event_id = b.client_event_id
                  AND a.client_event_id IS NOT NULL
            ");

            // 2. Add unique constraint on client_event_id
            Schema::table('discharge_progress_logs', function (Blueprint $table) {
                $table->unique('client_event_id', 'discharge_progress_logs_client_event_id_unique');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('discharge_progress_logs')) {
            Schema::table('discharge_progress_logs', function (Blueprint $table) {
                $table->dropUnique('discharge_progress_logs_client_event_id_unique');
            });
        }
    }
};
