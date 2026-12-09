<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Ambil seluruh template_field_id yang memiliki scope CHECKPOINT
        $cpFields = DB::table('template_fields')
            ->where('scope', 'CHECKPOINT')
            ->pluck('id')
            ->all();

        if (empty($cpFields)) {
            return;
        }

        // 2. Ambil seluruh foto yang ber-scope CHECKPOINT tapi masih menempel di laporan movement
        $photosToBackfill = DB::table('report_photos')
            ->join('reports', 'report_photos.report_id', '=', 'reports.id')
            ->whereIn('report_photos.template_field_id', $cpFields)
            ->whereNotNull('reports.movement_id')
            ->whereNull('report_photos.legacy_report_id')
            ->select(
                'report_photos.id as photo_id',
                'report_photos.report_id as old_report_id',
                'report_photos.photo_url',
                'report_photos.template_field_id',
                'reports.session_checkpoint_id',
                'reports.movement_id as source_movement_id',
                'reports.report_template_id',
                'reports.created_by'
            )
            ->get();

        // 3. Ambil seluruh values yang ber-scope CHECKPOINT tapi masih menempel di laporan movement
        $valuesToBackfill = DB::table('report_values')
            ->join('reports', 'report_values.report_id', '=', 'reports.id')
            ->whereIn('report_values.template_field_id', $cpFields)
            ->whereNotNull('reports.movement_id')
            ->whereNull('report_values.legacy_report_id')
            ->select(
                'report_values.id as value_id',
                'report_values.report_id as old_report_id',
                'report_values.template_field_id',
                'reports.session_checkpoint_id',
                'reports.movement_id as source_movement_id',
                'reports.report_template_id',
                'reports.created_by'
            )
            ->get();

        // Kelompokkan pemrosesan per session_checkpoint_id
        $groupedCheckpoints = $photosToBackfill->groupBy('session_checkpoint_id')
            ->union($valuesToBackfill->groupBy('session_checkpoint_id'));

        foreach ($groupedCheckpoints as $cpId => $items) {
            $firstItem = $items->first();
            $checkpoint = DB::table('session_checkpoints')->where('id', $cpId)->first();
            if (!$checkpoint) {
                continue;
            }

            // Cari template ID yang relevan
            $templateId = $firstItem->report_template_id;
            if (!$templateId && !empty($checkpoint->template_snapshot)) {
                $snapshot = json_decode((string) $checkpoint->template_snapshot, true);
                $templateId = $snapshot['template_id'] ?? null;
            }
            if (!$templateId) {
                $templateId = DB::table('report_templates')
                    ->where('checkpoint_id', $checkpoint->checkpoint_id)
                    ->value('id') ?? 5;
            }

            // Cari atau buat Laporan Umum Checkpoint (idempotent)
            $generalReport = DB::table('reports')
                ->where('session_checkpoint_id', $cpId)
                ->whereNull('movement_id')
                ->first();

            $wasCreated = false;
            if (!$generalReport) {
                $genReportId = (string) Str::ulid();
                DB::table('reports')->insert([
                    'id'                    => $genReportId,
                    'session_checkpoint_id' => $cpId,
                    'movement_id'           => null,
                    'report_template_id'    => $templateId,
                    'report_type'           => 'CHECKPOINT',
                    'scope'                 => 'CHECKPOINT',
                    'status'                => 'in_progress',
                    'created_by'            => $firstItem->created_by,
                    'sync_status'           => 'SYNCED',
                    'created_at'            => now(),
                    'updated_at'            => now(),
                ]);
                $wasCreated = true;
            } else {
                $genReportId = $generalReport->id;
                DB::table('reports')
                    ->where('id', $genReportId)
                    ->update([
                        'scope'       => 'CHECKPOINT',
                        'report_type' => 'CHECKPOINT',
                    ]);
            }

            // Pindahkan foto yang relevan untuk checkpoint ini
            $cpPhotos = $photosToBackfill->where('session_checkpoint_id', $cpId);
            $photosMoved = 0;
            foreach ($cpPhotos as $p) {
                DB::table('report_photos')
                    ->where('id', $p->photo_id)
                    ->update([
                        'report_id'        => $genReportId,
                        'legacy_report_id' => $p->old_report_id,
                        'updated_at'       => now(),
                    ]);
                $photosMoved++;

                // Sinkronisasi ciqp_records jika foto approval CIQP
                $ciqpField = DB::table('template_fields')->where('id', $p->template_field_id)->first();
                if ($ciqpField && $ciqpField->field_key === 'foto_ciqp_approval') {
                    $existingCiqp = DB::table('ciqp_records')
                        ->where('session_checkpoint_id', $cpId)
                        ->first();

                    if (!$existingCiqp) {
                        DB::table('ciqp_records')->insert([
                            'id'                    => (string) Str::ulid(),
                            'session_checkpoint_id' => $cpId,
                            'movement_id'           => null,
                            'status'                => 'CLEARED',
                            'approval_photo_url'    => $p->photo_url,
                            'notes'                 => 'Auto-backfilled from legacy movement CIQP photo',
                            'cleared_at'            => now(),
                            'created_by'            => $p->created_by,
                            'created_at'            => now(),
                            'updated_at'            => now(),
                        ]);
                    } elseif (empty($existingCiqp->approval_photo_url)) {
                        DB::table('ciqp_records')
                            ->where('id', $existingCiqp->id)
                            ->update([
                                'approval_photo_url' => $p->photo_url,
                                'updated_at'         => now(),
                            ]);
                    }
                }
            }

            // Pindahkan values yang relevan untuk checkpoint ini
            $cpValues = $valuesToBackfill->where('session_checkpoint_id', $cpId);
            $valuesMoved = 0;
            foreach ($cpValues as $v) {
                DB::table('report_values')
                    ->where('id', $v->value_id)
                    ->update([
                        'report_id'        => $genReportId,
                        'legacy_report_id' => $v->old_report_id,
                        'updated_at'       => now(),
                    ]);
                $valuesMoved++;
            }

            // Catat ke tabel audit checkpoint_general_report_backfills
            DB::table('checkpoint_general_report_backfills')->insert([
                'id'                         => (string) Str::ulid(),
                'session_checkpoint_id'      => $cpId,
                'general_report_id'          => $genReportId,
                'source_movement_id'         => $firstItem->source_movement_id,
                'source_report_id'           => $firstItem->old_report_id,
                'photos_moved_count'         => $photosMoved,
                'values_moved_count'         => $valuesMoved,
                'was_general_report_created' => $wasCreated,
                'created_at'                 => now(),
                'updated_at'                 => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 1. Kembalikan seluruh report_photos ke old_report_id via legacy_report_id
        DB::table('report_photos')
            ->whereNotNull('legacy_report_id')
            ->update([
                'report_id'        => DB::raw('legacy_report_id'),
                'legacy_report_id' => null,
                'updated_at'       => now(),
            ]);

        // 2. Kembalikan seluruh report_values ke old_report_id via legacy_report_id
        DB::table('report_values')
            ->whereNotNull('legacy_report_id')
            ->update([
                'report_id'        => DB::raw('legacy_report_id'),
                'legacy_report_id' => null,
                'updated_at'       => now(),
            ]);

        // 3. Hapus general reports yang dibuat secara eksklusif selama backfill
        $createdGeneralReports = DB::table('checkpoint_general_report_backfills')
            ->where('was_general_report_created', true)
            ->pluck('general_report_id')
            ->all();

        if (!empty($createdGeneralReports)) {
            DB::table('reports')->whereIn('id', $createdGeneralReports)->delete();
        }

        // 4. Bersihkan tabel audit
        DB::table('checkpoint_general_report_backfills')->truncate();
    }
};
