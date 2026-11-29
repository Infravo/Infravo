<?php

namespace App;

use App\Models\InvoiceInboxItem;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class InvoiceEmail
{
    public const int MAX_BYTES = 50 * 1024 * 1024;

    public function parse(string $path): string
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['original' => __('The original message is missing or too large.')]);
        }
        $response = Http::connectTimeout(5)->timeout(35)->withOptions(['allow_redirects' => false])
            ->withToken((string) config('invoices.ocr_token'))->withBody(file_get_contents($path), 'message/rfc822')
            ->post(rtrim(config('invoices.ocr_url'), '/').'/email')->throw()->json();
        if (! is_array($response) || ! is_string($response['text'] ?? null) || mb_strlen($response['text']) > 150000) {
            throw ValidationException::withMessages(['original' => __('The e-mail message could not be read.')]);
        }

        return $response['text'];
    }

    public function read(InvoiceInboxItem $item): string
    {
        $path = $item->emailPath();
        if ($item->email_body_text !== null) {
            return $item->email_body_text;
        }
        try {
            $text = $this->parse($path);
            $item->update(['email_body_text' => $text, 'email_error' => null]);

            return $text;
        } catch (\Throwable $exception) {
            $item->update(['email_error' => __('The message could not be displayed. Please read it again or download the original e-mail.')]);
            throw $exception;
        }
    }
}
