<?php

namespace App\Notifications;

use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Locales;
use App\Mail\MailTemplates;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareProduct;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

class SoftwareAdvisoryNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<array{software:string, reference:string, title:string, classification:?string, cves:list<string>, exploited?:bool, epss?:?float}> $matches */
    public function __construct(public array $matches)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        app(PermissionRegistrar::class)->clearPermissionsCollection();
        $recipient = $notifiable instanceof User ? $notifiable->fresh() : null;

        return $recipient instanceof User && Gate::forUser($recipient)->allows('viewAny', SoftwareProduct::class);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return self::mail($this->matches, SoftwareAdvisoryMatchResource::getUrl('index', panel: 'infravo'));
    }

    /** @param list<array{software:string, reference:string, title:string, classification:?string, cves:list<string>, exploited?:bool, epss?:?float}> $matches */
    public static function mail(array $matches, string $url): MailMessage
    {
        $items = array_map(function (array $match): array {
            $flags = array_filter([
                ($match['exploited'] ?? false) ? __('ACTIVELY EXPLOITED (CISA KEV)') : null,
                ($match['epss'] ?? null) !== null ? __('Exploit probability :percent%', ['percent' => Locales::number($match['epss'] * 100, 1)]) : null,
            ]);

            return ['title' => $match['software'], 'badge' => implode(' · ', array_filter([$match['classification'] ? __(SecurityAdvisory::CLASSIFICATIONS[$match['classification']] ?? $match['classification']) : null, ...$flags])),
                'meta' => $match['reference'].': '.$match['title'], 'text' => $match['cves'] === [] ? null : implode(', ', $match['cves']),
                'color' => ($match['exploited'] ?? false) || $match['classification'] === 'kritisch' ? '#b91c1c' : ($match['classification'] === 'hoch' ? '#d97706' : '#71717a')];
        }, $matches);

        return MailTemplates::compose('software_advisory', ['count' => (string) count($matches)], $url, [['type' => 'items', 'items' => $items]],
            heading: count($matches) === 1 ? __('New security advisory') : __('New security advisories'), eyebrow: __('Vulnerabilities'));
    }

    public static function sampleMail(string $key): MailMessage
    {
        return self::mail([
            ['software' => 'Google Chrome', 'reference' => 'WID-SEC-2026-4301', 'title' => __('Multiple vulnerabilities allow code execution'), 'classification' => 'kritisch', 'cves' => ['CVE-2026-120001', 'CVE-2026-120002'], 'exploited' => true, 'epss' => 0.9421],
            ['software' => 'ProFTPD', 'reference' => 'WID-SEC-2026-4259', 'title' => __('Multiple vulnerabilities allow file manipulation'), 'classification' => 'hoch', 'cves' => ['CVE-2026-119147'], 'exploited' => false, 'epss' => 0.1],
        ], url('/'));
    }
}
