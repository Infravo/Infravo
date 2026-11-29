<?php

namespace App\Services\Calendar;

use App\DocumentAccess;
use App\DomainAccess;
use App\Eur;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\DirectoryUsers\DirectoryUserResource;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Vulnerabilities\VulnerabilityResource;
use App\LocalDate;
use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\DirectoryUser;
use App\Models\DocumentApproval;
use App\Models\ProcurementRequest;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Task;
use App\Models\User;
use App\Models\Vulnerability;
use App\ProcurementAccess;
use App\ProcurementStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Collects events and deadlines from all areas for a period. Each source is only read if the user may see
 * the area; completed, cancelled or retired records do not appear.
 */
final class CalendarSources
{
    public const array SOURCES = [
        'events' => ['label' => 'Own events', 'tone' => 'violet'],
        'tasks' => ['label' => 'Tasks', 'tone' => 'blue'],
        'contracts' => ['label' => 'Contracts', 'tone' => 'amber'],
        'assets' => ['label' => 'Warranty & support', 'tone' => 'cyan'],
        'software' => ['label' => 'Licenses & vulnerabilities', 'tone' => 'rose'],
        'documents' => ['label' => 'Invoices & quotes', 'tone' => 'green'],
        'procurement' => ['label' => 'Procurement', 'tone' => 'teal'],
        'expenses' => ['label' => 'Expected expenses', 'tone' => 'lime'],
        'directory' => ['label' => 'AD accounts', 'tone' => 'slate'],
    ];

    private const string PANEL = 'infravo';

    /** @return list<string> Sources the user may read */
    public static function available(User $user): array
    {
        return array_values(array_filter(array_keys(self::SOURCES), fn (string $source): bool => self::canRead($user, $source)));
    }

    public static function canRead(User $user, string $source): bool
    {
        $gate = Gate::forUser($user);

        return match ($source) {
            'events' => DomainAccess::canRead(CalendarEvent::class, $user),
            'tasks' => DomainAccess::canRead(Task::class, $user),
            'contracts' => DomainAccess::canRead(Contract::class, $user),
            'assets' => DomainAccess::canRead(Asset::class, $user),
            'software' => DomainAccess::canRead(SoftwareProduct::class, $user),
            'documents' => $gate->allows('viewAny', DocumentApproval::class),
            'procurement' => $gate->allows('viewAny', ProcurementRequest::class),
            'expenses' => DomainAccess::canRead(BudgetExpense::class, $user),
            'directory' => $gate->allows('viewAny', DirectoryUser::class),
            default => false,
        };
    }

    /**
     * @param  list<string>|null  $sources  null for all readable sources
     * @return list<CalendarEntry> sorted by date, time and title
     */
    public static function between(User $user, CarbonImmutable $from, CarbonImmutable $to, ?array $sources = null): array
    {
        $today = LocalDate::today()->toDateString();
        $entries = [];
        foreach (self::available($user) as $source) {
            if ($sources !== null && ! in_array($source, $sources, true)) {
                continue;
            }
            foreach (self::$source($user, $from->toDateString(), $to->toDateString(), $today) as $entry) {
                $entries[] = $entry;
            }
        }
        usort($entries, fn (CalendarEntry $first, CalendarEntry $second): int => [$first->date, $first->startTime ?? '', $first->title, $first->key]
            <=> [$second->date, $second->startTime ?? '', $second->title, $second->key]);

        return $entries;
    }

    /** @return iterable<CalendarEntry> */
    private static function events(User $user, string $from, string $to, string $today): iterable
    {
        $query = CalendarEvent::query()->overlapping(CarbonImmutable::parse($from), CarbonImmutable::parse($to))->with('asset:id,name');
        foreach ($query->get() as $event) {
            yield new CalendarEntry('event-'.$event->id, 'events', __(CalendarEvent::CATEGORIES[$event->category] ?? 'Event'), $event->title,
                $event->location ?? $event->asset?->name, $event->starts_on->toDateString(), $event->ends_on?->toDateString(),
                CalendarEvent::time($event->starts_time), CalendarEvent::time($event->ends_time),
                self::url(CalendarEventResource::class, $event->id), eventId: $event->id);
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function tasks(User $user, string $from, string $to, string $today): iterable
    {
        $query = Task::query()->where('status', '!=', 'done')->whereBetween('due_on', [$from, $to])->with('assignee:id,name');
        foreach ($query->get() as $task) {
            $date = $task->due_on->toDateString();
            yield new CalendarEntry('task-'.$task->id, 'tasks', __('Task due'), $task->title, $task->assignee?->name ?? __(Task::STATUSES[$task->status]),
                $date, url: self::url(TaskResource::class, $task->id), overdue: $date < $today);
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function contracts(User $user, string $from, string $to, string $today): iterable
    {
        foreach (Contract::query()->where('status', 'active')->whereBetween('notice_due_on', [$from, $to])->get() as $contract) {
            $date = self::date($contract->notice_due_on);
            yield new CalendarEntry('contract-notice-'.$contract->id, 'contracts', __('Notice period'), $contract->name, $contract->provider,
                $date, url: self::url(ContractResource::class, $contract->id), overdue: $date < $today);
        }
        foreach (Contract::query()->whereIn('status', ['active', 'cancelled'])->whereBetween('ends_on', [$from, $to])->get() as $contract) {
            yield new CalendarEntry('contract-end-'.$contract->id, 'contracts', $contract->status === 'cancelled' ? __('Contract ends (terminated)') : __('Contract end'),
                $contract->name, $contract->provider, self::date($contract->ends_on), url: self::url(ContractResource::class, $contract->id));
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function assets(User $user, string $from, string $to, string $today): iterable
    {
        foreach (['warranty_until' => __('Warranty ends'), 'support_until' => __('Support ends')] as $column => $kind) {
            foreach (Asset::query()->where('status', '!=', 'retired')->whereBetween($column, [$from, $to])->get() as $asset) {
                yield new CalendarEntry('asset-'.$column.'-'.$asset->id, 'assets', $kind, $asset->name, $asset->asset_tag,
                    self::date($asset->{$column}), url: self::url(AssetResource::class, $asset->id));
            }
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function software(User $user, string $from, string $to, string $today): iterable
    {
        foreach (SoftwareLicense::query()->whereBetween('valid_until', [$from, $to])->with('product:id,name')->get() as $license) {
            yield new CalendarEntry('license-'.$license->id, 'software', __('License expires'), $license->product?->name ?? $license->name, $license->name,
                self::date($license->valid_until), url: self::url(SoftwareProductResource::class, $license->software_product_id));
        }
        $vulnerabilities = Vulnerability::query()->where('kev', true)->whereBetween('kev_due_on', [$from, $to])
            ->whereHas('matches', fn (Builder $match): Builder => $match->whereIn('status', ['open', 'affected']))->get();
        foreach ($vulnerabilities as $vulnerability) {
            $date = self::date($vulnerability->kev_due_on);
            yield new CalendarEntry('kev-'.$vulnerability->id, 'software', __('KEV deadline (CISA)'), $vulnerability->cve_id, $vulnerability->kev_name,
                $date, url: self::url(VulnerabilityResource::class, $vulnerability->id), overdue: $date < $today);
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function documents(User $user, string $from, string $to, string $today): iterable
    {
        $kinds = [
            'payment_due_on' => [__('Payment due date'), ['invoice']],
            'discount_due_on' => [__('Discount deadline'), ['invoice']],
            'review_due_on' => [__('Review by'), ['offer', 'invoice', 'credit_note']],
            'valid_until' => [__('Quote valid until'), ['offer']],
        ];
        foreach ($kinds as $column => [$kind, $types]) {
            $query = DocumentAccess::query(DocumentApproval::query(), $user)->whereIn('type', $types)
                ->whereNotIn('status', ['completed', 'cancelled', 'rejected', 'expired'])->whereBetween($column, [$from, $to]);
            if ($column === 'review_due_on') {
                $query->whereIn('status', ['draft', 'awaiting_approval', 'changes_requested']);
            }
            foreach ($query->get() as $document) {
                $date = self::date($document->{$column});
                yield new CalendarEntry('document-'.$column.'-'.$document->id, 'documents', $kind, $document->title, $document->supplier_name,
                    $date, url: self::url(DocumentApprovalResource::class, $document->id), overdue: $date < $today);
            }
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function procurement(User $user, string $from, string $to, string $today): iterable
    {
        $closed = [ProcurementStatus::Completed, ProcurementStatus::Received, ProcurementStatus::Cancelled, ProcurementStatus::Rejected];
        $query = ProcurementAccess::query(ProcurementRequest::query(), $user)->whereNotIn('status', array_map(fn (ProcurementStatus $status): string => $status->value, $closed))
            ->whereBetween('required_date', [$from, $to]);
        foreach ($query->get() as $request) {
            if (Gate::forUser($user)->allows('view', $request)) {
                $date = self::date($request->required_date);
                yield new CalendarEntry('procurement-'.$request->id, 'procurement', __('Required by'), $request->title, $request->status->getLabel(),
                    $date, url: self::url(ProcurementRequestResource::class, $request->id), overdue: $date < $today);
            }
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function expenses(User $user, string $from, string $to, string $today): iterable
    {
        $query = BudgetExpense::query()->where('status', 'expected')->whereNull('paid_on')->whereBetween('due_on', [$from, $to]);
        foreach ($query->get() as $expense) {
            $date = self::date($expense->due_on);
            yield new CalendarEntry('expense-'.$expense->id, 'expenses', __('Expense expected'), $expense->name,
                Eur::format($expense->amount_cents), $date, url: self::url(BudgetExpenseResource::class, $expense->id));
        }
    }

    /** @return iterable<CalendarEntry> */
    private static function directory(User $user, string $from, string $to, string $today): iterable
    {
        $timezone = LocalDate::timezone();
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();
        $query = DirectoryUser::query()->where('is_present', true)->where('account_enabled', true)->whereBetween('account_expires_at', [$start, $end]);
        foreach ($query->get() as $account) {
            yield new CalendarEntry('directory-'.$account->id, 'directory', __('AD account expires'), $account->display_name, $account->department,
                $account->account_expires_at->setTimezone($timezone)->toDateString(), url: self::url(DirectoryUserResource::class, $account->id));
        }
    }

    private static function date(CarbonInterface|string $date): string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : substr($date, 0, 10);
    }

    /** @param class-string<\Filament\Resources\Resource> $resource */
    private static function url(string $resource, int $id): string
    {
        return $resource::getUrl('view', ['record' => $id], panel: self::PANEL);
    }
}
