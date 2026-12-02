<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Infrastructure\Operations\OperationsCache;
use App\Infrastructure\Persistence\StoreCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

final readonly class StoreOperations
{
    public function __construct(private StoreCatalog $stores, private OperationsCache $cache) {}

    public function index(): JsonResponse
    {
        $items = $this->cache->stores(fn (): array => $this->stores->list()->map(static fn (stdClass $store): array => [
            'id' => (string) $store->id,
            'name' => $store->name,
            'created_at' => $store->created_at,
        ])->all());

        return response()->json(['items' => $items]);
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']], [
            'name.required' => 'Informe o nome da loja.',
            'name.max' => 'O nome deve ter até 255 caracteres.',
        ]);
        $id = $this->stores->register($data['name']);
        if ($id === null) {
            return response()->json(['message' => 'Já existe uma loja com esse nome.'], 409);
        }

        return response()->json(['id' => (string) $id, 'name' => $data['name']], 201);
    }
}
