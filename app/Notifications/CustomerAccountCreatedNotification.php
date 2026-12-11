<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email notification sent to the Customer company's registered email address
 * when Super Admin creates a new Customer user account.
 *
 * Intentionally synchronous (not queued) so delivery failures are caught
 * immediately and reported to Super Admin without duplicate queue retries,
 * and never sends plaintext passwords.
 */
class CustomerAccountCreatedNotification extends Notification
{
    public function __construct(
        public readonly string $name,
        public readonly string $email,
        public readonly string $companyName,
        public readonly string $activationUrl,
        public readonly string $loginUrl,
        public readonly string $statusLabel = 'Aktif',
        public readonly int $expiryMinutes = 60,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Akun Customer GTD-MoveLog Dibuat – {$this->companyName}")
            ->view('emails.customer-account-created', [
                'name'          => $this->name,
                'email'         => $this->email,
                'companyName'   => $this->companyName,
                'activationUrl' => $this->activationUrl,
                'loginUrl'      => $this->loginUrl,
                'statusLabel'   => $this->statusLabel,
                'expiryMinutes' => $this->expiryMinutes,
            ]);
    }
}
