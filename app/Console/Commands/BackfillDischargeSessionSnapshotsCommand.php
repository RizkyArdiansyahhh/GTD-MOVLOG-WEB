<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SessionCheckpointStatus;
use App\Models\SessionCheckpoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillDischargeSessionSnapshotsCommand extends Command
{
    protected $signature = 'discharge-sessions:backfill-snapshots {--dry-run : Simulasikan perubahan tanpa menulis ke database}';

    protected $description = 'Tambahkan action bermode discharge_sessions ke snapshot checkpoint yang belum COMPLETED dan nonaktifkan field bongkar lama secara idempoten.';

    private const OLD_BONGKAR_KEYS = [
        'packing_list_item',
        'status_bongkar',
        'jumlah_dipindah_sesi',
        'satuan',
        'total_dipindah',
        'foto_progress_bongkar',
        'jumlah_referensi_sts',
        'jumlah_didischarge_sesi',
        'status_discharge',
        'foto_discharge_port',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sessionActionsConfig = config('packing_list.session_mode_actions', []);

        $checkpoints = SessionCheckpoint::with(['checkpoint', 'shippingSession'])
            ->orderBy('shipping_session_id')
            ->get();

        $updatedCount = 0;
        $skippedCompleted = 0;
        $unchangedCount = 0;

        foreach ($checkpoints as $sc) {
            $seq = (int) ($sc->checkpoint?->sequence ?? 0);
            $assignNo = $sc->shippingSession?->assignment_no ?? $sc->shipping_session_id;

            if ($sc->status === SessionCheckpointStatus::COMPLETED) {
                $skippedCompleted++;
                $this->line("SKIPPED (COMPLETED) | {$assignNo} | Step {$seq} | {$sc->id}");
                continue;
            }

            $configuredActions = $sessionActionsConfig[$seq] ?? [];
            if (empty($configuredActions)) {
                $unchangedCount++;
                $this->line("UNCHANGED (no session action for Step {$seq}) | {$assignNo} | {$sc->id}");
                continue;
            }

            $snapshot = $sc->template_snapshot ?? [];
            if (!is_array($snapshot)) {
                $snapshot = [];
            }

            $changed = false;

            // 1. Deactivate legacy bongkar fields in snapshot['fields'] and snapshot['photo_slots']
            foreach (['fields', 'photo_slots'] as $bucket) {
                if (!empty($snapshot[$bucket]) && is_array($snapshot[$bucket])) {
                    foreach ($snapshot[$bucket] as $idx => $item) {
                        $fk = $item['field_key'] ?? '';
                        if (in_array($fk, self::OLD_BONGKAR_KEYS, true) && ($item['is_active'] ?? true) !== false) {
                            $snapshot[$bucket][$idx]['is_active'] = false;
                            $snapshot[$bucket][$idx]['required'] = false;
                            $snapshot[$bucket][$idx]['is_required'] = false;
                            $snapshot[$bucket][$idx]['replaced_by'] = 'discharge_sessions';
                            $changed = true;
                        }
                    }
                }
            }

            // 2. Ensure session-mode actions exist in snapshot['actions']
            $actions = $snapshot['actions'] ?? [];
            if (!is_array($actions)) {
                $actions = [];
            }

            foreach ($configuredActions as $actionKey => $cfg) {
                $existingIdx = null;
                foreach ($actions as $i => $act) {
                    if (($act['key'] ?? $act['action_key'] ?? null) === $actionKey) {
                        $existingIdx = $i;
                        break;
                    }
                }

                $targetAction = [
                    'key'           => $actionKey,
                    'action_key'    => $actionKey,
                    'title'         => (string) ($cfg['title'] ?? $actionKey),
                    'label'         => (string) ($cfg['title'] ?? $actionKey),
                    'scope'         => (string) ($cfg['scope'] ?? 'MOVEMENT'),
                    'movement_type' => $cfg['movement_type'] ?? 'TONGKANG',
                    'is_repeatable' => (bool) ($cfg['is_repeatable'] ?? true),
                    'gate_rule'     => $cfg['gate_rule'] ?? null,
                    'mode'          => (string) ($cfg['mode'] ?? 'discharge_sessions'),
                    'sort_order'    => (int) ($cfg['sort_order'] ?? 99),
                    'fields'        => [],
                    'photo_slots'   => [],
                ];

                if ($existingIdx === null) {
                    $actions[] = $targetAction;
                    $changed = true;
                } elseif (($actions[$existingIdx]['mode'] ?? null) !== $targetAction['mode'] || !empty($actions[$existingIdx]['fields']) || !empty($actions[$existingIdx]['photo_slots'])) {
                    $actions[$existingIdx] = $targetAction;
                    $changed = true;
                }
            }

            if ($changed) {
                usort($actions, fn ($a, $b) => ($a['sort_order'] ?? 999) <=> ($b['sort_order'] ?? 999));
                $snapshot['actions'] = array_values($actions);

                if (!$dryRun) {
                    DB::transaction(function () use ($sc, $snapshot) {
                        $locked = SessionCheckpoint::where('id', $sc->id)->lockForUpdate()->first();
                        if ($locked && $locked->status !== SessionCheckpointStatus::COMPLETED) {
                            $locked->update(['template_snapshot' => $snapshot]);
                        }
                    });
                }

                $updatedCount++;
                $prefix = $dryRun ? 'WOULD_UPDATE' : 'UPDATED';
                $this->line("{$prefix} | {$assignNo} | Step {$seq} | {$sc->id}");
            } else {
                $unchangedCount++;
                $this->line("UNCHANGED | {$assignNo} | Step {$seq} | {$sc->id}");
            }
        }

        $modeLabel = $dryRun ? 'DRY-RUN' : 'APPLIED';
        $this->info("[{$modeLabel}] updated={$updatedCount}, skipped_completed={$skippedCompleted}, unchanged={$unchangedCount}");

        return self::SUCCESS;
    }
}
