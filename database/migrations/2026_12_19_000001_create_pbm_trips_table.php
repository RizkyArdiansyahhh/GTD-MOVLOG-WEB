<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pbm_trips')) {
            Schema::create('pbm_trips', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('session_checkpoint_id')
                    ->constrained('session_checkpoints')
                    ->cascadeOnDelete();
                $table->unsignedInteger('trip_no');
                $table->string('status', 20)->default('in_progress'); // in_progress, completed, void

                $table->timestamp('departed_at')->nullable();
                $table->decimal('departed_lat', 10, 7)->nullable();
                $table->decimal('departed_lng', 10, 7)->nullable();
                $table->foreignUlid('departed_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp('arrived_at')->nullable();
                $table->decimal('arrived_lat', 10, 7)->nullable();
                $table->decimal('arrived_lng', 10, 7)->nullable();
                $table->foreignUlid('arrived_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp('onboard_at')->nullable();
                $table->decimal('onboard_lat', 10, 7)->nullable();
                $table->decimal('onboard_lng', 10, 7)->nullable();
                $table->foreignUlid('onboard_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->text('notes')->nullable();
                $table->string('void_reason', 500)->nullable();
                $table->foreignUlid('voided_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->timestamp('voided_at')->nullable();

                $table->string('client_event_id', 100)->nullable()->unique();
                $table->timestamps();

                $table->index(['session_checkpoint_id', 'trip_no']);
                $table->index(['session_checkpoint_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pbm_trips');
    }
};
