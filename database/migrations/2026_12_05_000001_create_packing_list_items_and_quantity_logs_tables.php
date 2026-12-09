<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('packing_list_items')) {
            Schema::create('packing_list_items', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('shipping_session_id')
                    ->constrained('shipping_sessions')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->foreignUlid('source_document_id')
                    ->nullable()
                    ->constrained('documents')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->unsignedInteger('line_no');
                $table->string('item_name', 255);
                $table->decimal('total_quantity', 14, 3);
                $table->string('unit', 50)->default('UNIT');
                $table->string('measure_type', 16)->default('COUNT');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['shipping_session_id', 'line_no'], 'packing_list_items_session_line_unique');
                $table->index(['shipping_session_id', 'is_active'], 'packing_list_items_session_active_idx');
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE packing_list_items ADD CONSTRAINT packing_list_items_measure_type_check CHECK (measure_type IN ('COUNT', 'BULK'))");
                DB::statement("ALTER TABLE packing_list_items ADD CONSTRAINT packing_list_items_total_qty_positive CHECK (total_quantity > 0)");
            }
        }

        if (!Schema::hasTable('quantity_logs')) {
            Schema::create('quantity_logs', function (Blueprint $table) {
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
                    ->nullable()
                    ->constrained('movements')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->foreignUlid('packing_list_item_id')
                    ->constrained('packing_list_items')
                    ->cascadeOnUpdate()
                    ->restrictOnDelete();
                $table->foreignUlid('report_id')
                    ->nullable()
                    ->constrained('reports')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->string('action_key', 64);
                $table->decimal('quantity', 14, 3);
                $table->string('unit', 50);
                $table->string('client_event_id', 100)->unique('quantity_logs_client_event_id_unique');
                $table->foreignUlid('reported_by')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->timestamp('reported_at');
                $table->timestamp('voided_at')->nullable();
                $table->string('void_reason', 255)->nullable();
                $table->timestamps();

                $table->index(
                    ['shipping_session_id', 'session_checkpoint_id', 'packing_list_item_id'],
                    'quantity_logs_session_chk_item_idx'
                );
                $table->index(['movement_id', 'voided_at'], 'quantity_logs_movement_void_idx');
                $table->index(['report_id', 'voided_at'], 'quantity_logs_report_void_idx');
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE quantity_logs ADD CONSTRAINT quantity_logs_qty_positive CHECK (quantity > 0)");
            }
        }

        Schema::table('movements', function (Blueprint $table) {
            if (!Schema::hasColumn('movements', 'allocated_unit')) {
                $table->string('allocated_unit', 50)->nullable()->after('allocated_quantity');
            }
            if (!Schema::hasColumn('movements', 'client_event_id')) {
                $table->string('client_event_id', 100)->nullable()->after('created_by');
                $table->unique('client_event_id', 'movements_client_event_id_unique');
            }
        });

        Schema::table('shipping_sessions', function (Blueprint $table) {
            if (!Schema::hasColumn('shipping_sessions', 'cargo_type')) {
                $table->string('cargo_type', 16)->nullable()->after('unit');
            }
            if (!Schema::hasColumn('shipping_sessions', 'requires_lashing')) {
                $table->boolean('requires_lashing')->default(true)->after('cargo_type');
            }
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE shipping_sessions DROP CONSTRAINT IF EXISTS shipping_sessions_cargo_type_check");
            DB::statement("ALTER TABLE shipping_sessions ADD CONSTRAINT shipping_sessions_cargo_type_check CHECK (cargo_type IS NULL OR cargo_type IN ('COUNT', 'BULK'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE shipping_sessions DROP CONSTRAINT IF EXISTS shipping_sessions_cargo_type_check");
        }

        Schema::table('shipping_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('shipping_sessions', 'requires_lashing')) {
                $table->dropColumn('requires_lashing');
            }
            if (Schema::hasColumn('shipping_sessions', 'cargo_type')) {
                $table->dropColumn('cargo_type');
            }
        });

        Schema::table('movements', function (Blueprint $table) {
            if (Schema::hasColumn('movements', 'client_event_id')) {
                $table->dropUnique('movements_client_event_id_unique');
                $table->dropColumn('client_event_id');
            }
            if (Schema::hasColumn('movements', 'allocated_unit')) {
                $table->dropColumn('allocated_unit');
            }
        });

        Schema::dropIfExists('quantity_logs');
        Schema::dropIfExists('packing_list_items');
    }
};
