<?php

namespace App\Filament\Resources\Contracts\Pages;

use App\Filament\Imports\ContractImporter;
use App\Filament\InteractsWithDeadlineTimeline;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\TableExport;
use App\Models\Contract;
use App\TimelineWindow;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;
use RomanSulzhyk\FilamentImport\Actions\ExcelImportAction;

class ListContracts extends ListRecords
{
    use HasPageHeader, InteractsWithDeadlineTimeline;

    protected static string $resource = ContractResource::class;

    public function content(Schema $schema): Schema
    {
        $schema = parent::content($schema);

        return $schema->components([
            View::make('filament.components.deadline-timeline')->viewData(fn (): array => ['timeline' => $this->getDeadlineTimeline()]),
            ...$schema->getComponents(),
        ]);
    }

    protected function timelineConfig(): array
    {
        return ['preference' => 'contract_timeline_zoom', 'title' => __('Contract deadlines'), 'singular' => __('deadline'), 'plural' => __('deadlines'),
            'legend' => ['contract_end' => __('Contract end'), 'notice_due' => __('Notice period')]];
    }

    private function timelineQuery(TimelineWindow $window): Builder
    {
        $range = [$window->start->toDateString(), $window->end->toDateString()];

        return (clone $this->getFilteredTableQuery())->setEagerLoads([])->select('contracts.*')
            ->where(fn (Builder $query): Builder => $query->whereBetween('ends_on', $range)
                ->orWhere(fn (Builder $notice): Builder => $notice->where('notice_months', '>', 0)->whereBetween('notice_due_on', $range)));
    }

    protected function timelineEvents(TimelineWindow $window): array
    {
        $events = [];
        foreach ($this->timelineQuery($window)->get() as $contract) {
            if (! Gate::allows('view', $contract)) {
                continue;
            }
            foreach (['contract_end' => $contract->ends_on, 'notice_due' => $contract->notice_months > 0 ? $contract->notice_due_on : null] as $kind => $date) {
                if ($date === null || ! $window->contains($date)) {
                    continue;
                }
                $events[] = ['id' => $contract->id, 'key' => $contract->id.'-'.$kind,
                    'title' => $contract->name.' ('.$contract->contract_number.')', 'date' => $date, 'color' => $kind,
                    'detail' => $this->timelineConfig()['legend'][$kind].' · '.__(Contract::STATUSES[$contract->status])];
            }
        }

        return $events;
    }

    public function openTimelineRecord(int $contractId): void
    {
        $this->authorizeTimelineAccess();
        $contract = $this->timelineQuery($this->timelineWindow())->findOrFail($contractId);
        Gate::authorize('view', $contract);
        $this->redirect(ContractResource::getUrl(Gate::allows('update', $contract) ? 'edit' : 'view', ['record' => $contract]));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            TableExport::make('vertraege'),
            ExcelImportAction::make()->label(__('Import CSV / XLSX'))
                ->importer(ContractImporter::class)->authorize(fn () => Gate::allows('import', Contract::class)),
        ];
    }
}
