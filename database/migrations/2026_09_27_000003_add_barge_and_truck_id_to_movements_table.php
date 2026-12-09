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
        Schema::table('movements', function (Blueprint $table) {
            $table->foreignId('barge_id')->nullable()->after('parent_movement_id')->constrained('barges')->nullOnDelete();
            $table->foreignId('truck_id')->nullable()->after('barge_id')->constrained('trucks')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('movements', function (Blueprint $table) {
            $table->dropForeign(['barge_id']);
            $table->dropColumn('barge_id');
            $table->dropForeign(['truck_id']);
            $table->dropColumn('truck_id');
        });
    }
};
