<?php

namespace App\Models;

use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Enums\SyncStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Report extends Model
{
    use HasUlids;

    protected $fillable = [
        'session_checkpoint_id',
        'movement_id',
        'report_template_id',
        'status',
        'action_statuses',
        'event_at',
        'delivery_note_date',
        'report_type',
        'moved_quantity',
        'description',
        'latitude',
        'longitude',
        'created_by',
        'sync_status',
        'version',
        'scope',
    ];

    protected static function booted(): void
    {
        static::creating(function (Report $report) {
            if (empty($report->scope)) {
                $report->scope = empty($report->movement_id) ? 'CHECKPOINT' : 'MOVEMENT';
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ReportStatus::class,
            'action_statuses' => 'array',
            'event_at' => 'datetime',
            'delivery_note_date' => 'date:Y-m-d',

            'moved_quantity' => 'decimal:2',

            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',

            'report_type' => ReportType::class,
            'sync_status' => SyncStatus::class,
            'version' => 'integer',

            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function sessionCheckpoint(): BelongsTo
    {
        return $this->belongsTo(
            SessionCheckpoint::class
        );
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(
            Movement::class
        );
    }

    public function reportTemplate(): BelongsTo
    {
        return $this->belongsTo(
            ReportTemplate::class
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function reportValues(): HasMany
    {
        return $this->hasMany(
            ReportValue::class
        );
    }

    public function values(): HasMany
    {
        return $this->hasMany(
            ReportValue::class
        );
    }

    public function photos(): HasMany
    {
        return $this->hasMany(
            ReportPhoto::class
        );
    }

    public function dischargeProgressLogs(): HasMany
    {
        return $this->hasMany(
            DischargeProgressLog::class
        );
    }

    public function dischargeSessions(): HasMany
    {
        return $this->hasMany(
            DischargeSession::class
        );
    }
}