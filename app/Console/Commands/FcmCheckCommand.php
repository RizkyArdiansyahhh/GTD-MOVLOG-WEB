<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\Contracts\FcmDiagnosticsInterface;
use Illuminate\Console\Command;

class FcmCheckCommand extends Command
{
    protected $signature = 'notifications:fcm-check
                            {--token= : Send a real test push to one device token (local environment only)}';

    protected $description = 'Development-only diagnostic command to verify FCM credentials and optionally send a test push';

    public function handle(
        FcmDiagnosticsInterface $diagnostics,
        FcmClientInterface $fcmClient,
    ): int {
        if (!$this->laravel->environment('local')) {
            $this->error('Command notifications:fcm-check hanya boleh dijalankan pada environment local.');

            return self::FAILURE;
        }

        $fcmEnabled = (bool) config('notifications.fcm_enabled', false);
        $this->line('FCM_ENABLED: ' . ($fcmEnabled ? 'true' : 'false'));

        $credentialsPath = (string) config('notifications.firebase_credentials', '');
        if ($credentialsPath === '') {
            $this->error('FIREBASE_CREDENTIALS belum dikonfigurasi.');

            return self::FAILURE;
        }

        if (!is_file($credentialsPath) || !is_readable($credentialsPath)) {
            $this->error("File FIREBASE_CREDENTIALS tidak ditemukan atau tidak terbaca: {$credentialsPath}");

            return self::FAILURE;
        }

        $raw = @file_get_contents($credentialsPath);
        if (!is_string($raw) || trim($raw) === '') {
            $this->error('File FIREBASE_CREDENTIALS kosong atau gagal dibaca.');

            return self::FAILURE;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->error('File FIREBASE_CREDENTIALS bukan JSON yang valid.');

            return self::FAILURE;
        }

        $projectId = isset($decoded['project_id']) && is_string($decoded['project_id']) ? trim($decoded['project_id']) : '';
        $clientEmail = isset($decoded['client_email']) && is_string($decoded['client_email']) ? trim($decoded['client_email']) : '';

        if ($projectId === '' || $clientEmail === '') {
            $this->error('JSON kredensial tidak lengkap: project_id atau client_email kosong.');

            return self::FAILURE;
        }

        // Only print safe non-secret metadata (NEVER print private_key or raw file contents)
        $this->info("project_id: {$projectId}");
        $this->info("client_email: {$clientEmail}");

        $targetToken = $this->option('token');
        if (is_string($targetToken) && trim($targetToken) !== '') {
            return $this->sendTestMessage($fcmClient, trim($targetToken));
        }

        $result = $diagnostics->validateCredentials();

        return match ($result['status']) {
            FcmDiagnosticsInterface::STATUS_CREDENTIALS_OK => $this->reportOk(
                'kredensial OK (token palsu ditolak seperti yang diharapkan)'
            ),
            FcmDiagnosticsInterface::STATUS_AUTH_ERROR => $this->reportFail('kredensial/izin salah'),
            FcmDiagnosticsInterface::STATUS_API_DISABLED => $this->reportFail('API FCM belum aktif'),
            FcmDiagnosticsInterface::STATUS_NETWORK_ERROR => $this->reportFail('jaringan'),
            default => $this->reportFail('kredensial/izin salah'),
        };
    }

    private function sendTestMessage(FcmClientInterface $fcmClient, string $token): int
    {
        try {
            $sendResult = $fcmClient->send(
                token: $token,
                title: 'GTD FCM Test',
                body: 'Pesan uji dari notifications:fcm-check (local).',
                data: [
                    'notification_id'       => 'fcm-check-test',
                    'event_code'            => 'FCM_CHECK',
                    'shipping_session_id'   => '',
                    'session_checkpoint_id' => '',
                    'checkpoint_sequence'   => '',
                    'assignment_no'         => '',
                ],
                androidOptions: [
                    'channel_id' => (string) config('notifications.android_channel_id', 'gtd_shipping_updates'),
                    'priority'   => 'high',
                    'tag'        => 'fcm-check',
                ],
            );

            if ($sendResult->sent) {
                $this->info("Pesan uji terkirim. provider_message_id: {$sendResult->providerMessageId}");

                return self::SUCCESS;
            }

            $code = $sendResult->errorCode ?? 'UNKNOWN';
            $this->error("Gagal mengirim pesan uji ({$code}): " . ($sendResult->errorMessage ?? 'unknown error'));

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('Gagal mengirim pesan uji (jaringan/server): ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    private function reportOk(string $label): int
    {
        $this->info("Hasil validasi FCM: {$label}");

        return self::SUCCESS;
    }

    private function reportFail(string $label): int
    {
        $this->error("Hasil validasi FCM: {$label}");

        return self::FAILURE;
    }
}
