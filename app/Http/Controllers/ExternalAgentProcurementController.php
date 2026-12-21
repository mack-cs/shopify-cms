<?php

namespace App\Http\Controllers;

use App\Models\ProcurementSupplierOrder;
use App\Services\ExternalAgentProcurementAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

final class ExternalAgentProcurementController
{
    public function __construct(private readonly ExternalAgentProcurementAccess $procurement) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $filters = $this->filters($request);
        $page = $this->procurement->loadOrders($this->procurement->orders($filters))
            ->simplePaginate($filters['per_page'])
            ->appends($request->only([
                'per_page', 'order_number', 'sku', 'status', 'line_status', 'product_status',
                'eta_from', 'eta_to', 'overdue', 'outstanding_only', 'updated_from', 'updated_to',
            ]));

        $this->log($request, 200);

        return response()->json($page->through(
            fn (ProcurementSupplierOrder $order): array => $this->procurement->presentOrder($order)
        ));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $order = $this->procurement->order((int) $id);
        if (! $order instanceof ProcurementSupplierOrder) {
            $this->log($request, 404);

            return response()->json(['message' => 'Purchase order not found.'], 404);
        }
        $this->log($request, 200);

        return response()->json(['data' => $this->procurement->presentOrder($order)]);
    }

    public function sku(Request $request, string $sku): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $filters = $this->filters($request, requireDates: false);
        $matches = $this->procurement->sku($sku, (bool) $filters['outstanding_only']);
        if ($matches === []) {
            $this->log($request, 404);

            return response()->json(['message' => 'SKU not found.'], 404);
        }
        $this->log($request, 200);

        return response()->json(['data' => $matches]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        if ($this->procurement->allows((string) $request->attributes->get('external_agent_id'))) {
            return null;
        }
        $this->log($request, 403);

        return response()->json(['message' => 'This external agent cannot read procurement.'], 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request, bool $requireDates = true): array
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'order_number' => ['sometimes', 'string', 'max:255'],
            'sku' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::in(['open', 'partially_received', 'received', 'cancelled'])],
            'line_status' => ['sometimes', 'string', Rule::in(['open', 'cancelled'])],
            'product_status' => ['sometimes', 'string', 'max:32'],
            'eta_from' => [$requireDates ? 'sometimes' : 'exclude', 'date_format:Y-m-d'],
            'eta_to' => [$requireDates ? 'sometimes' : 'exclude', 'date_format:Y-m-d'],
            'updated_from' => ['sometimes', 'date_format:Y-m-d'],
            'updated_to' => ['sometimes', 'date_format:Y-m-d'],
            'overdue' => ['sometimes', 'boolean'],
            'outstanding_only' => ['sometimes', 'boolean'],
        ]);

        return [
            'per_page' => (int) ($validated['per_page'] ?? 25),
            'order_number' => trim((string) ($validated['order_number'] ?? '')),
            'sku' => trim((string) ($validated['sku'] ?? '')),
            'status' => (string) ($validated['status'] ?? ''),
            'line_status' => (string) ($validated['line_status'] ?? ''),
            'product_status' => trim((string) ($validated['product_status'] ?? '')),
            'eta_from' => (string) ($validated['eta_from'] ?? ''),
            'eta_to' => (string) ($validated['eta_to'] ?? ''),
            'updated_from' => (string) ($validated['updated_from'] ?? ''),
            'updated_to' => (string) ($validated['updated_to'] ?? ''),
            'overdue' => (bool) ($validated['overdue'] ?? false),
            'outstanding_only' => (bool) ($validated['outstanding_only'] ?? false),
        ];
    }

    private function log(Request $request, int $status): void
    {
        Log::info('External agent procurement read.', [
            'agent' => (string) $request->attributes->get('external_agent_id'),
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'status' => $status,
        ]);
    }
}
