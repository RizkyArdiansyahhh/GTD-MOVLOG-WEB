<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Models\Barge;
use App\Models\Movement;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\Truck;
use App\Models\User;
use App\Services\MovementService;
use Illuminate\Database\Seeder;

class MovementSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Seeds Tongkang and Truk physical movements via MovementService::createMovement
     * so lashing & CIQP records are automatically initialized.
     */
    public function run(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->seedAll();
    }

    /**
     * Public helper callable in tests (against lms_db_testing) without touching lms_db.
     */
    public function seedAll(): void
    {
        $superAdmin = User::where('email', 'superadmin@lms.local')->first()
            ?? User::first();

        if (!$superAdmin) {
            return;
        }

        // 1. Target Shipment: TRK-2024-001 (Excavator CAT 320 - Active Session)
        $session1 = ShippingSession::where('assignment_no', 'TRK-2024-001')->first();
        if ($session1) {
            $this->seedSessionMovements(
                $session1,
                $superAdmin->id,
                [
                    ['name' => 'BG Marine Power 3001', 'status' => MovementStatus::COMPLETED],
                    ['name' => 'BG Samudera Perkasa 02', 'status' => MovementStatus::COMPLETED],
                ],
                [
                    [
                        'name'        => 'Trailer Lowbed KT 8831 QA',
                        'parent_idx'  => 0, // Tongkang 1
                        'status'      => MovementStatus::COMPLETED,
                    ],
                    [
                        'name'        => 'Trailer Lowbed B 9482 UT',
                        'parent_idx'  => 0, // Tongkang 1
                        'status'      => MovementStatus::IN_PROGRESS,
                    ],
                    [
                        'name'        => 'Trailer Tronton KT 7712 MZ',
                        'parent_idx'  => 1, // Tongkang 2
                        'status'      => MovementStatus::PENDING,
                    ],
                ]
            );
        }

        // 2. Target Shipment: TRK-2024-003 (Komatsu PC200-8 - 100% Delivered Session)
        $session3 = ShippingSession::where('assignment_no', 'TRK-2024-003')->first();
        if ($session3) {
            $this->seedSessionMovements(
                $session3,
                $superAdmin->id,
                [
                    ['name' => 'BG United Maritime 01', 'status' => MovementStatus::COMPLETED],
                    ['name' => 'BG United Maritime 02', 'status' => MovementStatus::COMPLETED],
                ],
                [
                    [
                        'name'        => 'Trailer Lowbed KT 1001 UM',
                        'parent_idx'  => 0,
                        'status'      => MovementStatus::COMPLETED,
                    ],
                    [
                        'name'        => 'Trailer Lowbed KT 1002 UM',
                        'parent_idx'  => 0,
                        'status'      => MovementStatus::COMPLETED,
                    ],
                    [
                        'name'        => 'Trailer Tronton KT 1003 UM',
                        'parent_idx'  => 1,
                        'status'      => MovementStatus::COMPLETED,
                    ],
                ]
            );
        }

        // 3. Target Shipment: SES-2048 (E2E Operational Test Session)
        $session2048 = ShippingSession::where('assignment_no', 'SES-2048')->first();
        if ($session2048) {
            $this->seedSessionMovements(
                $session2048,
                $superAdmin->id,
                [
                    ['name' => 'Tongkang 1', 'status' => MovementStatus::COMPLETED],
                ],
                []
            );
        }
    }


    /**
     * Helper to seed Tongkang (Step 1) and Trucks (Step 3 with Parent-Child relation)
     * through MovementService::createMovement so lashing & CIQP records are auto-created.
     */
    private function seedSessionMovements(
        ShippingSession $session,
        string $userId,
        array $tongkangsConfig,
        array $trucksConfig
    ): void {
        $step1Checkpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->first();

        $step3Checkpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 3))
            ->first();

        if (!$step1Checkpoint || !$step3Checkpoint) {
            return;
        }

        $movementService = app(MovementService::class);
        $origSessionStatus = $session->status;
        $origStep1Status = $step1Checkpoint->status;
        $origStep3Status = $step3Checkpoint->status;

        // A. Seed Step 1 Tongkangs via MovementService::createMovement
        $createdTongkangs = [];
        foreach ($tongkangsConfig as $config) {
            $existing = Movement::where('session_checkpoint_id', $step1Checkpoint->id)
                ->whereRaw('LOWER(movement_name) = ?', [strtolower($config['name'])])
                ->first();

            if ($existing) {
                $createdTongkangs[] = $existing;
                continue;
            }

            $barge = Barge::firstOrCreate(
                ['name' => $config['name']],
                ['status' => 'active', 'capacity_ton' => 3000]
            );

            // Temporarily open status only if seeding into an already-completed historical seed session
            if ($session->status === \App\Enums\ShippingSessionStatus::DELIVERED) {
                $session->update(['status' => \App\Enums\ShippingSessionStatus::IN_TRANSIT]);
            }
            if ($step1Checkpoint->status === \App\Enums\SessionCheckpointStatus::COMPLETED) {
                $step1Checkpoint->update(['status' => \App\Enums\SessionCheckpointStatus::IN_PROGRESS]);
            }

            $tongkang = $movementService->createMovement(
                $session->fresh(),
                $step1Checkpoint->fresh(),
                [
                    'barge_id'      => $barge->id,
                    'movement_name' => $config['name'],
                    'movement_type' => MovementType::TRANSFER->value,
                    'status'        => $config['status']->value,
                ],
                $userId
            );
            $createdTongkangs[] = $tongkang;
        }

        // B. Seed Step 3 Trucks via MovementService::createMovement (linked to Parent Tongkangs)
        foreach ($trucksConfig as $config) {
            $existing = Movement::where('session_checkpoint_id', $step3Checkpoint->id)
                ->whereRaw('LOWER(movement_name) = ?', [strtolower($config['name'])])
                ->first();

            if ($existing) {
                continue;
            }

            $parentTongkang = $createdTongkangs[$config['parent_idx']] ?? $createdTongkangs[0];
            $truck = Truck::firstOrCreate(
                ['license_plate' => $config['name']],
                ['status' => 'active', 'capacity_ton' => 25]
            );

            if ($session->status === \App\Enums\ShippingSessionStatus::DELIVERED) {
                $session->update(['status' => \App\Enums\ShippingSessionStatus::IN_TRANSIT]);
            }
            if ($step3Checkpoint->status === \App\Enums\SessionCheckpointStatus::COMPLETED) {
                $step3Checkpoint->update(['status' => \App\Enums\SessionCheckpointStatus::IN_PROGRESS]);
            }

            $movementService->createMovement(
                $session->fresh(),
                $step3Checkpoint->fresh(),
                [
                    'truck_id'           => $truck->id,
                    'parent_movement_id' => $parentTongkang->id,
                    'movement_name'      => $config['name'],
                    'movement_type'      => MovementType::HAULING->value,
                    'status'             => $config['status']->value,
                ],
                $userId
            );
        }

        // Restore original session/checkpoint statuses if temporarily toggled
        if ($session->fresh()->status !== $origSessionStatus) {
            $session->update(['status' => $origSessionStatus]);
        }
        if ($step1Checkpoint->fresh()->status !== $origStep1Status) {
            $step1Checkpoint->update(['status' => $origStep1Status]);
        }
        if ($step3Checkpoint->fresh()->status !== $origStep3Status) {
            $step3Checkpoint->update(['status' => $origStep3Status]);
        }
    }
}
