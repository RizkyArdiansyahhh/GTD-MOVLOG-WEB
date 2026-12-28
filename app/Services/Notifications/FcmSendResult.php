<?php

declare(strict_types=1);

namespace App\Services\Notifications;

final readonly class FcmSendResult
{
    public function __construct(
        public bool $sent,
        public ?string $providerMessageId = null,
        public bool $permanentFailure = false,
        public bool $deactivateDevice = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}

    public static function ok(string $providerMessageId): self
    {
        return new self(sent: true, providerMessageId: $providerMessageId);
    }

    public static function permanentInvalidToken(string $errorMessage, string $errorCode = 'UNREGISTERED'): self
    {
        return new self(
            sent: false,
            permanentFailure: true,
            deactivateDevice: true,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }

    public static function permanentNonTokenFailure(string $errorMessage, string $errorCode): self
    {
        return new self(
            sent: false,
            permanentFailure: true,
            deactivateDevice: false,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }
}
