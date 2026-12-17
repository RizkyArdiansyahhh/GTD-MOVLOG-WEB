<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserDevice extends Model
{
    use HasUlids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'user_id',
        'platform',
        'push_id',
        'push_id_type',
        'device_name',
        'is_active',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active'    => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Upsert device by push_id, reassigning user_id if another user logs in on the same device.
     */
    public static function upsertForUser(
        string $userId,
        string $platform,
        string $pushId,
        string $pushIdType = 'fcm_token',
        ?string $deviceName = null,
    ): self {
        return self::updateOrCreate(
            ['push_id' => $pushId],
            [
                'user_id'      => $userId,
                'platform'     => $platform,
                'push_id_type' => $pushIdType,
                'device_name'  => $deviceName,
                'is_active'    => true,
                'last_seen_at' => now(),
            ]
        );
    }

    /**
     * Deactivate device token on logout.
     */
    public static function revokeByPushId(string $pushId): int
    {
        return self::where('push_id', $pushId)->update([
            'is_active' => false,
        ]);
    }
}
