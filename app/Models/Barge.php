<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Barge extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'capacity_ton',
        'call_sign',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'capacity_ton' => 'decimal:2',
        ];
    }
}
