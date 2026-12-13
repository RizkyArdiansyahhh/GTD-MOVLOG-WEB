<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserActivationToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manages cryptographically secure, single-use customer account activation tokens.
 */
class AccountActivationService
{
    public const DEFAULT_EXPIRY_MINUTES = 1440; // 24 hours

    public function expiryMinutes(): int
    {
        return (int) config('auth.activation.expire_minutes', self::DEFAULT_EXPIRY_MINUTES);
    }

    /**
     * Issue a new single-use activation token for the given user and invalidate
     * any previously unconsumed tokens for that user.
     */
    public function issueToken(User $user): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = now()->addMinutes($this->expiryMinutes());

        DB::transaction(function () use ($user, $tokenHash, $expiresAt): void {
            UserActivationToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->delete();

            UserActivationToken::create([
                'user_id' => $user->id,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'used_at' => null,
            ]);
        });

        return $rawToken;
    }

    /**
     * Inspect an activation token without mutating it.
     * Returns account data only when the token is valid.
     *
     * @return array{status: 'valid'|'used'|'expired'|'invalid', token: ?UserActivationToken}
     */
    public function inspectTokenStatus(string $rawToken): array
    {
        if ($rawToken === '' || ! ctype_xdigit($rawToken)) {
            return ['status' => 'invalid', 'token' => null];
        }

        $tokenHash = hash('sha256', $rawToken);

        /** @var UserActivationToken|null $record */
        $record = UserActivationToken::with(['user.customer'])
            ->where('token_hash', $tokenHash)
            ->first();

        if (! $record || ! hash_equals((string) $record->token_hash, $tokenHash)) {
            return ['status' => 'invalid', 'token' => null];
        }

        if ($record->user === null) {
            return ['status' => 'invalid', 'token' => null];
        }

        if ($record->used_at !== null) {
            return ['status' => 'used', 'token' => null];
        }

        if ($record->expires_at === null || $record->expires_at->isPast()) {
            return ['status' => 'expired', 'token' => null];
        }

        return ['status' => 'valid', 'token' => $record];
    }

    /**
     * Activate a customer account atomically, setting their personal email (if NULL)
     * and password, and consuming the activation token.
     *
     * @throws ValidationException
     */
    public function activate(string $rawToken, ?string $emailInput, string $plainPassword): User
    {
        if ($rawToken === '' || ! ctype_xdigit($rawToken)) {
            throw ValidationException::withMessages([
                'token' => ['This activation link is invalid.'],
            ]);
        }

        $tokenHash = hash('sha256', $rawToken);

        try {
            return DB::transaction(function () use ($tokenHash, $emailInput, $plainPassword): User {
                /** @var UserActivationToken|null $token */
                $token = UserActivationToken::query()
                    ->where('token_hash', $tokenHash)
                    ->lockForUpdate()
                    ->first();

                if (! $token || ! hash_equals((string) $token->token_hash, $tokenHash)) {
                    throw ValidationException::withMessages([
                        'token' => ['This activation link is invalid.'],
                    ]);
                }

                if ($token->used_at !== null) {
                    throw ValidationException::withMessages([
                        'token' => ['This activation link has already been used.'],
                    ]);
                }

                if ($token->expires_at === null || $token->expires_at->isPast()) {
                    throw ValidationException::withMessages([
                        'token' => ['This activation link has expired.'],
                    ]);
                }

                /** @var User|null $user */
                $user = User::query()
                    ->whereKey($token->user_id)
                    ->lockForUpdate()
                    ->first();

                if (! $user) {
                    throw ValidationException::withMessages([
                        'token' => ['This activation link is invalid.'],
                    ]);
                }

                $existingEmail = User::normalizeEmail($user->email);
                $submittedEmail = User::normalizeEmail($emailInput);

                if ($existingEmail !== null) {
                    if ($submittedEmail !== null && $submittedEmail !== $existingEmail) {
                        throw ValidationException::withMessages([
                            'email' => ['The email address for this account cannot be changed during activation.'],
                        ]);
                    }
                    $user->email = $existingEmail;
                } else {
                    if ($submittedEmail === null) {
                        throw ValidationException::withMessages([
                            'email' => ['Personal email address is required.'],
                        ]);
                    }

                    $duplicateExists = User::query()
                        ->whereNull('deleted_at')
                        ->whereRaw('LOWER(email) = ?', [$submittedEmail])
                        ->where('id', '!=', $user->id)
                        ->exists();

                    if ($duplicateExists) {
                        throw ValidationException::withMessages([
                            'email' => ['This email address is already registered.'],
                        ]);
                    }

                    $user->email = $submittedEmail;
                }

                $user->password = $plainPassword;
                $user->remember_token = Str::random(60);
                $user->email_verified_at = $user->email_verified_at ?? now();

                if ($user->status === UserStatus::Pending) {
                    $user->status = UserStatus::Active;
                }

                $user->save();

                $token->used_at = now();
                $token->save();

                UserActivationToken::query()
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $token->id)
                    ->whereNull('used_at')
                    ->delete();

                return $user->fresh(['roles', 'customer']);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => ['This email address is already registered.'],
            ]);
        }
    }
}
