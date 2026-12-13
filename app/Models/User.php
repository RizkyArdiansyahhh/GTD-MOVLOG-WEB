<?php

namespace App\Models;

use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use Notifiable;
    use HasUlids;
    use HasRoles;
    use SoftDeletes;

    /**
     * Indicates if the model's ID is auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The data type of the primary key.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'customer_id',
        'name',
        'email',
        'password',
        'status',
        'phone',
        'avatar',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Normalize an email address for consistent case-insensitive storage and lookup.
     * Blank or whitespace-only values are normalized to null.
     */
    public static function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $trimmed = trim($email);
        if ($trimmed === '') {
            return null;
        }

        return mb_strtolower($trimmed, 'UTF-8');
    }

    /**
     * Model lifecycle hooks for email normalization, safe restore, and token revocation.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->email === null || is_string($user->email)) {
                $user->email = static::normalizeEmail($user->email);
            }
        });

        static::restoring(function (self $user): void {
            $normalizedEmail = static::normalizeEmail($user->email);
            $user->email = $normalizedEmail;

            if ($normalizedEmail === null) {
                return;
            }

            $conflictExists = static::query()
                ->whereNull('deleted_at')
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->where('id', '!=', $user->id)
                ->exists();

            if ($conflictExists) {
                throw new BusinessException(
                    'Cannot restore user because this email address is already registered to an active account.',
                    422,
                    'EMAIL_ALREADY_IN_USE'
                );
            }
        });

        static::deleting(function (self $user): void {
            // Revoke active Sanctum API tokens and pending activation tokens
            // without touching historical business records.
            $user->tokens()->delete();
            $user->activationTokens()->delete();

            $normalizedEmail = static::normalizeEmail($user->email);
            if ($normalizedEmail !== null) {
                DB::table('password_reset_tokens')
                    ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->delete();
            }
        });
    }

    /**
     * Attribute casting.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'status' => UserStatus::class,
            'email_verified_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Check if the user account is active.
     */
    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }
    /**
     * Send the GTD-branded password reset notification.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordRequested(
            $token,
            $this->getEmailForPasswordReset()
        ));
    }
    /**
     * Get the public URL for the user's avatar.
     *
     * Returns the storage URL if an avatar exists, otherwise null.
     * This accessor allows `avatar_url` to be accessed on the model
     * (used in HandleInertiaRequests middleware and UserResource).
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->avatar ? Storage::url($this->avatar) : null,
        );
    }

    /**
     * The customer company this user represents (only applicable for role 'customer').
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * Shipping sessions created by this user.
     */
    public function shippingSessions(): HasMany
    {
        return $this->hasMany(ShippingSession::class, 'created_by');
    }

    /**
     * Documents uploaded by this user.
     */
    public function uploadedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'uploaded_by');
    }

    /**
     * Documents verified by this user.
     */
    public function verifiedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'verified_by');
    }

    /**
     * Session checkpoints handled by this user.
     */
    public function sessionCheckpoints(): HasMany
    {
        return $this->hasMany(SessionCheckpoint::class, 'pic_user_id');
    }

    /**
     * Movements created by this user.
     */
    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class, 'created_by');
    }

    /**
     * Reports created by this user.
     */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'created_by');
    }

    /**
     * Account activation tokens issued for this user.
     */
    public function activationTokens(): HasMany
    {
        return $this->hasMany(UserActivationToken::class, 'user_id');
    }
}