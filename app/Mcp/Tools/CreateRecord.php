<?php

namespace App\Mcp\Tools;

use App\Api\ResourceRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_record')]
#[Description('Creates a record. `data` holds the writable fields listed under `writable_on_create` in list_resources. Validation errors are returned in the interface language.')]
class CreateRecord extends InfravoTool
{
    protected function ability(): string
    {
        return 'write';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->enum(app(ResourceRegistry::class)->slugs())->description('Resource slug')->required(),
            'data' => $schema->object()->description('Field values, amounts in cents')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['resource' => ['required', 'string'], 'data' => ['present', 'array']]);

        return $this->respond(function ($user) use ($request): array {
            $resource = (string) $request->get('resource');

            return $this->records()->present($resource, $this->records()->create($user, $resource, (array) $request->get('data')));
        });
    }
}
