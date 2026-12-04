<?php

namespace App\Filament\Pages;

use App\Api\ApiAccess;
use App\Locales;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Attributes\Locked;
use UnitEnum;

class ApiTokens extends Page implements HasTable
{
    use InteractsWithTable;

    /** Validity choices in days; 0 creates a token that never expires and stays valid until it is revoked. */
    public const array EXPIRY_DAYS = [30 => '30 days', 90 => '90 days', 180 => '180 days', 365 => '1 year', 0 => 'Never expires'];

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $slug = 'api-tokens';

    protected string $view = 'filament.pages.api-tokens';

    /** Plain text of the token just created; shown only once. */
    #[Locked]
    public ?string $plainToken = null;

    public function getTitle(): string|Htmlable
    {
        return __('API tokens');
    }

    public static function canAccess(): bool
    {
        return ApiAccess::userMayUse(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['apiEnabled' => ApiAccess::enabled(), 'apiUrl' => url('/api/v1'), 'mcpUrl' => url('/mcp')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createToken')->label(__('Create token'))->icon(Heroicon::OutlinedPlus)->modalHeading(__('New API token'))->modalSubmitActionLabel(__('Create'))
                ->visible(fn (): bool => ApiAccess::enabled())
                ->schema([
                    TextInput::make('name')->label(__('Name'))->placeholder(__('e.g. Claude Code on my laptop'))->required()->maxLength(80),
                    Select::make('expires_in_days')->label(__('Valid for'))->options(Locales::labels(self::EXPIRY_DAYS))->default(90)->required()->native(false)->selectablePlaceholder(false)->live()
                        ->helperText(fn (Get $get): ?string => (int) $get('expires_in_days') === 0 ? __('The token stays valid until you revoke it. Revoke it as soon as it is no longer needed.') : null),
                    CheckboxList::make('abilities')->label(__('Permissions'))->options(Locales::labels(ApiAccess::ABILITIES))->default(['read'])->required()
                        ->helperText(__('Your user\'s permissions always apply as well. "Read" is always included.')),
                ])
                ->action(fn (array $data) => $this->createToken($data)),
        ];
    }

    /** @param array{name:string, expires_in_days:int|string, abilities:list<string>} $data */
    private function createToken(array $data): void
    {
        $user = auth()->user()?->fresh();
        abort_unless($user instanceof User && ApiAccess::userMayUse($user) && ApiAccess::enabled(), 403);
        if ($user->tokens()->count() >= ApiAccess::MAX_TOKENS_PER_USER) {
            Notification::make()->title(__('Token limit reached'))->body(__('Each user can have at most :max tokens. Please revoke a token you no longer need first.', ['max' => ApiAccess::MAX_TOKENS_PER_USER]))->danger()->send();

            return;
        }
        $abilities = array_values(array_unique(['read', ...array_intersect($data['abilities'], array_keys(ApiAccess::ABILITIES))]));
        $days = array_key_exists((int) $data['expires_in_days'], self::EXPIRY_DAYS) ? (int) $data['expires_in_days'] : 90;
        $token = $user->createToken(trim($data['name']), $abilities, $days === 0 ? null : now()->addDays($days));
        $this->plainToken = $token->plainTextToken;
        AuditTrail::record('api_token.created', 'API token "'.trim($data['name']).'" created', [
            'category' => 'authentication', 'actor' => $user, 'subject' => $user, 'properties' => ['token' => trim($data['name']), 'abilities' => $abilities, 'expires_in_days' => $days === 0 ? null : $days],
        ]);
        $this->resetTable();
    }

    public function dismissToken(): void
    {
        $this->plainToken = null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => PersonalAccessToken::query()->where('tokenable_type', (new User)->getMorphClass())->where('tokenable_id', auth()->id()))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight('semibold'),
                TextColumn::make('abilities')->label(__('Permissions'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state): string => __(ApiAccess::ABILITIES[$state] ?? $state)),
                TextColumn::make('last_used_at')->label(__('Last used'))->since()->placeholder(__('Never yet')),
                TextColumn::make('expires_at')->label(__('Expires'))->date()->placeholder(__('Never'))
                    ->color(fn (PersonalAccessToken $record): ?string => $record->expires_at?->isPast() ? 'danger' : null)
                    ->description(fn (PersonalAccessToken $record): ?string => $record->expires_at?->isPast() ? __('Expired') : null),
                TextColumn::make('created_at')->label(__('Created'))->dateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('revoke')->label(__('Revoke'))->icon(Heroicon::OutlinedTrash)->color('danger')->requiresConfirmation()
                    ->modalHeading(__('Revoke token?'))->modalDescription(__('Clients using this token lose access immediately.'))
                    ->action(function (PersonalAccessToken $record): void {
                        abort_unless((int) $record->tokenable_id === (int) auth()->id() && $record->tokenable_type === (new User)->getMorphClass(), 403);
                        AuditTrail::record('api_token.revoked', 'API token "'.$record->name.'" revoked', [
                            'category' => 'authentication', 'actor' => auth()->user(), 'subject' => auth()->user(), 'properties' => ['token' => $record->name],
                        ]);
                        $record->delete();
                    }),
            ])
            ->emptyStateHeading(__('No tokens yet'))->emptyStateDescription(__('With a token, scripts and AI clients access Infravo with your permissions.'));
    }
}
