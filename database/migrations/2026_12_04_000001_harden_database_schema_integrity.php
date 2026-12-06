<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Harden database schema integrity, foreign-key lifecycles, ULID morph compatibility, and indexes:
     * 1. ciqp_records.movement_id -> NULLABLE + partial unique index when movement_id IS NULL (supports CHECKPOINT scope before barge creation).
     * 2. reports.session_checkpoint_id -> ON DELETE CASCADE (prevents chk_report_scope_and_target violation on session/checkpoint deletion).
     * 3. documents.shipping_session_id -> ON DELETE SET NULL (protects verified legal/customs PDFs from accidental cascade deletion) + document_data -> jsonb.
     * 4. shipping_sessions.status -> default 'pending' (matches ShippingSessionStatus enum instead of invalid 'DRAFT').
     * 5. activity_log.subject_id & causer_id -> varchar(36) (prevents bigint crash with 26-char ULID models).
     * 6. Remove redundant duplicate B-tree indexes & add unique index on checkpoints.sequence.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        // 1. Normalize any legacy 'DRAFT' shipping session statuses before tightening default
        if (Schema::hasTable('shipping_sessions')) {
            DB::table('shipping_sessions')
                ->where('status', 'DRAFT')
                ->update(['status' => 'pending']);
        }

        if ($driver === 'pgsql') {
            // 1. ciqp_records: allow pre-movement CHECKPOINT-scoped CIQP records
            if (Schema::hasTable('ciqp_records')) {
                DB::statement('ALTER TABLE ciqp_records ALTER COLUMN movement_id DROP NOT NULL;');
                DB::statement('
                    CREATE UNIQUE INDEX IF NOT EXISTS ciqp_records_checkpoint_unattached_unique
                    ON ciqp_records (session_checkpoint_id)
                    WHERE movement_id IS NULL;
                ');
            }

            // 2. reports: cascade delete when session_checkpoint is deleted so SET NULL never violates chk_report_scope_and_target
            if (Schema::hasTable('reports')) {
                DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_session_checkpoint_id_foreign;');
                DB::statement('
                    ALTER TABLE reports
                    ADD CONSTRAINT reports_session_checkpoint_id_foreign
                    FOREIGN KEY (session_checkpoint_id) REFERENCES session_checkpoints(id)
                    ON UPDATE CASCADE ON DELETE CASCADE;
                ');
            }

            // 3. documents: protect legal/customs documents on session deletion & upgrade document_data to jsonb
            if (Schema::hasTable('documents')) {
                DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_shipping_session_id_foreign;');
                DB::statement('
                    ALTER TABLE documents
                    ADD CONSTRAINT documents_shipping_session_id_foreign
                    FOREIGN KEY (shipping_session_id) REFERENCES shipping_sessions(id)
                    ON UPDATE CASCADE ON DELETE SET NULL;
                ');
                DB::statement('ALTER TABLE documents ALTER COLUMN document_data TYPE jsonb USING document_data::jsonb;');
            }

            // 4. shipping_sessions: align default status with ShippingSessionStatus::PENDING ('pending')
            if (Schema::hasTable('shipping_sessions')) {
                DB::statement("ALTER TABLE shipping_sessions ALTER COLUMN status SET DEFAULT 'pending';");
            }

            // 5. activity_log: support 26-char ULID and 36-char UUID morph keys
            if (Schema::hasTable('activity_log')) {
                DB::statement('ALTER TABLE activity_log ALTER COLUMN subject_id TYPE varchar(36) USING subject_id::varchar(36);');
                DB::statement('ALTER TABLE activity_log ALTER COLUMN causer_id TYPE varchar(36) USING causer_id::varchar(36);');
            }

            // 6. Drop duplicate non-unique indexes superseded by unique indexes
            DB::statement('DROP INDEX IF EXISTS session_checkpoint_pics_session_checkpoint_id_user_id_index;');
            DB::statement('DROP INDEX IF EXISTS discharge_progress_logs_client_event_id_index;');

            // 7. Enforce unique sequence on master checkpoints if data is clean
            if (Schema::hasTable('checkpoints')) {
                $hasDuplicateSeq = DB::table('checkpoints')
                    ->select('sequence')
                    ->groupBy('sequence')
                    ->havingRaw('COUNT(*) > 1')
                    ->exists();

                if (!$hasDuplicateSeq) {
                    DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS checkpoints_sequence_unique ON checkpoints (sequence);');
                }
            }
        } else {
            // Portable fallback for SQLite / MySQL environments
            if (Schema::hasTable('ciqp_records')) {
                Schema::table('ciqp_records', function (Blueprint $table) {
                    $table->ulid('movement_id')->nullable()->change();
                });
            }

            if (Schema::hasTable('reports')) {
                Schema::table('reports', function (Blueprint $table) {
                    $table->dropForeign(['session_checkpoint_id']);
                    $table->foreign('session_checkpoint_id')
                        ->references('id')
                        ->on('session_checkpoints')
                        ->cascadeOnUpdate()
                        ->cascadeOnDelete();
                });
            }

            if (Schema::hasTable('documents')) {
                Schema::table('documents', function (Blueprint $table) {
                    $table->dropForeign(['shipping_session_id']);
                    $table->foreign('shipping_session_id')
                        ->references('id')
                        ->on('shipping_sessions')
                        ->cascadeOnUpdate()
                        ->nullOnDelete();
                });
            }

            if (Schema::hasTable('shipping_sessions')) {
                Schema::table('shipping_sessions', function (Blueprint $table) {
                    $table->string('status')->default('pending')->change();
                });
            }

            if (Schema::hasTable('activity_log')) {
                Schema::table('activity_log', function (Blueprint $table) {
                    $table->string('subject_id', 36)->nullable()->change();
                    $table->string('causer_id', 36)->nullable()->change();
                });
            }
        }
    }

    /**
     * Reverse the migrations cleanly.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS checkpoints_sequence_unique;');

            if (Schema::hasTable('session_checkpoint_pics')) {
                DB::statement('
                    CREATE INDEX IF NOT EXISTS session_checkpoint_pics_session_checkpoint_id_user_id_index
                    ON session_checkpoint_pics (session_checkpoint_id, user_id);
                ');
            }

            if (Schema::hasTable('discharge_progress_logs')) {
                DB::statement('
                    CREATE INDEX IF NOT EXISTS discharge_progress_logs_client_event_id_index
                    ON discharge_progress_logs (client_event_id);
                ');
            }

            if (Schema::hasTable('shipping_sessions')) {
                DB::statement("ALTER TABLE shipping_sessions ALTER COLUMN status SET DEFAULT 'DRAFT';");
            }

            if (Schema::hasTable('documents')) {
                DB::statement('ALTER TABLE documents ALTER COLUMN document_data TYPE json USING document_data::json;');
                DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_shipping_session_id_foreign;');
                DB::statement('
                    ALTER TABLE documents
                    ADD CONSTRAINT documents_shipping_session_id_foreign
                    FOREIGN KEY (shipping_session_id) REFERENCES shipping_sessions(id)
                    ON UPDATE CASCADE ON DELETE CASCADE;
                ');
            }

            if (Schema::hasTable('reports')) {
                DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_session_checkpoint_id_foreign;');
                DB::statement('
                    ALTER TABLE reports
                    ADD CONSTRAINT reports_session_checkpoint_id_foreign
                    FOREIGN KEY (session_checkpoint_id) REFERENCES session_checkpoints(id)
                    ON UPDATE CASCADE ON DELETE SET NULL;
                ');
            }

            if (Schema::hasTable('ciqp_records')) {
                DB::statement('DROP INDEX IF EXISTS ciqp_records_checkpoint_unattached_unique;');
                DB::table('ciqp_records')->whereNull('movement_id')->delete();
                DB::statement('ALTER TABLE ciqp_records ALTER COLUMN movement_id SET NOT NULL;');
            }
        }
    }
};
