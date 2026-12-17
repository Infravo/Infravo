<?php

namespace App\Filament\Pages;

use App\ActiveDirectoryConnection;
use App\ApplicationSettings;
use App\Auth\ResolveSsoUser;
use App\EntraConnection;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\SettingsNavigation;
use App\InvoiceMailbox;
use App\Jobs\SyncDirectory;
use App\Jobs\SyncEntraPhotos;
use App\Jobs\SyncIntuneDevices;
use App\Jobs\SyncIntuneSoftware;
use App\Locales;
use App\Mail\MailTemplates;
use App\Modules;
use App\Services\Audit\AuditTrail;
use App\Services\Audit\SiemForwarder;
use App\Services\Directory\DirectorySync;
use App\Services\Entra\ProfilePhotos;
use App\Services\Intune\GraphClient;
use App\Services\Mail\SmtpConnection;
use App\Services\Outline\OutlineClient;
use App\Services\Software\SoftwareInventory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

class Settings extends Page
{
    /** @var array<string, array{label:string, icon:string, fields:list<string>}> */
    public const array SECTIONS = [
        'branding' => ['label' => 'Branding', 'icon' => 'heroicon-o-paint-brush', 'fields' => [
            'app_name', 'organization_name', 'show_app_name', 'show_app_name_documents', 'menu_icon_and_name', 'logo_light', 'logo_dark', 'favicon',
            'remove_logo_light', 'remove_logo_dark', 'remove_favicon', 'accent_color', 'remove_accent_color',
        ]],
        'webapp' => ['label' => 'Web app', 'icon' => 'heroicon-o-device-phone-mobile', 'fields' => [
            'webapp_name', 'webapp_short_name', 'webapp_description', 'webapp_theme_color', 'webapp_background_color', 'webapp_icon', 'remove_webapp_icon',
        ]],
        'general' => ['label' => 'General', 'icon' => 'heroicon-o-adjustments-horizontal', 'fields' => [
            'default_locale', 'session_lifetime_minutes', 'support_email', 'offer_validity_days', 'document_reminder_days', 'procurement_reminder_days', 'deadline_reminders_enabled', 'calendar_feed_enabled', 'handover_extra_text',
        ]],
        'modules' => ['label' => 'Modules', 'icon' => 'heroicon-o-squares-2x2', 'fields' => ['enabled_modules']],
        'sso' => ['label' => 'SSO', 'icon' => 'heroicon-o-key', 'fields' => [
            'entra_enabled', 'entra_tenant_id', 'entra_client_id', 'entra_client_secret', 'clear_entra_secret', 'entra_redirect_uri', 'entra_button_label', 'entra_create_users', 'entra_new_user_role',
            'directory_enabled', 'directory_host', 'directory_port', 'directory_security', 'directory_base_dn',
            'directory_bind_dn', 'directory_password', 'clear_directory_password',
            'directory_sync_enabled', 'directory_user_filter', 'directory_sync_interval_minutes', 'directory_auto_tasks_enabled',
        ]],
        'intune' => ['label' => 'Microsoft Intune', 'icon' => 'heroicon-o-computer-desktop', 'fields' => [
            'intune_enabled', 'intune_tenant_id', 'intune_client_id', 'intune_client_secret', 'clear_intune_secret', 'intune_scripts_enabled', 'intune_sync_interval_minutes',
        ]],
        'software' => ['label' => 'Software', 'icon' => 'heroicon-o-shield-exclamation', 'fields' => [
            'software_sync_enabled', 'advisory_check_enabled', 'advisory_tasks_enabled', 'cve_import_enabled', 'nvd_api_key', 'clear_nvd_api_key',
        ]],
        'knowledge' => ['label' => 'Knowledge base', 'icon' => 'heroicon-o-book-open', 'fields' => [
            'outline_enabled', 'outline_url', 'outline_api_token', 'clear_outline_token', 'outline_public_collection_id',
        ]],
        'api' => ['label' => 'API & MCP', 'icon' => 'heroicon-o-code-bracket', 'fields' => ['api_enabled']],
        'smtp' => ['label' => 'E-mail delivery', 'icon' => 'heroicon-o-paper-airplane', 'fields' => [
            'mail_enabled', 'mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_password', 'clear_mail_password', 'mail_from_address', 'mail_verify_peer',
        ]],
        'siem' => ['label' => 'SIEM', 'icon' => 'heroicon-o-shield-check', 'fields' => [
            'siem_enabled', 'siem_host', 'siem_port', 'siem_protocol', 'siem_format', 'siem_verify_peer',
        ]],
        'mail' => ['label' => 'E-mail', 'icon' => 'heroicon-o-envelope', 'fields' => ['mail_signature_html', 'mail_footer_text']],
        'invoices' => ['label' => 'Invoice inbox', 'icon' => 'heroicon-o-inbox-stack', 'fields' => [
            'invoice_mail_enabled', 'invoice_mail_tenant_id', 'invoice_mail_client_id', 'invoice_mail_client_secret',
            'invoice_mailbox', 'invoice_mail_start_on', 'clear_invoice_mail_secret',
        ]],
    ];

    /**
     * Entra ID and Active Directory had their own sections until 1.0.3; old links open the matching tab of "SSO".
     *
     * @var array<string, string>
     */
    public const array SSO_TABS = ['entra' => 'entra', 'directory' => 'directory'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    #[Locked]
    public int $revision = 0;

    #[Locked]
    public string $section = 'branding';

    #[Locked]
    public string $ssoTab = 'entra';

    public function getTitle(): string|Htmlable
    {
        return __(self::SECTIONS[$this->section]['label']);
    }

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public static function resolveSection(mixed $section): string
    {
        if (is_string($section) && array_key_exists($section, self::SSO_TABS)) {
            return 'sso';
        }

        return is_string($section) && array_key_exists($section, self::SECTIONS) ? $section : 'branding';
    }

    public static function sectionUrl(string $section, ?string $tab = null): string
    {
        $tab = self::SSO_TABS[$tab ?? $section] ?? null;
        $section = self::resolveSection($section);
        $query = match (true) {
            $section === 'branding' => [],
            $section === 'sso' && $tab !== null => ['section' => $section, 'tab' => $tab],
            default => ['section' => $section],
        };

        return static::getUrl($query);
    }

    public static function canAccess(): bool
    {
        return SettingsNavigation::canAccess();
    }

    public static function getNavigationUrl(): string
    {
        return SettingsNavigation::landingUrl();
    }

    /** @return array<NavigationItem> */
    public static function getNavigationItems(): array
    {
        return array_map(fn (NavigationItem $item): NavigationItem => $item->isActiveWhen(fn (): bool => SettingsNavigation::isCurrentRequest()), parent::getNavigationItems());
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        if (! ApplicationSettings::canManage(auth()->user())) {
            $this->redirect(static::getNavigationUrl(), navigate: false);

            return;
        }
        $this->section = self::resolveSection(request()->query('section'));
        $this->ssoTab = self::requestedSsoTab(request()->query('tab'), request()->query('section'));
        $settings = app(ApplicationSettings::class);
        $this->revision = $settings->record()?->revision ?? 0;
        $this->form->fill(Arr::only($settings->formData(), self::SECTIONS[$this->section]['fields']));
    }

    public function form(Schema $schema): Schema
    {
        return FormLayout::compact($schema)->statePath('data')->components(match ($this->section) {
            'intune' => [
                FormLayout::section(__('Microsoft Intune'))->description(__('Import new devices at the selected interval and update existing device information. Your own field changes as well as purchase and contract data are kept.'))->schema([
                    Toggle::make('intune_enabled')->label(__('Enable Intune import and device sync'))->live()->columnSpanFull(),
                    Select::make('intune_sync_interval_minutes')->label(__('Synchronisation interval'))->options(Locales::labels(ApplicationSettings::INTUNE_INTERVALS))->required()
                        ->hintAction(OperationsForms::help(__('Applies to new imports and updates. The next run happens no earlier than this interval after the last sync.')))->columnSpanFull(),
                    TextInput::make('intune_tenant_id')->label(__('Tenant ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('intune_enabled')),
                    TextInput::make('intune_client_id')->label(__('Application ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('intune_enabled')),
                    TextInput::make('intune_client_secret')->label(__('Replace client secret'))->password()->autocomplete('new-password')->maxLength(4096)
                        ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('intune_client_secret')) ? __('Secret stored. Leave empty to keep it.') : __('No secret stored yet.')),
                    Toggle::make('clear_intune_secret')->label(__('Remove client secret'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('intune_client_secret'))),
                    Toggle::make('intune_scripts_enabled')->label(__('Allow PowerShell via Intune Remediations'))->columnSpanFull()
                        ->hintAction(OperationsForms::help(__('For targeted workflow jobs on Windows devices. Requires Intune Remediations, suitable licenses and the Intune Management Extension.')))->helperText(__('Requires suitable Intune licenses and the Management Extension.')),
                    Actions::make([
                        Action::make('testIntune')->label(__('Test saved connection'))->icon('heroicon-o-signal')->color('gray')->action(fn () => $this->testIntune()),
                        Action::make('syncIntune')->label(__('Import all devices'))->icon('heroicon-o-arrow-down-tray')->color('gray')->action(fn () => $this->syncIntune()),
                    ])->columnSpanFull(),
                    View::make('filament.components.intune-status')->columnSpanFull(),
                ])->columns(2),
                FormLayout::section(__('Microsoft Graph · application permissions'))->collapsed()->schema([Text::make(__('Use a separate app registration with admin consent. For the inventory: DeviceManagementManagedDevices.Read.All. For scripts maintained in Infravo: DeviceManagementScripts.ReadWrite.All; if you only select existing packages, DeviceManagementScripts.Read.All is enough. For starting devices: DeviceManagementManagedDevices.PrivilegedOperations.All. The Remediation API is currently Microsoft Graph Beta.'))])->columns(1),
            ],
            'software' => [
                FormLayout::section(__('Software & vulnerabilities'))->description(__('Installed software is imported from Intune and matched against the security advisories of the BSI (CERT-Bund). For matches with high criticality, the IT role is notified by e-mail.'))->schema([
                    Toggle::make('software_sync_enabled')->label(__('Import software from Intune'))->columnSpanFull()
                        ->helperText(__('Requires the Intune integration to be enabled. Software already recorded is kept when this is switched off.')),
                    Actions::make([Action::make('syncSoftware')->label(__('Sync software now'))->icon('heroicon-o-arrow-path')->color('gray')->action(fn () => $this->syncSoftware())])->columnSpanFull(),
                    View::make('filament.components.software-sync-status')->columnSpanFull(),
                    Toggle::make('advisory_check_enabled')->label(__('Check for BSI security advisories'))->columnSpanFull()
                        ->helperText(__('Fetches the public WID feed every 15 minutes, matches it and sends notifications. Matches already found are kept.')),
                    Toggle::make('advisory_tasks_enabled')->label(__('Create tasks automatically for urgent matches'))->columnSpanFull()
                        ->helperText(__('For high criticality, actively exploited vulnerabilities (CISA KEV) or a high probability of exploitation (EPSS from 50 %), a task is created with a deadline (3 days if critical or exploited, otherwise 14 days) and the affected devices.')),
                    View::make('filament.components.advisory-status')->columnSpanFull(),
                ])->columns(2),
                FormLayout::section(__('CVE catalog'))->description(__('Loads new and changed CVEs from the NVD daily at 06:15. Vendor information the NVD still lacks comes from CIRCL. Actively exploited vulnerabilities are marked according to the CISA KEV catalog. Matches in software in use appear under "Vulnerabilities".'))->schema([
                    Toggle::make('cve_import_enabled')->label(__('Load CVEs from NVD and CIRCL'))->columnSpanFull()
                        ->helperText(__('The first run loads the last 120 days. CVEs are deleted after one year unless they are in the KEV catalog or affect software in use.')),
                    TextInput::make('nvd_api_key')->label(__('Replace NVD API key'))->password()->autocomplete('new-password')->maxLength(4096)
                        ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('nvd_api_key')) ? __('Key stored. Leave empty to keep it.') : __('Optional and free via nvd.nist.gov. Without a key, fetching is slower (5 instead of 50 requests per 30 seconds).')),
                    Toggle::make('clear_nvd_api_key')->label(__('Remove stored key'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('nvd_api_key'))),
                    View::make('filament.components.vulnerability-status')->columnSpanFull(),
                ])->columns(2),
            ],
            'smtp' => [
                FormLayout::section(__('SMTP server'))->description(__('Sends all e-mail notifications through your own mail server or a relay. Without this setting, the configuration from the server environment applies; in development that is only a log.'))->schema([
                    Toggle::make('mail_enabled')->label(__('Use own SMTP server'))->live()->columnSpanFull(),
                    TextInput::make('mail_host')->label(__('Server'))->placeholder(__('smtp.company.internal'))->maxLength(253)->required(fn (Get $get): bool => (bool) $get('mail_enabled')),
                    TextInput::make('mail_port')->label(__('Port'))->numeric()->minValue(1)->maxValue(65535)->required(),
                    Select::make('mail_encryption')->label(__('Encryption'))->options(Locales::labels(ApplicationSettings::MAIL_ENCRYPTIONS))->required()
                        ->helperText(__('STARTTLS is enforced; sending fails rather than transmitting credentials unencrypted.')),
                    TextInput::make('mail_from_address')->label(__('Sender address'))->email()->maxLength(255)->required(fn (Get $get): bool => (bool) $get('mail_enabled'))
                        ->helperText(__('The sender name is the app name from the branding.')),
                    TextInput::make('mail_username')->label(__('Username'))->maxLength(255)->autocomplete(false)->helperText(__('Leave empty if the server accepts mail without authentication (e.g. an internal relay).')),
                    TextInput::make('mail_password')->label(__('Replace password'))->password()->autocomplete('new-password')->maxLength(4096)
                        ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('mail_password')) ? __('Password stored. Leave empty to keep it.') : __('No password stored yet.')),
                    Toggle::make('clear_mail_password')->label(__('Remove stored password'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('mail_password'))),
                    Toggle::make('mail_verify_peer')->label(__('Verify server certificate'))->columnSpanFull()
                        ->helperText(__('Only switch off for an internal server with a self-signed certificate.')),
                    Actions::make([
                        Action::make('testMailConnection')->label(__('Test saved connection'))->icon('heroicon-o-signal')->color('gray')->action(fn () => $this->testMailConnection()),
                        Action::make('sendTestMail')->label(__('Send test e-mail to me'))->icon('heroicon-o-paper-airplane')->color('gray')->action(fn () => $this->sendTestMail()),
                    ])->columnSpanFull(),
                ])->columns(2),
            ],
            'siem' => [
                FormLayout::section(__('Send audit log to the SIEM'))->description(__('Sends every audit log entry in order via syslog with JSON content, e.g. to a Wazuh manager. After an outage, sending resumes from the last confirmed entry.'))->schema([
                    Toggle::make('siem_enabled')->label(__('Forward audit log'))->live()->columnSpanFull(),
                    TextInput::make('siem_host')->label(__('Server'))->placeholder(__('wazuh.company.internal'))->maxLength(253)->required(fn (Get $get): bool => (bool) $get('siem_enabled')),
                    TextInput::make('siem_port')->label(__('Port'))->numeric()->minValue(1)->maxValue(65535)->required(),
                    Select::make('siem_protocol')->label(__('Protocol'))->options(Locales::labels(SiemForwarder::PROTOCOLS))->required()
                        ->helperText(__('UDP and TCP are unencrypted. Only use TLS if the receiver (e.g. an upstream rsyslog) offers it; a Wazuh manager itself only accepts syslog over UDP and TCP.')),
                    Select::make('siem_format')->label(__('Message format'))->options(Locales::labels(SiemForwarder::FORMATS))->required(),
                    Toggle::make('siem_verify_peer')->label(__('Verify server certificate (TLS only)'))->columnSpanFull(),
                    View::make('filament.components.siem-status')->columnSpanFull(),
                    Actions::make([
                        Action::make('sendSiemTest')->label(__('Send test message'))->icon('heroicon-o-paper-airplane')->color('gray')->action(fn () => $this->sendSiemTest()),
                        Action::make('forwardAuditLog')->label(__('Forward now'))->icon('heroicon-o-arrow-path')->color('gray')->action(fn () => $this->forwardAuditLog()),
                    ])->columnSpanFull(),
                ])->columns(2),
            ],
            'mail' => [
                FormLayout::section(__('Signature and footer'))->description(__('Applies to all e-mail notifications. Logo and accent colour come from the branding. The texts of the individual notifications are customised under "E-mail templates".'))->schema([
                    CodeEditor::make('mail_signature_html')->label(__('Signature (HTML)'))->language(Language::Html)->columnSpanFull()->live(debounce: 700)
                        ->helperText(__('Simple formatting is allowed: p, br, strong, em, u, a, ul, ol, li, span, div, hr, h3 and images (https). Everything else is removed. Leave empty for "Your IT support".')),
                    TextInput::make('mail_footer_text')->label(__('Additional footer line'))->maxLength(500)->columnSpanFull()->live(debounce: 700),
                    View::make('filament.components.mail-preview')->columnSpanFull()->viewData(fn (Get $get): array => [
                        'html' => MailTemplates::previewHtml('support_ticket', [], ['mail_signature_html' => filled($get('mail_signature_html')) ? MailTemplates::sanitizeHtml((string) $get('mail_signature_html')) : null, 'mail_footer_text' => $get('mail_footer_text')]),
                    ]),
                ])->columns(1),
            ],
            'knowledge' => [
                FormLayout::section(__('Outline · knowledge base'))->description(__('Connects the self-hosted Outline instance read-only. When a ticket is created, matching articles are suggested; in the ticket view, IT sees articles matching the subject.'))->schema([
                    Toggle::make('outline_enabled')->label(__('Connect knowledge base'))->live()->columnSpanFull(),
                    TextInput::make('outline_url')->label(__('Address of the Outline instance'))->placeholder(__('https://wiki.company.internal'))->maxLength(255)->required(fn (Get $get): bool => (bool) $get('outline_enabled'))->columnSpanFull(),
                    TextInput::make('outline_api_token')->label(__('Replace API token'))->password()->autocomplete('new-password')->maxLength(4096)
                        ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('outline_api_token')) ? __('Token stored. Leave empty to keep it.') : __('No token stored yet. Create a token with read permissions in Outline under Settings → API.')),
                    Toggle::make('clear_outline_token')->label(__('Remove token'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('outline_api_token'))),
                    TextInput::make('outline_public_collection_id')->label(__('Collection for employees (ID)'))->maxLength(36)->columnSpanFull()
                        ->helperText(__('Only articles from this collection are suggested in the employee portal. Without it, employees see no suggestions, so no internal titles become visible. IT sees matches from all collections readable with the token.')),
                    Actions::make([Action::make('testOutline')->label(__('Test saved connection'))->icon('heroicon-o-signal')->color('gray')->action(fn () => $this->testOutline())])->columnSpanFull(),
                ])->columns(2),
            ],
            'api' => [
                FormLayout::section(__('API and MCP server'))->description(__('Allows personal API tokens to access the REST API (/api/v1) and the MCP server (/mcp). The permissions of the token owner always apply. Every user creates tokens under "API tokens" in the user menu.'))->schema([
                    Toggle::make('api_enabled')->label(__('Enable API and MCP server'))->columnSpanFull()
                        ->helperText(__('When switched off, all requests with tokens are rejected; the tokens remain.')),
                ])->columns(1),
            ],
            'invoices' => [
                FormLayout::section(__('Invoice mailbox · Microsoft 365'))->description(__('Separate technical access to the invoice mailbox. In Exchange Application RBAC grant Mail.Read for this mailbox only; do not grant additional organisation-wide Mail.Read permissions.'))->schema([
                    View::make('filament.components.invoice-mailbox-status')->columnSpanFull(),
                    Toggle::make('invoice_mail_enabled')->label(__('Fetch mailbox every five minutes'))->live()->columnSpanFull(),
                    TextInput::make('invoice_mailbox')->label(__('Invoice mailbox'))->email()->maxLength(255)->required(fn (Get $get): bool => (bool) $get('invoice_mail_enabled')),
                    OperationsForms::date('invoice_mail_start_on')->label(__('Import messages from'))->required(),
                    TextInput::make('invoice_mail_tenant_id')->label(__('Tenant ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('invoice_mail_enabled')),
                    TextInput::make('invoice_mail_client_id')->label(__('Application ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('invoice_mail_enabled')),
                    TextInput::make('invoice_mail_client_secret')->label(__('Replace client secret'))->password()->autocomplete('new-password')->maxLength(4096)
                        ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('invoice_mail_client_secret')) ? __('Secret stored. Leave empty to keep it.') : __('No secret stored yet.')),
                    Toggle::make('clear_invoice_mail_secret')->label(__('Remove client secret'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('invoice_mail_client_secret'))),
                    Actions::make([Action::make('testInvoiceMailbox')->label(__('Test saved mailbox connection'))->icon('heroicon-o-signal')->color('gray')->action(fn () => $this->testInvoiceMailbox())])->columnSpanFull(),
                ])->columns(2),
                FormLayout::section(__('Local document recognition'))->description(__('PDF text, embedded invoice XML and Tesseract OCR are processed exclusively in the internal OCR container. No invoices are sent to a cloud OCR provider.'))->schema([
                    Actions::make([Action::make('testInvoiceOcr')->label(__('Test local OCR service'))->icon('heroicon-o-server')->color('gray')->action(fn () => $this->testInvoiceOcr())]),
                ]),
            ],
            'branding' => [
                FormLayout::section(__('Your application'))->description(__('App name and logos apply to both panels, the sign-in pages and the e-mail design.'))->schema([
                    TextInput::make('app_name')->label(__('App name'))->required()->maxLength(80),
                    TextInput::make('organization_name')->label(__('Company / organization'))->maxLength(120),
                    Toggle::make('show_app_name')->label(__('Show app name below own logo'))->helperText(__('In the menu and on the sign-in page. Switch off for a logo with a built-in wordmark.'))->columnSpanFull(),
                    Toggle::make('menu_icon_and_name')->label(__('Show app icon and app name in the menu'))->helperText(__('Instead of your own logo at the top of the menu. The sign-in page, e-mails and documents keep the logo. Without an own app icon, the default icon is used.'))->columnSpanFull(),
                    Toggle::make('show_app_name_documents')->label(__('Show app name in document headers'))->helperText(__('Below the logo in e-mails and in documents such as the handover protocol (PDF).'))->columnSpanFull(),
                    View::make('filament.components.settings-brand-preview')->columnSpanFull(),
                ])->columns(2),
                FormLayout::section(__('Accent colour'))->description(__('Colours the line in the header of documents such as the handover protocol (PDF). The application interface stays unchanged. Without a selection, the default blue applies.'))->schema([
                    ColorPicker::make('accent_color')->label(__('Accent colour'))->hex()->helperText(__('Printed as a thick line below the logo. Please choose a clearly visible colour.')),
                    Toggle::make('remove_accent_color')->label(__('Reset to default colour'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->values()['accent_color'])),
                    View::make('filament.components.accent-preview')->columnSpanFull(),
                ])->columns(2),
                FormLayout::section(__('Own logos'))->description(__('PNG, JPEG or WebP up to 2 MB. Without your own file, the default logo is used. A single logo variant applies to both colour modes.'))->schema([
                    $this->logoUpload('logo_light', __('Logo for light mode')),
                    $this->logoUpload('logo_dark', __('Logo for dark mode')),
                    $this->logoUpload('favicon', __('App icon / favicon')),
                    Toggle::make('remove_logo_light')->label(__('Reset light logo'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->values()['logo_light'])),
                    Toggle::make('remove_logo_dark')->label(__('Reset dark logo'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->values()['logo_dark'])),
                    Toggle::make('remove_favicon')->label(__('Reset app icon'))->visible(fn (): bool => filled(app(ApplicationSettings::class)->values()['favicon'])),
                ])->columns(['default' => 1, 'lg' => 3]),
            ],
            'webapp' => [
                FormLayout::section(__('Install as an app'))->description(__('Browsers such as Chrome, Edge and Safari can install the IT app and the support portal as apps with their own window and icon. These details appear in the installed app; changes apply to new installations, browsers update existing ones over time.'))->schema([
                    TextInput::make('webapp_name')->label(__('App name'))->maxLength(45)->placeholder(fn (): string => app(ApplicationSettings::class)->name())
                        ->helperText(__('Shown when installing and in the app list. The support portal adds "Support". Empty uses the app name from Branding.')),
                    TextInput::make('webapp_short_name')->label(__('Short name'))->maxLength(12)
                        ->helperText(__('Below the icon on the home screen, at most 12 characters. Empty uses the beginning of the app name.')),
                    Textarea::make('webapp_description')->label(__('Description'))->maxLength(200)->rows(2)->columnSpanFull(),
                    ColorPicker::make('webapp_theme_color')->label(__('Title bar colour'))->hex()->placeholder(ApplicationSettings::DEFAULT_WEBAPP_THEME)
                        ->helperText(__('Colour of the window title bar or status bar of the installed app.')),
                    ColorPicker::make('webapp_background_color')->label(__('Start screen colour'))->hex()->placeholder('#ffffff')
                        ->helperText(__('Background while the app starts.')),
                ])->columns(2),
                FormLayout::section(__('App icon'))->description(__('Square PNG, JPEG or WebP, at least 512 × 512 pixels, up to 4 MB. The sizes for Android, Windows, macOS and iOS are created from it. Without an own icon, the Infravo icon is used.'))->schema([
                    FileUpload::make('webapp_icon')->label(__('App icon'))->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(4096)->storeFiles(false),
                    Toggle::make('remove_webapp_icon')->label(__('Reset to the Infravo icon'))->visible(fn (): bool => app(ApplicationSettings::class)->hasOwnWebAppIcon()),
                    View::make('filament.components.webapp-icon-preview'),
                ])->columns(['default' => 1, 'lg' => 2]),
            ],
            'general' => [
                FormLayout::section(__('Language'))->description(__('Default language for users who have not chosen one in their profile, and for e-mails to them.'))->schema([
                    Select::make('default_locale')->label(__('Default language'))->options(Locales::SUPPORTED)->required(),
                ]),
                FormLayout::section(__('Sign-in'))->schema([
                    Select::make('session_lifetime_minutes')->label(__('Sign out after inactivity'))->options(Locales::labels(ApplicationSettings::SESSION_LIFETIMES))
                        ->placeholder(__('Server default (SESSION_LIFETIME)'))
                        ->helperText(__('Users stay signed in as long as they use Infravo within this time. Applies to both panels from the next page load.')),
                ]),
                FormLayout::section(__('Contact'))->schema([
                    TextInput::make('support_email')->label(__('Support contact address'))->email()->maxLength(255)->helperText(__('Shown as the contact in the e-mail footer.')),
                ]),
                FormLayout::section(__('Deadlines and reminders'))->description(__('Defaults for new quotes and the existing reminder processes. Deadlines already entered on documents are kept.'))->schema([
                    TextInput::make('offer_validity_days')->label(__('Default quote validity'))->numeric()->minValue(1)->maxValue(90)->required()->suffix(__('days')),
                    TextInput::make('document_reminder_days')->label(__('First document approval reminder after'))->numeric()->minValue(1)->maxValue(10)->required()->suffix(__('working days')),
                    TextInput::make('procurement_reminder_days')->label(__('First procurement reminder after'))->numeric()->minValue(1)->maxValue(30)->required()->suffix(__('days')),
                    Toggle::make('deadline_reminders_enabled')->label(__('Deadline reminders to the IT role'))->columnSpanFull()
                        ->helperText(__('On working days at 7:30 a summary e-mail about warranty and support end of devices, notice periods of contracts and expiring software licenses (90, 30, 14 and 7 days before and when due).')),
                    Toggle::make('calendar_feed_enabled')->label(__('Allow calendar subscription for Outlook'))->columnSpanFull()
                        ->helperText(__('Users can create a personal subscription link in the calendar. It delivers the events and deadlines the user may see, without signing in. Switching this off blocks all links immediately.')),
                ])->columns(['default' => 1, 'lg' => 3]),
                FormLayout::section(__('Handover protocols'))->description(__('The standard confirmation text is fixed. Here you can add your own note that appears on every protocol.'))->schema([
                    Textarea::make('handover_extra_text')->label(__('Additional note'))->rows(3)->maxLength(2000)->placeholder(__('e.g. a reference to the IT usage policy'))->columnSpanFull(),
                ]),
                FormLayout::section(__('E-mail delivery'))->description(fn (): string => config('mail.default') === 'log'
                    ? __('Sending is not set up yet. Notifications are currently only logged locally; an SMTP server can be configured under "E-mail delivery".')
                    : __('Sending uses the e-mail connection set up on the server.')),
            ],
            'modules' => [
                FormLayout::section(__('Modules'))->description(__('Switched-off modules disappear for all users, super admins included: from the navigation, the dashboard, the calendar, search, the support portal, the API and MCP server, and from reminder e-mails. Their data is kept and is back as soon as the module is switched on again.'))->schema([
                    CheckboxList::make('enabled_modules')->hiddenLabel()->options(Modules::options())->descriptions(Modules::descriptions())
                        ->columns(['default' => 1, 'lg' => 2])->bulkToggleable(),
                ]),
            ],
            'sso' => [
                Tabs::make(__('SSO'))->contained(false)->persistTabInQueryString('tab')
                    ->activeTab(fn (): int => $this->ssoTab === 'directory' ? 2 : 1)->tabs([
                        Tab::make(__('Entra ID'))->id('entra')->schema([
                            FormLayout::section(__('Microsoft Entra ID · SSO'))->description(__('Sign-in with Microsoft in both panels. Accounts are linked by an administrator, or automatically at the first sign-in if enabled below.'))->schema([
                                Toggle::make('entra_enabled')->label(__('Enable Entra ID sign-in'))->live()->columnSpanFull(),
                                TextInput::make('entra_tenant_id')->label(__('Directory / tenant ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('entra_enabled')),
                                TextInput::make('entra_client_id')->label(__('Application / client ID'))->maxLength(36)->required(fn (Get $get): bool => (bool) $get('entra_enabled')),
                                TextInput::make('entra_client_secret')->label(__('Replace client secret'))->password()->autocomplete('new-password')->maxLength(4096)
                                    ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('entra_client_secret')) ? __('Secret stored. Leave empty to keep it.') : __('No secret stored yet.')),
                                Toggle::make('clear_entra_secret')->label(__('Remove stored client secret'))->helperText(__('Entra sign-in must be disabled to remove it.'))
                                    ->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('entra_client_secret'))),
                                TextInput::make('entra_redirect_uri')->label(__('Redirect URI for the app registration'))->readOnly()->dehydrated(false)->columnSpanFull(),
                                TextInput::make('entra_button_label')->label(__('Sign-in button text'))->placeholder(fn (): string => __('Sign in with Microsoft'))->maxLength(60)
                                    ->helperText(__('Shown with the Microsoft logo on both login pages. Leave empty for the default.'))->columnSpanFull(),
                                Toggle::make('entra_create_users')->label(__('Create users at their first sign-in'))->live()->columnSpanFull()
                                    ->helperText(__('Someone from the tenant without an Infravo user gets one at their first sign-in. If a user with the same e-mail address exists, the account is linked to it instead; super admins are never linked this way, link them with infravo:link-sso.')),
                                Select::make('entra_new_user_role')->label(__('Role for new users'))->placeholder(__('No role: an administrator grants access'))
                                    ->options(fn (): array => ResolveSsoUser::assignableRoles()->mapWithKeys(fn (string $role): array => [$role => $role])->all())
                                    ->helperText(__('Linked existing users keep their roles. Super admin cannot be granted here.'))
                                    ->visible(fn (Get $get): bool => (bool) $get('entra_create_users')),
                                Actions::make([Action::make('testEntra')->label(__('Test saved Entra tenant'))->icon('heroicon-o-signal')->color('gray')
                                    ->action(fn () => $this->testEntra())])->columnSpanFull(),
                                Text::make(__('Profile photos: at SSO sign-in, the user\'s own photo is imported with the "User.Read" permission. For the daily sync of all users, the app registration also needs the application permission "ProfilePhoto.Read.All" (or "User.Read.All") with admin consent. Without a photo, initials are shown.'))->columnSpanFull(),
                                View::make('filament.components.entra-photos-status')->columnSpanFull(),
                                Actions::make([Action::make('syncEntraPhotos')->label(__('Sync profile photos now'))->icon('heroicon-o-photo')->color('gray')
                                    ->action(fn () => $this->syncEntraPhotos())])->columnSpanFull(),
                            ])->columns(2),
                        ]),
                        Tab::make(__('Active Directory'))->id('directory')->schema([
                            FormLayout::section(__('Active Directory · LDAP'))->description(__('Configure and test the connection to the on-premises directory. The service account only needs read permissions; nothing is changed in the directory. There is no direct AD sign-in.'))->schema([
                                Toggle::make('directory_enabled')->label(__('Enable directory integration'))->live()->columnSpanFull(),
                                TextInput::make('directory_host')->label(__('Domain controller'))->placeholder(__('dc01.company.internal'))->maxLength(253),
                                TextInput::make('directory_port')->label(__('Port'))->numeric()->minValue(1)->maxValue(65535)->required(),
                                Select::make('directory_security')->label(__('Encryption'))
                                    ->options(['ldaps' => 'LDAPS', 'starttls' => __('LDAP with StartTLS')])->required()
                                    ->helperText(__('Certificates must be trusted by the application server.')),
                                TextInput::make('directory_base_dn')->label(__('Base DN'))->placeholder(__('DC=company,DC=internal'))->maxLength(1000),
                                TextInput::make('directory_bind_dn')->label(__('Bind DN / service account'))->placeholder(__('svc-infravo@company.internal'))->maxLength(1000)->autocomplete(false),
                                TextInput::make('directory_password')->label(__('Replace service account password'))->password()->autocomplete('new-password')->maxLength(4096)
                                    ->helperText(fn (): string => filled(app(ApplicationSettings::class)->secret('directory_password')) ? __('Password stored. Leave empty to keep it.') : __('No password stored yet.')),
                                Toggle::make('clear_directory_password')->label(__('Remove stored password'))->helperText(__('The integration must be disabled to remove it.'))
                                    ->visible(fn (): bool => filled(app(ApplicationSettings::class)->secret('directory_password'))),
                                Actions::make([Action::make('testDirectory')->label(__('Test saved AD connection'))->icon('heroicon-o-signal')->color('gray')
                                    ->action(fn () => $this->testDirectory())])->columnSpanFull(),
                            ])->columns(2),
                            FormLayout::section(__('Sync employees'))->description(__('Reads the user accounts from the directory (read-only) and shows them under "Employees (AD)". The first run only records the initial state. After that, new and disabled accounts can automatically create an onboarding or offboarding task.'))->schema([
                                Toggle::make('directory_sync_enabled')->label(__('Sync user accounts regularly'))->live()->columnSpanFull(),
                                Select::make('directory_sync_interval_minutes')->label(__('Sync'))->options(Locales::labels(ApplicationSettings::INTUNE_INTERVALS))->required(),
                                TextInput::make('directory_user_filter')->label(__('LDAP filter'))->maxLength(500)->required()
                                    ->helperText(__('Default: all person accounts. Service accounts can be excluded e.g. with (!(sAMAccountName=svc-*)).')),
                                Toggle::make('directory_auto_tasks_enabled')->label(__('Create onboarding and offboarding tasks automatically'))->columnSpanFull()
                                    ->helperText(__('Uses the first template of the type "Onboarding" or "Offboarding". For offboarding, the person\'s devices and licensed software are added.')),
                                Actions::make([Action::make('syncDirectory')->label(__('Sync now'))->icon('heroicon-o-arrow-path')->color('gray')->action(fn () => $this->syncDirectory())])->columnSpanFull(),
                                View::make('filament.components.directory-status')->columnSpanFull(),
                            ])->columns(2),
                        ]),
                    ])->columnSpanFull(),
            ],
        });
    }

    public function testIntune(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(GraphClient::class)->test());
    }

    public function testOutline(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(OutlineClient::class)->test());
    }

    public function syncIntune(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        try {
            app(GraphClient::class)->tenantId();
        } catch (ValidationException $exception) {
            Notification::make()->title(__('Intune not ready yet'))->body(collect($exception->errors())->flatten()->first())->warning()->send();

            return;
        }
        SyncIntuneDevices::dispatch()->afterCommit();
        Notification::make()->title(__('Intune import scheduled'))->body(__('All Intune devices are imported in the background and existing links updated.'))->success()->send();
    }

    public function syncSoftware(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        try {
            $tenant = app(GraphClient::class)->tenantId();
        } catch (ValidationException $exception) {
            Notification::make()->title(__('Intune not ready yet'))->body(collect($exception->errors())->flatten()->first())->warning()->send();

            return;
        }
        if (! SyncIntuneSoftware::isEnabled()) {
            Notification::make()->title(__('Software import is off'))->body(__('Turn on "Import software from Intune" and save first.'))->warning()->send();

            return;
        }
        SoftwareInventory::requestFullSync($tenant);
        SyncIntuneSoftware::dispatch()->afterCommit();
        Notification::make()->title(__('Software sync started'))->body(__('The installed apps of all Intune devices are read again in the background. The progress is shown below.'))->success()->send();
    }

    private function logoUpload(string $key, string $label): FileUpload
    {
        return FileUpload::make($key)->label($label)->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
            ->maxSize(2048)->storeFiles(false);
    }

    public function save(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        try {
            $settings = app(ApplicationSettings::class);
            $settings->save(auth()->user(), $this->form->getStateOnly(self::SECTIONS[$this->section]['fields']), $this->revision);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $key): array => [str_starts_with($key, 'data.') || $key === 'settings' ? $key : 'data.'.$key => $messages])->all());
        }
        Notification::make()->title(__('Settings saved'))->success()->send();
        $this->redirect(static::sectionUrl($this->section, $this->section === 'sso' ? $this->currentSsoTab() : null), navigate: false);
    }

    private static function requestedSsoTab(mixed $tab, mixed $section): string
    {
        return self::SSO_TABS[is_string($tab) ? $tab : ''] ?? self::SSO_TABS[is_string($section) ? $section : ''] ?? 'entra';
    }

    /**
     * The tabs switch in the browser only and keep the open tab in the address, so the save request finds it in the referrer.
     * Without one, the tab the page was opened with stays open.
     */
    private function currentSsoTab(): string
    {
        parse_str((string) parse_url((string) request()->header('Referer'), PHP_URL_QUERY), $query);

        return self::requestedSsoTab($query['tab'] ?? $this->ssoTab, null);
    }

    public function testEntra(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(EntraConnection::class)->test(app(ApplicationSettings::class)->values()['entra_tenant_id']));
    }

    public function testDirectory(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(ActiveDirectoryConnection::class)->test(app(ApplicationSettings::class)->directory()));
    }

    public function testMailConnection(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(SmtpConnection::class)->test());
    }

    public function sendTestMail(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(fn (): string => app(SmtpConnection::class)->sendTest((string) auth()->user()->email));
    }

    public function syncEntraPhotos(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        if (! ProfilePhotos::enabled()) {
            Notification::make()->title(__('Entra not active'))->body(__('Please enable and save the Entra sign-in first.'))->warning()->send();

            return;
        }
        SyncEntraPhotos::dispatch()->afterCommit();
        Notification::make()->title(__('Sync scheduled'))->body(__('The profile photos are fetched from Entra in the background.'))->success()->send();
    }

    public function sendSiemTest(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(function (): string {
            if (! SiemForwarder::enabled()) {
                throw ValidationException::withMessages(['siem' => __('Please enable and save forwarding first.')]);
            }
            try {
                app(SiemForwarder::class)->sendTest();
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['siem' => $exception->getMessage()]);
            }
            AuditTrail::record('siem.test', 'Test message sent to the SIEM', ['category' => 'system']);

            return __('The test message has been sent. It should appear in the SIEM as the event "siem.test".');
        });
    }

    public function forwardAuditLog(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(function (): string {
            if (! SiemForwarder::enabled()) {
                throw ValidationException::withMessages(['siem' => __('Please enable and save forwarding first.')]);
            }
            try {
                $result = app(SiemForwarder::class)->forwardPending();
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['siem' => $exception->getMessage()]);
            }

            return __(':count entries sent.', ['count' => $result['sent']]);
        });
    }

    public function syncDirectory(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        if (! DirectorySync::enabled()) {
            Notification::make()->title(__('Sync not active'))->body(__('Please enable and save the integration and the sync first.'))->warning()->send();

            return;
        }
        SyncDirectory::dispatch()->afterCommit();
        Notification::make()->title(__('Sync scheduled'))->body(__('The user accounts are read from the Active Directory in the background.'))->success()->send();
    }

    public function testInvoiceMailbox(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(function (): string {
            app(ApplicationSettings::class)->apply();

            try {
                return app(InvoiceMailbox::class)->test();
            } catch (\Throwable) {
                throw ValidationException::withMessages(['mailbox' => __('Mailbox connection not confirmed. Check the tenant, credentials and mailbox permission.')]);
            }
        });
    }

    public function testInvoiceOcr(): void
    {
        abort_unless(ApplicationSettings::canManage(auth()->user()?->fresh()), 403);
        $this->showConnectionResult(function (): string {
            try {
                Http::timeout(5)->get(rtrim(config('invoices.ocr_url'), '/').'/health')->throw();
            } catch (\Throwable) {
                throw ValidationException::withMessages(['ocr' => __('The local OCR service is not reachable yet.')]);
            }

            return __('The local OCR service is reachable.');
        });
    }

    private function showConnectionResult(\Closure $test): void
    {
        try {
            Notification::make()->title(__('Connection test'))->body($test())->success()->persistent()->send();
        } catch (ValidationException $exception) {
            Notification::make()->title(__('Connection not confirmed'))->body(collect($exception->errors())->flatten()->first())->danger()->persistent()->send();
        }
    }
}
