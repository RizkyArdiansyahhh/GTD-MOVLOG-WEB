<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Truck extends Model
{
    use HasFactory;

    protected $fillable = [
        'license_plate',
        'brand_model',
        'vendor_name',
        'capacity_ton',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'capacity_ton' => 'decimal:2',
        ];
    }
}
