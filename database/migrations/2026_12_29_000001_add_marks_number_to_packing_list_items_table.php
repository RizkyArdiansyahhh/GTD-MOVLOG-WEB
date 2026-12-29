<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_list_items', function (Blueprint $table) {
            $table->string('marks_number', 150)->nullable()->after('item_name');
            $table->index(['shipping_session_id', 'marks_number'], 'pli_session_marks_idx');
        });
    }

    public function down(): void
    {
        Schema::table('packing_list_items', function (Blueprint $table) {
            $table->dropIndex('pli_session_marks_idx');
            $table->dropColumn('marks_number');
        });
    }
};
