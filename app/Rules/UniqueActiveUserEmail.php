<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Ensures an email address is unique among active (non-soft-deleted) users
 * using case-insensitive comparison.
 */
class UniqueActiveUserEmail implements ValidationRule
{
    public function __construct(
        private readonly ?string $ignoreUserId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $normalizedEmail = User::normalizeEmail($value);

        $query = User::query()
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail]);

        if ($this->ignoreUserId !== null && $this->ignoreUserId !== '') {
            $query->where('id', '!=', $this->ignoreUserId);
        }

        if ($query->exists()) {
            $fail('This email address is already registered.');
        }
    }
}
