<?php

namespace App\Providers;

use App\ApplicationSettings;
use App\DocumentAccess;
use App\DomainAccess;
use App\Eur;
use App\Filament\FileExplorer;
use App\Filament\RecordContextMenus;
use App\Filament\ResizableTables;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\Resources\JobTitles\JobTitleResource;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\Subnets\SubnetResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\TableAppearance;
use App\Http\Controllers\OperationsMediaController;
use App\Http\Responses\PanelLoginResponse;
use App\IpAllocation;
use App\LicenseBalances;
use App\LocalDate;
use App\Locales;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use App\Models\DeviceHandover;
use App\Models\DeviceType;
use App\Models\DirectoryUser;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\IntuneScript;
use App\Models\InvoiceInboxItem;
use App\Models\IpAddress;
use App\Models\JobTitle;
use App\Models\MailTemplate;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Models\Vulnerability;
use App\Modules;
use App\Policies\ActivityPolicy;
use App\Policies\AssetPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\BudgetExpensePolicy;
use App\Policies\BudgetLinePolicy;
use App\Policies\BudgetPolicy;
use App\Policies\CalendarEventPolicy;
use App\Policies\ContractPolicy;
use App\Policies\DeviceHandoverPolicy;
use App\Policies\DeviceTypePolicy;
use App\Policies\DirectoryUserPolicy;
use App\Policies\DocumentApprovalPolicy;
use App\Policies\DynamicFieldsAdministrationPolicy;
use App\Policies\ExternalServiceContactPolicy;
use App\Policies\ExternalServiceProviderPolicy;
use App\Policies\FlowAdministrationPolicy;
use App\Policies\InvoiceInboxItemPolicy;
use App\Policies\IpAddressPolicy;
use App\Policies\JobTitlePolicy;
use App\Policies\MailTemplatePolicy;
use App\Policies\ProcurementRequestPolicy;
use App\Policies\RolePolicy;
use App\Policies\SoftwareAdvisoryMatchPolicy;
use App\Policies\SoftwareInstallationPolicy;
use App\Policies\SoftwareLicensePolicy;
use App\Policies\SoftwareProductPolicy;
use App\Policies\SubnetPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\SupportTicketPolicy;
use App\Policies\TaskPolicy;
use App\Policies\TaskTemplatePolicy;
use App\Policies\UserPolicy;
use App\Policies\VulnerabilityPolicy;
use App\ProcurementAccess;
use App\ProcurementStatus;
use App\Services\Audit\AuditEventSubscriber;
use App\Services\Directory\DirectorySource;
use App\Services\Directory\LdapDirectorySource;
use App\Services\Entra\ProfilePhotos;
use App\Spatie5ActivitySource;
use App\SupportAccess;
use App\UserAdministration;
use Ardavan\FilamentFileExplorer\Http\Controllers\MediaController;
use BladeUI\Icons\Factory as IconFactory;
use DutchCodingCompany\FilamentSocialite\Events\Login as SocialiteSignIn;
use DutchCodingCompany\FilamentSocialite\Events\UserNotAllowed as SocialiteSignInRefused;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use LaBoiteACode\FilamentActivityTimeline\ActivityTimeline;
use LaBoiteACode\FilamentActivityTimeline\Presentation\AttributePresentation;
use LaBoiteACode\FilamentActivityTimeline\Sources\SpatieActivitySource;
use Livewire\Livewire;
use Packstub\Flow\Models\Secret;
use Packstub\Flow\Models\Workflow;
use Packstub\Flow\Models\WorkflowRun;
use Packstub\Flow\Models\WorkflowVersion;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider;
use Spatie\Activitylog\Models\Activity;
use Spiggle\DynamicFields\Models\CustomField;
use Symfony\Component\Mime\Address;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Livewire::componentHook(ResizableTables::class);
        // Own SVG icons as "infravo-<file>", e.g. the Microsoft logo on the Entra sign-in button.
        $this->callAfterResolving(IconFactory::class, fn (IconFactory $icons) => $icons->add('infravo', ['path' => resource_path('svg'), 'prefix' => 'infravo']));
        $this->app->scoped(ApplicationSettings::class);
        // Registered as the gate is created, so it runs before the permission and super admin checks packages add later.
        $this->app->extend(GateContract::class, fn (GateContract $gate): GateContract => $gate->before(Modules::gate(...)));
        $this->app->scoped(LicenseBalances::class);
        $this->app->bind(DirectorySource::class, fn (): DirectorySource => new LdapDirectorySource(app(ApplicationSettings::class)->directory(), (string) app(ApplicationSettings::class)->values()['directory_user_filter']));
        $this->app->extend('mail.manager', function (MailManager $manager): MailManager {
            app(ApplicationSettings::class)->applyMail($manager);

            return $manager;
        });
        $this->app->bind(LoginResponse::class, PanelLoginResponse::class);
        $this->app->bind(MediaController::class, OperationsMediaController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentTimezone::set(LocalDate::timezone());
        Password::defaults(fn (): Password => Password::min(12)->max(255));
        Queue::before(function (): void {
            app(ApplicationSettings::class)->applyMail();
            Locales::use(Locales::default());
        });
        Event::listen(CommandStarting::class, function (): void {
            try {
                Locales::use(Locales::default());
            } catch (Throwable) {
                // Commands such as view:cache also run while building the image, without a database.
            }
        });
        Event::subscribe(AuditEventSubscriber::class);
        Event::listen(SocialiteSignIn::class, function (SocialiteSignIn $event): void {
            $user = $event->socialiteUser->getUser();
            if (! $user instanceof User || ! is_string($event->oauthUser->token ?? null) || ! ProfilePhotos::enabled()) {
                return;
            }
            try {
                app(ProfilePhotos::class)->syncFromSignIn($user, $event->oauthUser->token);
            } catch (Throwable) {
                // A missing profile photo must never break the sign-in.
            }
        });
        // The refused Microsoft account's object ID is what an administrator needs for infravo:link-sso.
        Event::listen(SocialiteSignInRefused::class, fn (SocialiteSignInRefused $event) => Log::warning('SSO sign-in refused: the account is not linked to a user with access to this panel.', [
            'provider' => request()->route('provider'), 'subject' => $event->oauthUser->getId(), 'email' => $event->oauthUser->getEmail(), 'path' => request()->path(),
        ]));
        Table::configureUsing(fn (Table $table) => $table->defaultPaginationPageOption(25)->defaultDateDisplayFormat(fn (): string => Locales::dateFormat())->defaultDateTimeDisplayFormat(fn (): string => Locales::dateTimeFormat()));
        Schema::configureUsing(fn (Schema $schema) => $schema->defaultDateDisplayFormat(fn (): string => Locales::dateFormat())->defaultDateTimeDisplayFormat(fn (): string => Locales::dateTimeFormat()));
        DatePicker::configureUsing(fn (DatePicker $picker) => $picker->displayFormat(fn (): string => Locales::dateFormat())->locale(fn (): string => Locales::current()));
        // Tab bars wider than their space scroll sideways; a normal mouse wheel scrolls them too, until either end is reached.
        Tabs::configureUsing(fn (Tabs $tabs) => $tabs->extraAttributes([
            'class' => 'infravo-segmented',
            'x-on:wheel' => "const bar = \$el.querySelector(':scope > .fi-tabs'); const step = \$event.deltaY; if (bar && step !== 0 && Math.abs(step) > Math.abs(\$event.deltaX) && (step > 0 ? bar.scrollLeft + bar.clientWidth < bar.scrollWidth - 1 : bar.scrollLeft > 0)) { bar.scrollLeft += step; \$event.preventDefault(); }",
        ], merge: true));
        TextInput::configureUsing(fn (TextInput $input) => $input->inlinePrefix()->inlineSuffix());
        Select::configureUsing(fn (Select $select) => $select->native(false)->selectablePlaceholder(fn (Select $field): bool => ! $field->isRequired()));
        Textarea::configureUsing(fn (Textarea $textarea) => $textarea->autosize()->rows(1));
        Field::configureUsing(fn (Field $field) => $field->validationAttribute(fn (Field $component): string => ($label = $component->getLabel()) instanceof Htmlable ? $component->getDefaultLabel() : (string) $label));
        Activity::creating(function (Activity $activity): void {
            // activity_log.subject_id is numeric; MySQL would reject UUID keys (e.g. workflows) and drop the entry.
            if ($activity->subject_id !== null && ! ctype_digit((string) $activity->subject_id)) {
                $activity->properties = collect($activity->properties)->put('subject_key', (string) $activity->subject_id);
                $activity->subject_id = null;
            }
            $via = request()->attributes->get('infravo.via');
            if ($via !== null) {
                $activity->properties = collect($activity->properties)->put('via', $via)->put('token', request()->user()?->currentAccessToken()?->name);
            }
        });
        RateLimiter::for('infravo-api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->user()?->currentAccessToken()?->getKey() ?? $request->ip()));
        Activity::created(AuditEventSubscriber::mirrorActivity(...));
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $senders = $event->message->getFrom();
            if (count($senders) === 1 && $senders[0]->getAddress() === config('mail.from.address')) {
                $event->message->from(new Address($senders[0]->getAddress(), app(ApplicationSettings::class)->name()));
            }
        });

        RecordContextMenus::register();
        TableAppearance::register();

        Livewire::addNamespace('filament-file-explorer',
            viewPath: base_path('vendor/ardavan/filament-file-explorer/resources/views/livewire'),
            classNamespace: 'App\\Filament',
        );
        Livewire::component('filament-file-explorer::file-explorer', FileExplorer::class);
        Livewire::component('filament-file-explorer.file-explorer', FileExplorer::class);

        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(Budget::class, BudgetPolicy::class);
        Gate::policy(BudgetLine::class, BudgetLinePolicy::class);
        Gate::policy(BudgetExpense::class, BudgetExpensePolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(ExternalServiceProvider::class, ExternalServiceProviderPolicy::class);
        Gate::policy(ExternalServiceContact::class, ExternalServiceContactPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(ProcurementRequest::class, ProcurementRequestPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(JobTitle::class, JobTitlePolicy::class);
        Gate::policy(DeviceType::class, DeviceTypePolicy::class);
        Gate::policy(TaskTemplate::class, TaskTemplatePolicy::class);
        Gate::policy(MailTemplate::class, MailTemplatePolicy::class);
        Gate::policy(DirectoryUser::class, DirectoryUserPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(DocumentApproval::class, DocumentApprovalPolicy::class);
        Gate::policy(InvoiceInboxItem::class, InvoiceInboxItemPolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(SoftwareProduct::class, SoftwareProductPolicy::class);
        Gate::policy(SoftwareInstallation::class, SoftwareInstallationPolicy::class);
        Gate::policy(SoftwareLicense::class, SoftwareLicensePolicy::class);
        Gate::policy(DeviceHandover::class, DeviceHandoverPolicy::class);
        Gate::policy(SoftwareAdvisoryMatch::class, SoftwareAdvisoryMatchPolicy::class);
        Gate::policy(Vulnerability::class, VulnerabilityPolicy::class);
        Gate::policy(CalendarEvent::class, CalendarEventPolicy::class);

        Activity::addGlobalScope('operations_visibility', function (Builder $query): void {
            $user = auth()->user();
            if ($user === null || $user->hasRole('super_admin')) {
                return;
            }
            $blocked = array_values(array_filter(DomainAccess::MODELS, fn (string $model): bool => ! DomainAccess::canRead($model, $user)));
            if (! DocumentAccess::canReview($user)) {
                $blocked[] = InvoiceInboxItem::class;
            }
            if (! DomainAccess::canRead(Contract::class, $user)) {
                $blocked[] = ContractRate::class;
            }
            if (! DomainAccess::canRead(BudgetExpense::class, $user)) {
                $blocked[] = ContractCharge::class;
            }
            if (! DomainAccess::canRead(SoftwareProduct::class, $user)) {
                $blocked[] = SoftwareLicense::class;
            }
            if (! UserAdministration::canManage($user)) {
                $blocked[] = JobTitle::class;
                $blocked[] = DeviceType::class;
                $blocked[] = TaskTemplate::class;
                $blocked[] = MailTemplate::class;
                $blocked[] = ApplicationSetting::class;
            }
            if (! SupportAccess::canReadAll($user)) {
                $blocked[] = SupportTicket::class;
            }
            if ($blocked !== []) {
                $query->where(fn ($q) => $q->whereNull('subject_type')->orWhereNotIn('subject_type', $blocked));
            }
        });

        Activity::addGlobalScope('procurement_visibility', function (Builder $query): void {
            $user = auth()->user();
            if ($user === null || ProcurementAccess::canReadAll($user)) {
                return;
            }
            $query->where(fn (Builder $nested) => $nested->whereNull('subject_type')->orWhere('subject_type', '!=', ProcurementRequest::class)
                ->orWhere(fn (Builder $own) => $own->where('subject_type', ProcurementRequest::class)
                    ->whereIn('subject_id', ProcurementRequest::where('requester_id', $user->id)->select('id'))));
        });

        Activity::addGlobalScope('document_visibility', function (Builder $query): void {
            $user = auth()->user();
            if ($user === null || DocumentAccess::canReview($user)) {
                return;
            }
            $query->where(fn (Builder $scope) => $scope->whereNull('subject_type')->orWhere('subject_type', '!=', DocumentApproval::class)
                ->orWhere(fn (Builder $documents) => $documents->where('subject_type', DocumentApproval::class)
                    ->whereIn('subject_id', DocumentAccess::query(DocumentApproval::query(), $user)->select('id'))));
        });

        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(Subnet::class, SubnetPolicy::class);
        Gate::policy(IpAddress::class, IpAddressPolicy::class);
        Gate::policy(Workflow::class, FlowAdministrationPolicy::class);
        Gate::policy(IntuneScript::class, FlowAdministrationPolicy::class);
        Gate::policy(WorkflowRun::class, FlowAdministrationPolicy::class);
        Gate::policy(WorkflowVersion::class, FlowAdministrationPolicy::class);
        Gate::policy(Secret::class, FlowAdministrationPolicy::class);
        Gate::policy(CustomField::class, DynamicFieldsAdministrationPolicy::class);

        $this->presentActivityTimelines();
        Event::listen(LocaleUpdated::class, fn () => $this->presentActivityTimelines());

        ActivityTimeline::registerSource('spatie', fn (): Spatie5ActivitySource => new Spatie5ActivitySource(
            SpatieActivitySource::make(),
        ));

        Event::listen(SocialiteWasCalled::class, function (SocialiteWasCalled $event): void {
            $event->extendSocialite('microsoft', Provider::class);
        });
    }

    /**
     * Labels for the change history. Registered again whenever the language changes, because the timeline keeps plain strings.
     */
    private function presentActivityTimelines(): void
    {
        ActivityTimeline::forModel(User::class)->resource(UserResource::class)
            ->label(__('User'))->pluralLabel(__('Users'))
            ->attributeLabels(['name' => __('Name'), 'email' => __('E-mail address'), 'is_service_account' => __('Service account'), 'job_title_id' => __('Job title (ID)'), 'support_approver_id' => __('Manager (ID)')]);
        ActivityTimeline::forModel(JobTitle::class)->resource(JobTitleResource::class)
            ->label(__('Job title'))->pluralLabel(__('Job titles'))->attributeLabels(['name' => __('Job title'), 'approval_revision' => __('Limit version')])
            ->attributes(['approval_limit_cents' => AttributePresentation::make(__('Net approval limit per order'))->formatUsing(fn ($value): string => Eur::format((int) $value))]);

        ActivityTimeline::forModel(Subnet::class)->resource(SubnetResource::class)
            ->label(__('Subnet'))->pluralLabel(__('Subnets'))
            ->attributeLabels(['name' => __('Name'), 'cidr' => 'CIDR', 'location' => __('Location'), 'description' => __('Description')])
            ->attributes([
                'allocation_ranges' => AttributePresentation::make(__('IP allocation ranges'))->formatUsing(fn (mixed $value): string => IpAllocation::describe($value)),
                'device_type_codes' => AttributePresentation::make(__('Device types'))->formatUsing(fn (mixed $value): string => DeviceType::describe($value)),
            ]);
        ActivityTimeline::forModel(IpAddress::class)->resource(IpAddressResource::class)
            ->label(__('IP address'))->pluralLabel(__('IP addresses'))
            ->attributeLabels(['address' => __('IP address'), 'hostname' => __('Hostname'), 'mac_address' => __('MAC address'), 'note' => __('Note')])
            ->attributes([
                'status' => AttributePresentation::make(__('Status'))->map(Locales::labels(IpAddress::STATUSES)),
                'allocation_type' => AttributePresentation::make(__('Allocation type'))->map(Locales::labels(IpAddress::ALLOCATION_TYPES)),
                'subnet_id' => AttributePresentation::make(__('Subnet'))->relationship('subnet', 'cidr'),
            ]);

        ActivityTimeline::forModel(Supplier::class)->resource(SupplierResource::class)
            ->label(__('Supplier'))->pluralLabel(__('Suppliers'))
            ->attributeLabels(['name' => __('Company name'), 'vat_id' => __('VAT ID'), 'customer_number' => __('Customer number'), 'contact_name' => __('Contact person'), 'email' => __('E-mail'), 'phone' => __('Phone'), 'website' => __('Website'), 'address' => __('Address'), 'note' => __('Note')]);

        ActivityTimeline::forModel(ExternalServiceProvider::class)->resource(ExternalServiceProviderResource::class)
            ->label(__('External service provider'))->pluralLabel(__('External service providers'))
            ->attributeLabels(['name' => __('Company name'), 'specialty' => __('Service / specialty'), 'email' => __('Central e-mail'), 'phone' => __('Phone'), 'website' => __('Website'), 'address' => __('Address'), 'note' => __('Note')]);
        ActivityTimeline::forModel(ExternalServiceContact::class)->label(__('Contact person'))->pluralLabel(__('Contact persons'))
            ->attributeLabels(['name' => __('Name'), 'role' => __('Function / role'), 'email' => __('E-mail'), 'phone' => __('Phone'), 'mobile' => __('Mobile number'), 'note' => __('Note')])
            ->attributes(['external_service_provider_id' => AttributePresentation::make(__('Company'))->relationship('provider', 'name')]);

        ActivityTimeline::forModel(CalendarEvent::class)->resource(CalendarEventResource::class)->label(__('Event'))->pluralLabel(__('Events'))
            ->attributeLabels(['title' => __('Title'), 'description' => __('Description'), 'location' => __('Place'), 'starts_on' => __('Start'), 'ends_on' => __('End'), 'starts_time' => __('From'), 'ends_time' => __('To')])
            ->attributes([
                'category' => AttributePresentation::make(__('Category'))->map(Locales::labels(CalendarEvent::CATEGORIES)),
                'asset_id' => AttributePresentation::make(__('Device'))->relationship('asset', 'name'),
            ]);

        ActivityTimeline::forModel(Task::class)->resource(TaskResource::class)->label(__('Task'))->pluralLabel(__('Tasks'))
            ->attributeLabels(['title' => __('Title'), 'description' => __('Description'), 'due_on' => __('Due on'), 'position' => __('Card order')])
            ->attributes([
                'status' => AttributePresentation::make(__('Status'))->map(Locales::labels(Task::STATUSES)),
                'priority' => AttributePresentation::make(__('Priority'))->map(Locales::labels(Task::PRIORITIES)),
                'assignee_id' => AttributePresentation::make(__('Responsible person'))->relationship('assignee', 'name'),
            ]);

        ActivityTimeline::forModel(Asset::class)->resource(AssetResource::class)->label(__('Inventory device'))->pluralLabel(__('Inventory devices'))
            ->attributeLabels([
                'asset_tag' => __('Asset tag'), 'name' => __('Device name'), 'manufacturer' => __('Manufacturer'), 'model' => __('Model'),
                'serial_number' => __('Serial number'), 'location' => __('Location'), 'assigned_to' => __('Responsible person'), 'department' => __('Department'),
                'network_name' => __('Network name'), 'mac_address_lan' => __('MAC address LAN'), 'mac_address_wlan' => __('MAC address WLAN'),
                'mac_address_dock' => __('MAC address dock'), 'included_accessories' => __('Included accessories'),
                'purchased_on' => __('Purchase date'), 'warranty_until' => __('Warranty until'), 'support_until' => __('Support until'),
                'ip_address_id' => __('Primary IP (ID)'), 'note' => __('Note'),
            ])->attributes([
                'category' => AttributePresentation::make(__('Device type'))->formatUsing(fn ($value): string => DeviceType::query()->where('code', $value)->value('name') ?? (string) $value),
                'status' => AttributePresentation::make(__('Status'))->map(Locales::labels(Asset::STATUSES)),
                'purchase_cost_cents' => AttributePresentation::make(__('Purchase cost'))->formatUsing(fn ($value) => $value === null ? '—' : Eur::format((int) $value)),
            ]);
        ActivityTimeline::forModel(Contract::class)->resource(ContractResource::class)->label(__('Contract'))->pluralLabel(__('Contracts'))
            ->attributeLabels([
                'contract_number' => __('Contract reference'), 'name' => __('Designation'), 'provider' => __('Provider'),
                'starts_on' => __('Start'), 'minimum_term_ends_on' => __('Minimum term until'), 'ends_on' => __('End'), 'notice_months' => __('Notice period (months)'),
                'renewal_months' => __('Renewal (months)'), 'asset_id' => __('Inventory device (ID)'), 'note' => __('Note'),
            ])->attributes([
                'type' => AttributePresentation::make(__('Contract type'))->map(Locales::labels(Contract::TYPES)),
                'status' => AttributePresentation::make(__('Status'))->map(Locales::labels(Contract::STATUSES)),
                'billing_interval' => AttributePresentation::make(__('Payment interval'))->map(Locales::labels(Contract::INTERVALS)),
                'amount_cents' => AttributePresentation::make(__('Amount per interval'))->formatUsing(fn ($value) => Eur::format((int) $value)),
            ]);
        ActivityTimeline::forModel(Budget::class)->resource(BudgetResource::class)->label(__('Annual budget'))->pluralLabel(__('Annual budgets'))
            ->attributeLabels(['year' => __('Fiscal year'), 'name' => __('Designation'), 'note' => __('Note')]);
        ActivityTimeline::forModel(BudgetLine::class)->resource(BudgetLineResource::class)->label(__('Budget line'))->pluralLabel(__('Budget lines'))
            ->attributeLabels(['budget_id' => __('Annual budget (ID)'), 'code' => __('Line code'), 'name' => __('Designation'), 'contract_id' => __('Contract (ID)'), 'note' => __('Note')])
            ->attributes([
                'category' => AttributePresentation::make(__('Cost category'))->map(Locales::labels(BudgetLine::CATEGORIES)),
                'planned_cents' => AttributePresentation::make(__('Planned amount'))->formatUsing(fn ($value) => Eur::format((int) $value)),
            ]);
        ActivityTimeline::forModel(BudgetExpense::class)->resource(BudgetExpenseResource::class)->label(__('Actual expense'))->pluralLabel(__('Actual expenses'))
            ->attributeLabels(['budget_line_id' => __('Budget line (ID)'), 'name' => __('Designation'), 'spent_on' => __('Expense date'), 'reference' => __('Receipt / reference'), 'note' => __('Note')])
            ->attributes(['amount_cents' => AttributePresentation::make(__('Amount'))->formatUsing(fn ($value) => Eur::format((int) $value))]);

        ActivityTimeline::forModel(SupportTicket::class)->resource(SupportTicketResource::class)
            ->label(__('Ticket'))->pluralLabel(__('Tickets'))
            ->attributeLabels(['subject' => __('Subject'), 'assignee_id' => __('Responsible (ID)'), 'approver_id' => __('Head of department (ID)'), 'approval_revision' => __('Request version'), 'approval_decided_by' => __('Decided by (ID)')])
            ->attributes([
                'status' => AttributePresentation::make(__('Status'))->map(Locales::labels(SupportTicket::STATUSES)),
                'category' => AttributePresentation::make(__('Category'))->map(Locales::labels(SupportTicket::CATEGORIES)),
                'approval_status' => AttributePresentation::make(__('Hardware approval'))->map(Locales::labels(SupportTicket::APPROVAL_STATUSES)),
                'priority' => AttributePresentation::make(__('Priority'))->map(Locales::labels(SupportTicket::PRIORITIES)),
            ]);

        ActivityTimeline::forModel(DocumentApproval::class)
            ->resource(DocumentApprovalResource::class)
            ->label(__('Document approval'))->pluralLabel(__('Document approvals'))
            ->attributeLabels(['title' => __('Designation'), 'supplier_name' => __('Provider'), 'reference' => __('Document number'),
                'revision' => __('Review revision'), 'valid_until' => __('Quote valid until'), 'review_due_on' => __('Internal review deadline'), 'approver_id' => __('Managing director approval (ID)')])
            ->attributes(['status' => AttributePresentation::make(__('Status'))->map(Locales::labels(DocumentApproval::STATUSES)),
                'net_cents' => AttributePresentation::make(__('Net amount'))->formatUsing(fn ($value): string => Eur::format((int) $value)),
                'gross_cents' => AttributePresentation::make(__('Gross amount'))->formatUsing(fn ($value): string => Eur::format((int) $value))]);

        ActivityTimeline::forModel(ProcurementRequest::class)
            ->resource(ProcurementRequestResource::class)
            ->label(__('Procurement request'))->pluralLabel(__('Procurement requests'))
            ->attributeLabels(['title' => __('Requirement'), 'justification' => __('Justification'), 'required_date' => __('Required by'), 'priority' => __('Priority'), 'support_ticket_id' => __('Hardware request')])
            ->attributes(['status' => AttributePresentation::make(__('Status'))->map(collect(ProcurementStatus::cases())->mapWithKeys(fn ($status): array => [$status->value => $status->getLabel()])->all())]);
    }
}
