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
use App\Models\PackingListItem;
use App\Models\ReportPhoto;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class Step2ActiveSessionSeeder extends Seeder
{
    public function run(): void
    {
        $budi = User::where('email', 'like', '%budi%')
            ->orWhere('name', 'like', '%Budi%')
            ->first()
            ?? User::role(UserRole::FieldWorker->value)->first()
            ?? User::factory()->create([
                'name'   => 'Budi Santoso',
                'status' => UserStatus::Active->value,
            ]);
        if (!$budi->hasRole(UserRole::FieldWorker->value)) {
            $budi->assignRole(UserRole::FieldWorker->value);
        }

        $otherPic = User::role(UserRole::FieldWorker->value)
            ->where('id', '!=', $budi->id)
            ->first() ?? $budi;

        $customer = Customer::first() ?? Customer::create([
            'company_name' => 'PT Sejahtera Logistik',
            'address'      => 'Jakarta',
        ]);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();
        $cp2 = Checkpoint::where('sequence', 2)->firstOrFail();

        $assignmentNo = 'TRK-STEP2-' . now()->format('His');
        $session = ShippingSession::create([
            'customer_id'           => $customer->id,
            'created_by'            => $budi->id,
            'assignment_no'         => $assignmentNo,
            'cargo_name'            => 'Excavator CAT 320',
            'total_quantity'        => 1,
            'unit'                  => 'Unit',
            'origin'                => 'Tanjung Priok, Jakarta',
            'destination'           => 'Site Batubara, Balikpapan',
            'current_checkpoint_id' => $cp2->id,
            'status'                => ShippingSessionStatus::IN_TRANSIT,
        ]);

        PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator CAT 320',
            'total_quantity'      => 1,
            'unit'                => 'Unit',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
            'pic_user_id' => $budi->id,
        ]);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();
        $step1->update([
            'pic_user_id'   => $budi->id,
            'status'        => SessionCheckpointStatus::COMPLETED->value,
            'actual_start'  => now()->subHours(4),
            'actual_finish' => now()->subHour(),
        ]);

        $step2 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 2))
            ->firstOrFail();
        $step2->update([
            'pic_user_id'  => $budi->id,
            'status'       => SessionCheckpointStatus::IN_PROGRESS->value,
            'actual_start' => now()->subHour(),
        ]);

        SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->whereIn('sequence', [3, 4]))
            ->update(['pic_user_id' => $otherPic->id]);

        $movement = Movement::create([
            'session_checkpoint_id' => $step1->id,
            'created_by'            => $budi->id,
            'movement_type'         => MovementType::TRANSFER,
            'movement_name'         => 'TB. Bahtera Logistik 12',
            'sequence'              => 1,
            'status'                => MovementStatus::COMPLETED,
            'allocated_quantity'    => 1,
        ]);

        // CIQP Cleared for Step 1
        $ciqp = CiqpRecord::create([
            'session_checkpoint_id' => $step1->id,
            'movement_id'           => $movement->id,
            'status'                => 'CLEARED',
            'cleared_at'            => now()->subHours(3),
            'created_by'            => $budi->id,
        ]);
        foreach (array_keys(CiqpAgencyClearance::AGENCIES) as $code) {
            CiqpAgencyClearance::create([
                'ciqp_record_id' => $ciqp->id,
                'agency_code'    => $code,
                'is_required'    => true,
                'status'         => 'CLEARED',
                'cleared_at'     => now()->subHours(3),
                'updated_by'     => $budi->id,
            ]);
        }

        // Completed Movement Report for Step 1
        $report1 = app(MovementService::class)->getOrCreateReportForMovement(
            $session,
            $step1,
            $movement,
            (string) $budi->id
        );
        $report1->update([
            'status'          => ReportStatus::COMPLETED,
            'action_statuses' => [
                'sandar_longside' => 'completed',
                'bongkar_mv'      => 'completed',
                'lashing'         => 'completed',
                'cast_off'        => 'completed',
            ],
            'latitude'  => -6.10250,
            'longitude' => 106.88500,
            'event_at'  => now()->subHours(2),
        ]);

        $fields = collect($step1->template_snapshot['fields'] ?? [])->keyBy('field_key');
        $saveVal = function (string $key, string $actionKey, string $val) use ($report1, $fields) {
            $tfId = $fields->get($key)['id'] ?? null;
            if (!$tfId) return;
            ReportValue::updateOrCreate(
                ['report_id' => $report1->id, 'template_field_id' => $tfId],
                ['field_key' => $key, 'action_key' => $actionKey, 'value' => $val]
            );
        };

        $saveVal('sandar_longside', 'sandar_longside', json_encode([
            'checked'   => true,
            'status'    => 'confirmed',
            'latitude'  => -6.10250,
            'longitude' => 106.88500,
            'event_at'  => now()->subHours(3)->toIso8601String(),
        ]));
        $saveVal('status_lashing', 'lashing', 'Sudah dilakukan & aman');
        $saveVal('jenis_pengaman', 'lashing', 'Wire rope 24mm & rantai baja');
        $saveVal('barge_cast_off', 'cast_off', json_encode([
            'checked'   => true,
            'status'    => 'confirmed',
            'latitude'  => -6.10260,
            'longitude' => 106.88510,
            'event_at'  => now()->subHours(2)->toIso8601String(),
        ]));

        Lashing::create([
            'movement_id'         => $movement->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
            'verified_by'         => $budi->id,
            'verified_at'         => now()->subHours(2),
        ]);

        foreach (['foto_sandar_longside' => 'sandar_longside', 'foto_lashing_tongkang' => 'lashing', 'foto_barge_cast_off' => 'cast_off'] as $pKey => $aKey) {
            ReportPhoto::create([
                'report_id'       => $report1->id,
                'field_key'       => $pKey,
                'action_key'      => $aKey,
                'client_event_id' => (string) Str::uuid(),
                'photo_url'       => 'https://placehold.co/600x400?text=' . $pKey,
                'taken_at'        => now()->subHours(2),
            ]);
        }

        DischargeSession::create([
            'id'                    => (string) Str::ulid(),
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $step1->id,
            'movement_id'           => $movement->id,
            'report_id'             => $report1->id,
            'action_key'            => 'bongkar_mv',
            'session_number'        => 1,
            'client_event_id'       => (string) Str::uuid(),
            'status'                => 'finished',
            'started_at'            => now()->subHours(3),
        ]);

        $this->command?->info("Seeded {$assignmentNo} (Step 1 COMPLETED, Step 2 IN_PROGRESS untuk PIC: {$budi->name})");
    }
}
