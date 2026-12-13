<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Rules\UniqueActiveUserEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Update User Request
 *
 * Handles validation for updating an existing user.
 */
class UpdateUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $userParam = $this->route('user');
        $user = $userParam instanceof \App\Models\User
            ? $userParam
            : \App\Models\User::findOrFail($userParam);

        return $this->user()->can('update', $user);
    }

    /**
     * Prepare the data for validation.
     *
     * Mirrors the same normalization logic as StoreUserRequest:
     * - Synchronizes company_id <-> customer_id for Customer role.
     * - Clears both for non-Customer roles so customer_id is nulled in DB.
     */
    protected function prepareForValidation(): void
    {
        if ($this->exists('email') && (is_string($this->input('email')) || $this->input('email') === null)) {
            $this->merge([
                'email' => User::normalizeEmail($this->input('email')),
            ]);
        }

        $role = $this->input('role');
        $isCustomer = in_array(strtolower((string) $role), [
            UserRole::Customer->value,
            'customer',
        ], true);

        if ($isCustomer) {
            // Synchronize company_id and customer_id
            if ($this->filled('company_id') && ! $this->filled('customer_id')) {
                $this->merge(['customer_id' => $this->input('company_id')]);
            } elseif ($this->filled('customer_id') && ! $this->filled('company_id')) {
                $this->merge(['company_id' => $this->input('customer_id')]);
            }
        } else {
            // Ensure company is not assigned to non-customer accounts
            $this->merge([
                'company_id'  => null,
                'customer_id' => null,
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userParam = $this->route('user');
        $existingUser = $userParam instanceof User
            ? $userParam
            : ($userParam !== null ? User::find($userParam) : null);
        $userId = $existingUser ? (string) $existingUser->id : ($userParam !== null ? (string) $userParam : null);

        $role = $this->input('role') ?? $existingUser?->roles->first()?->name;
        $isCustomerRole = in_array(strtolower((string) $role), [
            UserRole::Customer->value,
            'customer',
        ], true);

        // Allow NULL email only when the account is a Customer that does not yet have an email.
        // Never allow an account with an existing valid email to be cleared back to NULL.
        $allowNullableEmail = $isCustomerRole && $existingUser !== null && $existingUser->email === null;
        $allowOmittedEmail = $existingUser !== null && ($existingUser->email !== null || $isCustomerRole);

        return [
            'company_id' => [
                'nullable',
                Rule::requiredIf($isCustomerRole),
                'string',
                'exists:customers,id',
            ],
            'customer_id' => [
                'nullable',
                Rule::requiredIf($isCustomerRole),
                'string',
                'exists:customers,id',
            ],
            'name'     => ['required', 'string', 'max:255'],
            'email'    => array_values(array_filter([
                $allowOmittedEmail ? 'sometimes' : null,
                $allowNullableEmail ? 'nullable' : 'required',
                'string',
                'email',
                'max:255',
                new UniqueActiveUserEmail($userId),
            ])),
            'password' => ['nullable', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'status'   => ['required', Rule::enum(UserStatus::class)],
            'role'     => ['nullable', Rule::enum(UserRole::class)],
            'phone'    => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.required'    => 'Company Name is required when the selected role is Customer.',
            'company_id.required_if' => 'Company Name is required when the selected role is Customer.',
            'company_id.exists'      => 'The selected company is invalid.',
            'customer_id.required'   => 'Company Name is required when the selected role is Customer.',
            'customer_id.required_if' => 'Company Name is required when the selected role is Customer.',
            'customer_id.exists'     => 'The selected company is invalid.',
        ];
    }

    /**
     * Custom attribute names for validation errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'company_id'  => 'Company Name',
            'customer_id' => 'Company Name',
        ];
    }
}
