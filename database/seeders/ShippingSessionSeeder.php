<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\ShippingSession;
use App\Models\User;
use Illuminate\Database\Seeder;

class ShippingSessionSeeder extends Seeder
{
    public function run(): void
    {
        $defaultCust = Customer::first();
        $superAdmin = User::where('email', 'superadmin@lms.local')->first() ?? User::first();
        $custA = Customer::where('email', 'customer@lms.local')->first() ?? $defaultCust;
        $custMining = Customer::where('email', 'logistics@unitedmining.co.id')->first() ?? $defaultCust;

        $cpKapal = Checkpoint::where('name', 'Kapal')->first();
        $cpPelabuhan = Checkpoint::where('name', 'Pelabuhan')->first();
        $cpSite = Checkpoint::where('name', 'Site')->first();

        $sessions = [
            [
                'assignment_no'         => 'TRK-2024-001',
                'cargo_name'            => 'Excavator CAT 320',
                'customer_id'           => $custA?->id,
                'created_by'            => $superAdmin?->id,
                'total_quantity'        => 1.00,
                'unit'                  => 'Unit',
                'origin'                => 'Tanjung Priok, Jakarta',
                'destination'           => 'Site Batubara, Balikpapan',
                'current_checkpoint_id' => $cpPelabuhan?->id,
                'status'                => 'in_transit',
            ],
            [
                'assignment_no'         => 'SES-2048',
                'cargo_name'            => 'Excavator CAT 320 GC',
                'customer_id'           => $custMining?->id,
                'created_by'            => $superAdmin?->id,
                'total_quantity'        => 2.00,
                'unit'                  => 'Unit',
                'origin'                => 'Pelabuhan Merak',
                'destination'           => 'Site Tambang Morowali',
                'current_checkpoint_id' => $cpPelabuhan?->id,
                'status'                => 'in_transit',
            ],
            [
                'assignment_no'         => 'TRK-2024-003',
                'cargo_name'            => 'Komatsu PC200-8 Heavy Excavator',
                'customer_id'           => $custMining?->id,
                'created_by'            => $superAdmin?->id,
                'total_quantity'        => 1.00,
                'unit'                  => 'Unit',
                'origin'                => 'Balikpapan',
                'destination'           => 'Site Muara Wahau',
                'current_checkpoint_id' => $cpSite?->id,
                'status'                => 'delivered',
            ],
            [
                'assignment_no'         => 'TRK-2024-004',
                'cargo_name'            => 'Komatsu PC300 Excavator',
                'customer_id'           => $custA?->id,
                'created_by'            => $superAdmin?->id,
                'total_quantity'        => 2.00,
                'unit'                  => 'Unit',
                'origin'                => 'Pelabuhan Tanjung Perak, Surabaya',
                'destination'           => 'Site Pertambangan Kutai',
                'current_checkpoint_id' => $cpKapal?->id,
                'status'                => 'in_transit',
            ],
        ];

        foreach ($sessions as $data) {
            if ($data['customer_id'] && $data['created_by']) {
                $session = ShippingSession::updateOrCreate(
                    ['assignment_no' => $data['assignment_no']],
                    $data
                );

                \App\Models\SessionUnit::updateOrCreate(
                    [
                        'shipping_session_id' => $session->id,
                        'unit_name'           => $data['cargo_name'],
                    ],
                    [
                        'quantity' => max(1, (int) round((float) $data['total_quantity'])),
                        'notes'    => null,
                    ]
                );
            }
        }
    }
}
