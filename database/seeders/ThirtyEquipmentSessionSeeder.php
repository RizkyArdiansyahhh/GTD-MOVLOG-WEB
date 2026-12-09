<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\PackingListItem;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\SessionCheckpointService;
use Illuminate\Database\Seeder;

/**
 * Seeds a demo shipping session (TRK-2026-030) containing 30 units of heavy equipment
 * across 4 structured Packing List items so multi-unit / batch reporting can be tested easily.
 *
 * Run: php artisan db:seed --class=ThirtyEquipmentSessionSeeder
 */
class ThirtyEquipmentSessionSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmin = User::where('email', 'superadmin@lms.local')->first() ?? User::first();
        $budi = User::where('email', 'fieldworker@lms.local')->first() ?? $superAdmin;
        $customer = Customer::first();

        if (!$customer || !$superAdmin) {
            $this->command?->warn('Customer atau User belum tersedia. Jalankan DatabaseSeeder terlebih dahulu.');
            return;
        }

        $checkpoints = Checkpoint::orderBy('sequence', 'asc')->get();
        $cpKapal = $checkpoints->firstWhere('sequence', 1) ?? $checkpoints->first();

        $session = ShippingSession::updateOrCreate(
            ['assignment_no' => 'TRK-2026-030'],
            [
                'cargo_name'            => '30 Unit Alat Berat (Excavator, Bulldozer, Hauler, Crane)',
                'customer_id'           => $customer->id,
                'created_by'            => $superAdmin->id,
                'total_quantity'        => 30.00,
                'unit'                  => 'Unit',
                'origin'                => 'Pelabuhan Tanjung Priok, Jakarta',
                'destination'           => 'Site Pertambangan Kutai Timur',
                'current_checkpoint_id' => $cpKapal?->id,
                'status'                => 'in_transit',
            ]
        );

        // Structured Packing List Items (total = 30 Unit)
        $equipmentItems = [
            ['line_no' => 1, 'name' => 'Komatsu PC300 Excavator',           'qty' => 10.0],
            ['line_no' => 2, 'name' => 'Caterpillar D8T Bulldozer',         'qty' => 8.0],
            ['line_no' => 3, 'name' => 'Volvo A40G Articulated Hauler',     'qty' => 6.0],
            ['line_no' => 4, 'name' => 'Sany STC500 Truck Crane',           'qty' => 6.0],
        ];

        foreach ($equipmentItems as $item) {
            PackingListItem::updateOrCreate(
                [
                    'shipping_session_id' => $session->id,
                    'line_no'             => $item['line_no'],
                ],
                [
                    'item_name'             => $item['name'],
                    'total_quantity'        => $item['qty'],
                    'unit'                  => 'Unit',
                    'measure_type'          => PackingListItem::MEASURE_COUNT,
                    'measure_type_override' => false,
                    'is_active'             => true,
                ]
            );

            SessionUnit::updateOrCreate(
                [
                    'shipping_session_id' => $session->id,
                    'unit_name'           => $item['name'],
                ],
                [
                    'quantity' => (int) $item['qty'],
                ]
            );
        }

        // Create 4 SessionCheckpoints with immutable template snapshots & Budi as PIC
        foreach ($checkpoints as $checkpoint) {
            $seq = (int) $checkpoint->sequence;
            $status = $seq === 1 ? 'in_progress' : 'pending';
            $template = $checkpoint->reportTemplates()->latest()->first();
            $snapshot = $template
                ? SessionCheckpointService::buildTemplateSnapshotForTemplate($template)
                : null;

            $sc = SessionCheckpoint::updateOrCreate(
                [
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $checkpoint->id,
                ],
                [
                    'pic_user_id'       => $budi?->id,
                    'status'            => $status,
                    'actual_start'      => $seq === 1 ? now() : null,
                    'actual_finish'     => null,
                    'template_snapshot' => $snapshot,
                    'sync_status'       => 'SYNCED',
                ]
            );

            if ($budi) {
                SessionCheckpointPic::updateOrCreate(
                    [
                        'session_checkpoint_id' => $sc->id,
                        'user_id'               => $budi->id,
                    ],
                    [
                        'responsibility_scope' => 'ALL',
                        'is_primary'           => true,
                        'assigned_at'          => now(),
                    ]
                );
            }
        }

        $this->command?->info('Seeded session TRK-2026-030 (30 Unit Alat Berat across 4 Packing List items, without barges).');
    }
}
