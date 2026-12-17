<?php

namespace App;

use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeadlineReminder;
use App\Models\SoftwareLicense;
use App\Models\User;
use App\Notifications\DeadlineReminderNotification;
use App\Services\Advisories\AdvisoryMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

final class DeadlineReminders
{
    /** Reminder stages in days before the deadline; 0 means due today or already passed. */
    public const array STAGES = [0, 7, 14, 30, 90];

    public const int OVERDUE_DAYS = 30;

    public const array KINDS = [
        'warranty' => ['label' => 'Warranty ends', 'model' => Asset::class, 'column' => 'warranty_until'],
        'support' => ['label' => 'Support ends', 'model' => Asset::class, 'column' => 'support_until'],
        'contract_notice' => ['label' => 'Notice period', 'model' => Contract::class, 'column' => 'notice_due_on'],
        'license' => ['label' => 'License expires', 'model' => SoftwareLicense::class, 'column' => 'valid_until'],
    ];

    public static function enabled(): bool
    {
        return (bool) app(ApplicationSettings::class)->values()['deadline_reminders_enabled'];
    }

    /** Sends one summary mail per newly reached stage to the IT role and returns the number of reported deadlines. */
    public static function run(?CarbonImmutable $today = null): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $today ??= LocalDate::today();
        $recipients = User::whereHas('roles', fn ($query) => $query->where('roles.name', AdvisoryMatcher::ALERT_ROLE)->where('roles.guard_name', 'web'))->get();
        if ($recipients->isEmpty()) {
            return 0;
        }
        $due = self::dueItems($today);
        if ($due === []) {
            return 0;
        }
        foreach ($recipients as $recipient) {
            $lines = array_values(array_filter($due, fn (array $item): bool => Gate::forUser($recipient)->allows('view', $item['record'])));
            if ($lines !== []) {
                $recipient->notify(new DeadlineReminderNotification(array_map(fn (array $item): array => [
                    'kind' => __(self::KINDS[$item['kind']]['label']), 'name' => $item['record']->name, 'due_on' => $item['due_on'], 'days' => $item['days'],
                    'url' => match (true) {
                        $item['record'] instanceof Contract => 'contract',
                        $item['record'] instanceof SoftwareLicense => 'license',
                        default => 'asset',
                    },
                    'id' => $item['record'] instanceof SoftwareLicense ? $item['record']->software_product_id : $item['record']->getKey(),
                ], $lines)));
            }
        }
        foreach ($due as $item) {
            $reminder = new DeadlineReminder;
            $reminder->forceFill(['subject_type' => $item['record']::class, 'subject_id' => $item['record']->getKey(), 'kind' => $item['kind'],
                'due_on' => $item['due_on'], 'stage' => $item['stage'], 'sent_at' => now()])->save();
        }

        return count($due);
    }

    /** @return list<array{record: Asset|Contract|SoftwareLicense, kind: string, due_on: string, days: int, stage: int}> */
    private static function dueItems(CarbonImmutable $today): array
    {
        $items = [];
        foreach (self::KINDS as $kind => $definition) {
            if (! Modules::enabled(Modules::of($definition['model']))) {
                continue;
            }
            $query = $definition['model']::query()->whereBetween($definition['column'], [$today->subDays(self::OVERDUE_DAYS)->toDateString(), $today->addDays(max(self::STAGES))->toDateString()]);
            $query = match ($definition['model']) {
                Contract::class => $query->where('status', 'active'),
                Asset::class => $query->where('status', '!=', 'retired'),
                default => $query,
            };
            foreach ($query->orderBy($definition['column'])->get() as $record) {
                $dueOn = CarbonImmutable::parse($record->{$definition['column']})->startOfDay();
                $days = (int) $today->diffInDays($dueOn, false);
                $stage = collect(self::STAGES)->first(fn (int $stage): bool => $stage >= $days) ?? 0;
                $sent = DeadlineReminder::where('subject_type', $record::class)->where('subject_id', $record->getKey())->where('kind', $kind)
                    ->whereDate('due_on', $dueOn->toDateString())->where('stage', $stage)->exists();
                if (! $sent) {
                    $items[] = ['record' => $record, 'kind' => $kind, 'due_on' => $dueOn->toDateString(), 'days' => $days, 'stage' => $stage];
                }
            }
        }

        return $items;
    }
}
