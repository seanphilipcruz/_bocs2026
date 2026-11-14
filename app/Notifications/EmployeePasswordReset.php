<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmployeePasswordReset extends Notification
{
    public function __construct(
        public readonly string $url,
        private readonly int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your BOCS password')
            ->line('A password reset was requested for your BOCS account.')
            ->action('Reset Password', $this->url)
            ->line("This link expires in {$this->expiresInMinutes} minutes and can be used once.")
            ->line('If you did not request a password reset, you can ignore this email.')
            ->salutation('this is a system generated message, do not reply.');
    }
}
