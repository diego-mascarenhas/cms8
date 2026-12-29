<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ImportEnterprisesRequest;
use App\Models\Team;
use App\Services\Import\EnterpriseImportService;
use Illuminate\Http\JsonResponse;

class ImportEnterpriseController extends Controller
{
    public function store(ImportEnterprisesRequest $request, EnterpriseImportService $service): JsonResponse
    {
        $team = $request->attributes->get('team');
        $sourceProvider = (string) $request->attributes->get('source_provider');

        if (! $team instanceof Team || $sourceProvider === '')
        {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $results = $service->importBatch($team, $sourceProvider, $request->validated('records'));

        return response()->json($this->summarize($results));
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    private function summarize(array $results): array
    {
        return [
            'success' => true,
            'created' => collect($results)->where('status', 'created')->count(),
            'updated' => collect($results)->where('status', 'updated')->count(),
            'failed' => collect($results)->where('status', 'failed')->count(),
            'results' => $results,
        ];
    }
}
