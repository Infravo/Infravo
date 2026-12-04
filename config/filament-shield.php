<?php

declare(strict_types=1);
use App\Filament\Pages\ApiTokens;
use App\Filament\Pages\Calendar;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FileManager;
use App\Filament\Pages\Settings;
use App\Filament\Pages\WorkflowRuns;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\CustomFields\CustomFieldResource;
use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use App\Filament\Resources\DeviceTypes\DeviceTypeResource;
use App\Filament\Resources\DirectoryUsers\DirectoryUserResource;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use App\Filament\Resources\IntuneScripts\IntuneScriptResource;
use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use App\Filament\Resources\InvoiceRoutingRules\InvoiceRoutingRuleResource;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\Resources\JobTitles\JobTitleResource;
use App\Filament\Resources\MailTemplates\MailTemplateResource;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Secrets\SecretResource;
use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Filament\Resources\Subnets\SubnetResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\TaskTemplates\TaskTemplateResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Vulnerabilities\VulnerabilityResource;
use App\Filament\Resources\Workflows\WorkflowResource;
use LaBoiteACode\FilamentLogsExplorer\Pages\LogsExplorer;
use Spiggle\DynamicFields\Licensing\Filament\Pages\ManageSpiggleLicenses;

return [

    /*
    |--------------------------------------------------------------------------
    | Shield Resource
    |--------------------------------------------------------------------------
    |
    | Here you may configure the built-in role management resource. You can
    | customize the URL, choose whether to show model paths, group it under
    | a cluster, and decide which permission tabs to display.
    |
    */

    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => true,
            // Dashboard widgets follow the read permission of their area (e.g. devices), not a permission of their own.
            'widgets' => false,
            'resources' => true,
            'custom_permissions' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When your application supports teams, Shield will automatically detect
    | and configure the tenant model during setup. This enables tenant-scoped
    | roles and permissions throughout your application.
    |
    */

    'tenant_model' => null,

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | This value contains the class name of your user model. This model will
    | be used for role assignments and must implement the HasRoles trait
    | provided by the Spatie\Permission package.
    |
    */

    'auth_provider_model' => 'App\\Models\\User',

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    |
    | Here you may define a super admin that has unrestricted access to your
    | application. You can choose to implement this via Laravel's gate system
    | or as a traditional role with all permissions explicitly assigned.
    |
    */

    'super_admin' => [
        'enabled' => true,
        'name' => 'super_admin',
        'define_via_gate' => true,
        'intercept_gate' => 'before',
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel User
    |--------------------------------------------------------------------------
    |
    | When enabled, Shield will create a basic panel user role that can be
    | assigned to users who should have access to your Filament panels but
    | don't need any specific permissions beyond basic authentication.
    |
    */

    'panel_user' => [
        'enabled' => true,
        'name' => 'panel_user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Builder
    |--------------------------------------------------------------------------
    |
    | You can customize how permission keys are generated to match your
    | preferred naming convention and organizational standards. Shield uses
    | these settings when creating permission names from your resources.
    |
    | Supported formats: snake, kebab, pascal, camel, upper_snake, lower_snake
    |
    | Note: The separator must not conflict with the case format's own
    | delimiter. For example, `_` cannot be used with snake/lower_snake/
    | upper_snake, and `-` cannot be used with kebab.
    |
    | When `format_custom_permission_keys` is true (default), custom
    | permissions defined below will have their keys formatted according to
    | the case setting. If your custom permissions come from external sources
    | (e.g. Terraform, Keycloak) and must remain unchanged, set this to false.
    | When using the separator in custom permission definitions, each segment
    | will be formatted independently (e.g. 'view:system_log' with pascal
    | case becomes 'View:SystemLog').
    |
    */

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        'format_custom_permission_keys' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | Shield can automatically generate Laravel policies for your resources.
    | Generated policies mirror each model's location: models under
    | app/Models map into the path below (keeping their nesting), models in
    | any other "Models" directory get a sibling "Policies" directory, and
    | vendor models fall back to the path below. When merge is enabled, the
    | methods below will be combined with any resource-specific methods you
    | define in the resources section.
    |
    */

    'policies' => [
        'path' => app_path('Policies'),
        // The role editor offers exactly the permissions listed under resources.manage; the policies are written by hand.
        'merge' => false,
        'generate' => false,
        'methods' => ['viewAny', 'view', 'create', 'update', 'delete'],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization
    |--------------------------------------------------------------------------
    |
    | Shield supports multiple languages out of the box. When enabled, you
    | can provide translated labels for permissions to create a more
    | localized experience for your international users.
    |
    */

    'localization' => [
        'enabled' => true,
        'key' => 'shield-permissions',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | Here you can fine-tune permissions for specific Filament resources.
    | Use the 'manage' array to override the default policy methods for
    | individual resources, giving you granular control over permissions.
    |
    */

    'resources' => [
        'subject' => 'model',
        // Only the actions each area really has; every listed permission takes effect.
        'manage' => [
            AssetResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'import', 'uploadAttachment', 'deleteAttachment'],
            AuditLogResource::class => ['viewAny', 'view'],
            BudgetResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            BudgetLineResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'import'],
            BudgetExpenseResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'uploadAttachment', 'deleteAttachment'],
            CalendarEventResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            ContractResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'import', 'uploadAttachment', 'deleteAttachment'],
            DepartmentResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            DeviceHandoverResource::class => ['viewAny', 'view', 'create', 'update', 'uploadAttachment'],
            DeviceTypeResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            DirectoryUserResource::class => ['viewAny', 'view'],
            ExternalServiceProviderResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            InvoiceRoutingRuleResource::class => ['viewAny', 'view', 'update', 'delete'],
            IpAddressResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'import'],
            MailTemplateResource::class => ['viewAny', 'view', 'update'],
            ProcurementRequestResource::class => ['create'],
            // Reading only: creating and changing roles stays with super admins.
            RoleResource::class => ['viewAny', 'view'],
            SoftwareProductResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            SubnetResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'import'],
            SupplierResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
            SupportTicketResource::class => ['viewAny', 'view', 'create', 'update', 'comment'],
            TaskResource::class => ['viewAny', 'view', 'create', 'update', 'delete', 'reorder'],
            TaskTemplateResource::class => ['viewAny', 'view', 'create', 'update', 'delete'],
        ],
        // Only for super admins (users, job titles with approval limits, automation that runs code, configuration),
        // or governed by other permissions: documents and the invoice inbox by the document permissions below,
        // vulnerabilities and advisories by the software permissions.
        'exclude' => [
            UserResource::class, JobTitleResource::class,
            WorkflowResource::class, SecretResource::class, IntuneScriptResource::class, CustomFieldResource::class,
            DocumentApprovalResource::class, InvoiceInboxItemResource::class,
            VulnerabilityResource::class, SoftwareAdvisoryMatchResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Most Filament pages only require view permissions. Pages listed in the
    | exclude array will be skipped during permission generation and won't
    | appear in your role management interface.
    |
    */

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        // Settings, files, logs, workflow runs and licences are for super admins; API tokens and the calendar follow other permissions.
        'exclude' => [
            Dashboard::class, Settings::class, FileManager::class, LogsExplorer::class, ManageSpiggleLicenses::class, WorkflowRuns::class,
            ApiTokens::class, Calendar::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    |
    | Like pages, widgets typically only need view permissions. Add widgets
    | to the exclude array if you don't want them to appear in your role
    | management interface.
    |
    */

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Permissions
    |--------------------------------------------------------------------------
    |
    | Sometimes you need permissions that don't map to resources, pages, or
    | widgets. Define any custom permissions here and they'll be available
    | when editing roles in your application.
    |
    | Keys are formatted per the Permission Builder settings above; set
    | permissions.format_custom_permission_keys to false to use them as-is.
    |
    */

    'custom_permissions' => [
        'Review:DocumentApproval' => 'Documents: IT review and further processing',
        'Approve:DocumentApproval' => 'Documents: assigned managing director approvals within the job title limit',
        'Account:DocumentApproval' => 'Documents: assigned invoices in accounting',
        'CreateOwn:ProcurementRequest' => 'Procurement: create and manage own requests',
        'Review:ProcurementRequest' => 'Procurement: IT review and account assignment',
        'Approve:ProcurementRequest' => 'Procurement: managing director approval',
        'Approve:SupportTicket' => 'Support: approve or reject assigned hardware requests',
        'ViewOwn:SupportTicket' => 'Support: view own tickets',
        'CreateOwn:SupportTicket' => 'Support: create own tickets',
        'CommentOwn:SupportTicket' => 'Support: comment on own tickets',
        'ViewAny:ExternalServiceContact' => 'Contact persons: list',
        'View:ExternalServiceContact' => 'Contact persons: view',
        'Create:ExternalServiceContact' => 'Contact persons: create',
        'Update:ExternalServiceContact' => 'Contact persons: edit',
        'Delete:ExternalServiceContact' => 'Contact persons: delete',
        'Export:AuditLog' => 'Audit log: export',
        'Verify:AuditLog' => 'Audit log: verify the hash chain',
        'Update:SystemUpdates' => 'System updates: install updates',
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity Discovery
    |--------------------------------------------------------------------------
    |
    | By default, Shield only looks for entities in your default Filament
    | panel. Enable these options if you're using multiple panels and want
    | Shield to discover entities across all of them.
    |
    */

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Policy
    |--------------------------------------------------------------------------
    |
    | Shield can automatically register a policy for role management itself.
    | This lets you control who can manage roles using Laravel's built-in
    | authorization system. Requires a RolePolicy class in your app.
    |
    */

    'register_role_policy' => true,

];
