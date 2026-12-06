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
        // 1. Create session_checkpoint_pics table for multi-PIC assignment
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

                $table->index(['session_checkpoint_id', 'user_id']);
                $table->index(['user_id', 'responsibility_scope']);
            });

            // Backfill existing session_checkpoints.pic_user_id into session_checkpoint_pics
            $existingCheckpoints = DB::table('session_checkpoints')
                ->whereNotNull('pic_user_id')
                ->select('id', 'pic_user_id', 'created_at')
                ->get();

            foreach ($existingCheckpoints as $chk) {
                DB::table('session_checkpoint_pics')->insert([
                    'id'                    => (string) Str::ulid(),
                    'session_checkpoint_id' => $chk->id,
                    'user_id'               => $chk->pic_user_id,
                    'responsibility_scope'  => 'ALL',
                    'is_primary'            => true,
                    'assigned_at'           => $chk->created_at ?? now(),
                    'created_at'            => now(),
                    'updated_at'            => now(),
                ]);
            }
        }

        // 2. Enhance report_photos with field_key, action_key, client_event_id
        Schema::table('report_photos', function (Blueprint $table) {
            if (!Schema::hasColumn('report_photos', 'field_key')) {
                $table->string('field_key')->nullable()->after('template_field_id');
            }
            if (!Schema::hasColumn('report_photos', 'action_key')) {
                $table->string('action_key')->nullable()->after('field_key');
            }
            if (!Schema::hasColumn('report_photos', 'client_event_id')) {
                $table->string('client_event_id')->nullable()->after('caption');
                $table->index('client_event_id');
            }
            $table->index(['report_id', 'field_key']);
        });

        // 3. Enhance report_values with field_key and action_key
        Schema::table('report_values', function (Blueprint $table) {
            if (!Schema::hasColumn('report_values', 'field_key')) {
                $table->string('field_key')->nullable()->after('template_field_id');
            }
            if (!Schema::hasColumn('report_values', 'action_key')) {
                $table->string('action_key')->nullable()->after('field_key');
            }
        });

        // 4. Enhance movements with allocated_quantity
        Schema::table('movements', function (Blueprint $table) {
            if (!Schema::hasColumn('movements', 'allocated_quantity')) {
                $table->decimal('allocated_quantity', 12, 2)->nullable()->after('movement_type');
            }
        });

        // 5. Enhance template_fields with action_key
        Schema::table('template_fields', function (Blueprint $table) {
            if (!Schema::hasColumn('template_fields', 'action_key')) {
                $table->string('action_key')->nullable()->default('operational')->after('field_key');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('template_fields', function (Blueprint $table) {
            $table->dropColumn('action_key');
        });

        Schema::table('movements', function (Blueprint $table) {
            $table->dropColumn('allocated_quantity');
        });

        Schema::table('report_values', function (Blueprint $table) {
            $table->dropColumn(['field_key', 'action_key']);
        });

        Schema::table('report_photos', function (Blueprint $table) {
            $table->dropIndex(['report_id', 'field_key']);
            $table->dropIndex(['client_event_id']);
            $table->dropColumn(['field_key', 'action_key', 'client_event_id']);
        });

        Schema::dropIfExists('session_checkpoint_pics');
    }
};
