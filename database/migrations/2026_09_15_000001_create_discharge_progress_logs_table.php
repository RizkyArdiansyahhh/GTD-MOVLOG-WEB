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
        if (!Schema::hasTable('discharge_progress_logs')) {
            Schema::create('discharge_progress_logs', function (Blueprint $table) {
                $table->ulid('id')->primary();

                $table->foreignUlid('shipping_session_id')
                    ->constrained('shipping_sessions')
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

                $table->decimal('quantity', 12, 2);
                $table->timestamp('event_at');
                $table->text('notes')->nullable();

                $table->foreignUlid('created_by')
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->restrictOnDelete();

                $table->string('client_event_id')->nullable()->index();
                $table->timestamps();

                $table->index(['shipping_session_id', 'movement_id']);
                $table->index(['report_id', 'event_at']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('discharge_progress_logs');
    }
};
