<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\CustomerAccountCreatedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Handles sending the company-level email notification when a Super Admin
 * creates a new Customer user account.
 */
class CustomerAccountNotificationService
{
    /**
     * Send an email notification to the PT/Company email address linked to
     * the newly created Customer user. Never throws so account creation is
     * never rolled back on mail errors.
     *
     * @return array{status: string, company_name: ?string, company_email: ?string, error?: string}
     */
    public function notifyCompanyAccountCreated(User $user): array
    {
        if (! $user->hasRole(UserRole::Customer->value)) {
            return [
                'status' => 'skipped',
                'company_name' => null,
                'company_email' => null,
            ];
        }

        // Ensure the user record and its customer relation exist in storage.
        $user->loadMissing('customer');
        $company = $user->customer;

        if (! $user->exists || ! $user->customer_id || ! $company) {
            Log::warning('customer.account_created.missing_company_relation', [
                'user_id' => (string) $user->id,
                'customer_id' => $user->customer_id ? (string) $user->customer_id : null,
            ]);

            return [
                'status' => 'missing_company',
                'company_name' => null,
                'company_email' => null,
            ];
        }

        $companyEmail = trim((string) ($company->email ?? ''));
        if ($companyEmail === '' || filter_var($companyEmail, FILTER_VALIDATE_EMAIL) === false) {
            Log::warning('customer.account_created.missing_or_invalid_company_email', [
                'user_id' => (string) $user->id,
                'customer_id' => (string) $company->id,
                'company_name' => $company->company_name,
                'raw_email' => $company->email,
            ]);

            return [
                'status' => 'missing_email',
                'company_name' => $company->company_name,
                'company_email' => null,
            ];
        }

        try {
            $token = Password::broker()->createToken($user);
            $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');
            $activationUrl = $baseUrl . route('password.reset', [
                'token' => $token,
                'email' => $user->email,
            ], false);
            $loginUrl = $baseUrl . route('login', [], false);

            $brokerName = (string) config('auth.defaults.passwords', 'users');
            $expiryMinutes = (int) config("auth.passwords.{$brokerName}.expire", 60);

            Notification::route('mail', $companyEmail)->notify(
                new CustomerAccountCreatedNotification(
                    name: $user->name,
                    email: $user->email,
                    companyName: $company->company_name,
                    activationUrl: $activationUrl,
                    loginUrl: $loginUrl,
                    statusLabel: $user->isActive() ? 'Aktif' : 'Tidak Aktif',
                    expiryMinutes: $expiryMinutes,
                )
            );

            Log::info('customer.account_created.email_sent', [
                'user_id' => (string) $user->id,
                'customer_id' => (string) $company->id,
                'company_name' => $company->company_name,
                'company_email' => $companyEmail,
                'user_email' => $user->email,
            ]);

            return [
                'status' => 'sent',
                'company_name' => $company->company_name,
                'company_email' => $companyEmail,
            ];
        } catch (Throwable $e) {
            Log::error('customer.account_created.email_failed', [
                'user_id' => (string) $user->id,
                'customer_id' => (string) $company->id,
                'company_name' => $company->company_name,
                'company_email' => $companyEmail,
                'user_email' => $user->email,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'company_name' => $company->company_name,
                'company_email' => $companyEmail,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Build consistent flash messages for controllers after account creation.
     *
     * @param  array{status: string, company_name: ?string, company_email: ?string, error?: string}  $result
     * @return array{success: string, warning?: string}
     */
    public function buildFlashMessages(array $result, string $defaultSuccessMessage = 'New account created successfully.'): array
    {
        $companyName = $result['company_name'] ?? 'terpilih';
        $companyEmail = $result['company_email'] ?? '';

        return match ($result['status']) {
            'sent' => [
                'success' => "Akun Customer berhasil dibuat dan email notifikasi telah dikirim ke {$companyEmail}.",
            ],
            'missing_email' => [
                'success' => $defaultSuccessMessage,
                'warning' => "Akun Customer berhasil dibuat, namun email notifikasi tidak dikirim karena PT {$companyName} belum memiliki alamat email yang valid.",
            ],
            'failed' => [
                'success' => $defaultSuccessMessage,
                'warning' => "Akun Customer berhasil dibuat, namun pengiriman email notifikasi ke {$companyEmail} gagal. Silakan periksa log atau konfigurasi email.",
            ],
            default => [
                'success' => $defaultSuccessMessage,
            ],
        };
    }
}
