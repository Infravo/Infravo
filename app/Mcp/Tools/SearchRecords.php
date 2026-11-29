<?php

namespace App\Mcp\Tools;

use App\Api\ResourceRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_records')]
#[Description('Searches and filters records of a resource. Returns {data, meta}. Use `filters` for exact matches on the filterable fields and `q` for text search.')]
#[IsReadOnly]
class SearchRecords extends InfravoTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->enum(app(ResourceRegistry::class)->slugs())->description('Resource slug, e.g. assets or contracts')->required(),
            'q' => $schema->string()->description('Free-text search'),
            'filters' => $schema->object()->description('Exact-match filters as {field: value}; comma-separated values mean "any of". Only fields listed under `filters` in list_resources.'),
            'sort' => $schema->string()->description('Comma-separated fields, prefix with - for descending'),
            'per_page' => $schema->integer()->description('1-100, default 25'),
            'page' => $schema->integer()->description('Page number, default 1'),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['resource' => ['required', 'string'], 'q' => ['nullable', 'string'], 'filters' => ['nullable', 'array'], 'sort' => ['nullable', 'string'], 'per_page' => ['nullable', 'integer'], 'page' => ['nullable', 'integer']]);

        return $this->respond(function ($user) use ($request): array {
            $resource = (string) $request->get('resource');
            $page = $this->records()->paginate($user, $resource, [
                'filter' => (array) $request->get('filters', []), 'q' => $request->get('q'), 'sort' => $request->get('sort'),
                'per_page' => $request->get('per_page'), 'page' => $request->get('page'),
            ]);

            return [
                'data' => $page->getCollection()->map(fn ($record): array => $this->records()->present($resource, $record))->values()->all(),
                'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ];
        });
    }
}
