<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DischargeProgressLog extends Model
{
    use HasUlids;

    protected $table = 'discharge_progress_logs';

    protected $fillable = [
        'shipping_session_id',
        'movement_id',
        'report_id',
        'quantity',
        'event_at',
        'notes',
        'created_by',
        'client_event_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity'   => 'decimal:2',
            'event_at'   => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function shippingSession(): BelongsTo
    {
        return $this->belongsTo(ShippingSession::class, 'shipping_session_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(Movement::class, 'movement_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
