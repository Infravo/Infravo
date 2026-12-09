<?php

namespace App\Api;

use App\Api\Resources\AssetsDefinition;
use App\Api\Resources\GenericDefinition;
use App\Api\Resources\IpAddressesDefinition;
use App\Api\Resources\SoftwareInstallationsDefinition;
use App\Api\Resources\SuppliersDefinition;
use App\Api\Resources\SupportTicketCommentsDefinition;
use App\Api\Resources\SupportTicketsDefinition;
use App\DocumentAccess;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\Department;
use App\Models\DeviceHandover;
use App\Models\DeviceType;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\InvoiceInboxItem;
use App\Models\ProcurementRequest;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Task;
use App\Models\User;
use App\Models\Vulnerability;
use App\ProcurementAccess;
use InvalidArgumentException;

final class ResourceRegistry
{
    private const array TIMESTAMPS = ['created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @var array<string, ApiResourceDefinition>|null */
    private ?array $definitions = null;

    /** @return list<ApiResourceDefinition> */
    private function build(): array
    {
        return [
            new AssetsDefinition,
            new SuppliersDefinition,
            new IpAddressesDefinition,
            new SoftwareInstallationsDefinition,
            new SupportTicketsDefinition,
            new SupportTicketCommentsDefinition,

            new GenericDefinition('device-types', 'Device types', DeviceType::class,
                ['id' => 'integer', 'code' => 'string', 'name' => 'string', ...self::TIMESTAMPS], ['name'], [], ['name', 'code'], true, 'name'),
            new GenericDefinition('departments', 'Departments', Department::class,
                ['id' => 'integer', 'name' => 'string', 'cost_center' => 'string', 'approver_id' => 'integer', 'active' => 'boolean', ...self::TIMESTAMPS],
                ['name', 'cost_center', 'approver_id', 'active'], ['active', 'approver_id'], ['name', 'cost_center'], true, 'name'),
            new GenericDefinition('service-providers', 'External service providers', ExternalServiceProvider::class,
                ['id' => 'integer', 'name' => 'string', 'specialty' => 'string', 'email' => 'string', 'phone' => 'string', 'website' => 'string', 'address' => 'string', 'note' => 'string', ...self::TIMESTAMPS],
                ['name', 'specialty', 'email', 'phone', 'website', 'address', 'note'], [], ['name', 'specialty', 'email'], true, 'name'),
            new GenericDefinition('service-contacts', 'Service provider contacts', ExternalServiceContact::class,
                ['id' => 'integer', 'external_service_provider_id' => 'integer', 'name' => 'string', 'role' => 'string', 'email' => 'string', 'phone' => 'string', 'mobile' => 'string', 'note' => 'string', ...self::TIMESTAMPS],
                ['external_service_provider_id', 'name', 'role', 'email', 'phone', 'mobile', 'note'], ['external_service_provider_id'], ['name', 'email', 'role'], true, 'name'),
            new GenericDefinition('contracts', 'Contracts', Contract::class,
                ['id' => 'integer', 'supplier_id' => 'integer', 'contract_number' => 'string', 'name' => 'string', 'provider' => 'string', 'type' => 'string', 'status' => 'string',
                    'starts_on' => 'date', 'minimum_term_ends_on' => 'date', 'ends_on' => 'date', 'notice_due_on' => 'date', 'notice_months' => 'integer', 'renewal_months' => 'integer', 'billing_interval' => 'string',
                    'amount_cents' => 'cents', 'asset_id' => 'integer', 'automatic_expenses' => 'boolean', 'billing_anchor_on' => 'date', 'payment_timing' => 'string',
                    'payment_offset_days' => 'integer', 'note' => 'string', ...self::TIMESTAMPS],
                ['supplier_id', 'contract_number', 'name', 'provider', 'type', 'status', 'starts_on', 'minimum_term_ends_on', 'ends_on', 'notice_months', 'renewal_months', 'billing_interval', 'amount_cents',
                    'asset_id', 'automatic_expenses', 'billing_anchor_on', 'payment_timing', 'payment_offset_days', 'note'],
                ['supplier_id', 'type', 'status', 'billing_interval', 'asset_id'], ['name', 'contract_number', 'provider'], true, 'name'),
            new GenericDefinition('software-products', 'Software', SoftwareProduct::class,
                ['id' => 'integer', 'name' => 'string', 'vendor' => 'string', 'required_seats' => 'integer', 'aliases' => 'json', 'source' => 'string', 'is_ignored' => 'boolean', 'note' => 'string', ...self::TIMESTAMPS],
                ['name', 'vendor', 'required_seats', 'aliases', 'is_ignored', 'note'], ['source', 'is_ignored'], ['name', 'vendor'], true, 'name'),
            new GenericDefinition('software-licenses', 'Software licenses', SoftwareLicense::class,
                ['id' => 'integer', 'software_product_id' => 'integer', 'name' => 'string', 'license_type' => 'string', 'seats' => 'integer', 'quantity' => 'integer', 'pack_size' => 'integer',
                    'unit_price_cents' => 'cents', 'supplier_id' => 'integer', 'contract_id' => 'integer', 'valid_until' => 'date', 'note' => 'string', ...self::TIMESTAMPS],
                ['software_product_id', 'name', 'license_type', 'seats', 'quantity', 'pack_size', 'unit_price_cents', 'supplier_id', 'contract_id', 'valid_until', 'note'],
                ['software_product_id', 'license_type', 'supplier_id', 'contract_id'], ['name'], true, 'name'),
            new GenericDefinition('subnets', 'Subnets', Subnet::class,
                ['id' => 'integer', 'name' => 'string', 'cidr' => 'string', 'family' => 'integer', 'location' => 'string', 'description' => 'string', 'allocation_ranges' => 'json', 'device_type_codes' => 'json',
                    'assignment' => 'string', 'port' => 'string', 'interface' => 'string', 'vlan_id' => 'integer', 'vlan_name' => 'string', ...self::TIMESTAMPS],
                ['name', 'cidr', 'location', 'description', 'allocation_ranges', 'device_type_codes', 'assignment', 'port', 'interface', 'vlan_id', 'vlan_name'],
                ['family', 'location', 'assignment', 'vlan_id'], ['name', 'cidr', 'location', 'interface', 'vlan_name'], true, 'name'),
            new GenericDefinition('tasks', 'Tasks', Task::class,
                ['id' => 'integer', 'title' => 'string', 'description' => 'string', 'status' => 'string', 'priority' => 'string', 'assignee_id' => 'integer', 'due_on' => 'date', 'recurrence' => 'string', ...self::TIMESTAMPS],
                ['title', 'description', 'status', 'priority', 'assignee_id', 'due_on', 'recurrence'], ['status', 'priority', 'assignee_id'], ['title', 'description'], true),
            new GenericDefinition('budgets', 'Annual budgets', Budget::class,
                ['id' => 'integer', 'year' => 'integer', 'name' => 'string', 'amount_basis' => 'string', 'note' => 'string', ...self::TIMESTAMPS],
                ['year', 'name', 'amount_basis', 'note'], ['year'], ['name'], true, 'year'),
            new GenericDefinition('budget-lines', 'Budget lines', BudgetLine::class,
                ['id' => 'integer', 'budget_id' => 'integer', 'code' => 'string', 'name' => 'string', 'category' => 'string', 'planned_cents' => 'cents', 'contract_id' => 'integer', 'note' => 'string', ...self::TIMESTAMPS],
                ['budget_id', 'code', 'name', 'category', 'planned_cents', 'contract_id', 'note'], ['budget_id', 'category', 'contract_id'], ['name', 'code'], true),
            new GenericDefinition('budget-expenses', 'Actual expenses', BudgetExpense::class,
                ['id' => 'integer', 'budget_line_id' => 'integer', 'name' => 'string', 'spent_on' => 'date', 'amount_cents' => 'cents', 'reference' => 'string', 'note' => 'string', 'status' => 'string',
                    'due_on' => 'date', 'paid_on' => 'date', 'kind' => 'string', 'contract_charge_id' => 'integer', 'document_approval_id' => 'integer', ...self::TIMESTAMPS],
                ['budget_line_id', 'name', 'spent_on', 'amount_cents', 'reference', 'note', 'status', 'due_on', 'paid_on', 'kind'], ['budget_line_id', 'status', 'kind'], ['name', 'reference'], true),

            // Read only: approval, status and booking flows stay in the interface.
            new GenericDefinition('procurement-requests', 'Procurement requests', ProcurementRequest::class,
                ['id' => 'integer', 'number' => 'string', 'title' => 'string', 'justification' => 'string', 'status' => 'string', 'priority' => 'string', 'required_date' => 'date',
                    'requester_id' => 'integer', 'reviewer_id' => 'integer', 'support_ticket_id' => 'integer', 'budget_line_id' => 'integer', 'cost_center' => 'string', 'total_cents' => 'cents',
                    'currency' => 'string', 'approval_status' => 'string', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'completed_at' => 'datetime', ...self::TIMESTAMPS],
                [], ['status', 'priority', 'requester_id', 'budget_line_id', 'approval_status'], ['title', 'number'], false, 'id', ProcurementAccess::query(...)),
            new GenericDefinition('document-approvals', 'Document approvals', DocumentApproval::class,
                ['id' => 'integer', 'number' => 'string', 'title' => 'string', 'type' => 'string', 'status' => 'string', 'supplier_id' => 'integer', 'supplier_name' => 'string', 'department_id' => 'integer',
                    'contract_id' => 'integer', 'reference' => 'string', 'cost_center' => 'string', 'net_cents' => 'cents', 'gross_cents' => 'cents', 'currency' => 'string',
                    'issued_on' => 'date', 'valid_until' => 'date', 'payment_due_on' => 'date', 'created_by_id' => 'integer', 'approver_id' => 'integer', ...self::TIMESTAMPS],
                [], ['status', 'type', 'supplier_id', 'department_id'], ['title', 'number', 'reference', 'supplier_name'], false, 'id', DocumentAccess::query(...)),
            new GenericDefinition('invoice-inbox-items', 'Invoice inbox', InvoiceInboxItem::class,
                ['id' => 'integer', 'original_filename' => 'string', 'source' => 'string', 'status' => 'string', 'sender' => 'string', 'subject' => 'string', 'received_at' => 'datetime',
                    'document_approval_id' => 'integer', 'department_id' => 'integer', ...self::TIMESTAMPS],
                [], ['status', 'source', 'department_id'], ['original_filename', 'sender', 'subject'], false),
            new GenericDefinition('device-handovers', 'Device handovers', DeviceHandover::class,
                ['id' => 'integer', 'kind' => 'string', 'user_id' => 'integer', 'recipient_name' => 'string', 'handed_over_on' => 'date', 'signed_at' => 'datetime', 'note' => 'string', ...self::TIMESTAMPS],
                [], ['kind', 'user_id'], ['recipient_name'], false),
            new GenericDefinition('advisory-matches', 'Vulnerability matches', SoftwareAdvisoryMatch::class,
                ['id' => 'integer', 'software_product_id' => 'integer', 'security_advisory_id' => 'integer', 'vulnerability_id' => 'integer', 'matched_product_name' => 'string', 'score' => 'integer',
                    'version_status' => 'string', 'status' => 'string', 'note' => 'string', 'task_id' => 'integer', 'reviewed_at' => 'datetime', ...self::TIMESTAMPS],
                [], ['software_product_id', 'vulnerability_id', 'status'], ['matched_product_name'], false),
            new GenericDefinition('vulnerabilities', 'CVE catalog', Vulnerability::class,
                ['id' => 'integer', 'cve_id' => 'string', 'description' => 'string', 'nvd_status' => 'string', 'cvss_score' => 'number', 'cvss_severity' => 'string', 'cvss_version' => 'string',
                    'cvss_vector' => 'string', 'cwes' => 'json', 'affected' => 'json', 'kev' => 'boolean', 'kev_added_on' => 'date', 'kev_due_on' => 'date', 'kev_ransomware' => 'boolean',
                    'kev_name' => 'string', 'kev_action' => 'string', 'epss' => 'number', 'epss_percentile' => 'number', 'published_at' => 'datetime', 'nvd_modified_at' => 'datetime', ...self::TIMESTAMPS],
                [], ['cve_id', 'kev', 'kev_ransomware', 'cvss_severity'], ['cve_id', 'description', 'kev_name'], false, '-published_at'),
            new GenericDefinition('audit-log', 'Audit log', AuditLog::class,
                ['seq' => 'integer', 'occurred_at' => 'string', 'event' => 'string', 'category' => 'string', 'severity' => 'integer', 'actor_id' => 'integer', 'actor_name' => 'string',
                    'actor_email' => 'string', 'ip_address' => 'string', 'subject_type' => 'string', 'subject_id' => 'string', 'subject_label' => 'string', 'description' => 'string', 'properties' => 'json'],
                [], ['category', 'event', 'severity', 'actor_id', 'subject_type'], ['description', 'subject_label', 'event'], false, 'seq'),
            new GenericDefinition('users', 'Users', User::class,
                ['id' => 'integer', 'name' => 'string', 'email' => 'string', 'created_at' => 'datetime'], [], [], ['name', 'email'], false, 'name'),
        ];
    }

    /** @return array<string, ApiResourceDefinition> */
    public function all(): array
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach ($this->build() as $definition) {
                $this->definitions[$definition->slug()] = $definition;
            }
        }

        return $this->definitions;
    }

    public function get(string $slug): ApiResourceDefinition
    {
        return $this->all()[$slug] ?? throw new InvalidArgumentException('Unknown resource: '.$slug);
    }

    public function has(string $slug): bool
    {
        return array_key_exists($slug, $this->all());
    }

    /** @return list<string> */
    public function slugs(): array
    {
        return array_keys($this->all());
    }
}
