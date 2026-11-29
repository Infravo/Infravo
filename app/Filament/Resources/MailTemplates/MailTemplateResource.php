<?php

namespace App\Filament\Resources\MailTemplates;

use App\Filament\FormLayout;
use App\Filament\Resources\MailTemplates\Pages\EditMailTemplate;
use App\Filament\Resources\MailTemplates\Pages\ListMailTemplates;
use App\Locales;
use App\Mail\MailTemplates;
use App\Models\MailTemplate;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MailTemplateResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = MailTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    public static function getModelLabel(): string
    {
        return __('E-mail template');
    }

    public static function getPluralModelLabel(): string
    {
        return __('E-mail templates');
    }

    public static function getEloquentQuery(): Builder
    {
        MailTemplates::ensureRows();

        return parent::getEloquentQuery()->whereIn('key', MailTemplates::keys());
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Texts'))->description(fn (?MailTemplate $record): string => $record === null ? '' : __(MailTemplates::definitions()[$record->key]['description']))->schema([
                TextInput::make('subject')->label(__('Subject'))->required()->maxLength(255)->live(debounce: 600),
                TextInput::make('greeting')->label(__('Greeting'))->required()->maxLength(255)->live(debounce: 600),
                Textarea::make('intro')->label(__('Introduction'))->rows(3)->maxLength(2000)->live(debounce: 600)->columnSpanFull()
                    ->helperText(__('Appears before the content. Separate paragraphs with a blank line. Leave empty for no text.')),
                Textarea::make('outro')->label(__('Closing text'))->rows(3)->maxLength(2000)->live(debounce: 600)->columnSpanFull()
                    ->helperText(__('Appears after the button. The signature is appended automatically.')),
                TextInput::make('button_label')->label(__('Button label'))->required()->maxLength(80)->live(debounce: 600),
            ])->columns(2)->columnSpanFull(),
            FormLayout::section(__('Placeholders'))->description(__('These placeholders can be used in the subject, greeting and texts, e.g. {{ ticket }}.'))->schema([
                View::make('filament.components.mail-placeholders')->columnSpanFull()->viewData(fn (?MailTemplate $record): array => [
                    'variables' => Locales::labels([...($record === null ? [] : MailTemplates::definitions()[$record->key]['variables']), ...MailTemplates::GLOBAL_VARIABLES]),
                ]),
            ])->collapsed()->columnSpanFull(),
            FormLayout::section(__('Preview'))->schema([
                View::make('filament.components.mail-preview')->columnSpanFull()->viewData(fn (?MailTemplate $record, Get $get): array => [
                    'html' => $record === null ? '' : MailTemplates::previewHtml($record->key, [
                        'subject' => $get('subject'), 'greeting' => $get('greeting'), 'intro' => $get('intro'), 'outro' => $get('outro'), 'button_label' => $get('button_label'),
                    ], locale: $record->locale),
                ]),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('key')->label(__('Notification'))->formatStateUsing(fn (string $state): string => __(MailTemplates::definitions()[$state]['label']))
                ->description(fn (MailTemplate $record): string => __(MailTemplates::definitions()[$record->key]['description'])),
            TextColumn::make('locale')->label(__('Language'))->formatStateUsing(fn (string $state): string => Locales::SUPPORTED[$state] ?? $state)->badge()->color('gray'),
            TextColumn::make('customized')->label(__('Texts'))->badge()->state(fn (MailTemplate $record): string => collect(MailTemplate::FIELDS)->contains(fn (string $field): bool => $record->{$field} !== null) ? __('Customized') : __('Default'))
                ->color(fn (string $state): string => $state === __('Customized') ? 'primary' : 'gray'),
            TextColumn::make('updated_at')->label(__('Changed'))->dateTime(timezone: 'Europe/Berlin')->placeholder('—'),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderBy('locale')->orderBy('id'))
            ->filters([SelectFilter::make('locale')->label(__('Language'))->options(Locales::SUPPORTED)->default(Locales::current())])
            ->recordActions([EditAction::make()->label(__('Edit'))])->recordUrl(fn (MailTemplate $record): string => static::getUrl('edit', ['record' => $record]))
            ->paginated(false)->emptyStateHeading(__('No templates'));
    }

    public static function getPages(): array
    {
        return ['index' => ListMailTemplates::route('/'), 'edit' => EditMailTemplate::route('/{record}/edit')];
    }
}
