<?php

namespace App\Mcp\Tools;

use App\LicenseBalances;
use App\Models\SoftwareProduct;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('license_balance')]
#[Description('Compares valid license seats with installations. With software_id: the balance of that software. Without: all software that is under-licensed ("short") or has unused seats ("unused"). A negative difference means too few licenses.')]
#[IsReadOnly]
class LicenseBalance extends InfravoTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['software_id' => $schema->integer()->description('Id of a software product (resource software-products)')];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['software_id' => ['nullable', 'integer']]);

        return $this->respond(function ($user) use ($request): array {
            Gate::forUser($user)->authorize('viewAny', SoftwareProduct::class);
            $balances = app(LicenseBalances::class);
            if ($request->get('software_id') !== null) {
                $product = SoftwareProduct::findOrFail((int) $request->get('software_id'));
                Gate::forUser($user)->authorize('view', $product);

                return ['software_id' => $product->id, 'name' => $product->name, 'balance' => $balances->for($product->id)];
            }
            $ids = [...$balances->productIds('short'), ...$balances->productIds('unused')];

            return SoftwareProduct::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])
                ->filter(fn (SoftwareProduct $product): bool => Gate::forUser($user)->allows('view', $product))
                ->map(fn (SoftwareProduct $product): array => ['software_id' => $product->id, 'name' => $product->name, 'balance' => $balances->for($product->id)])->values()->all();
        });
    }
}
