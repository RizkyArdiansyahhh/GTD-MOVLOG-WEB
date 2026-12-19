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

class Step3ActiveSessionSeeder extends Seeder
{
    public function run(): void
    {
        $src = ShippingSession::where('assignment_no', 'TRK-2024-001')->first()
            ?? ShippingSession::latest()->first();

        if (!$src) {
            $this->command?->error('Belum ada ShippingSession referensi. Jalankan DatabaseSeeder terlebih dulu.');
            return;
        }

        $existing = ShippingSession::where('assignment_no', 'TRK-2026-STEP3-01')->first();
        if ($existing) {
            $this->command?->info("Sesi {$existing->assignment_no} sudah ada (id: {$existing->id}).");
            return;
        }

        $newSession = DB::transaction(function () use ($src): ShippingSession {
            $now = now();

            $session = ShippingSession::create([
                'customer_id'           => $src->customer_id,
                'created_by'            => $src->created_by,
                'assignment_no'         => 'TRK-2026-STEP3-01',
                'cargo_name'            => 'Excavator CAT 320',
                'total_quantity'        => 2.00,
                'unit'                  => 'Unit',
                'origin'                => 'Tanjung Priok, Jakarta',
                'destination'           => 'Site Batubara, Balikpapan',
                'current_checkpoint_id' => 3,
                'status'                => ShippingSessionStatus::IN_TRANSIT->value,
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
                $status = match (true) {
                    $seq < 3  => SessionCheckpointStatus::COMPLETED->value,
                    $seq === 3 => SessionCheckpointStatus::IN_PROGRESS->value,
                    default   => SessionCheckpointStatus::PENDING->value,
                };

                $start = $seq <= 3 ? $now->copy()->subDays(4 - $seq) : null;
                $finish = $seq < 3 && $start ? $start->copy()->addHours(6) : null;

                $newCp = SessionCheckpoint::create([
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $cp->checkpoint_id,
                    'pic_user_id'         => $cp->pic_user_id,
                    'status'              => $status,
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

            // Step 1 Tongkang (completed in Step 1 & Step 2)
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

                foreach ([1, 2] as $seq) {
                    if (isset($checkpointsBySeq[$seq])) {
                        $templateId = $checkpointsBySeq[$seq]->template_snapshot['id']
                            ?? ReportTemplate::where('checkpoint_id', $checkpointsBySeq[$seq]->checkpoint_id)->value('id')
                            ?? ReportTemplate::value('id');

                        Report::create([
                            'session_checkpoint_id' => $checkpointsBySeq[$seq]->id,
                            'movement_id'           => $barge->id,
                            'report_template_id'    => $templateId,
                            'report_type'           => \App\Enums\ReportType::cases()[0]->value,
                            'status'                => ReportStatus::COMPLETED->value,
                            'created_by'            => $checkpointsBySeq[$seq]->pic_user_id ?? $src->created_by,
                        ]);
                    }
                }
            }

            return $session;
        });

        $this->command?->info("Sesi aktif di Tahap 3 berhasil dibuat: {$newSession->assignment_no} (id: {$newSession->id}).");
    }
}
