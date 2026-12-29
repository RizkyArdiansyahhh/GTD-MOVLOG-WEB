<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CiqpAgencyClearance extends Model
{
    use HasFactory, HasUlids;

    public const AGENCIES = [
        'BEA_CUKAI'  => 'Bea Cukai',
        'IMIGRASI'   => 'Imigrasi',
        'KARANTINA'  => 'Karantina',
        'SYAHBANDAR' => 'Syahbandar',
    ];

    public const STATUSES = ['PENDING', 'IN_PROGRESS', 'CLEARED', 'REJECTED'];

    protected $fillable = [
        'ciqp_record_id',
        'agency_code',
        'is_required',
        'status',
        'document_number',
        'valid_until',
        'notes',
        'cleared_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'cleared_at'  => 'datetime',
        ];
    }

    public function ciqpRecord(): BelongsTo
    {
        return $this->belongsTo(CiqpRecord::class);
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function photos(): BelongsToMany
    {
        return $this->belongsToMany(
            ReportPhoto::class,
            'ciqp_agency_photos',
            'ciqp_agency_clearance_id',
            'report_photo_id'
        )->withPivot('id', 'created_at');
    }

    public static function normalizeAgencyCode(string $raw): ?string
    {
        $normalized = strtoupper(str_replace([' ', '-'], '_', trim($raw)));

        return match ($normalized) {
            'BEA_CUKAI', 'BEACUKAI', 'CUSTOMS' => 'BEA_CUKAI',
            'IMIGRASI', 'IMMIGRATION'          => 'IMIGRASI',
            'KARANTINA', 'QUARANTINE'          => 'KARANTINA',
            'SYAHBANDAR', 'PORT_AUTHORITY', 'HARBOUR_MASTER' => 'SYAHBANDAR',
            default => null,
        };
    }

    public static function labelForCode(string $code): string
    {
        return self::AGENCIES[$code] ?? $code;
    }
}
