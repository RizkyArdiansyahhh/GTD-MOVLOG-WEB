<?php

namespace App\Models;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ShippingSession extends Model
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'customer_id',
        'created_by',
        'assignment_no',
        'cargo_name',
        'total_quantity',
        'unit',
        'cargo_type',
        'requires_lashing',
        'origin',
        'destination',
        'current_checkpoint_id',
        'status',
        'notes',
        'finance_triggered_at',
        'finance_triggered_by',
        'finance_notes',
    ];

    protected function casts(): array
    {
        return [
            'total_quantity' => 'decimal:2',
            'requires_lashing' => 'boolean',
            'status' => ShippingSessionStatus::class,
            'finance_triggered_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function currentCheckpoint(): BelongsTo
    {
        return $this->belongsTo(
            Checkpoint::class,
            'current_checkpoint_id'
        );
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function sessionCheckpoints(): HasMany
    {
        return $this->hasMany(SessionCheckpoint::class, 'shipping_session_id');
    }

    public function activeSessionCheckpoint(): HasOne
    {
        return $this->hasOne(SessionCheckpoint::class, 'shipping_session_id')
            ->where('status', SessionCheckpointStatus::IN_PROGRESS);
    }

    public function units(): HasMany
    {
        return $this->hasMany(SessionUnit::class, 'shipping_session_id');
    }

    public function financeTriggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finance_triggered_by');
    }

    public function dischargeProgressLogs(): HasMany
    {
        return $this->hasMany(DischargeProgressLog::class, 'shipping_session_id');
    }

    public function packingListItems(): HasMany
    {
        return $this->hasMany(PackingListItem::class, 'shipping_session_id')
            ->orderBy('line_no');
    }

    public function quantityLogs(): HasMany
    {
        return $this->hasMany(QuantityLog::class, 'shipping_session_id');
    }
}