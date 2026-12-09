<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('shipping_sessions', function (Blueprint $table) {
            if (!Schema::hasColumn('shipping_sessions', 'finance_triggered_at')) {
                $table->timestamp('finance_triggered_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('shipping_sessions', 'finance_triggered_by')) {
                $table->foreignUlid('finance_triggered_by')
                    ->nullable()
                    ->after('finance_triggered_at')
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('shipping_sessions', 'finance_notes')) {
                $table->text('finance_notes')->nullable()->after('finance_triggered_by');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipping_sessions', function (Blueprint $table) {
            $table->dropForeign(['finance_triggered_by']);
            $table->dropColumn(['finance_triggered_at', 'finance_triggered_by', 'finance_notes']);
        });
    }
};
