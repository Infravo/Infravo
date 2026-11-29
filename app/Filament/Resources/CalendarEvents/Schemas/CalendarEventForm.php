<?php

namespace App\Filament\Resources\CalendarEvents\Schemas;

use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Locales;
use App\Models\Asset;
use App\Models\CalendarEvent;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class CalendarEventForm
{
    public static function configure(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: self::sections());
    }

    /** Times are already local time; without a fixed time zone Filament would convert them like timestamps. */
    private static function time(string $name): TimePicker
    {
        return TimePicker::make($name)->seconds(false)->format('H:i')->timezone(config('app.timezone'));
    }

    /** @return list<Section> */
    public static function sections(): array
    {
        return [
            FormLayout::section(__('Event'))->icon('heroicon-o-calendar')->schema([
                TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->columnSpanFull(),
                Select::make('category')->label(__('Category'))->options(Locales::labels(CalendarEvent::CATEGORIES))->default('appointment')->required()->native(false),
                TextInput::make('location')->label(__('Place'))->maxLength(255),
                OperationsForms::date('starts_on')->label(__('Start'))->required()->live(),
                OperationsForms::date('ends_on')->label(__('End'))->helperText(__('Leave empty for single-day events.'))
                    ->minDate(fn (Get $get): ?string => $get('starts_on'))->afterOrEqual('starts_on'),
                self::time('starts_time')->label(__('From'))->helperText(__('Without a time, the event is all day.')),
                self::time('ends_time')->label(__('Until'))->requiredWith('starts_time')->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    $sameDay = blank($get('ends_on')) || $get('ends_on') === $get('starts_on');
                    if ($sameDay && filled($value) && filled($get('starts_time')) && substr((string) $value, 0, 5) <= substr((string) $get('starts_time'), 0, 5)) {
                        $fail(__('The end must be after the start.'));
                    }
                }),
                OperationsForms::related('asset_id', __('Device'), 'asset', Asset::class),
                Textarea::make('description')->label(__('Description'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
        ];
    }
}
