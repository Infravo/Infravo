<?php

namespace App\Api;

use Illuminate\Support\Str;

/** Builds the OpenAPI 3.1 description at runtime from the resource registry. */
final class OpenApiBuilder
{
    public function __construct(private readonly ResourceRegistry $registry) {}

    /** @return array<string, mixed> */
    public function build(string $baseUrl): array
    {
        $paths = [
            '/me' => ['get' => $this->operation('Own token and user', 'Meta', ['200' => 'User and token permissions'])],
            '/resources' => ['get' => $this->operation('Available resources with fields and actions', 'Meta', ['200' => 'Resources the user may read'])],
        ];
        $schemas = [];
        foreach ($this->registry->all() as $slug => $definition) {
            $schema = Str::studly($slug);
            $schemas[$schema] = ['type' => 'object', 'properties' => $this->properties($definition)];
            $ref = ['$ref' => '#/components/schemas/'.$schema];
            $list = ['get' => [...$this->operation('List: '.$definition->label(), $definition->label(), ['200' => 'Page of records'], $this->listParameters($definition))]];
            $item = ['get' => $this->operation('Single record: '.$definition->label(), $definition->label(), ['200' => 'Record', '404' => 'Not found'], [$this->idParameter()])];
            if ($definition->canCreate()) {
                $list['post'] = $this->operation('Create: '.$definition->label(), $definition->label(), ['201' => 'Created', '422' => 'Validation error'], [], $this->body($definition, true));
            }
            if ($definition->canUpdate()) {
                $item['patch'] = $this->operation('Update: '.$definition->label(), $definition->label(), ['200' => 'Updated', '422' => 'Validation error'], [$this->idParameter()], $this->body($definition, false));
            }
            if ($definition->canDelete()) {
                $item['delete'] = $this->operation('Delete: '.$definition->label(), $definition->label(), ['204' => 'Deleted', '422' => 'Cannot be deleted'], [$this->idParameter()]);
            }
            $paths['/'.$slug] = $list;
            $paths['/'.$slug.'/{id}'] = $item;
            $schemas[$schema]['x-resource'] = $ref;
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Infravo API', 'version' => '1.0.0', 'description' => 'Access with a personal API token (Authorization: Bearer). The permissions of the token owner apply.'],
            'servers' => [['url' => rtrim($baseUrl, '/')]],
            'security' => [['bearer' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']],
                'schemas' => $schemas,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function properties(ApiResourceDefinition $definition): array
    {
        $properties = [];
        foreach ($definition->fields() as $field => $type) {
            $properties[$field] = match ($type) {
                'integer', 'cents' => ['type' => ['integer', 'null']],
                'boolean' => ['type' => ['boolean', 'null']],
                'number' => ['type' => ['number', 'null']],
                'date' => ['type' => ['string', 'null'], 'format' => 'date'],
                'datetime' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'json' => [],
                default => ['type' => ['string', 'null']],
            };
            if ($type === 'cents') {
                $properties[Str::beforeLast($field, '_cents').'_eur'] = ['type' => ['string', 'null'], 'readOnly' => true];
            }
        }

        return $properties;
    }

    /** @return array<string, mixed> */
    private function body(ApiResourceDefinition $definition, bool $creating): array
    {
        $fields = $definition->fields();
        $properties = [];
        foreach ([...$definition->writableFor($creating), ...$definition->virtualWritable()] as $field) {
            $properties[$field] = isset($fields[$field]) ? $this->properties($definition)[$field] : [];
        }

        return ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false]]]];
    }

    /** @return list<array<string, mixed>> */
    private function listParameters(ApiResourceDefinition $definition): array
    {
        $parameters = [
            ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => $definition->searchable() === [] ? 'No full-text search' : 'Searches in: '.implode(', ', $definition->searchable())],
            ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Comma-separated fields, prefix with "-" for descending'],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => RecordService::MAX_PER_PAGE]],
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
        ];
        foreach ($definition->filters() as $filter) {
            $parameters[] = ['name' => 'filter['.$filter.']', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Value or comma-separated values'];
        }

        return $parameters;
    }

    /** @return array<string, mixed> */
    private function idParameter(): array
    {
        return ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];
    }

    /**
     * @param  array<string, string>  $responses
     * @param  list<array<string, mixed>>  $parameters
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function operation(string $summary, string $tag, array $responses, array $parameters = [], ?array $body = null): array
    {
        return array_filter([
            'summary' => $summary, 'tags' => [$tag], 'parameters' => $parameters ?: null, 'requestBody' => $body,
            'responses' => array_map(fn (string $description): array => ['description' => $description], $responses),
        ], fn (mixed $value): bool => $value !== null);
    }
}
