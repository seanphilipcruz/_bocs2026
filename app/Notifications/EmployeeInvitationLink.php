<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmployeeInvitationLink extends Notification
{
    public function __construct(public readonly string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), 'BOCS')
            ->subject('BOCS Invitation')
            ->line('You have been invited to register for BOCS.')
            ->action('Open invitation', $this->url)
            ->line('This invitation expires in 48 hours. Ask your BOCS administrator for a new invitation if it expires.')
            ->salutation('this is a system generated message, do not reply.');
    }
}
