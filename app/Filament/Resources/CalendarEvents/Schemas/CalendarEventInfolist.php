<?php

namespace App\Filament\Resources\CalendarEvents\Schemas;

use App\Filament\DetailLayout;
use App\Filament\Resources\Assets\AssetResource;
use App\Models\CalendarEvent;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CalendarEventInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Event'))->icon('heroicon-o-calendar')->schema([
                TextEntry::make('title')->label(__('Title'))->columnSpanFull(),
                TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpanFull(),
            ])->columns(2),
        ], aside: [DetailLayout::keyValues(__('Details'), 'heroicon-o-clock', [
            TextEntry::make('category')->label(__('Category'))->formatStateUsing(fn (string $state): string => __(CalendarEvent::CATEGORIES[$state] ?? $state))->badge(),
            TextEntry::make('when')->label(__('Period'))->state(fn (CalendarEvent $record): string => $record->period()),
            TextEntry::make('location')->label(__('Place'))->placeholder('—'),
            TextEntry::make('asset.name')->label(__('Device'))->placeholder('—')
                ->url(fn (CalendarEvent $record): ?string => $record->asset !== null && AssetResource::canView($record->asset) ? AssetResource::getUrl('view', ['record' => $record->asset]) : null),
            TextEntry::make('createdBy.name')->label(__('Added by'))->placeholder('—'),
        ])]);
    }
}
