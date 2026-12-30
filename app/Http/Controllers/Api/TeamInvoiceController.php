<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeamInvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $team = $request->attributes->get('team');

        if (! $team instanceof Team)
        {
            return response()->json([
                'success' => false,
                'error' => 'Team not found',
            ], 401);
        }

        $invoices = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->with(['enterprise:id,name', 'currency:id,code'])
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        $invoices->setCollection(
            $invoices->getCollection()->map(fn (Invoice $invoice): array => $this->present($invoice)),
        );

        return response()->json([
            'success' => true,
            'data' => $invoices,
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $team = $request->attributes->get('team');

        if (! $team instanceof Team)
        {
            return response()->json([
                'success' => false,
                'error' => 'Team not found',
            ], 401);
        }

        $invoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('id', $id)
            ->with(['enterprise:id,name', 'currency:id,code'])
            ->first();

        if (! $invoice instanceof Invoice)
        {
            return response()->json([
                'success' => false,
                'error' => 'Invoice not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($invoice),
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'source_provider' => $invoice->source_provider,
            'source_reference_id' => $invoice->source_reference_id,
            'number' => $invoice->number,
            'enterprise_id' => $invoice->enterprise_id,
            'enterprise' => $invoice->enterprise === null ? null : [
                'id' => $invoice->enterprise->id,
                'name' => $invoice->enterprise->name,
            ],
            'gross_amount' => $invoice->gross_amount === null ? null : (float) $invoice->gross_amount,
            'discount' => $invoice->discount === null ? null : (float) $invoice->discount,
            'total_amount' => $invoice->total_amount === null ? null : (float) $invoice->total_amount,
            'balance' => $invoice->balance === null ? null : (float) $invoice->balance,
            'currency_id' => $invoice->currency_id,
            'currency' => $invoice->currency?->code,
            'date' => $this->dateString($invoice->date),
            'due_date' => $this->dateString($invoice->due_date),
            'status' => $invoice->status,
        ];
    }

    private function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        if ($value instanceof \DateTimeInterface)
        {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }
}
