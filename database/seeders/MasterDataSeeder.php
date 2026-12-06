<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Barge;
use App\Models\Berth;
use App\Models\Driver;
use App\Models\StorageLocation;
use App\Models\Truck;
use Illuminate\Database\Seeder;

class MasterDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // 1. Barges
        $barges = [
            ['name' => 'TB. Nusantara Jaya 01', 'capacity_ton' => 3000.00, 'call_sign' => 'YDA-1122', 'status' => 'active'],
            ['name' => 'TB. Samudera Perkasa 08', 'capacity_ton' => 5000.00, 'call_sign' => 'YDA-3344', 'status' => 'active'],
            ['name' => 'TB. Maritim Sejahtera 05', 'capacity_ton' => 7500.00, 'call_sign' => 'YDA-5566', 'status' => 'active'],
            ['name' => 'TB. Bahtera Logistik 12', 'capacity_ton' => 10000.00, 'call_sign' => 'YDA-7788', 'status' => 'active'],
        ];
        foreach ($barges as $b) {
            Barge::updateOrCreate(['name' => $b['name']], $b);
        }

        // 2. Berths
        $berths = [
            ['name' => 'Dermaga Semayang 01', 'port_name' => 'Pelindo Balikpapan', 'status' => 'active'],
            ['name' => 'Dermaga Kariangau Interport', 'port_name' => 'Pelindo Balikpapan', 'status' => 'active'],
            ['name' => 'Dermaga Jamrud Utara', 'port_name' => 'Pelindo Surabaya', 'status' => 'active'],
            ['name' => 'Dermaga Samudera Multipurpose', 'port_name' => 'Pelindo Tanjung Priok', 'status' => 'active'],
        ];
        foreach ($berths as $berth) {
            Berth::updateOrCreate(['name' => $berth['name']], $berth);
        }

        // 3. Storage Locations
        $storages = [
            ['name' => 'Area Penumpukan Terbuka A1', 'area_code' => 'YARD-A1', 'status' => 'active'],
            ['name' => 'Area Penumpukan Terbuka B2', 'area_code' => 'YARD-B2', 'status' => 'active'],
            ['name' => 'Gudang Transit Logistik C1', 'area_code' => 'WH-C1', 'status' => 'active'],
            ['name' => 'Stockpile Dermaga Timur', 'area_code' => 'STP-EAST', 'status' => 'active'],
        ];
        foreach ($storages as $s) {
            StorageLocation::updateOrCreate(['name' => $s['name']], $s);
        }

        // 4. Trucks
        $trucks = [
            ['license_plate' => 'B 9123 XA', 'brand_model' => 'Hino 500 FM 260 JD', 'vendor_name' => 'PT Trans Kargo Andalan', 'capacity_ton' => 20.00, 'status' => 'active'],
            ['license_plate' => 'B 9456 KB', 'brand_model' => 'Mitsubishi Fuso Fighter', 'vendor_name' => 'PT Trans Kargo Andalan', 'capacity_ton' => 25.00, 'status' => 'active'],
            ['license_plate' => 'B 9789 TC', 'brand_model' => 'Isuzu Giga FVR', 'vendor_name' => 'CV Logistik Mandiri', 'capacity_ton' => 20.00, 'status' => 'active'],
            ['license_plate' => 'B 9911 QA', 'brand_model' => 'Nissan Diesel CWB', 'vendor_name' => 'CV Logistik Mandiri', 'capacity_ton' => 30.00, 'status' => 'active'],
        ];
        foreach ($trucks as $t) {
            Truck::updateOrCreate(['license_plate' => $t['license_plate']], $t);
        }

        // 5. Drivers
        $drivers = [
            ['name' => 'Budi Santoso', 'phone' => '081234567801', 'license_number' => 'SIM-B2-9901', 'status' => 'active'],
            ['name' => 'Ahmad Fauzi', 'phone' => '081234567802', 'license_number' => 'SIM-B2-9902', 'status' => 'active'],
            ['name' => 'Wahyudi Pratama', 'phone' => '081234567803', 'license_number' => 'SIM-B2-9903', 'status' => 'active'],
            ['name' => 'Dedik Setiawan', 'phone' => '081234567804', 'license_number' => 'SIM-B2-9904', 'status' => 'active'],
        ];
        foreach ($drivers as $d) {
            Driver::updateOrCreate(['name' => $d['name'], 'license_number' => $d['license_number']], $d);
        }
    }
}
