<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class QuantityLog extends Model
{
    use HasUlids;
    use LogsActivity;

    protected $fillable = [
        'id',
        'shipping_session_id',
        'session_checkpoint_id',
        'movement_id',
        'packing_list_item_id',
        'report_id',
        'discharge_session_id',
        'action_key',
        'quantity',
        'unit',
        'notes',
        'client_event_id',
        'reported_by',
        'reported_at',
        'voided_at',
        'voided_by',
        'void_reason',
        'replaced_by_log_id',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('quantity_log')
            ->logOnly(['voided_at', 'voided_by', 'void_reason'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'quantity'    => 'decimal:3',
            'reported_at' => 'datetime',
            'voided_at'   => 'datetime',
            'created_at'  => 'datetime',
            'updated_at'  => 'datetime',
        ];
    }

    public function shippingSession(): BelongsTo
    {
        return $this->belongsTo(ShippingSession::class, 'shipping_session_id');
    }

    public function sessionCheckpoint(): BelongsTo
    {
        return $this->belongsTo(SessionCheckpoint::class, 'session_checkpoint_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(Movement::class, 'movement_id');
    }

    public function packingListItem(): BelongsTo
    {
        return $this->belongsTo(PackingListItem::class, 'packing_list_item_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function dischargeSession(): BelongsTo
    {
        return $this->belongsTo(DischargeSession::class, 'discharge_session_id');
    }

    public function replacedByLog(): BelongsTo
    {
        return $this->belongsTo(QuantityLog::class, 'replaced_by_log_id');
    }
}
