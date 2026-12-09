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
        if (Schema::hasTable('session_checkpoint_pics')) {
            // 1. Safely deduplicate any existing records keeping the latest updated assignment
            DB::statement("
                DELETE FROM session_checkpoint_pics a
                USING session_checkpoint_pics b
                WHERE a.id < b.id
                  AND a.session_checkpoint_id = b.session_checkpoint_id
                  AND a.user_id = b.user_id
            ");

            // 2. Add composite unique constraint on (session_checkpoint_id, user_id)
            Schema::table('session_checkpoint_pics', function (Blueprint $table) {
                $table->unique(
                    ['session_checkpoint_id', 'user_id'],
                    'session_checkpoint_pics_checkpoint_user_unique'
                );
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('session_checkpoint_pics')) {
            Schema::table('session_checkpoint_pics', function (Blueprint $table) {
                $table->dropUnique('session_checkpoint_pics_checkpoint_user_unique');
            });
        }
    }
};
