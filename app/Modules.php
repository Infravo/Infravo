<?php

namespace App;

use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use App\Models\DeviceHandover;
use App\Models\DeviceType;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\IntuneScript;
use App\Models\InvoiceInboxItem;
use App\Models\InvoiceRoutingRule;
use App\Models\IpAddress;
use App\Models\ProcurementRequest;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\Vulnerability;
use Packstub\Flow\Models\Secret;
use Packstub\Flow\Models\Workflow;
use Packstub\Flow\Models\WorkflowRun;
use Packstub\Flow\Models\WorkflowVersion;

/**
 * The parts of Infravo an administrator can switch off under Settings → Modules. A switched-off module is closed for every
 * user, super admins included: its pages, navigation entries, dashboard widgets, calendar entries, API and MCP resources and
 * reminder e-mails disappear, because every permission check on its models is denied (see the gate in AppServiceProvider).
 * Its data is kept and is back as soon as the module is switched on again.
 */
final class Modules
{
    /** @var array<string, array{label:string, description:string, models:list<class-string>}> */
    public const array MODULES = [
        'devices' => ['label' => 'Devices', 'description' => 'Device inventory, handover protocols and device types.',
            'models' => [Asset::class, DeviceHandover::class, DeviceType::class]],
        'contracts' => ['label' => 'Contracts', 'description' => 'Contracts with notice periods, rates and charges.',
            'models' => [Contract::class, ContractRate::class, ContractCharge::class]],
        'suppliers' => ['label' => 'Suppliers and service providers', 'description' => 'Suppliers, external service providers and their contacts.',
            'models' => [Supplier::class, ExternalServiceProvider::class, ExternalServiceContact::class]],
        'tasks' => ['label' => 'Tasks', 'description' => 'Tasks and task templates.',
            'models' => [Task::class, TaskTemplate::class]],
        'tickets' => ['label' => 'Support tickets', 'description' => 'Support tickets in the IT app and the support portal, including ticket approvals.',
            'models' => [SupportTicket::class]],
        'procurement' => ['label' => 'Procurement requests', 'description' => 'Procurement and hardware requests in the IT app and the support portal.',
            'models' => [ProcurementRequest::class]],
        'documents' => ['label' => 'Document approvals', 'description' => 'Approval of quotes and other documents.',
            'models' => [DocumentApproval::class]],
        'ipam' => ['label' => 'IP Address Management', 'description' => 'Subnets and IP addresses.',
            'models' => [Subnet::class, IpAddress::class]],
        'software' => ['label' => 'Software and vulnerabilities', 'description' => 'Software, licenses, installations, vulnerability matches and the CVE catalog.',
            'models' => [SoftwareProduct::class, SoftwareLicense::class, SoftwareInstallation::class, SoftwareAdvisoryMatch::class, SecurityAdvisory::class, Vulnerability::class]],
        'budgets' => ['label' => 'Budgets', 'description' => 'Budgets, budget lines and expenses.',
            'models' => [Budget::class, BudgetLine::class, BudgetExpense::class]],
        'invoices' => ['label' => 'Invoice inbox', 'description' => 'Incoming invoices and their routing rules.',
            'models' => [InvoiceInboxItem::class, InvoiceRoutingRule::class]],
        'calendar' => ['label' => 'Calendar', 'description' => 'The calendar with its own events and the calendar subscription for Outlook.',
            'models' => [CalendarEvent::class]],
        'automation' => ['label' => 'Workflows and scripts', 'description' => 'Workflows, their runs and secrets, and Intune scripts.',
            'models' => [Workflow::class, WorkflowRun::class, WorkflowVersion::class, Secret::class, IntuneScript::class]],
    ];

    private static bool $bypassed = false;

    /** @var array<string, string|null> */
    private static array $modulesOf = [];

    public static function enabled(string $module): bool
    {
        return ! in_array($module, self::disabled(), true);
    }

    /** @return list<string> */
    public static function disabled(): array
    {
        $disabled = app(ApplicationSettings::class)->values()['disabled_modules'] ?? [];

        return is_array($disabled) ? array_values(array_intersect($disabled, array_keys(self::MODULES))) : [];
    }

    /** The module a model class, model or permission subject ("Asset" in "ViewAny:Asset") belongs to. */
    public static function of(object|string $subject): ?string
    {
        $class = is_object($subject) ? $subject::class : $subject;
        if (! array_key_exists($class, self::$modulesOf)) {
            self::$modulesOf[$class] = null;
            foreach (self::MODULES as $module => $definition) {
                foreach ($definition['models'] as $model) {
                    if ($class === $model || $class === class_basename($model) || (class_exists($class) && is_subclass_of($class, $model))) {
                        self::$modulesOf[$class] = $module;
                        break 2;
                    }
                }
            }
        }

        return self::$modulesOf[$class];
    }

    /**
     * Gate callback that runs before all others: denies every ability on a model of a switched-off module, and every
     * permission of the form "Action:Model" for one. Returns null otherwise so the normal checks decide.
     *
     * @param  array<int, mixed>  $arguments
     */
    public static function gate(mixed $user, string $ability, array $arguments = []): ?bool
    {
        if (self::$bypassed || self::disabled() === []) {
            return null;
        }
        $subject = $arguments[0] ?? null;
        if (! is_object($subject) && ! is_string($subject)) {
            $subject = null;
        }
        if ($subject === null && preg_match('/^[A-Za-z]+:([A-Za-z]+)$/', $ability, $match) === 1) {
            $subject = $match[1];
        }
        $module = $subject === null ? null : self::of($subject);

        return $module !== null && ! self::enabled($module) ? false : null;
    }

    /**
     * Runs the callback with the module check suspended, for references to existing records: a contract can keep pointing
     * at a supplier while the supplier module is switched off.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function bypass(callable $callback): mixed
    {
        $previous = self::$bypassed;
        self::$bypassed = true;
        try {
            return $callback();
        } finally {
            self::$bypassed = $previous;
        }
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_map(fn (array $module): string => __($module['label']), self::MODULES);
    }

    /** @return array<string, string> */
    public static function descriptions(): array
    {
        return array_map(fn (array $module): string => __($module['description']), self::MODULES);
    }
}
