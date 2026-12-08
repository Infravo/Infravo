<?php

namespace App\Filament;

use App\DomainAccess;
use App\Eur;
use App\Models\Supplier;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;

class OperationsForms
{
    public static function help(string $text): Action
    {
        return Action::make('fieldHelp')->icon('heroicon-o-question-mark-circle')->iconButton()->color('gray')
            ->label(fn (Action $action): string => $action->getSchemaComponent() instanceof Field
                ? __('Help: :field', ['field' => strip_tags((string) $action->getSchemaComponent()->getLabel())]) : __('Field help'))
            ->alpineClickHandler('void 0')
            ->extraAttributes([
                'class' => 'infravo-field-help',
                'x-tooltip' => '{ content: '.Js::from($text).', theme: $store.theme, allowHTML: false, trigger: '.Js::from('mouseenter focus click').' }',
            ]);
    }

    public static function date(string $name): DatePicker
    {
        return DatePicker::make($name)->native(false)->format('Y-m-d');
    }

    public static function users(string $name, string $label): Select
    {
        return Select::make($name)->label($label)->searchable()->preload()->allowHtml();
    }

    /**
     * Person picker options. Service accounts are left out, except the one already stored in the field ($current), so an
     * existing assignment keeps its label and still passes validation.
     *
     * @param  array<int|string,string>  $labels
     * @return array<int|string,string> HTML with avatar; names are escaped
     */
    public static function userOptions(array $labels, int|string|null $current = null): array
    {
        if ($labels === []) {
            return [];
        }
        $users = User::query()->with('avatar')->whereKey(array_keys($labels))
            ->where(fn (Builder $query): Builder => $query->people()->when(filled($current), fn (Builder $query): Builder => $query->orWhereKey($current)))
            ->get()->keyBy('id');
        $options = [];
        foreach ($labels as $id => $label) {
            if ($users->has($id)) {
                $options[$id] = '<span class="infravo-user-option"><img src="'.e(Filament::getUserAvatarUrl($users[$id])).'" alt="" class="infravo-user-avatar">'
                    .'<span>'.e($label).'</span></span>';
            }
        }

        return $options;
    }

    public static function money(string $name, string $label, bool $required = true): MoneyField
    {
        return MoneyField::make($name)->label($label)->required($required);
    }

    public static function moneyCents(mixed $state, string $field = 'amount_eur'): ?int
    {
        return is_int($state) ? $state : Eur::parse($state, $field);
    }

    public static function supplier(?string $nameField = null): Select
    {
        return Select::make('supplier_id')->label(__('Supplier'))->searchable()->preload()->live()
            ->options(fn (): array => DomainAccess::canRead(Supplier::class) ? Supplier::query()->orderBy('name')->pluck('name', 'id')->all() : [])
            ->visible(fn (): bool => DomainAccess::canRead(Supplier::class))
            ->dehydrated(fn (): bool => DomainAccess::canRead(Supplier::class))->validatedWhenNotDehydrated(false)
            ->afterStateUpdated(function (mixed $state, Set $set) use ($nameField): void {
                if ($nameField !== null && filled($state)) {
                    $supplier = Supplier::findOrFail($state);
                    Gate::authorize('view', $supplier);
                    $set($nameField, $supplier->name);
                }
            });
    }

    public static function related(string $name, string $label, string $relation, string $model, string $title = 'name'): Select
    {
        return Select::make($name)->label($label)->relationship($relation, $title)->searchable()->preload()
            ->visible(fn (): bool => DomainAccess::canRead($model))->dehydrated(fn (): bool => DomainAccess::canRead($model));
    }
}
