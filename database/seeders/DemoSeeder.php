<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\Department;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates demo data (without Faker, so the seeder also runs in production images). Repeatable: existing records are reused
 * by their unique keys; nothing is created twice or overwritten.
 */
class DemoSeeder extends Seeder
{
    public const string ADMIN_EMAIL = 'admin@infravo.demo';

    public const string ADMIN_PASSWORD = 'Admin';

    public function run(): void
    {
        DB::transaction(function (): void {
            $admin = $this->admin();
            $staff = $this->staff();
            $departments = $this->departments($admin);
            $suppliers = $this->suppliers();
            $providers = $this->serviceProviders();
            $assets = $this->assets($suppliers, $staff, $departments);
            $this->network($assets);
            $contracts = $this->contracts($suppliers);
            $this->software($assets, $providers);
            $this->budget($contracts);
            $this->tasks($admin, $staff);
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $values
     */
    private function record(string $model, array $keys, array $values = []): Model
    {
        /** @var Model $record */
        $record = $model::query()->where($keys)->first() ?? new $model;
        if (! $record->exists) {
            $record->forceFill([...$keys, ...$values])->save();
        }

        return $record;
    }

    private function admin(): User
    {
        $user = User::query()->where('email', self::ADMIN_EMAIL)->first() ?? new User;
        $user->forceFill(['name' => 'Admin', 'email' => self::ADMIN_EMAIL, 'password' => self::ADMIN_PASSWORD, 'email_verified_at' => now()])->save();
        $user->syncRoles([Role::findOrCreate('super_admin', 'web')]);

        return $user;
    }

    /** @return array<string, User> */
    private function staff(): array
    {
        $it = Role::findOrCreate('it', 'web');
        $staff = [];
        foreach (['maria.becker' => 'Maria Becker', 'jonas.keller' => 'Jonas Keller', 'lena.vogt' => 'Lena Vogt'] as $local => $name) {
            $email = $local.'@infravo.demo';
            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                $user = (new User)->forceFill(['name' => $name, 'email' => $email, 'password' => Str::random(40), 'email_verified_at' => now()]);
                $user->save();
                $user->assignRole($local === 'lena.vogt' ? Role::findOrCreate('panel_user', 'web') : $it);
            }
            $staff[$local] = $user;
        }

        return $staff;
    }

    /** @return array<string, Department> */
    private function departments(User $admin): array
    {
        $departments = [];
        foreach (['IT' => 'CC-100', 'Sales' => 'CC-200', 'Accounting' => 'CC-300', 'Management' => 'CC-400'] as $name => $costCenter) {
            $departments[$name] = $this->record(Department::class, ['name' => $name], ['cost_center' => $costCenter, 'approver_id' => $admin->id]);
        }

        return $departments;
    }

    /** @return array<string, Supplier> */
    private function suppliers(): array
    {
        $rows = [
            'systemhaus' => ['IT-Systemhaus Nordwind GmbH', 'DE811234567', 'K-100234', 'Sabine Hoffmann', 'vertrieb@nordwind-it.example', '040 5550 120', 'https://nordwind-it.example', "Hafenstraße 12\n20457 Hamburg"],
            'mobilfunk' => ['Mobilfunk Express GmbH', 'DE822345678', 'K-778812', 'Tim Albrecht', 'geschaeftskunden@mobilfunk-express.example', '0800 5550 200', 'https://mobilfunk-express.example', "Königsallee 45\n40212 Düsseldorf"],
            'buero' => ['Büro & Technik Weber', 'DE833456789', 'K-4410', 'Anja Weber', 'bestellung@buero-weber.example', '0511 5550 330', null, "Marktplatz 3\n30159 Hannover"],
        ];
        $suppliers = [];
        foreach ($rows as $key => [$name, $vat, $customer, $contact, $email, $phone, $website, $address]) {
            $suppliers[$key] = $this->record(Supplier::class, ['name' => $name], ['vat_id' => $vat, 'customer_number' => $customer, 'contact_name' => $contact,
                'email' => $email, 'phone' => $phone, 'website' => $website, 'address' => $address]);
        }

        return $suppliers;
    }

    /** @return array<string, ExternalServiceProvider> */
    private function serviceProviders(): array
    {
        $network = $this->record(ExternalServiceProvider::class, ['name' => 'NetzWerk Consulting GmbH'], ['specialty' => 'Network, firewall and Wi-Fi',
            'email' => 'support@netzwerk-consulting.example', 'phone' => '040 5550 400', 'website' => 'https://netzwerk-consulting.example', 'address' => "Speicherstadt 8\n20457 Hamburg"]);
        $cloud = $this->record(ExternalServiceProvider::class, ['name' => 'Cloud & Backup Partner AG'], ['specialty' => 'Microsoft 365, backup and licensing',
            'email' => 'service@cloud-backup-partner.example', 'phone' => '069 5550 500', 'website' => 'https://cloud-backup-partner.example', 'address' => "Mainzer Landstraße 90\n60329 Frankfurt am Main"]);
        $this->record(ExternalServiceContact::class, ['external_service_provider_id' => $network->id, 'name' => 'Daniel Richter'], ['role' => 'Technical contact', 'email' => 'd.richter@netzwerk-consulting.example', 'phone' => '040 5550 401', 'mobile' => '0170 5550401']);
        $this->record(ExternalServiceContact::class, ['external_service_provider_id' => $cloud->id, 'name' => 'Katrin Schäfer'], ['role' => 'Account manager', 'email' => 'k.schaefer@cloud-backup-partner.example', 'phone' => '069 5550 501']);
        $this->record(ExternalServiceContact::class, ['external_service_provider_id' => $cloud->id, 'name' => 'Marco Lindner'], ['role' => 'Support (incidents)', 'email' => 'support@cloud-backup-partner.example', 'mobile' => '0171 5550502']);

        return ['network' => $network, 'cloud' => $cloud];
    }

    /**
     * @param  array<string, Supplier>  $suppliers
     * @param  array<string, User>  $staff
     * @param  array<string, Department>  $departments
     * @return array<string, Asset>
     */
    private function assets(array $suppliers, array $staff, array $departments): array
    {
        $rows = [
            'nb1' => ['DEMO-NB-001', 'NB-BECKER', 'client', 'Lenovo', 'ThinkPad T14 Gen 4', 'PF3K8L21', 'in_use', 'Office 2.01', 'maria.becker', 'IT', '2024-03-12', 129900, '2027-03-11'],
            'nb2' => ['DEMO-NB-002', 'NB-KELLER', 'client', 'Lenovo', 'ThinkPad T14 Gen 4', 'PF3K8L47', 'in_use', 'Office 2.02', 'jonas.keller', 'IT', '2024-03-12', 129900, '2027-03-11'],
            'nb3' => ['DEMO-NB-003', 'NB-VOGT', 'client', 'Dell', 'Latitude 5440', 'JX7M2K3', 'in_use', 'Office 1.04', 'lena.vogt', 'Sales', '2024-09-02', 118900, '2027-09-01'],
            'nb4' => ['DEMO-NB-004', 'NB-LAGER-01', 'client', 'Dell', 'Latitude 5440', 'JX7M2K9', 'in_stock', 'IT storage', null, 'IT', '2025-01-15', 118900, '2028-01-14'],
            'srv1' => ['DEMO-SRV-001', 'SRV-DC01', 'server', 'Dell', 'PowerEdge R650', 'SVR8821A', 'in_use', 'Server room', null, 'IT', '2023-05-20', 549000, '2028-05-19'],
            'srv2' => ['DEMO-SRV-002', 'SRV-FILE01', 'server', 'Dell', 'PowerEdge R450', 'SVR8821B', 'in_use', 'Server room', null, 'IT', '2023-05-20', 389000, '2028-05-19'],
            'sw1' => ['DEMO-NET-001', 'SW-CORE01', 'network', 'Cisco', 'Catalyst 9200L', 'FOC2411X0AB', 'in_use', 'Server room', null, 'IT', '2023-06-01', 219000, '2026-12-31'],
            'fw1' => ['DEMO-NET-002', 'FW-EDGE01', 'network', 'Fortinet', 'FortiGate 70F', 'FGT70FTK2300', 'in_use', 'Server room', null, 'IT', '2023-06-01', 169000, '2026-06-30'],
            'ph1' => ['DEMO-PH-001', 'Company phone Sales 1', 'phone', 'Apple', 'iPhone 15', 'DQ9XK2L3M', 'in_use', null, 'lena.vogt', 'Sales', '2024-02-05', 94900, '2026-02-04'],
            'ph2' => ['DEMO-PH-002', 'Company phone Management', 'phone', 'Samsung', 'Galaxy S24', 'R5CX102ABCD', 'repair', null, null, 'Management', '2024-02-05', 87900, '2026-02-04'],
        ];
        $assets = [];
        foreach ($rows as $key => [$tag, $name, $category, $manufacturer, $model, $serial, $status, $location, $holder, $department, $purchased, $cost, $warranty]) {
            $assets[$key] = $this->record(Asset::class, ['asset_tag' => $tag], ['name' => $name, 'category' => $category, 'manufacturer' => $manufacturer, 'model' => $model,
                'serial_number' => $serial, 'status' => $status, 'location' => $location, 'assigned_user_id' => $holder !== null ? $staff[$holder]->id : null,
                'assigned_to' => $holder !== null ? $staff[$holder]->name : null, 'department' => $department, 'supplier_id' => $suppliers[$category === 'phone' ? 'mobilfunk' : 'systemhaus']->id,
                'purchased_on' => $purchased, 'purchase_cost_cents' => $cost, 'warranty_until' => $warranty, 'note' => 'Demo data']);
        }

        return $assets;
    }

    /** @param array<string, Asset> $assets */
    private function network(array $assets): void
    {
        $servers = $this->record(Subnet::class, ['cidr' => '10.10.10.0/24'], ['name' => 'Server', 'location' => 'Server room', 'description' => 'Servers and infrastructure']);
        $management = $this->record(Subnet::class, ['cidr' => '10.10.99.0/24'], ['name' => 'Management', 'location' => 'Server room', 'description' => 'Management of switches and firewall']);
        $rows = [
            [$servers, '10.10.10.10', 'assigned', 'static', 'srv1'],
            [$servers, '10.10.10.11', 'assigned', 'static', 'srv2'],
            [$servers, '10.10.10.20', 'reserved', 'static', null],
            [$management, '10.10.99.1', 'assigned', 'static', 'fw1'],
            [$management, '10.10.99.2', 'assigned', 'static', 'sw1'],
        ];
        foreach ($rows as [$subnet, $address, $status, $type, $assetKey]) {
            $ip = $this->record(IpAddress::class, ['subnet_id' => $subnet->id, 'address' => $address], ['status' => $status, 'allocation_type' => $type]);
            if ($assetKey !== null && $assets[$assetKey]->ip_address_id === null) {
                $assets[$assetKey]->forceFill(['ip_address_id' => $ip->id])->save();
            }
        }
    }

    /**
     * @param  array<string, Supplier>  $suppliers
     * @return array<string, Contract>
     */
    private function contracts(array $suppliers): array
    {
        $year = now()->year;
        $rows = [
            'm365' => ['DEMO-V-001', 'Microsoft 365 Business Premium', 'Cloud & Backup Partner AG', 'subscription', 'systemhaus', 'monthly', 62500, "$year-01-01", ($year + 1).'-12-31', 1, 12],
            'mobile' => ['DEMO-V-002', 'Company phones mobile contract', 'Mobilfunk Express GmbH', 'mobile', 'mobilfunk', 'monthly', 18900, "$year-01-01", ($year + 1).'-12-31', 3, 24],
            'support' => ['DEMO-V-003', 'Network and firewall maintenance', 'NetzWerk Consulting GmbH', 'support', 'systemhaus', 'yearly', 480000, "$year-03-01", ($year + 1).'-02-28', 3, 12],
            'forti' => ['DEMO-V-004', 'FortiGuard hardware license FortiGate 70F', 'Fortinet', 'hardware_license', 'systemhaus', 'yearly', 129000, "$year-07-01", ($year + 1).'-06-30', 1, 12],
            'cal' => ['DEMO-V-005', 'Windows Server User CALs (3 × 10-pack)', 'IT-Systemhaus Nordwind GmbH', 'license', 'systemhaus', 'once', 44850, "$year-02-15", null, 0, 0],
        ];
        $contracts = [];
        foreach ($rows as $key => [$number, $name, $provider, $type, $supplier, $interval, $cents, $starts, $ends, $notice, $renewal]) {
            $contracts[$key] = $this->record(Contract::class, ['contract_number' => $number], ['name' => $name, 'provider' => $provider, 'type' => $type, 'status' => 'active',
                'supplier_id' => $suppliers[$supplier]->id, 'billing_interval' => $interval, 'amount_cents' => $cents, 'starts_on' => $starts, 'ends_on' => $ends,
                'notice_months' => $notice, 'renewal_months' => $renewal, 'note' => 'Demo data']);
        }

        return $contracts;
    }

    /**
     * @param  array<string, Asset>  $assets
     * @param  array<string, ExternalServiceProvider>  $providers
     */
    private function software(array $assets, array $providers): void
    {
        $m365 = $this->record(SoftwareProduct::class, ['name' => 'Microsoft 365 Business Premium'], ['vendor' => 'Microsoft', 'source' => 'manual', 'required_seats' => 25]);
        $cal = $this->record(SoftwareProduct::class, ['name' => 'Windows Server 2025 User CAL'], ['vendor' => 'Microsoft', 'source' => 'manual', 'required_seats' => 25]);
        $forti = $this->record(SoftwareProduct::class, ['name' => 'FortiOS'], ['vendor' => 'Fortinet', 'source' => 'manual']);
        $acrobat = $this->record(SoftwareProduct::class, ['name' => 'Adobe Acrobat Pro'], ['vendor' => 'Adobe', 'source' => 'manual']);

        $this->record(SoftwareLicense::class, ['software_product_id' => $m365->id, 'name' => 'M365 Business Premium annual subscription'], ['license_type' => 'subscription', 'quantity' => 25, 'pack_size' => 1,
            'unit_price_cents' => 2500, 'valid_until' => (now()->year + 1).'-12-31']);
        $this->record(SoftwareLicense::class, ['software_product_id' => $cal->id, 'name' => 'User CAL 10-pack'], ['license_type' => 'per_user', 'quantity' => 3, 'pack_size' => 10, 'unit_price_cents' => 14950]);
        $this->record(SoftwareLicense::class, ['software_product_id' => $forti->id, 'name' => 'FortiGuard Unified Protection'], ['license_type' => 'subscription', 'seats' => 1, 'valid_until' => now()->year.'-12-31']);
        $this->record(SoftwareLicense::class, ['software_product_id' => $acrobat->id, 'name' => 'Acrobat Pro single seat'], ['license_type' => 'per_user', 'quantity' => 2, 'pack_size' => 1, 'unit_price_cents' => 18200]);

        foreach (['nb1', 'nb2', 'nb3'] as $key) {
            if (! SoftwareInstallation::query()->where(['software_product_id' => $m365->id, 'asset_id' => $assets[$key]->id])->exists()) {
                (new SoftwareInstallation)->forceFill(['software_product_id' => $m365->id, 'asset_id' => $assets[$key]->id, 'version' => '16.0', 'source' => 'manual'])->save();
            }
        }
        foreach (['nb1', 'nb3', 'nb4'] as $key) {
            if (! SoftwareInstallation::query()->where(['software_product_id' => $acrobat->id, 'asset_id' => $assets[$key]->id])->exists()) {
                (new SoftwareInstallation)->forceFill(['software_product_id' => $acrobat->id, 'asset_id' => $assets[$key]->id, 'version' => '24.002', 'source' => 'manual'])->save();
            }
        }

        $m365->serviceProviders()->syncWithoutDetaching([$providers['cloud']->id]);
        $cal->serviceProviders()->syncWithoutDetaching([$providers['cloud']->id]);
        $forti->serviceProviders()->syncWithoutDetaching([$providers['network']->id]);
    }

    /** @param array<string, Contract> $contracts */
    private function budget(array $contracts): void
    {
        $year = now()->year;
        $budget = $this->record(Budget::class, ['year' => $year], ['name' => 'IT budget '.$year, 'amount_basis' => 'net']);
        $lines = [
            'hardware' => ['DEMO-HW', 'Hardware and peripherals', 'hardware', 1500000, null],
            'software' => ['DEMO-SW', 'Software and licenses', 'software', 1200000, null],
            'telecom' => ['DEMO-TK', 'Telecommunications', 'telecom', 300000, 'mobile'],
            'services' => ['DEMO-DL', 'Service providers and maintenance', 'services', 800000, 'support'],
        ];
        $created = [];
        foreach ($lines as $key => [$code, $name, $category, $planned, $contract]) {
            $created[$key] = $this->record(BudgetLine::class, ['budget_id' => $budget->id, 'code' => $code], ['name' => $name, 'category' => $category, 'planned_cents' => $planned,
                'contract_id' => $contract !== null ? $contracts[$contract]->id : null]);
        }
        $expenses = [
            ['hardware', 'Notebooks for Sales (2 pcs)', "$year-02-10", 237800, 'RE-2026-0231'],
            ['hardware', 'Docking stations', "$year-02-10", 31800, 'RE-2026-0231'],
            ['software', 'Windows Server User CALs', "$year-02-20", 44850, 'RE-2026-0302'],
            ['software', 'Acrobat Pro (2 licenses)', "$year-04-03", 36400, 'RE-2026-0488'],
            ['services', 'Firewall maintenance annual fee', "$year-03-05", 480000, 'RE-2026-0350'],
            ['telecom', 'Mobile January to March', "$year-03-31", 56700, 'RE-2026-0420'],
        ];
        foreach ($expenses as [$line, $name, $date, $cents, $reference]) {
            $this->record(BudgetExpense::class, ['budget_line_id' => $created[$line]->id, 'name' => $name, 'spent_on' => $date], ['amount_cents' => $cents, 'reference' => $reference,
                'status' => 'confirmed', 'kind' => 'expense']);
        }
    }

    /** @param array<string, User> $staff */
    private function tasks(User $admin, array $staff): void
    {
        $rows = [
            ['Update firewall firmware to FortiOS 7.4', 'Agree a maintenance window with NetzWerk Consulting.', 'todo', 'high', 'maria.becker', 14],
            ['Test backup restore', 'Quarterly restore test for the file server.', 'in_progress', 'normal', 'jonas.keller', 7],
            ['Roll out new notebooks for Sales', null, 'in_progress', 'normal', 'maria.becker', 3],
            ['Review CAL requirements for 2027', 'Reconcile the number of users with purchasing.', 'todo', 'low', null, 45],
            ['Review mobile contract for renewal', 'Mind the notice period.', 'todo', 'normal', 'jonas.keller', 30],
            ['Dispose of and document old devices', null, 'done', 'low', 'maria.becker', -10],
        ];
        foreach ($rows as [$title, $description, $status, $priority, $assignee, $dueInDays]) {
            if (Task::query()->where('title', $title)->exists()) {
                continue;
            }
            (new Task)->forceFill(['title' => $title, 'description' => $description, 'status' => $status, 'priority' => $priority,
                'assignee_id' => ($assignee !== null ? $staff[$assignee] : $admin)->id, 'due_on' => now()->addDays($dueInDays)->toDateString()])->save();
        }
    }
}
