<?php

namespace App;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InvoiceMailbox
{
    public function enabled(): bool
    {
        return config('invoices.mail.enabled') === true;
    }

    private function mailboxKey(): string
    {
        return hash('sha256', json_encode([config('invoices.mail.tenant_id'), config('invoices.mail.client_id'), mb_strtolower(config('invoices.mail.mailbox') ?? ''), config('invoices.mail.start_on')]));
    }

    /** @return array{enabled:bool,synced_at:?string,error:?string} */
    public function status(): array
    {
        $cursor = DB::table('invoice_mailbox_cursors')->where('mailbox_key', $this->mailboxKey())->first();

        return ['enabled' => $this->enabled(), 'synced_at' => $cursor?->synced_at, 'error' => $cursor?->error];
    }

    private function request(): PendingRequest
    {
        $settings = config('invoices.mail');
        Validator::make($settings, ['tenant_id' => ['required', 'uuid'], 'client_id' => ['required', 'uuid'],
            'client_secret' => ['required', 'string'], 'mailbox' => ['required', 'email'], 'start_on' => ['required', 'date_format:Y-m-d']])->validate();
        $cacheKey = 'invoice-mail-token:'.hash('sha256', $this->mailboxKey().$settings['client_secret']);
        $token = Cache::remember($cacheKey, 3000, function () use ($settings): string {
            $response = Http::asForm()->connectTimeout(10)->timeout(30)->withOptions(['allow_redirects' => false])
                ->post('https://login.microsoftonline.com/'.$settings['tenant_id'].'/oauth2/v2.0/token', [
                    'client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret'],
                    'grant_type' => 'client_credentials', 'scope' => 'https://graph.microsoft.com/.default',
                ])->throw();
            $token = $response->json('access_token');
            if (! is_string($token) || $token === '') {
                throw ValidationException::withMessages(['mailbox' => __('Microsoft returned no access token.')]);
            }

            return Crypt::encryptString($token);
        });

        return Http::withToken(Crypt::decryptString($token))->acceptJson()->connectTimeout(10)->timeout(45)
            ->withHeaders(['Prefer' => 'IdType="ImmutableId"'])->withOptions(['allow_redirects' => false])->retry(2, 1000);
    }

    private function baseUrl(): string
    {
        return 'https://graph.microsoft.com/v1.0/users/'.rawurlencode(config('invoices.mail.mailbox'));
    }

    private function get(string $url): Response
    {
        $parts = parse_url($url);
        $expectedPath = '/v1.0/users/'.strtolower(config('invoices.mail.mailbox')).'/';
        if (($parts['scheme'] ?? null) !== 'https' || strtolower($parts['host'] ?? '') !== 'graph.microsoft.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! str_starts_with(strtolower(rawurldecode($parts['path'] ?? '')), $expectedPath)) {
            throw ValidationException::withMessages(['mailbox' => __('Invalid Microsoft Graph continuation link.')]);
        }

        return $this->request()->get($url)->throw();
    }

    public function test(): string
    {
        $this->get($this->baseUrl().'/mailFolders/inbox/messages?$top=1&$select=id');

        return __('The invoice mailbox is reachable with read permissions.');
    }

    public function synchronize(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        return Cache::lock('invoice-mail-sync:'.$this->mailboxKey(), 600)->get(function (): int {
            $key = $this->mailboxKey();
            $cursor = DB::table('invoice_mailbox_cursors')->where('mailbox_key', $key)->first();
            $start = config('invoices.mail.start_on');
            $url = $cursor?->cursor ? Crypt::decryptString($cursor->cursor) : $this->baseUrl().'/mailFolders/inbox/messages/delta?'.http_build_query([
                '$select' => 'id,subject,from,receivedDateTime,hasAttachments,internetMessageId', '$top' => 25,
                '$filter' => 'receivedDateTime ge '.$start.'T00:00:00Z',
            ]);
            $imported = 0;
            for ($page = 0; $page < 20; $page++) {
                try {
                    $response = $this->get($url)->json();
                    foreach ($response['value'] ?? [] as $message) {
                        if (! isset($message['@removed']) && is_string($message['id'] ?? null)) {
                            $imported += $this->importMessage($message);
                        }
                    }
                    $next = $response['@odata.nextLink'] ?? $response['@odata.deltaLink'] ?? null;
                    if (! is_string($next)) {
                        throw ValidationException::withMessages(['mailbox' => __('Microsoft returned no continuation state.')]);
                    }
                    DB::table('invoice_mailbox_cursors')->updateOrInsert(['mailbox_key' => $key], [
                        'cursor' => Crypt::encryptString($next), 'synced_at' => now(), 'error' => null, 'updated_at' => now(), 'created_at' => $cursor?->created_at ?? now(),
                    ]);
                    if (! isset($response['@odata.nextLink'])) {
                        break;
                    }
                    $url = $next;
                } catch (\Throwable $exception) {
                    DB::table('invoice_mailbox_cursors')->updateOrInsert(['mailbox_key' => $key], [
                        ...($exception instanceof RequestException && $exception->response->status() === 410 ? ['cursor' => null] : []),
                        'error' => __('Mailbox retrieval failed. Check the connection and permissions.'), 'updated_at' => now(), 'created_at' => $cursor?->created_at ?? now(),
                    ]);
                    throw $exception;
                }
            }

            return $imported;
        }) ?? 0;
    }

    /** @param array<string,mixed> $message */
    private function importMessage(array $message): int
    {
        $base = $this->baseUrl().'/messages/'.rawurlencode($message['id']);
        $url = $base.'/attachments?$select=id,name,contentType,size,isInline';
        $emailPath = 'messages/'.$this->mailboxKey().'/'.hash('sha256', $message['id']).'.eml';
        $hasOriginal = Storage::disk('invoice-inbox')->exists($emailPath);
        $mailKey = hash('sha256', json_encode([config('invoices.mail.tenant_id'), mb_strtolower(config('invoices.mail.mailbox')), $message['id']]));
        $files = [];
        $temporaryPaths = [];
        $totalBytes = 0;
        try {
            if (! $hasOriginal) {
                $original = $this->get($base.'/$value')->body();
                if (strlen($original) > 50 * 1024 * 1024) {
                    throw ValidationException::withMessages(['mailbox' => __('The original message exceeds the import limit.')]);
                }
                Storage::disk('invoice-inbox')->put($emailPath, $original);
                unset($original);
                $hasOriginal = true;
            }
            do {
                $response = $this->get($url)->json();
                foreach ($response['value'] ?? [] as $attachment) {
                    if (($attachment['@odata.type'] ?? null) !== '#microsoft.graph.fileAttachment' || ($attachment['isInline'] ?? false)
                    ) {
                        continue;
                    }
                    if (($attachment['size'] ?? PHP_INT_MAX) > config('invoices.max_kb') * 1024 || count($files) >= 20) {
                        throw ValidationException::withMessages(['mailbox' => __('The e-mail exceeds the import limit of 20 attachments or 10 MB per file.')]);
                    }
                    $file = $this->get($base.'/attachments/'.rawurlencode($attachment['id']))->json();
                    $bytes = base64_decode($file['contentBytes'] ?? '', true);
                    if ($bytes === false || $bytes === '' || strlen($bytes) > config('invoices.max_kb') * 1024) {
                        throw ValidationException::withMessages(['mailbox' => __('Attachment could not be read completely.')]);
                    }
                    $totalBytes += strlen($bytes);
                    if ($totalBytes > 50 * 1024 * 1024) {
                        throw ValidationException::withMessages(['mailbox' => __('The e-mail attachments exceed 50 MB in total.')]);
                    }
                    $temporary = tempnam(sys_get_temp_dir(), 'invoice-mail-');
                    $temporaryPaths[] = $temporary;
                    file_put_contents($temporary, $bytes);
                    $files[] = ['file' => new UploadedFile($temporary, $attachment['name'], null, null, true), 'key' => hash('sha256', $mailKey.$attachment['id'])];
                }
                $url = $response['@odata.nextLink'] ?? null;
            } while (is_string($url));
            $item = app(InvoiceMailIntake::class)->receive($files, [
                'mail_key' => $mailKey,
                'source' => 'mailbox', 'sender' => mb_substr($message['from']['emailAddress']['address'] ?? '', 0, 255),
                'subject' => mb_substr($message['subject'] ?? '', 0, 255), 'message_id' => mb_substr($message['internetMessageId'] ?? $message['id'], 0, 1000),
                'email_path' => $emailPath, 'received_at' => $message['receivedDateTime'] ?? now(),
            ]);

            return (int) $item->wasRecentlyCreated;
        } finally {
            foreach ($temporaryPaths as $temporary) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }
}
