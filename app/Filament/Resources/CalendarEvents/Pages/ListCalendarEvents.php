<?php

namespace App\Filament\Resources\CalendarEvents\Pages;

use App\Filament\Pages\Calendar;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCalendarEvents extends ListRecords
{
    protected static string $resource = CalendarEventResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('calendar')->label(__('Go to calendar'))->icon('heroicon-o-calendar-days')->color('gray')->url(Calendar::getUrl()),
            CreateAction::make(),
        ];
    }
}
