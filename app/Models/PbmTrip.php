<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PbmTrip extends Model
{
    use HasUlids;

    protected $fillable = [
        'session_checkpoint_id',
        'trip_no',
        'status',
        'departed_at',
        'departed_lat',
        'departed_lng',
        'departed_by',
        'arrived_at',
        'arrived_lat',
        'arrived_lng',
        'arrived_by',
        'onboard_at',
        'onboard_lat',
        'onboard_lng',
        'onboard_by',
        'notes',
        'void_reason',
        'voided_by',
        'voided_at',
        'client_event_id',
    ];

    protected function casts(): array
    {
        return [
            'trip_no'      => 'integer',
            'departed_at'  => 'datetime',
            'departed_lat' => 'float',
            'departed_lng' => 'float',
            'arrived_at'   => 'datetime',
            'arrived_lat'  => 'float',
            'arrived_lng'  => 'float',
            'onboard_at'   => 'datetime',
            'onboard_lat'  => 'float',
            'onboard_lng'  => 'float',
            'voided_at'    => 'datetime',
        ];
    }

    public function sessionCheckpoint(): BelongsTo
    {
        return $this->belongsTo(SessionCheckpoint::class, 'session_checkpoint_id');
    }

    public function departedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'departed_by');
    }

    public function arrivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'arrived_by');
    }

    public function onboardByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'onboard_by');
    }

    public function voidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
