<?php

namespace App\Mcp\Tools;

use App\Models\IpAddress;
use App\Models\Subnet;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('next_free_ip')]
#[Description('Suggests the next free IP address of a subnet for an allocation type (static, dhcp or dhcp_fixed), based on the configured allocation ranges. dhcp_fixed reservations may lie in static or DHCP ranges; the suggestion comes from the DHCP ranges first. Returns null if no range is configured or the pool is exhausted. The address is only a suggestion and is not reserved.')]
#[IsReadOnly]
class NextFreeIp extends InfravoTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'subnet_id' => $schema->integer()->description('Id of the subnet (resource subnets)')->required(),
            'type' => $schema->string()->enum(array_keys(IpAddress::ALLOCATION_TYPES))->description('Allocation type, default static'),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['subnet_id' => ['required', 'integer'], 'type' => ['nullable', 'string']]);

        return $this->respond(function ($user) use ($request): array {
            $type = (string) ($request->get('type') ?? 'static');
            abort_unless(isset(IpAddress::ALLOCATION_TYPES[$type]), 422, 'Unknown allocation type.');
            Gate::forUser($user)->authorize('viewAny', Subnet::class);
            $subnet = Subnet::findOrFail((int) $request->get('subnet_id'));
            Gate::forUser($user)->authorize('view', $subnet);

            return ['subnet_id' => $subnet->id, 'cidr' => $subnet->cidr, 'type' => $type, 'address' => $subnet->nextAvailableAddress($type)];
        });
    }
}
