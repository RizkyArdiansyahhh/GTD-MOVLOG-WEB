<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('report_exports')) {
            Schema::create('report_exports', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();
                $table->string('report_name');
                $table->string('format', 16); // pdf, excel, csv
                $table->date('date_from')->nullable();
                $table->date('date_to')->nullable();
                $table->string('file_name');
                $table->string('file_path');
                $table->unsignedBigInteger('file_size_bytes')->default(0);
                $table->string('status', 20)->default('ready'); // ready, expired, failed
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'created_at']);
                $table->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
