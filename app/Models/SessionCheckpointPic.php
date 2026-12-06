<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionCheckpointPic extends Model
{
    use HasUlids;

    protected $table = 'session_checkpoint_pics';

    protected $fillable = [
        'session_checkpoint_id',
        'user_id',
        'responsibility_scope',
        'is_primary',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'is_primary'  => 'boolean',
            'assigned_at' => 'datetime',
            'created_at'  => 'datetime',
            'updated_at'  => 'datetime',
        ];
    }

    public function sessionCheckpoint(): BelongsTo
    {
        return $this->belongsTo(SessionCheckpoint::class, 'session_checkpoint_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Determine whether a responsibility scope authorizes the specified action key.
     */
    public static function isScopeAllowed(string $scope, string $actionKey): bool
    {
        $normScope = strtolower(trim($scope));
        $normAction = strtolower(trim($actionKey));

        if ($normScope === 'all') {
            return true;
        }

        if ($normScope === $normAction) {
            return true;
        }

        $scopeMap = [
            'dokumentasi'   => ['documentation', 'dokumentasi', 'ciqp', 'site_delivery', 'dokumen'],
            'documentation' => ['documentation', 'dokumentasi', 'ciqp', 'site_delivery', 'dokumen'],
            'ciqp'          => ['ciqp', 'documentation', 'dokumentasi', 'dokumen'],
            'lashing'       => ['lashing'],
            'operational'   => ['operational', 'operasional', 'preparation', 'pbm_movement', 'berthing', 'cast_off', 'vehicle'],
            'operasional'   => ['operational', 'operasional', 'preparation', 'pbm_movement', 'berthing', 'cast_off', 'vehicle'],
            'quantity'      => ['quantity', 'kuantitas', 'discharge', 'cargo'],
            'kuantitas'     => ['quantity', 'kuantitas', 'discharge', 'cargo'],
            'discharge'     => ['quantity', 'kuantitas', 'discharge', 'cargo'],
        ];

        return isset($scopeMap[$normScope]) && in_array($normAction, $scopeMap[$normScope], true);
    }
}
