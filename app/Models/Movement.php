<?php

namespace App\Models;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Movement extends Model
{
    use HasUlids;
    use LogsActivity;

    protected $fillable = [
        'id',
        'session_checkpoint_id',
        'parent_movement_id',
        'barge_id',
        'truck_id',
        'movement_name',
        'movement_type',
        'allocated_quantity',
        'allocated_unit',
        'sequence',
        'status',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'created_by',
        'client_event_id',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('movement')
            ->logOnly(['movement_name', 'allocated_quantity', 'allocated_unit', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'movement_type'      => MovementType::class,
            'status'             => MovementStatus::class,
            'allocated_quantity' => 'decimal:2',
            'sequence'           => 'integer',
            'cancelled_at'       => 'datetime',

            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }


    public function sessionCheckpoint(): BelongsTo
    {
        return $this->belongsTo(SessionCheckpoint::class);
    }

    public function parentMovement(): BelongsTo
    {
        return $this->belongsTo(
            Movement::class,
            'parent_movement_id'
        );
    }

    public function childMovements(): HasMany
    {
        return $this->hasMany(
            Movement::class,
            'parent_movement_id'
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'cancelled_by'
        );
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function dischargeProgressLogs(): HasMany
    {
        return $this->hasMany(DischargeProgressLog::class, 'movement_id');
    }

    public function quantityLogs(): HasMany
    {
        return $this->hasMany(QuantityLog::class, 'movement_id');
    }

    public function ciqpRecord(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(CiqpRecord::class);
    }

    public function lashings(): HasMany
    {
        return $this->hasMany(Lashing::class);
    }

    public function barge(): BelongsTo
    {
        return $this->belongsTo(Barge::class, 'barge_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class, 'truck_id');
    }
}