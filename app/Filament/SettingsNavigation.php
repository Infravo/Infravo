<?php

namespace App\Filament;

use App\ApplicationSettings;
use App\Filament\Pages\FileManager;
use App\Filament\Pages\Settings;
use App\Filament\Pages\SystemUpdates;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\CustomFields\CustomFieldResource;
use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\DeviceTypes\DeviceTypeResource;
use App\Filament\Resources\InvoiceRoutingRules\InvoiceRoutingRuleResource;
use App\Filament\Resources\JobTitles\JobTitleResource;
use App\Filament\Resources\MailTemplates\MailTemplateResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\TaskTemplates\TaskTemplateResource;
use App\Filament\Resources\Users\UserResource;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use LaBoiteACode\FilamentLogsExplorer\Pages\LogsExplorer;
use Rmsramos\Activitylog\Resources\Activitylog\ActivitylogResource;

use function Filament\Support\original_request;

class SettingsNavigation
{
    /** @return list<array{component:class-string,label:string,group:string,section?:string,icon?:string}> */
    private static function sections(): array
    {
        return [
            ['component' => SystemUpdates::class, 'label' => __('System updates'), 'group' => __('System settings')],
            ...collect(Settings::SECTIONS)->map(fn (array $section, string $key): array => [
                'component' => Settings::class, 'label' => __($section['label']),
                'group' => in_array($key, ['sso', 'invoices', 'intune', 'knowledge', 'smtp', 'siem', 'api'], true) ? __('Integrations') : __('System settings'),
                'section' => $key, 'icon' => $section['icon'],
            ])->values()->all(),
            ['component' => MailTemplateResource::class, 'label' => __('E-mail templates'), 'group' => __('System settings')],
            ['component' => UserResource::class, 'label' => __('Users'), 'group' => __('Users & permissions')],
            ['component' => DepartmentResource::class, 'label' => __('Departments'), 'group' => __('Users & permissions')],
            ['component' => JobTitleResource::class, 'label' => __('Job titles'), 'group' => __('Users & permissions')],
            ['component' => RoleResource::class, 'label' => __('Roles'), 'group' => __('Users & permissions')],
            ['component' => InvoiceRoutingRuleResource::class, 'label' => __('Invoice routing rules'), 'group' => __('Data')],
            ['component' => DeviceTypeResource::class, 'label' => __('Device types'), 'group' => __('Data')],
            ['component' => TaskTemplateResource::class, 'label' => __('Task templates'), 'group' => __('Data')],
            ['component' => CustomFieldResource::class, 'label' => __('Custom fields'), 'group' => __('Data')],
            ['component' => FileManager::class, 'label' => __('Files'), 'group' => __('Data')],
            ['component' => AuditLogResource::class, 'label' => __('Audit log'), 'group' => __('Logs')],
            ['component' => ActivitylogResource::class, 'label' => __('Change logs'), 'group' => __('Logs')],
            ['component' => LogsExplorer::class, 'label' => __('Application logs'), 'group' => __('Logs')],
        ];
    }

    /** @return list<array{component:class-string,label:string,group:string,section?:string,icon?:string}> */
    private static function accessibleSections(): array
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $user = auth()->user();
        if ($panel->getId() !== 'infravo' || $user === null || ! $user->canAccessPanel($panel)) {
            return [];
        }

        return array_values(array_filter(self::sections(), function (array $section) use ($user): bool {
            return $section['component'] === Settings::class
                ? ApplicationSettings::canManage($user)
                : $section['component']::canAccess();
        }));
    }

    public static function canAccess(): bool
    {
        return self::accessibleSections() !== [];
    }

    /** "Settings" opens the first settings page; System updates sits on top of the menu but is not where Settings starts. */
    public static function landingUrl(): string
    {
        $sections = self::accessibleSections();
        $section = collect($sections)->first(fn (array $section): bool => $section['component'] !== SystemUpdates::class) ?? $sections[0] ?? null;

        return $section === null ? Settings::getUrl() : $section['component']::getUrl();
    }

    /** @param array{component:class-string,label:string,group:string,section?:string,icon?:string} $section */
    private static function isActive(array $section): bool
    {
        $pattern = $section['component']::getNavigationItemActiveRoutePattern();

        return original_request()->routeIs($pattern)
            && (! isset($section['section']) || Settings::resolveSection(original_request()->query('section')) === $section['section']);
    }

    public static function isCurrentRequest(): bool
    {
        return Filament::getCurrentOrDefaultPanel()->getId() === 'infravo'
            && collect(self::sections())->contains(fn (array $section): bool => self::isActive($section));
    }

    /**
     * Every page in the settings area starts its breadcrumbs with "Settings", so the header has the same height on all of them.
     *
     * @param  array<int|string, string>  $breadcrumbs
     * @return array<int|string, string>
     */
    public static function breadcrumbs(array $breadcrumbs): array
    {
        if ($breadcrumbs === []) {
            $current = collect(self::accessibleSections())->first(fn (array $section): bool => self::isActive($section));
            $breadcrumbs = $current === null ? [] : [$current['label']];
        }

        $landingUrl = self::landingUrl();

        return [...(array_key_exists($landingUrl, $breadcrumbs) ? [__('Settings')] : [$landingUrl => __('Settings')]), ...$breadcrumbs];
    }

    /** @return list<NavigationGroup>|null */
    public static function forPage(Page $page): ?array
    {
        if (Filament::getCurrentOrDefaultPanel()->getId() !== 'infravo') {
            return null;
        }
        $component = $page instanceof ResourcePage ? $page::getResource() : $page::class;
        if (! collect(self::sections())->contains(fn (array $section): bool => $section['component'] === $component
            || ($page instanceof ResourcePage && is_a($section['component'], $component, true)))) {
            return null;
        }

        $groups = [];
        foreach (self::accessibleSections() as $section) {
            $groups[$section['group']][] = NavigationItem::make($section['label'])
                ->key($section['component'].($section['section'] ?? ''))->icon($section['icon'] ?? $section['component']::getNavigationIcon())
                ->url(isset($section['section']) ? Settings::sectionUrl($section['section']) : $section['component']::getUrl())
                ->isActiveWhen(fn (): bool => self::isActive($section));
        }

        return collect($groups)->map(fn (array $items, string $label): NavigationGroup => NavigationGroup::make($label)->items($items)->collapsible(false))->values()->all();
    }
}
