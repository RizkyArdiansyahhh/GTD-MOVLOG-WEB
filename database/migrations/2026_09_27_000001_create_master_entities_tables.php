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
        // 1. Barges (Master Armada Kapal Tongkang)
        Schema::create('barges', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('capacity_ton', 12, 2)->default(0.00);
            $table->string('call_sign')->nullable();
            $table->string('status')->default('active'); // active, maintenance, inactive
            $table->timestamps();
        });

        // 2. Berths (Master Dermaga Sandar Pelindo)
        Schema::create('berths', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('port_name')->default('Pelindo');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        // 3. Storage Locations (Master Area Penumpukan / Transit)
        Schema::create('storage_locations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('area_code')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        // 4. Trucks (Master Armada Truk Vendor)
        Schema::create('trucks', function (Blueprint $table) {
            $table->id();
            $table->string('license_plate')->unique();
            $table->string('brand_model')->nullable();
            $table->string('vendor_name')->nullable();
            $table->decimal('capacity_ton', 12, 2)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        // 5. Drivers (Master Pengemudi Truk)
        Schema::create('drivers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('license_number')->nullable(); // SIM
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('drivers');
        Schema::dropIfExists('trucks');
        Schema::dropIfExists('storage_locations');
        Schema::dropIfExists('berths');
        Schema::dropIfExists('barges');
    }
};
