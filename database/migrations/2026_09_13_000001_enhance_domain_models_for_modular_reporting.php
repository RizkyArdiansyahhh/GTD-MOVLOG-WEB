<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Create session_checkpoint_pics if it does not exist.
        if (!Schema::hasTable('session_checkpoint_pics')) {
            Schema::create('session_checkpoint_pics', function (Blueprint $table) {
                $table->ulid('id')->primary();

                $table->foreignUlid('session_checkpoint_id')
                    ->constrained('session_checkpoints')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();

                $table->foreignUlid('user_id')
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();

                $table->string('responsibility_scope')->default('ALL');
                $table->boolean('is_primary')->default(false);
                $table->timestamp('assigned_at')->nullable();

                $table->timestamps();

                $table->index(
                    ['session_checkpoint_id', 'user_id'],
                    'session_checkpoint_pics_checkpoint_user_index'
                );

                $table->index(
                    ['user_id', 'responsibility_scope'],
                    'session_checkpoint_pics_user_scope_index'
                );
            });

            // Backfill legacy PIC assignments only when the table is newly created.
            $existingCheckpoints = DB::table('session_checkpoints')
                ->whereNotNull('pic_user_id')
                ->select('id', 'pic_user_id', 'created_at')
                ->get();

            foreach ($existingCheckpoints as $checkpoint) {
                DB::table('session_checkpoint_pics')->insert([
                    'id'                    => (string) Str::ulid(),
                    'session_checkpoint_id' => $checkpoint->id,
                    'user_id'               => $checkpoint->pic_user_id,
                    'responsibility_scope'  => 'ALL',
                    'is_primary'            => true,
                    'assigned_at'           => $checkpoint->created_at ?? now(),
                    'created_at'            => now(),
                    'updated_at'            => now(),
                ]);
            }
        }

        // Ensure existing session_checkpoint_pics tables have required columns.
        if (Schema::hasTable('session_checkpoint_pics')) {
            if (!Schema::hasColumn('session_checkpoint_pics', 'responsibility_scope')) {
                Schema::table('session_checkpoint_pics', function (Blueprint $table) {
                    $table->string('responsibility_scope')->default('ALL');
                });
            }

            $addedIsPrimary = !Schema::hasColumn('session_checkpoint_pics', 'is_primary');
            if ($addedIsPrimary) {
                Schema::table('session_checkpoint_pics', function (Blueprint $table) {
                    $table->boolean('is_primary')->default(false);
                });
            }

            if (!Schema::hasColumn('session_checkpoint_pics', 'assigned_at')) {
                Schema::table('session_checkpoint_pics', function (Blueprint $table) {
                    $table->timestamp('assigned_at')->nullable();
                });
            }

            if ($addedIsPrimary) {
                $checkpoints = DB::table('session_checkpoints')
                    ->whereNotNull('pic_user_id')
                    ->select('id', 'pic_user_id', 'created_at')
                    ->get();

                foreach ($checkpoints as $checkpoint) {
                    DB::table('session_checkpoint_pics')
                        ->where('session_checkpoint_id', $checkpoint->id)
                        ->where('user_id', $checkpoint->pic_user_id)
                        ->update([
                            'is_primary'  => true,
                            'assigned_at' => DB::raw('COALESCE(assigned_at, created_at, CURRENT_TIMESTAMP)'),
                        ]);
                }
            }

            DB::statement('
                CREATE INDEX IF NOT EXISTS session_checkpoint_pics_user_scope_index
                ON session_checkpoint_pics (user_id, responsibility_scope)
            ');
        }

        // 2. Enhance report_photos.
        if (Schema::hasTable('report_photos')) {
            if (!Schema::hasColumn('report_photos', 'field_key')) {
                Schema::table('report_photos', function (Blueprint $table) {
                    $table->string('field_key')->nullable();
                });
            }

            if (!Schema::hasColumn('report_photos', 'action_key')) {
                Schema::table('report_photos', function (Blueprint $table) {
                    $table->string('action_key')->nullable();
                });
            }

            if (!Schema::hasColumn('report_photos', 'client_event_id')) {
                Schema::table('report_photos', function (Blueprint $table) {
                    $table->string('client_event_id')->nullable();
                });

                DB::statement('
                    CREATE INDEX IF NOT EXISTS report_photos_client_event_id_index
                    ON report_photos (client_event_id)
                ');
            }

            DB::statement('
                CREATE INDEX IF NOT EXISTS report_photos_report_id_field_key_index
                ON report_photos (report_id, field_key)
            ');
        }

        // 3. Enhance report_values.
        if (Schema::hasTable('report_values')) {
            if (!Schema::hasColumn('report_values', 'field_key')) {
                Schema::table('report_values', function (Blueprint $table) {
                    $table->string('field_key')->nullable();
                });
            }

            if (!Schema::hasColumn('report_values', 'action_key')) {
                Schema::table('report_values', function (Blueprint $table) {
                    $table->string('action_key')->nullable();
                });
            }
        }

        // 4. Enhance movements.
        if (Schema::hasTable('movements')
            && !Schema::hasColumn('movements', 'allocated_quantity')) {
            Schema::table('movements', function (Blueprint $table) {
                $table->decimal('allocated_quantity', 12, 2)->nullable();
            });
        }

        // 5. Enhance template_fields.
        if (Schema::hasTable('template_fields')
            && !Schema::hasColumn('template_fields', 'action_key')) {
            Schema::table('template_fields', function (Blueprint $table) {
                $table->string('action_key')
                    ->nullable()
                    ->default('operational');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Intentionally non-destructive.
     * Existing data and schema changes are preserved.
     */
    public function down(): void
    {
        // Do not drop session_checkpoint_pics or its data.
        // Do not remove columns that may contain production data.
    }
};
