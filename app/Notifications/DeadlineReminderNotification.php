<?php

namespace App\Notifications;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Locales;
use App\Mail\MailTemplates;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\SoftwareProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

class DeadlineReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<array{kind:string, name:string, due_on:string, days:int, url:string, id:int}> $items */
    public function __construct(public array $items)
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

        return $recipient instanceof User && collect([Asset::class, Contract::class, SoftwareProduct::class])->contains(fn (string $model): bool => Gate::forUser($recipient)->allows('viewAny', $model));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return self::mail($this->items, Filament::getPanel('infravo')->getUrl() ?? url('/'));
    }

    /** @param list<array{kind:string, name:string, due_on:string, days:int, url:string, id:int}> $items */
    public static function mail(array $items, string $url): MailMessage
    {
        $rows = array_map(function (array $item): array {
            $when = match (true) {
                $item['days'] < 0 => trans_choice('{1} overdue by :count day|[2,*] overdue by :count days', abs($item['days']), ['count' => abs($item['days'])]),
                $item['days'] === 0 => __('today'),
                default => trans_choice('{1} in :count day|[2,*] in :count days', $item['days'], ['count' => $item['days']]),
            };

            return [
                'title' => $item['name'], 'badge' => __($item['kind']), 'meta' => __(':date (:when)', ['date' => Locales::date(CarbonImmutable::parse($item['due_on'])), 'when' => $when]),
                'url' => self::url($item), 'color' => $item['days'] < 0 ? '#b91c1c' : ($item['days'] <= 7 ? '#d97706' : '#2563eb'),
            ];
        }, $items);

        return MailTemplates::compose('deadline_reminder', ['count' => (string) count($items)], $url, [['type' => 'items', 'items' => $rows]],
            heading: count($items) === 1 ? __('A deadline is expiring') : __('Deadlines are expiring'), eyebrow: __('Deadlines'));
    }

    public static function sampleMail(string $key): MailMessage
    {
        return self::mail([
            ['kind' => 'Notice period', 'name' => __('Firewall maintenance contract'), 'due_on' => now()->addDays(14)->toDateString(), 'days' => 14, 'url' => 'contract', 'id' => 1],
            ['kind' => 'Warranty ends', 'name' => 'Notebook CLIENT-FIN-01', 'due_on' => now()->addDays(5)->toDateString(), 'days' => 5, 'url' => 'asset', 'id' => 1],
            ['kind' => 'License expires', 'name' => __('Annual license Example CAD'), 'due_on' => now()->subDays(2)->toDateString(), 'days' => -2, 'url' => 'license', 'id' => 1],
        ], url('/'));
    }

    /** @param array{url:string, id:int} $item */
    private static function url(array $item): string
    {
        return match ($item['url']) {
            'contract' => ContractResource::getUrl('view', ['record' => $item['id']], panel: 'infravo'),
            'license' => SoftwareProductResource::getUrl('view', ['record' => $item['id']], panel: 'infravo'),
            default => AssetResource::getUrl('view', ['record' => $item['id']], panel: 'infravo'),
        };
    }
}
