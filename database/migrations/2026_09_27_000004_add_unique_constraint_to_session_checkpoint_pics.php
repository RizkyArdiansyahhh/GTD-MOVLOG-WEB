<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('session_checkpoint_pics')) {
            return;
        }

        // Check whether an equivalent unique index already exists.
        $hasUniqueIndex = DB::table('pg_indexes')
            ->where('schemaname', 'public')
            ->where('tablename', 'session_checkpoint_pics')
            ->whereRaw("indexdef ILIKE '%UNIQUE INDEX%'")
            ->whereRaw("indexdef ILIKE '%(session_checkpoint_id, user_id)%'")
            ->exists();

        if (!$hasUniqueIndex) {
            Schema::table('session_checkpoint_pics', function ($table) {
                $table->unique(
                    ['session_checkpoint_id', 'user_id'],
                    'session_checkpoint_pics_checkpoint_user_unique'
                );
            });
        }

        // No DELETE operation. Preserve all existing PIC records.
    }

    public function down(): void
    {
        // Intentionally non-destructive.
    }
};
