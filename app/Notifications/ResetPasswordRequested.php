<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordRequested extends Notification
{
    use Queueable;

    public readonly string $resetUrl;

    public readonly string $forgotPasswordUrl;

    public readonly string $email;

    public readonly int $expiryMinutes;

    public function __construct(string $token, string $email)
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $defaultBroker = (string) config('auth.defaults.passwords', 'users');

        $this->email = $email;
        $this->expiryMinutes = (int) config("auth.passwords.{$defaultBroker}.expire", 60);
        $this->resetUrl = $baseUrl . route('password.reset', [
            'token' => $token,
            'email' => $email,
        ], false);
        $this->forgotPasswordUrl = $baseUrl . route('password.request', [], false);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset Your GTD-MoveLog Password')
            ->view('emails.reset-password-requested', [
                'name' => $notifiable->name ?? null,
                'email' => $this->email,
                'resetUrl' => $this->resetUrl,
                'forgotPasswordUrl' => $this->forgotPasswordUrl,
                'expiryMinutes' => $this->expiryMinutes,
            ]);
    }
}
