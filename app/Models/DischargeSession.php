<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class DischargeSession extends Model
{
    use HasUlids;
    use LogsActivity;

    public const STATUS_OPEN = 'OPEN';
    public const STATUS_CLOSED = 'CLOSED';

    public const SOURCE_SESSION_API = 'session_api';
    public const SOURCE_LEGACY_API = 'legacy_api';

    protected $fillable = [
        'id',
        'shipping_session_id',
        'session_checkpoint_id',
        'movement_id',
        'report_id',
        'action_key',
        'session_number',
        'status',
        'source',
        'version',
        'started_at',
        'ended_at',
        'opened_by',
        'updated_by',
        'closed_by',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
        'notes',
        'client_event_id',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('discharge_session')
            ->logOnly([
                'status',
                'ended_at',
                'closed_by',
                'reopened_at',
                'reopened_by',
                'reopen_reason',
                'voided_at',
                'voided_by',
                'void_reason',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'session_number' => 'integer',
            'version'        => 'integer',
            'started_at'     => 'datetime',
            'ended_at'       => 'datetime',
            'reopened_at'    => 'datetime',
            'voided_at'      => 'datetime',
            'created_at'     => 'datetime',
            'updated_at'     => 'datetime',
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

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function quantityLogs(): HasMany
    {
        return $this->hasMany(QuantityLog::class, 'discharge_session_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ReportPhoto::class, 'discharge_session_id');
    }

    public function openedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function voidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function reopenedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
