<?php

namespace App\Filament;

use Asmit\ResizedColumn\Models\TableSetting;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\ComponentHook;

/** Applies the resize plugin to every Filament table, including vendor pages and nested components. */
class ResizableTables extends ComponentHook
{
    public function skip(): bool
    {
        return ! $this->component instanceof HasTable;
    }

    private function isEnabled(): bool
    {
        return auth()->check() && (Filament::getCurrentPanel()?->hasPlugin('asmit-resized-column') ?? false);
    }

    protected function render(): void
    {
        if (! $this->isEnabled()) {
            return;
        }
        $widths = TableSetting::where('user_id', auth()->id())->where('resource', $this->tableKey())->value('styles') ?? [];
        foreach ($this->component->getTable()->getColumns() as $name => $column) {
            $width = $widths[$name]['width'] ?? null;
            $style = is_int($width) && $width >= 100 && $width <= 1000
                ? 'min-width: '.$width.'px; width: '.$width.'px; max-width: '.$width.'px;' : null;
            $column->extraHeaderAttributes([
                'data-column-name' => $name,
                'data-column-id' => str($name)->camel()->kebab()->toString(),
                ...($style === null ? [] : ['style' => $style]),
            ], merge: true);
            if ($style !== null) {
                $column->extraCellAttributes(['style' => $style], merge: true);
            }
        }
        foreach ($this->component->getTable()->getRecordActions() as $action) {
            if ($action instanceof ActionGroup) {
                $action->iconButton()->hiddenLabel()->color('gray');
            }
        }
    }

    /** @param list<mixed> $parameters */
    protected function call(string $method, array $parameters, Closure $returnEarly): void
    {
        if ($method !== 'updateColumnWidth' || ! $this->isEnabled()) {
            return;
        }
        $validator = Validator::make(['column' => $parameters[0] ?? null, 'width' => $parameters[1] ?? null, 'count' => count($parameters)], [
            'column' => ['required', 'string', Rule::in(array_keys($this->component->getTable()->getColumns()))],
            'width' => ['required', 'integer', 'between:100,1000'],
            'count' => ['integer', 'in:2'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $field => $messages) {
                $this->component->addError($field, $messages[0]);
            }
            $returnEarly();

            return;
        }
        $values = $validator->validated();
        DB::transaction(function () use ($values): void {
            $setting = TableSetting::firstOrCreate(['user_id' => auth()->id(), 'resource' => $this->tableKey()], ['styles' => []]);
            $setting = TableSetting::lockForUpdate()->findOrFail($setting->id);
            $styles = $setting->styles ?? [];
            $styles[$values['column']] = ['width' => (int) $values['width']];
            $setting->update(['styles' => $styles]);
        }, 3);
        $this->component->skipRender();
        $returnEarly();
    }

    private function tableKey(): string
    {
        return 'infravo-columns:'.hash('sha256', Filament::getCurrentPanel()->getId().'|'.$this->component::class);
    }
}
