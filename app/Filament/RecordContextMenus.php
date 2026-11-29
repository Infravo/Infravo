<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Tables\Table;
use Leek\FilamentRightClick\Macros\RegisterMacros;
use Leek\FilamentRightClick\Menu\ContextMenuItem;

class RecordContextMenus
{
    public static function register(): void
    {
        FilamentAsset::register([
            Js::make('record-context-menu', resource_path('js/filament/record-context-menu.js')),
        ], 'infravo');

        ActionGroup::configureUsing(function (ActionGroup $group): void {
            $group
                ->hiddenLabel(fn (ActionGroup $group): bool => static::isRecordGroup($group))
                ->tooltip(fn (ActionGroup $group): mixed => static::isRecordGroup($group) ? $group->getLabel() : null);
        });

        Action::configureUsing(function (Action $action): void {
            $action->extraAttributes(fn (Action $action): array => static::actionAttributes($action), merge: true);
        });

        Table::configureUsing(function (Table $table): void {
            $table->extraAttributes(fn (Table $table): array => static::tableAttributes($table), merge: true);
        });
    }

    private static function isEnabled(): bool
    {
        return Filament::getCurrentPanel()?->hasPlugin('filament-right-click') ?? false;
    }

    private static function isRecordGroup(ActionGroup $group): bool
    {
        return static::isEnabled() && $group->getTable() !== null && $group->getRecord() !== null;
    }

    /** @return array<string, mixed> */
    private static function tableAttributes(Table $table): array
    {
        if (! static::isEnabled() || $table->getFlatRecordActions() === []) {
            return [];
        }

        return [
            'data-infravo-context-menu' => true,
            'data-filament-right-click-record-config' => RegisterMacros::encodeConfig([]),
            'data-filament-right-click-script-src' => FilamentAsset::getScriptSrc('filament-right-click', 'leek/filament-right-click'),
            'data-filament-right-click-style-href' => RegisterMacros::getStyleHref(),
            'x-init' => RegisterMacros::assetLoaderExpression(),
        ];
    }

    /** @return array<string, string> */
    private static function actionAttributes(Action $action): array
    {
        $table = $action->getTable();
        $record = $action->getRecord(withDefault: false);

        if (! static::isEnabled() || $action instanceof BulkAction || $table === null || $record === null
            || ! array_key_exists($action->getName(), $table->getFlatRecordActions())
            || $action->isHidden() || $action->isDisabled()) {
            return [];
        }

        return [
            'data-infravo-context-owner' => $table->getLivewire()->getId().'|'.$table->getRecordKey($record),
            'data-infravo-context-key' => $table->getLivewire()->getId().'|'.$table->getRecordKey($record).'|'.$action->getName(),
            'data-infravo-context-item' => RegisterMacros::encodeConfig([ContextMenuItem::for($action)]),
        ];
    }
}
