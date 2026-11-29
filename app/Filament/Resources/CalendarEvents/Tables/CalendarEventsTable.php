<?php

namespace App\Filament\Resources\CalendarEvents\Tables;

use App\Locales;
use App\Models\CalendarEvent;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class CalendarEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table->defaultSort('starts_on', 'desc')->columns([
            TextColumn::make('starts_on')->label(__('Period'))->sortable()->state(fn (CalendarEvent $record): string => $record->period()),
            TextColumn::make('title')->label(__('Title'))->searchable()->weight('medium'),
            TextColumn::make('category')->label(__('Category'))->badge()->formatStateUsing(fn (string $state): string => __(CalendarEvent::CATEGORIES[$state] ?? $state)),
            TextColumn::make('location')->label(__('Place'))->searchable()->placeholder('—'),
            TextColumn::make('asset.name')->label(__('Device'))->placeholder('—'),
        ])->filters([SelectFilter::make('category')->label(__('Category'))->options(Locales::labels(CalendarEvent::CATEGORIES))])
            ->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])->iconButton()])
            ->emptyStateHeading(__('No events yet'))->emptyStateDescription(__('Enter maintenance windows, audits or trainings in the calendar.'));
    }
}
