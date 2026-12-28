<?php

declare(strict_types=1);

namespace App\Services\Notifications\Contracts;

use App\Services\Notifications\FcmSendResult;

interface FcmClientInterface
{
    /**
     * Send an FCM push message to a device token.
     *
     * - Returns FcmSendResult::ok() on success.
     * - Returns FcmSendResult::permanentInvalidToken() on permanent invalid/unregistered token errors
     *   (caller must deactivate the device and NOT retry).
     * - Throws \Throwable on transient/network/server errors so queue retry/backoff applies.
     *
     * @param  array<string, string>  $data
     * @param  array{channel_id: string, priority: string, tag: string}  $androidOptions
     */
    public function send(
        string $token,
        string $title,
        string $body,
        array $data,
        array $androidOptions,
    ): FcmSendResult;
}
