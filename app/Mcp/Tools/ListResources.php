<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_resources')]
#[Description('Lists the Infravo resources you may read, with their fields, filters, searchable fields and whether you may create, update or delete them.')]
#[IsReadOnly]
class ListResources extends InfravoTool
{
    public function handle(Request $request): Response
    {
        return $this->respond(fn ($user): array => $this->records()->describeFor($user));
    }
}
