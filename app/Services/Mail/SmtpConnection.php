<?php

namespace App\Services\Mail;

use App\Notifications\MailTemplatePreviewNotification;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Throwable;

/** Checks the stored SMTP configuration: connection and sign-in without sending, or a test e-mail. */
class SmtpConnection
{
    public function __construct(private MailManager $mail) {}

    public function test(): string
    {
        $transport = $this->mail->mailer('smtp')->getSymfonyTransport();
        if (! $transport instanceof EsmtpTransport) {
            throw ValidationException::withMessages(['mail' => __('SMTP sending is not active.')]);
        }
        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface $exception) {
            throw ValidationException::withMessages(['mail' => $this->explain($exception)]);
        }

        return __('Connection and sign-in to the SMTP server were confirmed.');
    }

    public function sendTest(string $recipient): string
    {
        try {
            Notification::route('mail', $recipient)->notifyNow(new MailTemplatePreviewNotification('support_ticket'));
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['mail' => $this->explain($exception)]);
        }

        return __('The test e-mail was handed over to :recipient.', ['recipient' => $recipient]);
    }

    private function explain(Throwable $exception): string
    {
        $message = $exception->getMessage();

        return match (true) {
            str_contains($message, 'Connection could not be established') || str_contains($message, 'Connection refused') || str_contains($message, 'timed out') => __('The SMTP server cannot be reached at this address and port.'),
            str_contains($message, 'Authentication') || str_contains($message, ' 535') || str_contains($message, 'authenticat') => __('The SMTP server rejected the sign-in. Check the username and password.'),
            str_contains($message, 'STARTTLS') || str_contains($message, 'TLS') || str_contains($message, 'SSL') || str_contains($message, 'certificate') => __('The encrypted connection could not be established. Check the encryption, port and certificate.'),
            default => __('The SMTP server rejected the request (:message).', ['message' => mb_substr(strip_tags($message), 0, 160)]),
        };
    }
}
