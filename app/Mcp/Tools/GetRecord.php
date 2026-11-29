<?php

namespace App\Mcp\Tools;

use App\Api\ResourceRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_record')]
#[Description('Returns one record of a resource by its id.')]
#[IsReadOnly]
class GetRecord extends InfravoTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->enum(app(ResourceRegistry::class)->slugs())->description('Resource slug')->required(),
            'id' => $schema->integer()->description('Record id')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['resource' => ['required', 'string'], 'id' => ['required', 'integer']]);

        return $this->respond(function ($user) use ($request): array {
            $resource = (string) $request->get('resource');

            return $this->records()->present($resource, $this->records()->find($user, $resource, (int) $request->get('id')));
        });
    }
}
