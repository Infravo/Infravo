<?php

namespace App\Mcp\Tools;

use App\Api\ResourceRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_record')]
#[Description('Updates fields of a record (partial update). `data` holds the writable fields listed under `writable_on_update` in list_resources.')]
#[IsIdempotent]
class UpdateRecord extends InfravoTool
{
    protected function ability(): string
    {
        return 'write';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->enum(app(ResourceRegistry::class)->slugs())->description('Resource slug')->required(),
            'id' => $schema->integer()->description('Record id')->required(),
            'data' => $schema->object()->description('Fields to change, amounts in cents')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['resource' => ['required', 'string'], 'id' => ['required', 'integer'], 'data' => ['present', 'array']]);

        return $this->respond(function ($user) use ($request): array {
            $resource = (string) $request->get('resource');

            return $this->records()->present($resource, $this->records()->update($user, $resource, (int) $request->get('id'), (array) $request->get('data')));
        });
    }
}
