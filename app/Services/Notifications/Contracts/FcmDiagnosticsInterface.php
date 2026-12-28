<?php

declare(strict_types=1);

namespace App\Services\Notifications\Contracts;

interface FcmDiagnosticsInterface
{
    public const STATUS_CREDENTIALS_OK = 'credentials_ok';
    public const STATUS_AUTH_ERROR = 'auth_error';
    public const STATUS_API_DISABLED = 'api_disabled';
    public const STATUS_NETWORK_ERROR = 'network_error';

    /**
     * Perform a validate-only FCM request with a dummy token and return a classified diagnostic result.
     *
     * @return array{status: string, detail: string}
     */
    public function validateCredentials(string $dummyToken = 'fcm-check-invalid-dummy-token'): array;
}
