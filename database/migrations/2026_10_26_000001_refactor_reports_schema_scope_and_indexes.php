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
        // 1. Tambah kolom scope pada tabel reports
        if (!Schema::hasColumn('reports', 'scope')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->string('scope', 20)->default('MOVEMENT')->after('report_type');
                $table->index('scope');
            });
        }

        // 2. Set nilai scope untuk data lama sebelum CHECK constraint dipasang
        DB::table('reports')->whereNull('movement_id')->update(['scope' => 'CHECKPOINT']);
        DB::table('reports')->whereNotNull('movement_id')->update(['scope' => 'MOVEMENT']);

        // 3. Tambah kolom legacy_report_id untuk audit trail reversibilitas
        if (!Schema::hasColumn('report_photos', 'legacy_report_id')) {
            Schema::table('report_photos', function (Blueprint $table) {
                $table->string('legacy_report_id', 36)->nullable()->after('report_id');
                $table->index('legacy_report_id');
            });
        }

        if (!Schema::hasColumn('report_values', 'legacy_report_id')) {
            Schema::table('report_values', function (Blueprint $table) {
                $table->string('legacy_report_id', 36)->nullable()->after('report_id');
                $table->index('legacy_report_id');
            });
        }

        // 4. Buat tabel audit checkpoint_general_report_backfills
        if (!Schema::hasTable('checkpoint_general_report_backfills')) {
            Schema::create('checkpoint_general_report_backfills', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('session_checkpoint_id')
                    ->constrained('session_checkpoints')
                    ->cascadeOnDelete();
                $table->foreignUlid('general_report_id')
                    ->constrained('reports')
                    ->cascadeOnDelete();
                $table->foreignUlid('source_movement_id')
                    ->nullable()
                    ->constrained('movements')
                    ->nullOnDelete();
                $table->foreignUlid('source_report_id')
                    ->nullable()
                    ->constrained('reports')
                    ->nullOnDelete();
                $table->integer('photos_moved_count')->default(0);
                $table->integer('values_moved_count')->default(0);
                $table->boolean('was_general_report_created')->default(false);
                $table->timestamps();
            });
        }

        // 5. Drop constraint lama reports_session_checkpoint_movement_unique jika ada
        // Menggunakan block aman untuk Postgres
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_session_checkpoint_movement_unique;');

        // 6. Pasang CHECK constraint chk_report_scope_and_target
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS chk_report_scope_and_target;');
        DB::statement("
            ALTER TABLE reports ADD CONSTRAINT chk_report_scope_and_target CHECK (
                (scope = 'MOVEMENT' AND movement_id IS NOT NULL) OR
                (scope = 'CHECKPOINT' AND movement_id IS NULL AND session_checkpoint_id IS NOT NULL)
            );
        ");

        // 7. Pasang dua partial unique index
        DB::statement('DROP INDEX IF EXISTS reports_checkpoint_movement_idx;');
        DB::statement('DROP INDEX IF EXISTS reports_checkpoint_general_idx;');

        DB::statement("
            CREATE UNIQUE INDEX reports_checkpoint_movement_idx 
            ON reports (session_checkpoint_id, movement_id) 
            WHERE movement_id IS NOT NULL;
        ");

        DB::statement("
            CREATE UNIQUE INDEX reports_checkpoint_general_idx 
            ON reports (session_checkpoint_id) 
            WHERE movement_id IS NULL;
        ");

        // 8. Update FK movement_id to CASCADE ON DELETE agar tidak memicu SET NULL yang melanggar chk_report_scope_and_target
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_movement_id_foreign;');
        DB::statement('ALTER TABLE reports ADD CONSTRAINT reports_movement_id_foreign FOREIGN KEY (movement_id) REFERENCES movements(id) ON UPDATE CASCADE ON DELETE CASCADE;');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Restore FK movement_id to SET NULL
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_movement_id_foreign;');
        DB::statement('ALTER TABLE reports ADD CONSTRAINT reports_movement_id_foreign FOREIGN KEY (movement_id) REFERENCES movements(id) ON UPDATE CASCADE ON DELETE SET NULL;');

        // Drop partial unique indexes
        DB::statement('DROP INDEX IF EXISTS reports_checkpoint_movement_idx;');
        DB::statement('DROP INDEX IF EXISTS reports_checkpoint_general_idx;');

        // Drop CHECK constraint
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS chk_report_scope_and_target;');

        // Drop audit table
        Schema::dropIfExists('checkpoint_general_report_backfills');

        // Drop legacy_report_id columns
        if (Schema::hasColumn('report_photos', 'legacy_report_id')) {
            Schema::table('report_photos', function (Blueprint $table) {
                $table->dropIndex(['legacy_report_id']);
                $table->dropColumn('legacy_report_id');
            });
        }

        if (Schema::hasColumn('report_values', 'legacy_report_id')) {
            Schema::table('report_values', function (Blueprint $table) {
                $table->dropIndex(['legacy_report_id']);
                $table->dropColumn('legacy_report_id');
            });
        }

        // Re-add old unique constraint
        DB::statement('ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_session_checkpoint_movement_unique;');
        DB::statement('
            ALTER TABLE reports ADD CONSTRAINT reports_session_checkpoint_movement_unique 
            UNIQUE (session_checkpoint_id, movement_id);
        ');

        // Drop scope column
        if (Schema::hasColumn('reports', 'scope')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropIndex(['scope']);
                $table->dropColumn('scope');
            });
        }
    }
};
