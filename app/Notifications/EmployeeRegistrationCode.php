<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmployeeRegistrationCode extends Notification
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $code,
        private readonly string $subject = 'BOCS Registration',
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), 'BOCS')
            ->subject($this->subject)
            ->line("Here's your one time password: {$this->code} do not share with anyone.")
            ->salutation('this is a system generated message, do not reply.');
    }
}
