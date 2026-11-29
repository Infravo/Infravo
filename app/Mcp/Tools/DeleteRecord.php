<?php

namespace App\Mcp\Tools;

use App\Api\ResourceRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_record')]
#[Description('Permanently deletes a record. Requires confirm=true. Records that are still in use cannot be deleted and return an explanation.')]
#[IsDestructive]
class DeleteRecord extends InfravoTool
{
    protected function ability(): string
    {
        return 'delete';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->enum(app(ResourceRegistry::class)->slugs())->description('Resource slug')->required(),
            'id' => $schema->integer()->description('Record id')->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['resource' => ['required', 'string'], 'id' => ['required', 'integer'], 'confirm' => ['required', 'boolean']]);
        if ($request->get('confirm') !== true) {
            return Response::error('Set confirm=true to delete.');
        }

        return $this->respond(function ($user) use ($request): array {
            $this->records()->delete($user, (string) $request->get('resource'), (int) $request->get('id'));

            return ['deleted' => true];
        });
    }
}
