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
        // Priority 2: CIQP Records
        Schema::create('ciqp_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('session_checkpoint_id')
                ->constrained('session_checkpoints')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->foreignUlid('movement_id')
                ->constrained('movements')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->string('status')->default('PENDING'); // PENDING, IN_PROGRESS, CLEARED, REJECTED
            $table->string('approval_photo_url')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->foreignUlid('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['session_checkpoint_id', 'movement_id']);
        });

        // Priority 3: Lashings
        Schema::create('lashings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('movement_id')
                ->constrained('movements')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->integer('checkpoint_sequence'); // 1 for Tongkang, 3 for Truck
            $table->string('status')->default('PENDING'); // PENDING, IN_PROGRESS, COMPLETED
            $table->string('photo_url')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUlid('verified_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            // Idempotency: single lashing per movement and sequence
            $table->unique(['movement_id', 'checkpoint_sequence']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lashings');
        Schema::dropIfExists('ciqp_records');
    }
};
