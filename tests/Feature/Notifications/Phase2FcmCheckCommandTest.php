<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\Contracts\FcmDiagnosticsInterface;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\KreaitFcmClient;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Tests\TestCase;

class Phase2FcmCheckCommandTest extends TestCase
{
    private ?string $tempCredFile = null;

    protected function tearDown(): void
    {
        if ($this->tempCredFile !== null && is_file($this->tempCredFile)) {
            @unlink($this->tempCredFile);
        }
        parent::tearDown();
    }

    private function createTempCredentialsFile(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gtd_fcm_check_');
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->tempCredFile = $path;

        return $path;
    }

    private function forceLocalEnvironment(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
    }

    public function test_command_refuses_to_run_outside_local_environment(): void
    {
        $this->artisan('notifications:fcm-check')
            ->expectsOutputToContain('hanya boleh dijalankan pada environment local')
            ->assertExitCode(1);
    }

    public function test_command_prints_only_project_id_and_client_email_never_private_key_and_classifies_all_outcomes(): void
    {
        $this->forceLocalEnvironment();
        $secretSentinel = '-----BEGIN PRIVATE KEY-----SUPER-SECRET-SENTINEL-DO-NOT-PRINT';
        $credPath = $this->createTempCredentialsFile([
            'type'         => 'service_account',
            'project_id'   => 'gtd-movlog-dev',
            'client_email' => 'firebase-adminsdk@gtd-movlog-dev.iam.gserviceaccount.com',
            'private_key'  => $secretSentinel,
        ]);

        config([
            'notifications.fcm_enabled'          => true,
            'notifications.firebase_credentials' => $credPath,
        ]);

        $cases = [
            [FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK, 'kredensial OK (token palsu ditolak seperti yang diharapkan)', 0],
            [FcmDiagnosticsInterface::STATUS_AUTH_ERROR, 'kredensial/izin salah', 1],
            [FcmDiagnosticsInterface::STATUS_API_DISABLED, 'API FCM belum aktif', 1],
            [FcmDiagnosticsInterface::STATUS_NETWORK_ERROR, 'jaringan', 1],
        ];

        foreach ($cases as [$status, $expectedText, $expectedExit]) {
            $this->app->instance(FcmDiagnosticsInterface::class, new class($status) implements FcmDiagnosticsInterface {
                public function __construct(private readonly string $status) {}

                public function validateCredentials(string $dummyToken = 'fcm-check-invalid-dummy-token'): array
                {
                    return ['status' => $this->status, 'detail' => 'fake diagnostic detail'];
                }
            });

            $this->artisan('notifications:fcm-check')
                ->expectsOutputToContain('FCM_ENABLED: true')
                ->expectsOutputToContain('project_id: gtd-movlog-dev')
                ->expectsOutputToContain('client_email: firebase-adminsdk@gtd-movlog-dev.iam.gserviceaccount.com')
                ->expectsOutputToContain($expectedText)
                ->doesntExpectOutputToContain($secretSentinel)
                ->doesntExpectOutputToContain('PRIVATE KEY')
                ->assertExitCode($expectedExit);
        }
    }

    public function test_command_with_token_option_sends_test_message_via_fcm_client(): void
    {
        $this->forceLocalEnvironment();
        $credPath = $this->createTempCredentialsFile([
            'project_id'   => 'gtd-movlog-dev',
            'client_email' => 'firebase-adminsdk@gtd-movlog-dev.iam.gserviceaccount.com',
            'private_key'  => 'dummy-key-never-printed',
        ]);

        config([
            'notifications.fcm_enabled'          => true,
            'notifications.firebase_credentials' => $credPath,
        ]);

        $captured = [];
        $this->app->instance(FcmClientInterface::class, new class($captured) implements FcmClientInterface {
            public function __construct(public array &$captured) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->captured[] = compact('token', 'title', 'body', 'data', 'androidOptions');

                return FcmSendResult::ok('projects/gtd-movlog-dev/messages/test-999');
            }
        });

        $this->artisan('notifications:fcm-check', ['--token' => 'real-device-token-abc'])
            ->expectsOutputToContain('Pesan uji terkirim. provider_message_id: projects/gtd-movlog-dev/messages/test-999')
            ->assertExitCode(0);

        $this->assertCount(1, $captured);
        $this->assertSame('real-device-token-abc', $captured[0]['token']);
        $this->assertSame('gtd_shipping_updates', $captured[0]['androidOptions']['channel_id']);
        $this->assertSame('high', $captured[0]['androidOptions']['priority']);
    }

    public function test_kreait_throwable_classifier_maps_real_exception_types_accurately(): void
    {
        $this->assertSame(
            FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK,
            KreaitFcmClient::classifyValidationThrowable(new NotFound('Requested entity was not found'))['status']
        );
        $this->assertSame(
            FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK,
            KreaitFcmClient::classifyValidationThrowable(new InvalidArgument('The registration token is not a valid FCM registration token'))['status']
        );
        $this->assertSame(
            FcmDiagnosticsInterface::STATUS_AUTH_ERROR,
            KreaitFcmClient::classifyValidationThrowable(new AuthenticationError('Invalid JWT Signature'))['status']
        );
        $this->assertSame(
            FcmDiagnosticsInterface::STATUS_API_DISABLED,
            KreaitFcmClient::classifyValidationThrowable(new AuthenticationError('Firebase Cloud Messaging API has not been used in project 12345 before or it is disabled.'))['status']
        );
        $this->assertSame(
            FcmDiagnosticsInterface::STATUS_NETWORK_ERROR,
            KreaitFcmClient::classifyValidationThrowable(new ApiConnectionFailed('cURL error 6: Could not resolve host: fcm.googleapis.com'))['status']
        );
    }
}
