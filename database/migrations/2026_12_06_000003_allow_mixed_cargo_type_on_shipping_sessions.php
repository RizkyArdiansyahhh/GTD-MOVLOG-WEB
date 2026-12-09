<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE shipping_sessions DROP CONSTRAINT IF EXISTS shipping_sessions_cargo_type_check");
            DB::statement("ALTER TABLE shipping_sessions ADD CONSTRAINT shipping_sessions_cargo_type_check CHECK (cargo_type IS NULL OR cargo_type IN ('COUNT', 'BULK', 'MIXED'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::table('shipping_sessions')->where('cargo_type', 'MIXED')->update(['cargo_type' => 'COUNT']);
            DB::statement("ALTER TABLE shipping_sessions DROP CONSTRAINT IF EXISTS shipping_sessions_cargo_type_check");
            DB::statement("ALTER TABLE shipping_sessions ADD CONSTRAINT shipping_sessions_cargo_type_check CHECK (cargo_type IS NULL OR cargo_type IN ('COUNT', 'BULK'))");
        }
    }
};
