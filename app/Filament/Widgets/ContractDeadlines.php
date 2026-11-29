<?php

namespace App\Filament\Widgets;

use App\DomainAccess;
use App\Filament\Resources\Contracts\ContractResource;
use App\LocalDate;
use App\Locales;
use App\Models\Contract;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use LaBoiteACode\FilamentDashboardWidgets\Data\RecentItem;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\RecentItemsWidget;

class ContractDeadlines extends RecentItemsWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 9;

    protected string $view = 'filament.widgets.contract-deadlines';

    public function getColumnSpan(): int|string|array
    {
        return OperationsChart::secondaryColumnSpan();
    }

    public function getHeading(): ?string
    {
        return __('Notice periods');
    }

    public function getHeadingDescription(): ?string
    {
        return __('Overdue or due in the next 90 days · earliest five.');
    }

    public function getEmptyStateHeading(): string
    {
        return __('No open notice periods');
    }

    public function getEmptyStateDescription(): ?string
    {
        return __('No notice period of an active contract is overdue or due within 90 days.');
    }

    protected ?string $emptyStateIcon = 'heroicon-o-calendar-days';

    public static function canView(): bool
    {
        return DomainAccess::canRead(Contract::class);
    }

    protected function getLimit(): int
    {
        return 5;
    }

    protected function getItems(): array
    {
        abort_unless(static::canView(), 403);

        return Contract::query()->where('status', 'active')
            ->where('notice_due_on', '<=', LocalDate::today()->addDays(90)->toDateString())
            ->orderBy('notice_due_on')->orderBy('id')->limit($this->getLimit())->get()
            ->map(function (Contract $contract): RecentItem {
                $due = CarbonImmutable::parse($contract->notice_due_on);
                $overdue = $due->lessThan(LocalDate::today());

                return RecentItem::make($contract->name, $contract->provider)
                    ->meta(__('Cancel by :date', ['date' => Locales::date($due)]))
                    ->badge($overdue ? __('Past due') : ($due->isToday() ? __('Due today') : __('Due')))
                    ->badgeColor($overdue ? 'danger' : 'warning')
                    ->url(ContractResource::getUrl('view', ['record' => $contract]));
            })->all();
    }

    protected function getViewAllUrl(): string
    {
        abort_unless(static::canView(), 403);

        return ContractResource::getUrl();
    }

    public function viewAllAction(): Action
    {
        return parent::viewAllAction()->label(__('All contracts'));
    }
}
