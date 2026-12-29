<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\CiqpAgencyClearance;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\DischargeSession;
use App\Models\Lashing;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class Step1ArmadaReadyToCompleteSeeder extends Seeder
{
    public function run(): void
    {
        $pic = User::where('email', 'like', '%budi%')
            ->orWhere('name', 'like', '%Budi%')
            ->first()
            ?? User::role(UserRole::FieldWorker->value)->first()
            ?? User::factory()->create([
                'name'   => 'PIC Lapangan Test',
                'status' => UserStatus::Active->value,
            ]);
        if (!$pic->hasRole(UserRole::FieldWorker->value)) {
            $pic->assignRole(UserRole::FieldWorker->value);
        }

        $customer = Customer::first() ?? Customer::create([
            'company_name' => 'PT Sejahtera Logistik',
            'address'      => 'Jakarta',
        ]);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();

        $assignmentNo = 'TRK-STEP1-READY-' . now()->format('His');
        $session = ShippingSession::create([
            'customer_id'           => $customer->id,
            'created_by'            => $pic->id,
            'assignment_no'         => $assignmentNo,
            'cargo_name'            => 'Excavator & Heavy Equipment',
            'total_quantity'        => 100,
            'unit'                  => 'MT',
            'origin'                => 'Anchorage Jakarta',
            'destination'           => 'Balikpapan',
            'current_checkpoint_id' => $cp1->id,
            'status'                => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
            'pic_user_id' => $pic->id,
        ]);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->where('checkpoint_id', $cp1->id)
            ->firstOrFail();
        $step1->update([
            'status'       => SessionCheckpointStatus::IN_PROGRESS->value,
            'actual_start' => now()->subHours(2),
        ]);

        $movement = Movement::create([
            'session_checkpoint_id' => $step1->id,
            'created_by'            => $pic->id,
            'movement_type'         => MovementType::TRANSFER,
            'movement_name'         => 'TB. Bahtera Sejahtera 01',
            'sequence'              => 1,
            'status'                => MovementStatus::IN_PROGRESS,
            'allocated_quantity'    => 100,
        ]);

        // CIQP Cleared
        $ciqp = CiqpRecord::create([
            'session_checkpoint_id' => $step1->id,
            'movement_id'           => $movement->id,
            'status'                => 'CLEARED',
            'cleared_at'            => now()->subHour(),
            'created_by'            => $pic->id,
        ]);
        foreach (array_keys(CiqpAgencyClearance::AGENCIES) as $code) {
            CiqpAgencyClearance::create([
                'ciqp_record_id' => $ciqp->id,
                'agency_code'    => $code,
                'is_required'    => true,
                'status'         => 'CLEARED',
                'cleared_at'     => now()->subHour(),
                'updated_by'     => $pic->id,
            ]);
        }

        // Movement Report: all 4 actions completed, but Report status still in_progress (ready for "Geser untuk Selesaikan")
        $report = app(MovementService::class)->getOrCreateReportForMovement(
            $session,
            $step1,
            $movement,
            (string) $pic->id
        );
        $report->update([
            'status'          => ReportStatus::IN_PROGRESS,
            'action_statuses' => [
                'sandar_longside' => 'completed',
                'bongkar_mv'      => 'completed',
                'lashing'         => 'completed',
                'cast_off'        => 'completed',
            ],
            'latitude'  => -6.10250,
            'longitude' => 106.88500,
            'event_at'  => now(),
        ]);

        $fields = collect($step1->template_snapshot['fields'] ?? [])->keyBy('field_key');
        $saveVal = function (string $key, string $actionKey, string $val) use ($report, $fields) {
            $tfId = $fields->get($key)['id'] ?? null;
            if (!$tfId) return;
            ReportValue::updateOrCreate(
                ['report_id' => $report->id, 'template_field_id' => $tfId],
                ['field_key' => $key, 'action_key' => $actionKey, 'value' => $val]
            );
        };

        $saveVal('sandar_longside', 'sandar_longside', json_encode([
            'checked'   => true,
            'status'    => 'confirmed',
            'latitude'  => -6.10250,
            'longitude' => 106.88500,
            'event_at'  => now()->subMinutes(90)->toIso8601String(),
        ]));
        $saveVal('status_lashing', 'lashing', 'Sudah dilakukan & aman');
        $saveVal('jenis_pengaman', 'lashing', 'Wire rope 24mm & rantai baja');
        $saveVal('barge_cast_off', 'cast_off', json_encode([
            'checked'   => true,
            'status'    => 'confirmed',
            'latitude'  => -6.10260,
            'longitude' => 106.88510,
            'event_at'  => now()->subMinutes(10)->toIso8601String(),
        ]));

        Lashing::create([
            'movement_id'         => $movement->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
            'verified_by'         => $pic->id,
            'verified_at'         => now()->subMinutes(20),
        ]);

        DischargeSession::create([
            'id'                    => (string) Str::ulid(),
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $step1->id,
            'movement_id'           => $movement->id,
            'report_id'             => $report->id,
            'action_key'            => 'bongkar_mv',
            'session_number'        => 1,
            'client_event_id'       => (string) Str::uuid(),
            'status'                => 'finished',
            'started_at'            => now()->subMinutes(80),
        ]);

        foreach (['foto_sandar_longside' => 'sandar_longside', 'foto_lashing_tongkang' => 'lashing', 'foto_barge_cast_off' => 'cast_off'] as $pKey => $aKey) {
            ReportPhoto::create([
                'report_id'       => $report->id,
                'field_key'       => $pKey,
                'action_key'      => $aKey,
                'client_event_id' => (string) Str::uuid(),
                'photo_url'       => 'https://placehold.co/600x400?text=' . $pKey,
                'taken_at'        => now(),
            ]);
        }

        $this->command?->info("Seeded Step 1 Armada ready to complete: {$assignmentNo} (PIC: {$pic->email})");
    }
}
