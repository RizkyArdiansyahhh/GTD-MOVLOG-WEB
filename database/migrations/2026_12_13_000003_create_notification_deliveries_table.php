<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->uuid('notification_id');
            $table->char('user_id', 26);
            $table->char('user_device_id', 26);
            $table->string('channel', 20)->default('fcm');
            $table->string('status', 20)->default('pending'); // pending, sent, failed, skipped, expired
            $table->string('provider_message_id', 191)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->unique(['notification_id', 'channel', 'user_device_id'], 'notif_deliveries_unique_target');

            $table->foreign('notification_id')
                ->references('id')
                ->on('notifications')
                ->cascadeOnDelete();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
            $table->foreign('user_device_id')
                ->references('id')
                ->on('user_devices')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
