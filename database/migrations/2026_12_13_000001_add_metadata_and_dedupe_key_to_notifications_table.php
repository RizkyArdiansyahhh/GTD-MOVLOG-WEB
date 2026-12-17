<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('event_code', 64)->nullable()->after('type');
            $table->char('shipping_session_id', 26)->nullable()->after('event_code');
            $table->string('dedupe_key', 191)->nullable()->after('shipping_session_id');

            $table->index('event_code');
            $table->index('shipping_session_id');
            $table->unique('dedupe_key', 'notifications_dedupe_key_unique');

            $table->foreign('shipping_session_id')
                ->references('id')
                ->on('shipping_sessions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropForeign(['shipping_session_id']);
            $table->dropUnique('notifications_dedupe_key_unique');
            $table->dropIndex(['shipping_session_id']);
            $table->dropIndex(['event_code']);
            $table->dropColumn(['event_code', 'shipping_session_id', 'dedupe_key']);
        });
    }
};
