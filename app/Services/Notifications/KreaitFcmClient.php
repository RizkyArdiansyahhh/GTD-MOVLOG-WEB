<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\Contracts\FcmDiagnosticsInterface;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;

class KreaitFcmClient implements FcmClientInterface, FcmDiagnosticsInterface
{
    private ?Messaging $messaging = null;

    public function send(
        string $token,
        string $title,
        string $body,
        array $data,
        array $androidOptions,
    ): FcmSendResult {
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = (string) $v;
        }

        $androidPayload = [
            'priority'     => $androidOptions['priority'],
            'notification' => [
                'channel_id' => $androidOptions['channel_id'],
                'tag'        => $androidOptions['tag'],
            ],
        ];
        if (!empty($androidOptions['collapse_key'])) {
            $androidPayload['collapse_key'] = (string) $androidOptions['collapse_key'];
        }

        $message = CloudMessage::fromArray([
            'token'        => $token,
            'notification' => [
                'title' => $title,
                'body'  => $body,
            ],
            'data'    => $stringData,
            'android' => $androidPayload,
        ]);

        try {
            $response = $this->messaging()->send($message);
            $messageId = is_array($response) ? (string) ($response['name'] ?? '') : (string) $response;

            return FcmSendResult::ok($messageId !== '' ? $messageId : 'fcm-sent');
        } catch (NotFound $e) {
            return FcmSendResult::permanentInvalidToken($e->getMessage(), 'UNREGISTERED');
        } catch (InvalidMessage|InvalidArgument $e) {
            if (self::isInvalidRegistrationTokenMessage($e->getMessage())) {
                return FcmSendResult::permanentInvalidToken($e->getMessage(), 'INVALID_TOKEN');
            }

            Log::error('FCM rejected message due to invalid payload/arguments (device NOT deactivated).', [
                'error_code' => 'INVALID_ARGUMENT',
                'error'      => $e->getMessage(),
            ]);

            return FcmSendResult::permanentNonTokenFailure($e->getMessage(), 'INVALID_ARGUMENT');
        } catch (SenderIdMismatch $e) {
            Log::error('FCM sender ID mismatch (device NOT deactivated).', [
                'error_code' => 'SENDER_ID_MISMATCH',
                'error'      => $e->getMessage(),
            ]);

            return FcmSendResult::permanentNonTokenFailure($e->getMessage(), 'SENDER_ID_MISMATCH');
        } catch (AuthenticationError $e) {
            Log::error('FCM authentication/credential error (device NOT deactivated).', [
                'error_code' => 'AUTHENTICATION_ERROR',
                'error'      => $e->getMessage(),
            ]);

            return FcmSendResult::permanentNonTokenFailure($e->getMessage(), 'AUTHENTICATION_ERROR');
        }
    }

    /**
     * Only treat INVALID_ARGUMENT/InvalidMessage as a dead token when FCM explicitly indicates
     * the registration token itself is malformed or unregistered.
     */
    public static function isInvalidRegistrationTokenMessage(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'registration token')
            || str_contains($lower, 'unregistered')
            || str_contains($lower, 'not a valid fcm')
            || str_contains($lower, 'invalid registration');
    }

    public function validateCredentials(string $dummyToken = 'fcm-check-invalid-dummy-token'): array
    {
        $message = CloudMessage::fromArray([
            'token'        => $dummyToken,
            'notification' => [
                'title' => 'FCM Validate Only',
                'body'  => 'Credential check',
            ],
        ]);

        try {
            $this->messaging()->send($message, validateOnly: true);

            return [
                'status' => FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK,
                'detail' => 'validate-only accepted',
            ];
        } catch (\Throwable $e) {
            return self::classifyValidationThrowable($e);
        }
    }

    /**
     * Classify a validate-only throwable into one of the diagnostic buckets.
     *
     * @return array{status: string, detail: string}
     */
    public static function classifyValidationThrowable(\Throwable $e): array
    {
        $message = $e->getMessage();
        $lower = strtolower($message);

        if (
            str_contains($lower, 'has not been used in project')
            || str_contains($lower, 'service_disabled')
            || str_contains($lower, 'firebase cloud messaging api has not been used')
            || (str_contains($lower, 'fcm.googleapis.com') && str_contains($lower, 'disabled'))
        ) {
            return [
                'status' => FcmDiagnosticsInterface::STATUS_API_DISABLED,
                'detail' => $message,
            ];
        }

        if (
            $e instanceof NotFound
            || (($e instanceof InvalidMessage || $e instanceof InvalidArgument) && self::isInvalidRegistrationTokenMessage($message))
        ) {
            return [
                'status' => FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK,
                'detail' => $message,
            ];
        }

        if (
            $e instanceof AuthenticationError
            || $e instanceof SenderIdMismatch
            || str_contains($lower, 'unauthenticated')
            || str_contains($lower, 'permission_denied')
            || str_contains($lower, 'invalid_grant')
            || str_contains($lower, 'unauthorized')
            || str_contains($lower, 'invalid jwt')
        ) {
            return [
                'status' => FcmDiagnosticsInterface::STATUS_AUTH_ERROR,
                'detail' => $message,
            ];
        }

        if (
            $e instanceof ApiConnectionFailed
            || $e instanceof ServerUnavailable
            || $e instanceof ServerError
            || str_contains($lower, 'curl error')
            || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'connection timed out')
            || str_contains($lower, 'failed to connect')
        ) {
            return [
                'status' => FcmDiagnosticsInterface::STATUS_NETWORK_ERROR,
                'detail' => $message,
            ];
        }

        return [
            'status' => FcmDiagnosticsInterface::STATUS_AUTH_ERROR,
            'detail' => $message,
        ];
    }

    private function messaging(): Messaging
    {
        if ($this->messaging !== null) {
            return $this->messaging;
        }

        $credentials = (string) config('notifications.firebase_credentials', '');
        if ($credentials === '' || !is_file($credentials)) {
            throw new \RuntimeException('FIREBASE_CREDENTIALS file is not configured or missing.');
        }

        $this->messaging = (new Factory())
            ->withServiceAccount($credentials)
            ->createMessaging();

        return $this->messaging;
    }
}
