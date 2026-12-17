<?php

namespace App;

use App\Auth\ResolveSsoUser;
use App\Mail\MailTemplates;
use App\Models\ApplicationSetting;
use App\Models\User;
use App\Services\Audit\SiemForwarder;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApplicationSettings
{
    public const array MAIL_ENCRYPTIONS = ['tls' => 'STARTTLS (usually with port 587)', 'ssl' => 'SSL/TLS (usually with port 465)', 'none' => 'No encryption (not recommended)'];

    public const array LOGOS = ['logo_light', 'logo_dark', 'favicon'];

    /** Sizes made from the uploaded web app icon: 512 and 192 for the manifest, 180 for iOS ("apple-touch-icon"). */
    public const array WEBAPP_ICON_SIZES = [512, 192, 180];

    /** Theme colour of the installed app (title bar) while none is set: the dark tone of the Infravo icon. */
    public const string DEFAULT_WEBAPP_THEME = '#10192b';

    /** Default accent colour for documents while the branding has none of its own. */
    public const string DEFAULT_ACCENT = '#2563eb';

    /** Sign-out after inactivity, in minutes; without a selection SESSION_LIFETIME from the server environment applies. */
    public const array SESSION_LIFETIMES = [120 => '2 hours', 480 => '8 hours', 720 => '12 hours', 1440 => '1 day', 10080 => '7 days', 43200 => '30 days'];

    public const array INTUNE_INTERVALS = [5 => 'Every 5 minutes', 15 => 'Every 15 minutes', 30 => 'Every 30 minutes',
        60 => 'Hourly', 180 => 'Every 3 hours', 360 => 'Every 6 hours', 720 => 'Every 12 hours', 1440 => 'Daily'];

    private bool $loaded = false;

    private ?ApplicationSetting $record = null;

    public static function canManage(?User $actor): bool
    {
        return $actor !== null && UserAdministration::canManage($actor);
    }

    public function record(): ?ApplicationSetting
    {
        if (! $this->loaded) {
            $this->record = Schema::hasTable('application_settings') ? ApplicationSetting::find(1) : null;
            $this->loaded = true;
        }

        return $this->record;
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return [...$this->defaults(), ...($this->record()?->values ?? [])];
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'app_name' => config('app.name', 'Infravo'), 'organization_name' => null, 'default_locale' => Locales::isSupported(config('app.locale')) ? config('app.locale') : Locales::FALLBACK,
            'support_email' => null, 'session_lifetime_minutes' => null, 'show_app_name' => true, 'show_app_name_documents' => false, 'menu_icon_and_name' => false,
            'logo_light' => null, 'logo_dark' => null, 'favicon' => null, 'accent_color' => null,
            'webapp_name' => null, 'webapp_short_name' => null, 'webapp_description' => null,
            'webapp_theme_color' => null, 'webapp_background_color' => null, ...array_fill_keys(self::webAppIconKeys(), null),
            'offer_validity_days' => config('documents.offer_validity_days', 14),
            'document_reminder_days' => config('documents.first_reminder_business_days', 2),
            'procurement_reminder_days' => config('procurement.approval_reminder_days', 2),
            'entra_enabled' => (bool) config('services.microsoft.enabled', false),
            'entra_tenant_id' => config('services.microsoft.tenant'),
            'entra_client_id' => config('services.microsoft.client_id'),
            'entra_redirect_uri' => config('services.microsoft.redirect') ?: rtrim(config('app.url'), '/').'/app/oauth/callback/microsoft',
            'entra_create_users' => (bool) config('services.microsoft.create_users', false), 'entra_new_user_role' => config('services.microsoft.new_user_role'), 'entra_button_label' => config('services.microsoft.button_label'),
            'directory_enabled' => false, 'directory_host' => null, 'directory_port' => 636,
            'directory_security' => 'ldaps', 'directory_base_dn' => null, 'directory_bind_dn' => null,
            'directory_sync_enabled' => false, 'directory_user_filter' => '(&(objectCategory=person)(objectClass=user))', 'directory_sync_interval_minutes' => 60, 'directory_auto_tasks_enabled' => true,
            'intune_enabled' => false, 'intune_tenant_id' => null, 'intune_client_id' => null,
            'intune_scripts_enabled' => false,
            'intune_sync_interval_minutes' => 60,
            'software_sync_enabled' => true, 'advisory_check_enabled' => true, 'cve_import_enabled' => true, 'deadline_reminders_enabled' => true, 'calendar_feed_enabled' => true, 'advisory_tasks_enabled' => false, 'disabled_modules' => [], 'handover_extra_text' => null,
            'outline_enabled' => false, 'outline_url' => null, 'outline_public_collection_id' => null,
            'api_enabled' => false,
            'mail_signature_html' => null, 'mail_footer_text' => null,
            'mail_enabled' => false, 'mail_host' => null, 'mail_port' => 587, 'mail_encryption' => 'tls', 'mail_username' => null, 'mail_from_address' => null, 'mail_verify_peer' => true,
            'siem_enabled' => false, 'siem_host' => null, 'siem_port' => 514, 'siem_protocol' => 'tcp', 'siem_format' => 'rfc3164', 'siem_verify_peer' => true,
            'invoice_mail_enabled' => false, 'invoice_mail_tenant_id' => null, 'invoice_mail_client_id' => null,
            'invoice_mailbox' => null, 'invoice_mail_start_on' => LocalDate::today()->toDateString(),
        ];
    }

    public function name(): string
    {
        return $this->values()['app_name'];
    }

    public function customBrand(): bool
    {
        $values = $this->values();

        return $values['app_name'] !== 'Infravo' || filled($values['logo_light']) || filled($values['logo_dark']);
    }

    /** Has an own logo been uploaded (light or dark)? Without one, the brand is the icon with the app name. */
    public function hasOwnLogo(): bool
    {
        $values = $this->values();

        return filled($values['logo_light']) || filled($values['logo_dark']);
    }

    /** The app name appears in small type below an own logo in the menu and on the sign-in page. */
    public function showsNameBelowLogo(): bool
    {
        return $this->customBrand() && $this->hasOwnLogo() && $this->values()['show_app_name'];
    }

    /** The menu shows the own logo, unless the app icon with the app name was chosen for it instead. */
    public function menuShowsLogo(): bool
    {
        return $this->customBrand() && $this->hasOwnLogo() && ! $this->values()['menu_icon_and_name'];
    }

    /** An own logo exists, but the menu shows the app icon with the app name instead. */
    public function menuShowsIconAndName(): bool
    {
        return $this->customBrand() && $this->hasOwnLogo() && $this->values()['menu_icon_and_name'];
    }

    /** @return list<string> The settings keys holding the generated web app icons, e.g. "webapp_icon_512". */
    public static function webAppIconKeys(): array
    {
        return array_map(fn (int $size): string => 'webapp_icon_'.$size, self::WEBAPP_ICON_SIZES);
    }

    /** @return list<string> Settings keys whose value names a public file on the "branding" disk. */
    public static function brandingFileKeys(): array
    {
        return [...self::LOGOS, ...self::webAppIconKeys()];
    }

    /** URL of the web app icon in this size, or the Infravo default ("maskable": with room around the mark for round or squircle masks). */
    public function webAppIconUrl(int $size, bool $maskable = false): string
    {
        $filename = $this->values()['webapp_icon_'.$size] ?? null;
        if ($filename !== null) {
            return route('branding.image', ['filename' => $filename]);
        }

        return asset(match (true) {
            $size === 180 => 'icons/infravo-apple-touch.png',
            $maskable => 'icons/infravo-maskable-'.$size.'.png',
            default => 'icons/infravo-'.$size.'.png',
        });
    }

    public function hasOwnWebAppIcon(): bool
    {
        return filled($this->values()['webapp_icon_512']);
    }

    public function webAppThemeColor(): string
    {
        return $this->values()['webapp_theme_color'] ?: self::DEFAULT_WEBAPP_THEME;
    }

    public function logoUrl(bool $dark = false): string
    {
        $values = $this->values();
        $filename = $dark ? ($values['logo_dark'] ?: $values['logo_light']) : ($values['logo_light'] ?: $values['logo_dark']);

        return $filename === null ? asset($dark ? 'infravo-wordmark-dark.svg' : 'infravo-wordmark-light.svg')
            : route('branding.image', ['filename' => $filename]);
    }

    public function iconUrl(): string
    {
        $filename = $this->values()['favicon'];

        return $filename === null ? asset('infravo-logo.svg') : route('branding.image', ['filename' => $filename]);
    }

    public function markUrl(bool $dark = false): string
    {
        $values = $this->values();

        return filled($values['favicon']) || (blank($values['logo_light']) && blank($values['logo_dark']))
            ? $this->iconUrl() : $this->logoUrl($dark);
    }

    /** Accent colour as hex value for documents such as the handover protocol; the default colour without an own setting. */
    public function accentHex(): string
    {
        return $this->values()['accent_color'] ?: self::DEFAULT_ACCENT;
    }

    /** Readable text colour (dark or white) on a surface in the accent colour, e.g. for buttons in e-mails. */
    public function accentContrast(): string
    {
        [$red, $green, $blue] = array_map(fn (string $part): float => hexdec($part) / 255, str_split(ltrim($this->accentHex(), '#'), 2));
        $linear = fn (float $channel): float => $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        $luminance = 0.2126 * $linear($red) + 0.7152 * $linear($green) + 0.0722 * $linear($blue);

        return $luminance > 0.4 ? '#18181b' : '#ffffff';
    }

    public function secret(string $key): ?string
    {
        $secrets = $this->record()?->secrets ?? [];

        return array_key_exists($key, $secrets) ? $secrets[$key]
            : ($key === 'entra_client_secret' ? config('services.microsoft.client_secret') : null);
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        return [...Arr::except($this->values(), self::brandingFileKeys()),
            'webapp_icon' => null, 'remove_webapp_icon' => false,
            'entra_client_secret' => null, 'directory_password' => null, 'invoice_mail_client_secret' => null,
            'intune_client_secret' => null, 'clear_intune_secret' => false, 'outline_api_token' => null, 'clear_outline_token' => false, 'mail_password' => null, 'clear_mail_password' => false, 'nvd_api_key' => null, 'clear_nvd_api_key' => false,
            'clear_entra_secret' => false, 'clear_directory_password' => false, 'clear_invoice_mail_secret' => false,
            'remove_accent_color' => false,
            'enabled_modules' => array_values(array_diff(array_keys(Modules::MODULES), Modules::disabled())),
            ...array_fill_keys(self::LOGOS, null),
            ...array_fill_keys(array_map(fn (string $key): string => 'remove_'.$key, self::LOGOS), false)];
    }

    /** @return array{enabled:bool,client_id:?string,client_secret:?string,tenant:?string,redirect:string,create_users:bool,new_user_role:?string,button_label:?string} */
    public function entra(): array
    {
        $values = $this->values();

        return ['enabled' => (bool) $values['entra_enabled'], 'client_id' => $values['entra_client_id'],
            'client_secret' => $this->secret('entra_client_secret'), 'tenant' => $values['entra_tenant_id'],
            'redirect' => $values['entra_redirect_uri'], 'create_users' => (bool) $values['entra_create_users'], 'new_user_role' => $values['entra_new_user_role'], 'button_label' => $values['entra_button_label']];
    }

    /** @return array{enabled:bool,host:?string,port:int,security:string,base_dn:?string,bind_dn:?string,password:?string} */
    public function directory(): array
    {
        $values = $this->values();

        return ['enabled' => (bool) $values['directory_enabled'], 'host' => $values['directory_host'],
            'port' => (int) $values['directory_port'], 'security' => $values['directory_security'],
            'base_dn' => $values['directory_base_dn'], 'bind_dn' => $values['directory_bind_dn'],
            'password' => $this->secret('directory_password')];
    }

    public function apply(): void
    {
        $values = $this->values();
        config(['app.name' => $values['app_name'], 'mail.from.name' => $values['app_name'],
            'services.microsoft' => $this->entra(), 'documents.offer_validity_days' => $values['offer_validity_days'],
            'invoices.mail' => ['enabled' => (bool) $values['invoice_mail_enabled'], 'tenant_id' => $values['invoice_mail_tenant_id'],
                'client_id' => $values['invoice_mail_client_id'], 'client_secret' => $this->secret('invoice_mail_client_secret'),
                'mailbox' => $values['invoice_mailbox'], 'start_on' => $values['invoice_mail_start_on']],
            'documents.first_reminder_business_days' => $values['document_reminder_days'],
            'procurement.approval_reminder_days' => $values['procurement_reminder_days']]);
        if (filled($values['session_lifetime_minutes'])) {
            config(['session.lifetime' => (int) $values['session_lifetime_minutes']]);
        }
        $this->applyMail();
    }

    /**
     * Uses the SMTP server configured in the panel as the default mailer. Without an enabled setting the configuration from the server environment stays in place.
     */
    public function applyMail(?MailManager $manager = null): void
    {
        $values = $this->values();
        if (! $values['mail_enabled'] || blank($values['mail_host']) || blank($values['mail_from_address'])) {
            return;
        }
        $encryption = $values['mail_encryption'];
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => $values['mail_from_address'],
            'mail.mailers.smtp' => [...config('mail.mailers.smtp', []), 'transport' => 'smtp', 'url' => null,
                'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp', 'host' => $values['mail_host'], 'port' => (int) $values['mail_port'],
                'username' => filled($values['mail_username']) ? $values['mail_username'] : null, 'password' => $this->secret('mail_password'),
                'verify_peer' => (bool) $values['mail_verify_peer'], 'require_tls' => $encryption === 'tls', 'auto_tls' => $encryption !== 'none', 'timeout' => 15],
        ]);
        ($manager ?? app('mail.manager'))->forgetMailers();
    }

    /** @param array<string, mixed> $data */
    public function save(User $actor, array $data, int $expectedRevision): void
    {
        abort_unless(self::canManage($actor->fresh()), 403);
        $storedFiles = [];
        try {
            DB::transaction(function () use ($actor, $data, $expectedRevision, &$storedFiles): void {
                $record = ApplicationSetting::lockForUpdate()->find(1);
                if (($record?->revision ?? 0) !== $expectedRevision) {
                    throw ValidationException::withMessages(['settings' => __('The settings have been changed in the meantime. Please reload the page.')]);
                }
                $this->record = $record;
                $this->loaded = true;
                $values = $this->values();
                if (array_key_exists('enabled_modules', $data)) {
                    $data['disabled_modules'] = is_array($data['enabled_modules'])
                        ? array_values(array_diff(array_keys(Modules::MODULES), $data['enabled_modules'])) : $data['enabled_modules'];
                }
                $editable = Arr::except($values, [...self::brandingFileKeys(), 'entra_redirect_uri']);
                $values = [...$values, ...Arr::only($data, array_keys($editable))];
                $values = Validator::make($values, [
                    'app_name' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'organization_name' => ['nullable', 'string', 'max:120'], 'support_email' => ['nullable', 'email:rfc', 'max:255'],
                    'show_app_name' => ['required', 'boolean'], 'show_app_name_documents' => ['required', 'boolean'], 'menu_icon_and_name' => ['required', 'boolean'],
                    'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                    'webapp_name' => ['nullable', 'string', 'max:45', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'webapp_short_name' => ['nullable', 'string', 'max:12', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'webapp_description' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'webapp_theme_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                    'webapp_background_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                    'offer_validity_days' => ['required', 'integer', 'between:1,90'],
                    'document_reminder_days' => ['required', 'integer', 'between:1,10'],
                    'procurement_reminder_days' => ['required', 'integer', 'between:1,30'],
                    'entra_enabled' => ['required', 'boolean'],
                    'entra_tenant_id' => [Rule::requiredIf((bool) $values['entra_enabled']), 'nullable', 'uuid'],
                    'entra_client_id' => [Rule::requiredIf((bool) $values['entra_enabled']), 'nullable', 'uuid'],
                    'entra_button_label' => ['nullable', 'string', 'max:60', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'entra_create_users' => ['required', 'boolean'],
                    'entra_new_user_role' => ['nullable', 'string', Rule::in(ResolveSsoUser::assignableRoles()->all())],
                    'directory_enabled' => ['required', 'boolean'],
                    'directory_host' => [Rule::requiredIf((bool) $values['directory_enabled']), 'nullable', 'string', 'max:253',
                        function (string $attribute, mixed $value, \Closure $fail): void {
                            if (filter_var($value, FILTER_VALIDATE_IP) === false && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                                $fail(__('Please enter a host name or IP address without protocol and path.'));
                            }
                        }],
                    'directory_port' => ['required', 'integer', 'between:1,65535'],
                    'directory_security' => ['required', Rule::in(['ldaps', 'starttls'])],
                    'directory_sync_enabled' => ['required', 'boolean'],
                    'directory_auto_tasks_enabled' => ['required', 'boolean'],
                    'directory_sync_interval_minutes' => ['required', 'integer', Rule::in(array_keys(self::INTUNE_INTERVALS))],
                    'directory_user_filter' => ['required', 'string', 'max:500', 'not_regex:/[\x00-\x1F\x7F]/',
                        function (string $attribute, mixed $value, \Closure $fail): void {
                            $depth = 0;
                            foreach (str_split((string) $value) as $character) {
                                $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);
                                if ($depth < 0) {
                                    break;
                                }
                            }
                            if (! str_starts_with((string) $value, '(') || ! str_ends_with((string) $value, ')') || $depth !== 0) {
                                $fail(__('Please enter a valid LDAP filter in parentheses, e.g. (&(objectCategory=person)(objectClass=user)).'));
                            }
                        }],
                    'directory_base_dn' => [Rule::requiredIf((bool) $values['directory_enabled']), 'nullable', 'string', 'max:1000', 'not_regex:/[\x00\r\n]/'],
                    'directory_bind_dn' => [Rule::requiredIf((bool) $values['directory_enabled']), 'nullable', 'string', 'max:1000', 'not_regex:/[\x00\r\n]/'],
                    'invoice_mail_enabled' => ['required', 'boolean'],
                    'invoice_mail_tenant_id' => [Rule::requiredIf((bool) $values['invoice_mail_enabled']), 'nullable', 'uuid'],
                    'invoice_mail_client_id' => [Rule::requiredIf((bool) $values['invoice_mail_enabled']), 'nullable', 'uuid'],
                    'invoice_mailbox' => [Rule::requiredIf((bool) $values['invoice_mail_enabled']), 'nullable', 'email:rfc', 'max:255'],
                    'invoice_mail_start_on' => ['required', 'date_format:Y-m-d'],
                    'deadline_reminders_enabled' => ['required', 'boolean'],
                    'calendar_feed_enabled' => ['required', 'boolean'],
                    'default_locale' => ['required', Rule::in(array_keys(Locales::SUPPORTED))],
                    'session_lifetime_minutes' => ['nullable', 'integer', Rule::in(array_keys(self::SESSION_LIFETIMES))],
                    'advisory_tasks_enabled' => ['required', 'boolean'],
                    'disabled_modules' => ['present', 'array'],
                    'disabled_modules.*' => ['string', 'distinct', Rule::in(array_keys(Modules::MODULES))],
                    'handover_extra_text' => ['nullable', 'string', 'max:2000'],
                    'mail_enabled' => ['required', 'boolean'],
                    'mail_host' => [Rule::requiredIf((bool) $values['mail_enabled']), 'nullable', 'string', 'max:253',
                        function (string $attribute, mixed $value, \Closure $fail): void {
                            if (filter_var($value, FILTER_VALIDATE_IP) === false && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                                $fail(__('Please enter a host name or IP address without protocol and path.'));
                            }
                        }],
                    'mail_port' => ['required', 'integer', 'between:1,65535'],
                    'mail_encryption' => ['required', Rule::in(array_keys(self::MAIL_ENCRYPTIONS))],
                    'mail_username' => ['nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
                    'mail_from_address' => [Rule::requiredIf((bool) $values['mail_enabled']), 'nullable', 'email:rfc', 'max:255'],
                    'mail_verify_peer' => ['required', 'boolean'],
                    'siem_enabled' => ['required', 'boolean'],
                    'siem_host' => [Rule::requiredIf((bool) $values['siem_enabled']), 'nullable', 'string', 'max:253',
                        function (string $attribute, mixed $value, \Closure $fail): void {
                            if (filter_var($value, FILTER_VALIDATE_IP) === false && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                                $fail(__('Please enter a host name or IP address without protocol and path.'));
                            }
                        }],
                    'siem_port' => ['required', 'integer', 'between:1,65535'],
                    'siem_protocol' => ['required', Rule::in(array_keys(SiemForwarder::PROTOCOLS))],
                    'siem_format' => ['required', Rule::in(array_keys(SiemForwarder::FORMATS))],
                    'siem_verify_peer' => ['required', 'boolean'],
                    'mail_signature_html' => ['nullable', 'string', 'max:20000'],
                    'mail_footer_text' => ['nullable', 'string', 'max:500'],
                    'outline_enabled' => ['required', 'boolean'],
                    'api_enabled' => ['required', 'boolean'],
                    'outline_url' => [Rule::requiredIf((bool) $values['outline_enabled']), 'nullable', 'url:http,https', 'max:255', 'not_regex:/[\s@]/'],
                    'outline_public_collection_id' => ['nullable', 'uuid'],
                    'software_sync_enabled' => ['required', 'boolean'],
                    'advisory_check_enabled' => ['required', 'boolean'],
                    'cve_import_enabled' => ['required', 'boolean'],
                    'intune_enabled' => ['required', 'boolean'],
                    'intune_scripts_enabled' => ['required', 'boolean'],
                    'intune_sync_interval_minutes' => ['required', 'integer', Rule::in(array_keys(self::INTUNE_INTERVALS))],
                    'intune_tenant_id' => [Rule::requiredIf((bool) $values['intune_enabled']), 'nullable', 'uuid'],
                    'intune_client_id' => [Rule::requiredIf((bool) $values['intune_enabled']), 'nullable', 'uuid'],
                ])->validate() + Arr::only($values, [...self::brandingFileKeys(), 'entra_redirect_uri']);
                foreach (['show_app_name', 'show_app_name_documents', 'menu_icon_and_name', 'entra_enabled', 'entra_create_users', 'directory_enabled', 'invoice_mail_enabled', 'intune_enabled', 'intune_scripts_enabled', 'software_sync_enabled', 'advisory_check_enabled', 'cve_import_enabled', 'deadline_reminders_enabled', 'calendar_feed_enabled', 'advisory_tasks_enabled', 'outline_enabled', 'api_enabled', 'mail_enabled', 'mail_verify_peer', 'directory_sync_enabled', 'directory_auto_tasks_enabled', 'siem_enabled', 'siem_verify_peer'] as $key) {
                    $values[$key] = (bool) $values[$key];
                }
                foreach (['offer_validity_days', 'document_reminder_days', 'procurement_reminder_days', 'directory_port', 'intune_sync_interval_minutes', 'mail_port', 'directory_sync_interval_minutes', 'siem_port'] as $key) {
                    $values[$key] = (int) $values[$key];
                }
                $secrets = $record?->secrets ?? [];
                foreach (['entra_client_secret' => 'clear_entra_secret', 'directory_password' => 'clear_directory_password', 'invoice_mail_client_secret' => 'clear_invoice_mail_secret', 'intune_client_secret' => 'clear_intune_secret', 'outline_api_token' => 'clear_outline_token', 'mail_password' => 'clear_mail_password', 'nvd_api_key' => 'clear_nvd_api_key'] as $key => $clearKey) {
                    Validator::make($data, [$key => ['nullable', 'string', 'max:4096'], $clearKey => ['sometimes', 'boolean']])->validate();
                    if ($data[$clearKey] ?? false) {
                        $secrets[$key] = null;
                    } elseif (filled($data[$key] ?? null)) {
                        $secrets[$key] = $data[$key];
                    }
                }
                foreach (['entra_enabled' => 'entra_client_secret', 'directory_enabled' => 'directory_password', 'invoice_mail_enabled' => 'invoice_mail_client_secret', 'intune_enabled' => 'intune_client_secret', 'outline_enabled' => 'outline_api_token'] as $enabled => $key) {
                    $secret = array_key_exists($key, $secrets) ? $secrets[$key] : $this->secret($key);
                    if ($values[$enabled] && blank($secret)) {
                        throw ValidationException::withMessages([$key => __('Valid credentials are required to enable this.')]);
                    }
                }
                $values['mail_signature_html'] = blank($values['mail_signature_html']) ? null : MailTemplates::sanitizeHtml((string) $values['mail_signature_html']);
                $values['mail_footer_text'] = blank($values['mail_footer_text']) ? null : trim((string) $values['mail_footer_text']);
                $values['accent_color'] = ($data['remove_accent_color'] ?? false) || blank($values['accent_color']) ? null : strtolower((string) $values['accent_color']);
                foreach (['webapp_name', 'webapp_short_name', 'webapp_description'] as $key) {
                    $values[$key] = blank($values[$key]) ? null : trim((string) $values[$key]);
                }
                foreach (['webapp_theme_color', 'webapp_background_color'] as $key) {
                    $values[$key] = blank($values[$key]) ? null : strtolower((string) $values[$key]);
                }
                Validator::make($data, ['webapp_icon' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096', 'dimensions:min_width=512,min_height=512,ratio=1'], 'remove_webapp_icon' => ['sometimes', 'boolean']],
                    ['webapp_icon.dimensions' => __('The app icon must be square and at least 512 × 512 pixels.')])->validate();
                if (($data['webapp_icon'] ?? null) instanceof UploadedFile) {
                    foreach (WebAppIcon::resize($data['webapp_icon'], self::WEBAPP_ICON_SIZES) as $size => $png) {
                        $filename = Str::uuid().'.png';
                        Storage::disk('branding')->put($filename, $png);
                        $storedFiles[] = $filename;
                        $values['webapp_icon_'.$size] = $filename;
                    }
                } elseif ($data['remove_webapp_icon'] ?? false) {
                    $values = [...$values, ...array_fill_keys(self::webAppIconKeys(), null)];
                }
                foreach (self::LOGOS as $key) {
                    Validator::make($data, [$key => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'], 'remove_'.$key => ['sometimes', 'boolean']])->validate();
                    if (($data[$key] ?? null) instanceof UploadedFile) {
                        $filename = Str::uuid().'.'.$data[$key]->extension();
                        $data[$key]->storeAs('', $filename, 'branding');
                        $storedFiles[] = $filename;
                        $values[$key] = $filename;
                    } elseif ($data['remove_'.$key] ?? false) {
                        $values[$key] = null;
                    }
                }
                $changed = array_keys(array_filter($values, fn (mixed $value, string $key): bool => $value !== ($record?->values[$key] ?? $this->defaults()[$key] ?? null), ARRAY_FILTER_USE_BOTH));
                foreach ($secrets as $key => $value) {
                    if ($value !== ($record?->secrets[$key] ?? $this->secret($key))) {
                        $changed[] = $key;
                    }
                }
                $record ??= new ApplicationSetting;
                $record->saveForAdministration($actor, ['id' => 1, 'values' => $values, 'secrets' => $secrets,
                    'revision' => $expectedRevision + 1, 'updated_by_id' => $actor->id]);
                if ($changed !== []) {
                    activity('settings')->performedOn($record)->causedBy($actor)->event('updated')
                        ->withProperties(['changed_fields' => $changed])->log('Global settings changed');
                }
            }, 3);
        } catch (\Throwable $exception) {
            Storage::disk('branding')->delete($storedFiles);
            throw $exception;
        } finally {
            $this->loaded = false;
            $this->record = null;
        }
    }
}
