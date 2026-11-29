<?php

namespace App\Http\Controllers\Api;

use App\Api\RecordService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiResourceController extends Controller
{
    public function __construct(private readonly RecordService $records) {}

    public function index(Request $request, string $resource): JsonResponse
    {
        $page = $this->records->paginate($request->user(), $resource, $request->only(['filter', 'q', 'sort', 'per_page', 'page']));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($record): array => $this->records->present($resource, $record))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, string $resource, int $id): JsonResponse
    {
        return response()->json(['data' => $this->records->present($resource, $this->records->find($request->user(), $resource, $id))]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        $record = $this->records->create($request->user(), $resource, $request->json()->all());

        return response()->json(['data' => $this->records->present($resource, $record)], 201);
    }

    public function update(Request $request, string $resource, int $id): JsonResponse
    {
        $record = $this->records->update($request->user(), $resource, $id, $request->json()->all());

        return response()->json(['data' => $this->records->present($resource, $record)]);
    }

    public function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        $this->records->delete($request->user(), $resource, $id);

        return response()->json(null, 204);
    }
}
