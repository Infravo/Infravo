<?php

namespace App\Filament\Resources\AuditLogs;

use App\Filament\DetailLayout;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogs\Pages\ViewAuditLog;
use App\Locales;
use App\Models\AuditLog;
use App\Services\Audit\AuditTrail;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AuditLogResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = AuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $recordTitleAttribute = 'description';

    private const array SEVERITY_COLORS = ['info' => 'gray', 'notice' => 'info', 'warning' => 'warning', 'critical' => 'danger'];

    private const array SEVERITY_LABELS = ['info' => 'Information', 'notice' => 'Notice', 'warning' => 'Warning', 'critical' => 'Critical'];

    public static function getPluralModelLabel(): string
    {
        return __('Audit log');
    }

    public static function getModelLabel(): string
    {
        return __('Audit entry');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function time(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC')->timezone('Europe/Berlin');
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Log event'))->icon('heroicon-o-document-text')->schema([
                TextEntry::make('description')->label(__('Description')),
                TextEntry::make('event')->label(__('Log event'))->fontFamily(FontFamily::Mono),
                TextEntry::make('details')->label(__('Details'))->state(fn (AuditLog $record): ?string => $record->properties === null ? null : json_encode($record->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
                    ->fontFamily(FontFamily::Mono)->extraAttributes(['class' => 'whitespace-pre-wrap break-all'])->placeholder('—'),
            ]),
            Section::make(__('Integrity'))->icon('heroicon-o-lock-closed')->description(__('Every entry contains an HMAC over its content and the hash of its predecessor. If an entry is changed or removed, the chain breaks.'))->schema([
                TextEntry::make('hash')->label(__('Hash'))->fontFamily(FontFamily::Mono)->copyable()->extraAttributes(['class' => 'break-all']),
                TextEntry::make('prev_hash')->label(__('Hash of the predecessor'))->fontFamily(FontFamily::Mono)->extraAttributes(['class' => 'break-all']),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Entry details'), 'heroicon-o-information-circle', [
                TextEntry::make('seq')->label(__('Number')),
                TextEntry::make('occurred_at')->label(__('Time'))->state(fn (AuditLog $record): string => self::time($record->occurred_at)->format(Locales::dateTimeSecondsFormat())),
                TextEntry::make('category')->label(__('Area'))->formatStateUsing(fn (string $state): string => __(AuditTrail::CATEGORIES[$state] ?? $state)),
                TextEntry::make('severity')->label(__('Severity'))->badge()->formatStateUsing(fn (string $state): string => __(self::SEVERITY_LABELS[$state] ?? $state))->color(fn (string $state): string => self::SEVERITY_COLORS[$state] ?? 'gray'),
                TextEntry::make('actor_name')->label(__('User'))->placeholder(__('System / unknown')),
                TextEntry::make('actor_email')->label(__('E-mail'))->placeholder('—'),
                TextEntry::make('ip_address')->label(__('IP address'))->placeholder('—'),
                TextEntry::make('user_agent')->label(__('Browser'))->placeholder('—'),
                TextEntry::make('subject_type')->label(__('Object'))->placeholder('—'),
                TextEntry::make('subject_label')->label(__('Label'))->placeholder('—'),
                TextEntry::make('subject_id')->label(__('Object ID'))->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('seq', 'desc')->paginated([25, 50, 100])->columns([
            TextColumn::make('seq')->label(__('Seq. no.'))->sortable()->toggleable(),
            TextColumn::make('occurred_at')->label(__('Time'))->sortable()->state(fn (AuditLog $record): string => self::time($record->occurred_at)->format(Locales::dateTimeSecondsFormat())),
            TextColumn::make('severity')->label(__('Severity'))->badge()->formatStateUsing(fn (string $state): string => __(self::SEVERITY_LABELS[$state] ?? $state))->color(fn (string $state): string => self::SEVERITY_COLORS[$state] ?? 'gray'),
            TextColumn::make('category')->label(__('Area'))->formatStateUsing(fn (string $state): string => __(AuditTrail::CATEGORIES[$state] ?? $state))->toggleable(),
            TextColumn::make('description')->label(__('Log event'))->searchable()->wrap()->description(fn (AuditLog $record): string => $record->event),
            TextColumn::make('actor_name')->label(__('User'))->searchable(['actor_name', 'actor_email'])->placeholder(__('System'))->toggleable(),
            TextColumn::make('ip_address')->label(__('IP address'))->searchable()->placeholder('—')->toggleable(),
            TextColumn::make('subject_label')->label(__('Object'))->searchable()->placeholder('—')->description(fn (AuditLog $record): ?string => $record->subject_type)->toggleable(),
        ])->filters([
            SelectFilter::make('category')->label(__('Area'))->options(Locales::labels(AuditTrail::CATEGORIES)),
            SelectFilter::make('severity')->label(__('Severity'))->options(Locales::labels(self::SEVERITY_LABELS)),
            Filter::make('period')->label(__('Period'))->schema([
                DatePicker::make('from')->label(__('From'))->native(false),
                DatePicker::make('until')->label(__('Until'))->native(false),
            ])->columns(2)->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['from'] ?? null, fn (Builder $query, string $from) => $query->where('occurred_at', '>=', CarbonImmutable::parse($from, 'Europe/Berlin')->startOfDay()->utc()->format('Y-m-d H:i:s.u')))
                ->when($data['until'] ?? null, fn (Builder $query, string $until) => $query->where('occurred_at', '<=', CarbonImmutable::parse($until, 'Europe/Berlin')->endOfDay()->utc()->format('Y-m-d H:i:s.u')))),
            SelectFilter::make('event')->label(__('Log event'))->searchable()->options(fn (): array => AuditLog::query()->distinct()->orderBy('event')->pluck('event', 'event')->all()),
        ])->recordActions([ViewAction::make()])->recordUrl(fn (AuditLog $record): string => static::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('No entries yet'));
    }

    public static function getPages(): array
    {
        return ['index' => ListAuditLogs::route('/'), 'view' => ViewAuditLog::route('/{record}')];
    }
}
