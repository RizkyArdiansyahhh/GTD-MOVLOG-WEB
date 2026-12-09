<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('packing_list_items') && !Schema::hasColumn('packing_list_items', 'measure_type_override')) {
            Schema::table('packing_list_items', function (Blueprint $table) {
                $table->boolean('measure_type_override')->default(false)->after('measure_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('packing_list_items') && Schema::hasColumn('packing_list_items', 'measure_type_override')) {
            Schema::table('packing_list_items', function (Blueprint $table) {
                $table->dropColumn('measure_type_override');
            });
        }
    }
};
