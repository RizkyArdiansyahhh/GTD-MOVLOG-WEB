<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Checkpoint;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use Illuminate\Database\Seeder;

class SessionCheckpointSeeder extends Seeder
{
    public function run(): void
    {
        $budi = User::where('email', 'fieldworker@lms.local')->first();
        $rudi = User::where('email', 'rudi.h@lms.local')->first();
        $andi = User::where('email', 'andi.w@lms.local')->first();
        $dedi = User::where('email', 'dedi.k@lms.local')->first();

        $session1 = ShippingSession::where('assignment_no', 'TRK-2024-001')->first();
        $session2 = ShippingSession::where('assignment_no', 'SES-2048')->first();
        $session3 = ShippingSession::where('assignment_no', 'TRK-2024-003')->first();
        $session4 = ShippingSession::where('assignment_no', 'TRK-2024-004')->first();

        $checkpoints = Checkpoint::orderBy('sequence', 'asc')->get()->keyBy('name');

        // Define strict sequential checkpoint states for the 3 seeded sessions
        $sessionConfigs = [
            // TRK-2024-001 - Excavator CAT 320 (Fresh from Stage 1: Kapal in progress)
            [
                'session' => $session1,
                'stages'  => [
                    ['name' => 'Kapal',     'pic' => $budi, 'companions' => [$andi], 'status' => 'in_progress'],
                    ['name' => 'Tongkang',  'pic' => $budi, 'companions' => [$dedi], 'status' => 'pending'],
                    ['name' => 'Pelabuhan', 'pic' => $rudi, 'companions' => [$andi], 'status' => 'pending'],
                    ['name' => 'Site',      'pic' => $rudi, 'companions' => [],      'status' => 'pending'],
                ],
            ],
            // SES-2048 - Excavator CAT 320 GC (Stage 3: Pelabuhan in progress)
            [
                'session' => $session2,
                'stages'  => [
                    ['name' => 'Kapal',     'pic' => $budi, 'companions' => [],      'status' => 'completed'],
                    ['name' => 'Tongkang',  'pic' => $budi, 'companions' => [$dedi], 'status' => 'completed'],
                    ['name' => 'Pelabuhan', 'pic' => $budi, 'companions' => [$andi], 'status' => 'in_progress'],
                    ['name' => 'Site',      'pic' => null,  'companions' => [],      'status' => 'pending'],
                ],
            ],
            // TRK-2024-003 - Komatsu PC200-8 (Delivered - All 4 Stages Completed)
            [
                'session' => $session3,
                'stages'  => [
                    ['name' => 'Kapal',     'pic' => $budi, 'companions' => [], 'status' => 'completed'],
                    ['name' => 'Tongkang',  'pic' => $budi, 'companions' => [], 'status' => 'completed'],
                    ['name' => 'Pelabuhan', 'pic' => $budi, 'companions' => [], 'status' => 'completed'],
                    ['name' => 'Site',      'pic' => $budi, 'companions' => [], 'status' => 'completed'],
                ],
            ],
            // TRK-2024-004 - Komatsu PC300 (Kosong dari awal - Budi PIC di semua 4 tahap)
            [
                'session' => $session4,
                'stages'  => [
                    ['name' => 'Kapal',     'pic' => $budi, 'companions' => [], 'status' => 'in_progress'],
                    ['name' => 'Tongkang',  'pic' => $budi, 'companions' => [], 'status' => 'pending'],
                    ['name' => 'Pelabuhan', 'pic' => $budi, 'companions' => [], 'status' => 'pending'],
                    ['name' => 'Site',      'pic' => $budi, 'companions' => [], 'status' => 'pending'],
                ],
            ],
        ];

        foreach ($sessionConfigs as $config) {
            $session = $config['session'];
            if (!$session) {
                continue;
            }

            foreach ($config['stages'] as $stageConfig) {
                $checkpoint = $checkpoints[$stageConfig['name']] ?? null;
                if (!$checkpoint) {
                    continue;
                }

                $seq = $checkpoint->sequence ?? 1;
                $status = $stageConfig['status'];

                $actualStart = null;
                $actualFinish = null;

                if ($status === 'completed') {
                    $actualStart = now()->subDays(6 - $seq)->setHour(8)->setMinute(30);
                    $actualFinish = now()->subDays(5 - $seq)->setHour(17)->setMinute(0);
                } elseif ($status === 'in_progress') {
                    $actualStart = now()->subHours(12);
                    $actualFinish = null;
                }

                $template = $checkpoint->reportTemplates()->latest()->first();
                $snapshot = $template
                    ? \App\Services\SessionCheckpointService::buildTemplateSnapshotForTemplate($template)
                    : null;

                $sc = SessionCheckpoint::updateOrCreate(
                    [
                        'shipping_session_id' => $session->id,
                        'checkpoint_id'       => $checkpoint->id,
                    ],
                    [
                        'pic_user_id'       => $stageConfig['pic']?->id,
                        'status'            => $status,
                        'actual_start'      => $actualStart,
                        'actual_finish'     => $actualFinish,
                        'template_snapshot' => $snapshot,
                        'sync_status'       => 'SYNCED',
                    ]
                );

                // Sync multi-PIC pivot rows cleanly
                if ($stageConfig['pic']) {
                    SessionCheckpointPic::updateOrCreate(
                        [
                            'session_checkpoint_id' => $sc->id,
                            'user_id'               => $stageConfig['pic']->id,
                        ],
                        [
                            'responsibility_scope' => 'ALL',
                            'is_primary'           => true,
                            'assigned_at'          => $actualStart ?? now(),
                        ]
                    );
                }

                foreach ($stageConfig['companions'] ?? [] as $companion) {
                    if ($companion && $companion->id !== $stageConfig['pic']?->id) {
                        SessionCheckpointPic::updateOrCreate(
                            [
                                'session_checkpoint_id' => $sc->id,
                                'user_id'               => $companion->id,
                            ],
                            [
                                'responsibility_scope' => 'ALL',
                                'is_primary'           => false,
                                'assigned_at'          => $actualStart ?? now(),
                            ]
                        );
                    }
                }
            }
        }
    }
}
