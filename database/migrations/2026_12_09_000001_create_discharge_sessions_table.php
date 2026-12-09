<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('discharge_sessions')) {
            Schema::create('discharge_sessions', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('shipping_session_id')
                    ->constrained('shipping_sessions')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->foreignUlid('session_checkpoint_id')
                    ->constrained('session_checkpoints')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->foreignUlid('movement_id')
                    ->constrained('movements')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->foreignUlid('report_id')
                    ->constrained('reports')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->string('action_key', 64);
                $table->unsignedInteger('session_number');
                $table->string('status', 20)->default('OPEN');
                $table->string('source', 30)->default('session_api');
                $table->unsignedInteger('version')->default(1);
                $table->timestamp('started_at');
                $table->timestamp('ended_at')->nullable();
                $table->foreignUlid('opened_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->foreignUlid('updated_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->foreignUlid('closed_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->timestamp('reopened_at')->nullable();
                $table->foreignUlid('reopened_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->string('reopen_reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->string('client_event_id', 100)->unique('discharge_sessions_client_event_id_unique');
                $table->timestamp('voided_at')->nullable();
                $table->foreignUlid('voided_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->string('void_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(
                    ['report_id', 'action_key', 'session_number'],
                    'discharge_sessions_report_action_num_unique'
                );
                $table->index(
                    ['movement_id', 'action_key', 'voided_at'],
                    'discharge_sessions_mov_action_void_idx'
                );
            });
        }

        if (Schema::hasTable('quantity_logs')) {
            Schema::table('quantity_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('quantity_logs', 'discharge_session_id')) {
                    $table->foreignUlid('discharge_session_id')
                        ->nullable()
                        ->after('report_id')
                        ->constrained('discharge_sessions')
                        ->cascadeOnUpdate()
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('quantity_logs', 'replaced_by_log_id')) {
                    $table->ulid('replaced_by_log_id')
                        ->nullable()
                        ->after('void_reason');
                }
            });
        }

        if (Schema::hasTable('report_photos')) {
            Schema::table('report_photos', function (Blueprint $table) {
                if (!Schema::hasColumn('report_photos', 'discharge_session_id')) {
                    $table->foreignUlid('discharge_session_id')
                        ->nullable()
                        ->after('report_id')
                        ->constrained('discharge_sessions')
                        ->cascadeOnUpdate()
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('report_photos', 'late_upload')) {
                    $table->boolean('late_upload')
                        ->default(false)
                        ->after('is_cover');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('report_photos')) {
            Schema::table('report_photos', function (Blueprint $table) {
                if (Schema::hasColumn('report_photos', 'discharge_session_id')) {
                    $table->dropConstrainedForeignId('discharge_session_id');
                }
                if (Schema::hasColumn('report_photos', 'late_upload')) {
                    $table->dropColumn('late_upload');
                }
            });
        }

        if (Schema::hasTable('quantity_logs')) {
            Schema::table('quantity_logs', function (Blueprint $table) {
                if (Schema::hasColumn('quantity_logs', 'discharge_session_id')) {
                    $table->dropConstrainedForeignId('discharge_session_id');
                }
                if (Schema::hasColumn('quantity_logs', 'replaced_by_log_id')) {
                    $table->dropColumn('replaced_by_log_id');
                }
            });
        }

        Schema::dropIfExists('discharge_sessions');
    }
};
