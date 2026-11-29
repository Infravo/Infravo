<?php

namespace App\Notifications;

use App\Mail\MailTemplates;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Test e-mail with sample data so that a template can be checked in a real mail client (e.g. Outlook). */
class MailTemplatePreviewNotification extends Notification
{
    /** @param array<string, mixed> $overrides */
    public function __construct(public string $key, public array $overrides = []) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = MailTemplates::sampleMessage($this->key, $this->overrides);

        return $message->subject('[Test] '.$message->subject);
    }
}
