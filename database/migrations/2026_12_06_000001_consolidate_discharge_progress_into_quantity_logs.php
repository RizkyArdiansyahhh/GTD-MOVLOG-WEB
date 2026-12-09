<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Consolidate discharge_progress_logs into quantity_logs as the single Step 1-2 ledger.
     * - Allows quantity_logs.packing_list_item_id to be NULL (for sessions without packing_list_items).
     * - Adds nullable quantity_logs.notes for lossless discharge progress notes.
     * - Idempotently backfills existing rows from discharge_progress_logs into quantity_logs.
     * - Keeps legacy discharge_progress_logs table intact (deprecated, NOT dropped).
     */
    public function up(): void
    {
        if (!Schema::hasTable('quantity_logs')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE quantity_logs ALTER COLUMN packing_list_item_id DROP NOT NULL');
        } else {
            Schema::table('quantity_logs', function (Blueprint $table) {
                $table->ulid('packing_list_item_id')->nullable()->change();
            });
        }

        Schema::table('quantity_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('quantity_logs', 'notes')) {
                $table->text('notes')->nullable()->after('unit');
            }
        });

        if (!Schema::hasTable('discharge_progress_logs')) {
            return;
        }

        $legacyLogs = DB::table('discharge_progress_logs')->orderBy('event_at')->get();
        foreach ($legacyLogs as $row) {
            $report = DB::table('reports')->where('id', $row->report_id)->first();
            if (!$report || !$report->session_checkpoint_id) {
                continue;
            }

            $checkpoint = DB::table('session_checkpoints')
                ->join('checkpoints', 'checkpoints.id', '=', 'session_checkpoints.checkpoint_id')
                ->where('session_checkpoints.id', $report->session_checkpoint_id)
                ->select('session_checkpoints.id', 'checkpoints.sequence')
                ->first();

            $sequence = (int) ($checkpoint->sequence ?? 1);
            $actionKey = $sequence === 2 ? 'discharge_port' : 'bongkar_mv';

            $eventId = !empty($row->client_event_id)
                ? (string) $row->client_event_id
                : 'dpl-backfill:' . (string) $row->id;

            // Idempotent check
            $exists = DB::table('quantity_logs')->where('client_event_id', $eventId)->exists();
            if ($exists) {
                continue;
            }

            // Link to packing_list_item only when unambiguous (exactly 1 active item in session)
            $activeItems = DB::table('packing_list_items')
                ->where('shipping_session_id', $row->shipping_session_id)
                ->where('is_active', true)
                ->orderBy('line_no')
                ->get(['id', 'unit']);

            $itemId = $activeItems->count() === 1 ? (string) $activeItems->first()->id : null;
            $unit = $activeItems->count() === 1
                ? (string) $activeItems->first()->unit
                : (DB::table('movements')->where('id', $row->movement_id)->value('allocated_unit')
                    ?? DB::table('shipping_sessions')->where('id', $row->shipping_session_id)->value('unit')
                    ?? 'TON');

            DB::table('quantity_logs')->insert([
                'id'                    => strtolower((string) Str::ulid()),
                'shipping_session_id'   => $row->shipping_session_id,
                'session_checkpoint_id' => $report->session_checkpoint_id,
                'movement_id'           => $row->movement_id,
                'packing_list_item_id'  => $itemId,
                'report_id'             => $row->report_id,
                'action_key'            => $actionKey,
                'quantity'              => $row->quantity,
                'unit'                  => $unit ?: 'TON',
                'notes'                 => $row->notes,
                'client_event_id'       => $eventId,
                'reported_by'           => $row->created_by,
                'reported_at'           => $row->event_at ?? $row->created_at ?? now(),
                'voided_at'             => null,
                'void_reason'           => null,
                'created_at'            => $row->created_at ?? now(),
                'updated_at'            => $row->updated_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('quantity_logs')) {
            return;
        }

        // Remove only rows backfilled from discharge_progress_logs
        DB::table('quantity_logs')->where('client_event_id', 'like', 'dpl-backfill:%')->delete();

        if (Schema::hasTable('discharge_progress_logs')) {
            $legacyEventIds = DB::table('discharge_progress_logs')
                ->whereNotNull('client_event_id')
                ->pluck('client_event_id')
                ->all();
            if (!empty($legacyEventIds)) {
                DB::table('quantity_logs')->whereIn('client_event_id', $legacyEventIds)->delete();
            }
        }

        Schema::table('quantity_logs', function (Blueprint $table) {
            if (Schema::hasColumn('quantity_logs', 'notes')) {
                $table->dropColumn('notes');
            }
        });

        $hasNullItem = DB::table('quantity_logs')->whereNull('packing_list_item_id')->exists();
        if (!$hasNullItem) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE quantity_logs ALTER COLUMN packing_list_item_id SET NOT NULL');
            } else {
                Schema::table('quantity_logs', function (Blueprint $table) {
                    $table->ulid('packing_list_item_id')->nullable(false)->change();
                });
            }
        }
    }
};
