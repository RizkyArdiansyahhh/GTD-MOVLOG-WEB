<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CompletedSessionSeeder extends Seeder
{
    public function run(): void
    {
        $src = ShippingSession::where('assignment_no', 'TRK-2024-001')->first()
            ?? ShippingSession::latest()->first();

        if (!$src) {
            $this->command?->error('Belum ada ShippingSession referensi. Jalankan DatabaseSeeder terlebih dulu.');
            return;
        }

        $existing = ShippingSession::where('assignment_no', 'TRK-2026-DONE-01')->first();
        if ($existing) {
            $this->command?->info("Sesi {$existing->assignment_no} sudah ada (id: {$existing->id}).");
            return;
        }

        $newSession = DB::transaction(function () use ($src): ShippingSession {
            $now = now();

            $session = ShippingSession::create([
                'customer_id'           => $src->customer_id,
                'created_by'            => $src->created_by,
                'assignment_no'         => 'TRK-2026-DONE-01',
                'cargo_name'            => 'Excavator CAT 320',
                'total_quantity'        => 2.00,
                'unit'                  => 'Unit',
                'origin'                => 'Tanjung Priok, Jakarta',
                'destination'           => 'Site Batubara, Balikpapan',
                'current_checkpoint_id' => 4,
                'status'                => ShippingSessionStatus::DELIVERED->value,
                'cargo_type'            => PackingListItem::MEASURE_COUNT,
                'requires_lashing'      => false,
            ]);

            $srcCheckpoints = SessionCheckpoint::where('shipping_session_id', $src->id)
                ->with(['pics', 'checkpoint'])
                ->get()
                ->sortBy(fn ($cp) => (int) ($cp->checkpoint?->sequence ?? 0));

            $checkpointsBySeq = [];

            foreach ($srcCheckpoints as $cp) {
                $seq = (int) ($cp->checkpoint?->sequence ?? 1);
                $start = $now->copy()->subDays(5 - $seq);
                $finish = $start->copy()->addHours(6);

                $newCp = SessionCheckpoint::create([
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $cp->checkpoint_id,
                    'pic_user_id'         => $cp->pic_user_id,
                    'status'              => SessionCheckpointStatus::COMPLETED->value,
                    'template_snapshot'   => $cp->template_snapshot,
                    'actual_start'        => $start,
                    'actual_finish'       => $finish,
                ]);

                foreach ($cp->pics as $pic) {
                    SessionCheckpointPic::create([
                        'session_checkpoint_id' => $newCp->id,
                        'user_id'               => $pic->user_id,
                        'responsibility_scope'  => $pic->responsibility_scope ?? 'ALL',
                        'is_primary'            => (bool) $pic->is_primary,
                    ]);
                }

                $checkpointsBySeq[$seq] = $newCp;
            }

            PackingListItem::create([
                'shipping_session_id' => $session->id,
                'line_no'             => 1,
                'item_name'           => 'Excavator CAT 320',
                'total_quantity'      => 2.000,
                'unit'                => 'Unit',
                'measure_type'        => PackingListItem::MEASURE_COUNT,
                'is_active'           => true,
            ]);

            // Step 1 Tongkang (used in Step 1 & Step 2)
            $barge = null;
            if (isset($checkpointsBySeq[1])) {
                $barge = Movement::create([
                    'session_checkpoint_id' => $checkpointsBySeq[1]->id,
                    'movement_type'         => MovementType::TRANSFER->value,
                    'movement_name'         => 'TB. Maritim Sejahtera 05',
                    'allocated_quantity'    => 2.00,
                    'allocated_unit'        => 'Unit',
                    'status'                => MovementStatus::COMPLETED->value,
                    'created_by'            => $src->created_by,
                ]);
            }

            // Step 3 Truk (used in Step 3 & Step 4)
            $truck = null;
            if (isset($checkpointsBySeq[3])) {
                $truck = Movement::create([
                    'session_checkpoint_id' => $checkpointsBySeq[3]->id,
                    'movement_type'         => MovementType::HAULING->value,
                    'movement_name'         => 'B 9123 XYZ',
                    'allocated_quantity'    => 2.00,
                    'allocated_unit'        => 'Unit',
                    'status'                => MovementStatus::COMPLETED->value,
                    'created_by'            => $src->created_by,
                ]);
            }

            // Completed reports for all 4 steps
            foreach ($checkpointsBySeq as $seq => $cp) {
                $mov = $seq <= 2 ? $barge : $truck;
                if (!$mov) {
                    continue;
                }

                $templateId = $cp->template_snapshot['id']
                    ?? ReportTemplate::where('checkpoint_id', $cp->checkpoint_id)->value('id')
                    ?? ReportTemplate::value('id');

                Report::create([
                    'session_checkpoint_id' => $cp->id,
                    'movement_id'           => $mov->id,
                    'report_template_id'    => $templateId,
                    'report_type'           => \App\Enums\ReportType::cases()[0]->value,
                    'status'                => ReportStatus::COMPLETED->value,
                    'created_by'            => $cp->pic_user_id ?? $src->created_by,
                ]);
            }

            return $session;
        });

        $this->command?->info("Sesi selesai berhasil dibuat: {$newSession->assignment_no} (id: {$newSession->id}).");
    }
}
