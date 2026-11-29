<?php

namespace App\Mcp\Servers;

use App\Mcp\LocalAuthentication;
use App\Mcp\Tools\CreateRecord;
use App\Mcp\Tools\DeleteRecord;
use App\Mcp\Tools\GetRecord;
use App\Mcp\Tools\LicenseBalance;
use App\Mcp\Tools\ListResources;
use App\Mcp\Tools\NextFreeIp;
use App\Mcp\Tools\SearchRecords;
use App\Mcp\Tools\UpdateRecord;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;

class InfravoServer extends Server
{
    protected string $name = 'Infravo';

    protected string $version = '1.0.0';

    protected string $instructions = <<<'MARKDOWN'
        Infravo is an IT operations application (devices, software and licenses, contracts, suppliers, IP addresses, tickets, tasks, budgets).
        Labels and messages follow the interface language; stored data may be in German or English. You act with the permissions of the token owner; tools you are not allowed to use are not listed.
        Start with `list_resources` to see the available resources, their fields, filters and which actions are possible.
        Use `search_records` and `get_record` to read; amounts are returned in cents (`*_cents`) and as euro strings (`*_eur`); write cents.
        `create_record`, `update_record` and `delete_record` are only available with a write/delete token and validate like the web interface.
        An IP address always needs a device (`asset_id`). Deleting requires `confirm: true`.
    MARKDOWN;

    /** @var array<int, class-string<Tool>> */
    protected array $tools = [
        ListResources::class,
        SearchRecords::class,
        GetRecord::class,
        CreateRecord::class,
        UpdateRecord::class,
        DeleteRecord::class,
        LicenseBalance::class,
        NextFreeIp::class,
    ];

    protected function boot(): void
    {
        LocalAuthentication::attempt();
    }
}
