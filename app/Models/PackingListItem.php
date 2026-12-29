<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackingListItem extends Model
{
    use HasUlids;

    public const MEASURE_COUNT = 'COUNT';
    public const MEASURE_BULK = 'BULK';

    protected $fillable = [
        'id',
        'shipping_session_id',
        'source_document_id',
        'line_no',
        'item_name',
        'marks_number',
        'total_quantity',
        'unit',
        'measure_type',
        'measure_type_override',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'line_no'        => 'integer',
            'total_quantity'        => 'decimal:3',
            'measure_type_override' => 'boolean',
            'is_active'             => 'boolean',
            'created_at'     => 'datetime',
            'updated_at'     => 'datetime',
        ];
    }

    public function shippingSession(): BelongsTo
    {
        return $this->belongsTo(ShippingSession::class, 'shipping_session_id');
    }

    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'source_document_id');
    }

    public function quantityLogs(): HasMany
    {
        return $this->hasMany(QuantityLog::class, 'packing_list_item_id');
    }

    /**
     * Primary operational display label for field workers:
     * prefers Marks Number when present, falls back to item_name (e.g. bulk cargo).
     */
    public function displayLabel(): string
    {
        $marks = trim((string) ($this->marks_number ?? ''));
        return $marks !== '' ? $marks : (string) $this->item_name;
    }
}
