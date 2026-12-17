<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PackingListItem;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MultiPackingListSessionSeeder extends Seeder
{
    public function run(): void
    {
        $src = ShippingSession::where('assignment_no', 'TRK-2024-001')->first()
            ?? ShippingSession::latest()->first();

        if (!$src) {
            $this->command?->error('Belum ada ShippingSession referensi. Jalankan DatabaseSeeder terlebih dulu.');
            return;
        }

        $existing = ShippingSession::where('assignment_no', 'TRK-2026-MULTI-02')->first();
        if ($existing) {
            $this->command?->info("Sesi {$existing->assignment_no} sudah ada (id: {$existing->id}).");
            return;
        }

        $newSession = DB::transaction(function () use ($src): ShippingSession {
            $session = ShippingSession::create([
                'customer_id'           => $src->customer_id,
                'created_by'            => $src->created_by,
                'assignment_no'         => 'TRK-2026-MULTI-02',
                'cargo_name'            => 'Excavator CAT 320, Bulldozer Komatsu D85 & Wheel Loader Volvo L120',
                'total_quantity'        => 7.00,
                'unit'                  => 'Unit',
                'origin'                => 'Tanjung Priok, Jakarta',
                'destination'           => 'Site Batubara, Balikpapan',
                'current_checkpoint_id' => 1,
                'status'                => 'in_transit',
                'cargo_type'            => PackingListItem::MEASURE_COUNT,
                'requires_lashing'      => true,
            ]);

            $srcCheckpoints = SessionCheckpoint::where('shipping_session_id', $src->id)
                ->with(['pics', 'checkpoint'])
                ->get();

            foreach ($srcCheckpoints as $cp) {
                $seq = (int) ($cp->checkpoint?->sequence ?? 1);
                $newCp = SessionCheckpoint::create([
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $cp->checkpoint_id,
                    'pic_user_id'         => $cp->pic_user_id,
                    'status'              => $seq === 1 ? 'in_progress' : 'pending',
                    'template_snapshot'   => $cp->template_snapshot,
                    'actual_start'        => $seq === 1 ? now() : null,
                ]);

                foreach ($cp->pics as $pic) {
                    SessionCheckpointPic::create([
                        'session_checkpoint_id' => $newCp->id,
                        'user_id'               => $pic->user_id,
                        'responsibility_scope'  => $pic->responsibility_scope ?? 'ALL',
                        'is_primary'            => (bool) $pic->is_primary,
                    ]);
                }
            }

            foreach ([
                [1, 'Excavator CAT 320', 2.000],
                [2, 'Bulldozer Komatsu D85', 3.000],
                [3, 'Wheel Loader Volvo L120', 2.000],
            ] as [$lineNo, $name, $qty]) {
                PackingListItem::create([
                    'shipping_session_id' => $session->id,
                    'line_no'             => $lineNo,
                    'item_name'           => $name,
                    'total_quantity'      => $qty,
                    'unit'                => 'Unit',
                    'measure_type'        => PackingListItem::MEASURE_COUNT,
                    'is_active'           => true,
                ]);
            }

            return $session;
        });

        $this->command?->info("Berhasil membuat {$newSession->assignment_no} (id: {$newSession->id}) dengan 3 item Packing List (total 7 Unit).");
    }
}
