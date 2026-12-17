<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\ShippingSessionStatus;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FreshDischargeSessionSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmin = User::where('email', 'superadmin@lms.local')->first() ?? User::firstOrFail();
        $customer = Customer::firstOrFail();
        $cpKapal = Checkpoint::where('sequence', 1)->firstOrFail();
        $budi = User::where('email', 'fieldworker@lms.local')->first() ?? $superAdmin;

        $assignmentNo = 'TRK-2026-031';
        $existing = ShippingSession::where('assignment_no', $assignmentNo)->first();
        if ($existing) {
            $this->command?->info("Session {$assignmentNo} sudah ada (id={$existing->id}), dilewati.");
            return;
        }

        $session = DB::transaction(function () use ($assignmentNo, $customer, $superAdmin, $cpKapal, $budi) {
            $session = ShippingSession::create([
                'assignment_no'         => $assignmentNo,
                'cargo_name'            => 'Alat Berat & Material (6 Unit)',
                'cargo_type'            => 'COUNT',
                'customer_id'           => $customer->id,
                'created_by'            => $superAdmin->id,
                'total_quantity'        => 6.00,
                'unit'                  => 'Unit',
                'origin'                => 'Pelabuhan Tanjung Perak, Surabaya',
                'destination'           => 'Site Pertambangan Kutai',
                'current_checkpoint_id' => $cpKapal->id,
                'status'                => ShippingSessionStatus::IN_TRANSIT->value,
            ]);

            // Inisialisasi 4 checkpoint dengan template_snapshot terbaru (memuat bongkar_mv & discharge_port mode discharge_sessions)
            app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
                'pic_user_id' => $budi->id,
            ]);

            // Pastikan Budi menjadi PIC utama ALL di keempat tahap
            $checkpoints = SessionCheckpoint::where('shipping_session_id', $session->id)->get();
            foreach ($checkpoints as $sc) {
                SessionCheckpointPic::updateOrCreate(
                    [
                        'session_checkpoint_id' => $sc->id,
                        'user_id'               => $budi->id,
                    ],
                    [
                        'is_primary'  => true,
                        'assigned_at' => now(),
                    ]
                );
            }

            // Packing list items (belum ada tongkang & belum ada laporan)
            $items = [
                ['item_name' => 'Komatsu PC300 Excavator', 'total_quantity' => 4, 'unit' => 'Unit', 'measure_type' => 'COUNT'],
                ['item_name' => 'Caterpillar D8T Bulldozer', 'total_quantity' => 2, 'unit' => 'Unit', 'measure_type' => 'COUNT'],
            ];

            foreach ($items as $idx => $item) {
                PackingListItem::create([
                    'id'                  => strtolower((string) Str::ulid()),
                    'shipping_session_id' => $session->id,
                    'line_no'             => $idx + 1,
                    'item_name'           => $item['item_name'],
                    'total_quantity'      => $item['total_quantity'],
                    'unit'                => $item['unit'],
                    'measure_type'        => $item['measure_type'],
                    'is_active'           => true,
                ]);

                SessionUnit::create([
                    'shipping_session_id' => $session->id,
                    'unit_name'           => $item['item_name'],
                    'quantity'            => $item['total_quantity'],
                    'notes'               => null,
                ]);
            }

            return $session;
        });

        $this->command?->info("Berhasil membuat sesi baru {$assignmentNo} (id={$session->id}) tanpa tongkang/laporan.");
    }
}
