<?php

namespace App\Http\Controllers;

use App\Models\ProcurementPrediction;
use App\Models\ProcurementPredictionRun;
use App\Services\ExternalAgentStockPredictionAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class ExternalAgentStockPredictionController
{
    public function __construct(private readonly ExternalAgentStockPredictionAccess $predictions) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $filters = $this->filters($request);
        $run = $this->predictions->completedRun($filters['calculation_date']);
        if (! $run instanceof ProcurementPredictionRun) {
            $this->log($request, 404);

            return response()->json(['message' => $this->missingRunMessage($filters['calculation_date'])], 404);
        }
        $page = $this->predictions->predictions($run, $filters)->appends($request->only([
            'per_page', 'calculation_date', 'sku', 'action_status', 'vendor', 'generated_from', 'generated_to',
        ]));
        $this->log($request, 200);

        return response()->json($page->through(
            fn (ProcurementPrediction $row): array => $this->predictions->presentOutput($run, $row)
        ));
    }

    public function inputs(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $filters = $this->filters($request);
        $run = $this->predictions->completedRun($filters['calculation_date']);
        if (! $run instanceof ProcurementPredictionRun) {
            $this->log($request, 404);

            return response()->json(['message' => $this->missingRunMessage($filters['calculation_date'])], 404);
        }
        $result = $this->predictions->inputs($run, $filters);
        $page = $result['paginator']->appends($request->only([
            'per_page', 'calculation_date', 'sku', 'action_status', 'vendor', 'generated_from', 'generated_to',
        ]));
        $payload = $page->toArray();
        $payload['calculation_date'] = $run->calculation_date?->toDateString();
        $payload['movement_snapshot_available'] = $result['movement_snapshot_available'];
        $payload['incoming_stock_snapshot_available'] = $result['incoming_stock_snapshot_available'];
        $this->log($request, 200);

        return response()->json($payload);
    }

    public function sku(Request $request, string $sku): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $filters = $this->filters($request);
        $run = $this->predictions->completedRun($filters['calculation_date']);
        if (! $run instanceof ProcurementPredictionRun) {
            $this->log($request, 404);

            return response()->json(['message' => $this->missingRunMessage($filters['calculation_date'])], 404);
        }
        $matches = $this->predictions->sku($run, $sku);
        if ($matches === []) {
            $this->log($request, 404);

            return response()->json(['message' => 'SKU not found.'], 404);
        }
        $this->log($request, 200);

        return response()->json(['data' => $matches]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        if ($this->predictions->allows((string) $request->attributes->get('external_agent_id'))) {
            return null;
        }
        $this->log($request, 403);

        return response()->json(['message' => 'This external agent cannot read stock predictions.'], 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'calculation_date' => ['sometimes', 'date_format:Y-m-d'],
            'sku' => ['sometimes', 'string', 'max:255'],
            'action_status' => ['sometimes', 'string', 'max:40'],
            'vendor' => ['sometimes', 'string', 'max:255'],
            'generated_from' => ['sometimes', 'date_format:Y-m-d'],
            'generated_to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return [
            'per_page' => (int) ($validated['per_page'] ?? 25),
            'calculation_date' => (string) ($validated['calculation_date'] ?? ''),
            'sku' => trim((string) ($validated['sku'] ?? '')),
            'action_status' => trim((string) ($validated['action_status'] ?? '')),
            'vendor' => trim((string) ($validated['vendor'] ?? '')),
            'generated_from' => (string) ($validated['generated_from'] ?? ''),
            'generated_to' => (string) ($validated['generated_to'] ?? ''),
        ];
    }

    private function missingRunMessage(string $calculationDate): string
    {
        return $calculationDate === ''
            ? 'No completed stock prediction is available.'
            : 'No completed stock prediction is available for that date.';
    }

    private function log(Request $request, int $status): void
    {
        Log::info('External agent stock prediction read.', [
            'agent' => (string) $request->attributes->get('external_agent_id'),
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'status' => $status,
        ]);
    }
}
