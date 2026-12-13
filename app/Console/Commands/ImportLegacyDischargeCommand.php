<?php

namespace App\Console\Commands;

use App\Models\DischargeSession;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportLegacyDischargeCommand extends Command
{
    protected $signature = 'discharge-sessions:import-legacy {--dry-run : Tampilkan perubahan tanpa menulis ke database}';

    protected $description = 'Impor laporan bongkar lama (kategori B & C) pada checkpoint non-COMPLETED menjadi sesi discharge CLOSED secara idempotent';

    private const QTY_KEYS = ['jumlah_dipindah_sesi', 'jumlah_didischarge_sesi'];
    private const ITEM_KEYS = ['packing_list_item', 'packing_list_item_id'];
    private const UNIT_KEYS = ['satuan', 'unit'];
    private const PHOTO_KEYS = ['foto_progress_bongkar', 'foto_discharge_port'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $imported = 0;
        $skippedA = 0;
        $skippedCompleted = 0;
        $skippedAlreadyImported = 0;
        $ambiguous = [];

        $reports = Report::query()
            ->where('scope', 'MOVEMENT')
            ->whereHas('sessionCheckpoint.checkpoint', fn ($q) => $q->whereIn('sequence', [1, 2]))
            ->with([
                'sessionCheckpoint.checkpoint',
                'sessionCheckpoint.shippingSession',
                'reportValues',
                'photos',
            ])
            ->orderBy('created_at')
            ->get();

        foreach ($reports as $report) {
            $sc = $report->sessionCheckpoint;
            if (!$sc || !$sc->checkpoint) {
                continue;
            }

            $seq = (int) $sc->checkpoint->sequence;
            $actionKey = $seq === 1 ? 'bongkar_mv' : 'discharge_port';
            $assignNo = $sc->shippingSession?->assignment_no ?? $sc->shipping_session_id;

            $statusVal = $sc->status instanceof \BackedEnum ? $sc->status->value : (string) $sc->status;
            if (strtolower($statusVal) === 'completed') {
                $skippedCompleted++;
                continue;
            }

            $clientEventId = 'legacy-import-' . $report->id;
            $existingSession = DischargeSession::where('client_event_id', $clientEventId)->first();
            if ($existingSession) {
                $skippedAlreadyImported++;
                continue;
            }

            $hasActiveQlogs = QuantityLog::where('report_id', $report->id)
                ->whereNull('voided_at')
                ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
                ->exists();

            if ($hasActiveQlogs) {
                $skippedA++;
                $this->line("SKIPPED (Kategori A: sudah ada quantity_logs) | {$assignNo} | Step {$seq} | Report {$report->id}");
                continue;
            }

            $valuesByKey = $report->reportValues->pluck('value', 'field_key');
            $qtyRaw = null;
            foreach (self::QTY_KEYS as $k) {
                if (isset($valuesByKey[$k]) && is_numeric($valuesByKey[$k]) && (float) $valuesByKey[$k] > 0) {
                    $qtyRaw = (float) $valuesByKey[$k];
                    break;
                }
            }

            $unlinkedPhotos = $report->photos
                ->whereIn('field_key', self::PHOTO_KEYS)
                ->whereNull('discharge_session_id');

            // Category D: empty (no quantity and no bongkar photos)
            if ($qtyRaw === null && $unlinkedPhotos->isEmpty()) {
                continue;
            }

            $itemRaw = null;
            foreach (self::ITEM_KEYS as $k) {
                if (!empty($valuesByKey[$k])) {
                    $itemRaw = trim((string) $valuesByKey[$k]);
                    break;
                }
            }

            $unitRaw = 'UNIT';
            foreach (self::UNIT_KEYS as $k) {
                if (!empty($valuesByKey[$k])) {
                    $unitRaw = trim((string) $valuesByKey[$k]);
                    break;
                }
            }

            $resolvedItem = $this->resolvePackingListItem($sc->shipping_session_id, $itemRaw);
            $canCreateQlog = $qtyRaw !== null && $resolvedItem !== null;

            if ($qtyRaw !== null && $resolvedItem === null) {
                $ambiguous[] = [
                    'assignment_no' => $assignNo,
                    'step'          => $seq,
                    'report_id'     => $report->id,
                    'qty'           => $qtyRaw,
                    'item_raw'      => $itemRaw ?? '(kosong)',
                    'reason'        => 'Barang packing list tidak ditemukan / ambigu pada sesi ini',
                ];
            }

            if ($dryRun) {
                $this->line(sprintf(
                    'WOULD_IMPORT | %s | Step %d | Report %s | qty=%s | qlog=%s | photos=%d',
                    $assignNo,
                    $seq,
                    $report->id,
                    $qtyRaw ?? 'null',
                    $canCreateQlog ? 'YES' : 'NO (ambigu)',
                    $unlinkedPhotos->count()
                ));
                $imported++;
                continue;
            }

            DB::transaction(function () use ($report, $sc, $actionKey, $clientEventId, $qtyRaw, $resolvedItem, $unitRaw, $unlinkedPhotos, $canCreateQlog) {
                $maxNum = (int) DischargeSession::where('report_id', $report->id)
                    ->where('action_key', $actionKey)
                    ->max('session_number');

                $ts = $report->event_at ?? $report->created_at ?? now();

                $session = DischargeSession::create([
                    'id'                    => strtolower((string) Str::ulid()),
                    'shipping_session_id'   => $sc->shipping_session_id,
                    'session_checkpoint_id' => $sc->id,
                    'movement_id'           => $report->movement_id,
                    'report_id'             => $report->id,
                    'action_key'            => $actionKey,
                    'session_number'        => $maxNum + 1,
                    'status'                => DischargeSession::STATUS_CLOSED,
                    'source'                => 'legacy_import',
                    'version'               => 1,
                    'started_at'            => $ts,
                    'ended_at'              => $ts,
                    'opened_by'             => $report->created_by,
                    'updated_by'            => $report->created_by,
                    'closed_by'             => $report->created_by,
                    'notes'                 => 'Impor dari form lama',
                    'client_event_id'       => $clientEventId,
                ]);

                if ($canCreateQlog) {
                    QuantityLog::create([
                        'id'                    => strtolower((string) Str::ulid()),
                        'shipping_session_id'   => $sc->shipping_session_id,
                        'session_checkpoint_id' => $sc->id,
                        'movement_id'           => $report->movement_id,
                        'packing_list_item_id'  => $resolvedItem->id,
                        'report_id'             => $report->id,
                        'discharge_session_id'  => $session->id,
                        'action_key'            => $actionKey,
                        'quantity'              => $qtyRaw,
                        'unit'                  => $resolvedItem->unit ?? $unitRaw,
                        'client_event_id'       => 'legacy-import-qlog-' . $report->id,
                        'reported_by'           => $report->created_by,
                        'reported_at'           => $ts,
                        'notes'                 => 'Impor dari form lama',
                    ]);
                }

                if ($unlinkedPhotos->isNotEmpty()) {
                    ReportPhoto::whereIn('id', $unlinkedPhotos->pluck('id')->all())
                        ->update(['discharge_session_id' => $session->id]);
                }
            });

            $this->line("IMPORTED | {$assignNo} | Step {$seq} | Report {$report->id} | photos={$unlinkedPhotos->count()}");
            $imported++;
        }

        if (!empty($ambiguous)) {
            $this->warn('Daftar item/angka ambigu (quantity_logs TIDAK dibuat):');
            foreach ($ambiguous as $amb) {
                $this->warn(" - {$amb['assignment_no']} Step {$amb['step']} Report {$amb['report_id']}: qty={$amb['qty']}, item='{$amb['item_raw']}' ({$amb['reason']})");
            }
        }

        $prefix = $dryRun ? '[DRY-RUN]' : '[APPLIED]';
        $this->info("{$prefix} imported={$imported}, skipped_a={$skippedA}, skipped_completed={$skippedCompleted}, skipped_already_imported={$skippedAlreadyImported}, ambiguous_qlog=" . count($ambiguous));

        return self::SUCCESS;
    }

    private function resolvePackingListItem(string $shippingSessionId, ?string $raw): ?PackingListItem
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $items = PackingListItem::where('shipping_session_id', $shippingSessionId)->get();
        if ($items->isEmpty()) {
            return null;
        }

        $byId = $items->firstWhere('id', $raw);
        if ($byId) {
            return $byId;
        }

        $matches = $items->filter(function (PackingListItem $item) use ($raw) {
            $name = trim((string) $item->item_name);
            return strcasecmp($name, $raw) === 0 || stripos($raw, $name) === 0;
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
