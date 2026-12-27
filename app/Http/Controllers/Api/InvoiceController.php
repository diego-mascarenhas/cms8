<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Policies\InvoicePolicy;
use App\Services\Billing\StripeInvoiceDraftDiscardService;
use App\Services\Billing\StripeInvoiceDraftFinalizeService;
use App\Services\Finance\InvoiceDeletionService;
use App\Services\Finance\InvoiceDisplayLineItemService;
use App\Support\SearchNormalizer;
use App\Support\StripeInvoiceBillTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        // Check if user can view any invoices
        if (! $user->can('viewAny', Invoice::class))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view invoices',
                'data' => [],
            ], 403);
        }

        // Apply role-based filtering
        $query = Invoice::query();
        $filter = InvoicePolicy::getQueryFilter($user);
        $filter($query);

        $search = $request->get('search');
        if (is_string($search) && trim($search) !== '')
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, ['number'], trim($search));
        }

        $invoices = $query
            ->with(['enterprise:id,name', 'type:id,name', 'currency:id,code', 'stripeInvoiceSync'])
            ->orderBy('created_at', 'desc')
            ->paginate($request->get('per_page', 20));

        $invoices->getCollection()->transform(fn (Invoice $invoice) => $this->present($invoice));

        return response()->json([
            'success' => true,
            'message' => 'Invoices retrieved successfully',
            'data' => $invoices->items(),
            'pagination' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
            ],
            'user_info' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->effectiveRoleName('No role'),
            ],
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $user = auth()->user();

        if (! $user->can('create', Invoice::class))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to create invoices',
            ], 403);
        }

        // Validate the request
        $validatedData = $request->validate([
            'enterprise_id' => 'required|exists:enterprises,id',
            'billing_id' => 'nullable|integer',
            'type_id' => 'required|exists:invoice_types,id',
            'operation' => 'nullable|string|max:255',
            'number' => 'required|string|max:255',
            'date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:date',
            'gross_amount' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'total_amount' => 'required|numeric|min:0',
            'balance' => 'nullable|numeric',
            'status' => 'required|integer|min:1|max:8',
        ]);

        try
        {
            $invoice = Invoice::create($validatedData);

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'data' => $invoice->load(['enterprise:id,name', 'type:id,name']),
                'user_info' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->effectiveRoleName('No role'),
                ],
            ], 201);
        } catch (\Exception $e)
        {
            return response()->json([
                'success' => false,
                'message' => 'Error creating invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = auth()->user();
        $invoice = Invoice::with([
            'enterprise:id,name',
            'type:id,name',
            'currency:id,code',
            'stripeInvoiceSync',
            'items.category',
            'team:id,name',
        ])->find($id);

        if (! $invoice)
        {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found',
            ], 404);
        }

        if (! $user->can('view', $invoice))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view this invoice',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice retrieved successfully',
            'data' => $this->presentDetail($invoice),
            'user_info' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->effectiveRoleName('No role'),
            ],
        ]);
    }

    public function finalizeDraft(
        string $id,
        StripeInvoiceDraftFinalizeService $finalizeService,
    ): JsonResponse {
        return $this->runDraftAction($id, function (Invoice $invoice) use ($finalizeService): array
        {
            $updated = $finalizeService->finalize(auth()->user(), $invoice);

            return [
                'message' => __('Invoice created from the draft.'),
                'data' => $this->presentDetail($updated->load([
                    'enterprise:id,name',
                    'type:id,name',
                    'currency:id,code',
                    'stripeInvoiceSync',
                    'items.category',
                    'team:id,name',
                ])),
            ];
        });
    }

    public function discardDraft(
        string $id,
        StripeInvoiceDraftDiscardService $discardService,
    ): JsonResponse {
        return $this->runDraftAction($id, function (Invoice $invoice) use ($discardService): array
        {
            $outcome = $discardService->discard(auth()->user(), $invoice);

            return [
                'message' => $outcome === 'soft_deleted'
                    ? __('Stripe does not allow deleting this draft, so it was archived in Humano.')
                    : __('Draft invoice deleted from Humano and Stripe.'),
                'data' => [
                    'id' => $invoice->id,
                    'outcome' => $outcome,
                ],
            ];
        });
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = auth()->user();
        $invoice = Invoice::find($id);

        if (! $invoice)
        {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found',
            ], 404);
        }

        if (! $user->can('update', $invoice))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to update this invoice',
            ], 403);
        }

        // Validate the request
        $validatedData = $request->validate([
            'enterprise_id' => 'sometimes|required|exists:enterprises,id',
            'billing_id' => 'nullable|integer',
            'type_id' => 'sometimes|required|exists:invoice_types,id',
            'operation' => 'nullable|string|max:255',
            'number' => 'sometimes|required|string|max:255',
            'date' => 'sometimes|required|date',
            'due_date' => 'nullable|date|after_or_equal:date',
            'gross_amount' => 'sometimes|required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'total_amount' => 'sometimes|required|numeric|min:0',
            'balance' => 'nullable|numeric',
            'status' => 'sometimes|required|integer|min:1|max:8',
        ]);

        try
        {
            $invoice->update($validatedData);

            return response()->json([
                'success' => true,
                'message' => 'Invoice updated successfully',
                'data' => $invoice->load(['enterprise:id,name', 'type:id,name']),
                'user_info' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->effectiveRoleName('No role'),
                ],
            ]);
        } catch (\Exception $e)
        {
            return response()->json([
                'success' => false,
                'message' => 'Error updating invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id, InvoiceDeletionService $invoiceDeletionService)
    {
        $user = auth()->user();
        $invoice = Invoice::find($id);

        if (! $invoice)
        {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found',
            ], 404);
        }

        if (! $user->can('delete', $invoice))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to delete this invoice',
            ], 403);
        }

        try
        {
            $invoiceDeletionService->delete($user, $invoice);

            return response()->json([
                'success' => true,
                'message' => __('Invoice deleted successfully.'),
                'user_info' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->effectiveRoleName('No role'),
                ],
            ]);
        } catch (ValidationException $e)
        {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: __('Could not delete the invoice.'),
            ], 422);
        } catch (\Exception $e)
        {
            return response()->json([
                'success' => false,
                'message' => 'Error deleting invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * @param  callable(Invoice): array{message: string, data: mixed}  $action
     */
    private function runDraftAction(string $id, callable $action): JsonResponse
    {
        $user = auth()->user();
        $invoice = Invoice::with(['enterprise:id,name', 'stripeInvoiceSync'])->find($id);

        if (! $invoice)
        {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found',
            ], 404);
        }

        if (! $user->can('view', $invoice))
        {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view this invoice',
            ], 403);
        }

        try
        {
            $result = $action($invoice);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => $result['data'],
                'user_info' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->effectiveRoleName('No role'),
                ],
            ]);
        } catch (ValidationException $exception)
        {
            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?: __('Could not update the draft invoice.'),
            ], 422);
        }
    }

    private function present(Invoice $invoice): Invoice
    {
        $invoice->setAttribute('status_label', $invoice->status_label);
        $invoice->setAttribute('currency_code', $invoice->currency_code);
        $invoice->setAttribute('payment_url', $invoice->stripeHostedInvoiceUrl());
        $invoice->setAttribute('pdf_url', $invoice->stripeInvoiceSync?->invoice_pdf);
        $invoice->setAttribute('is_credit_note', $invoice->isCreditNote());

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDetail(Invoice $invoice): array
    {
        $user = auth()->user();
        $billTo = StripeInvoiceBillTo::forInvoice($invoice);
        $discardService = app(StripeInvoiceDraftDiscardService::class);
        $finalizeService = app(StripeInvoiceDraftFinalizeService::class);
        $lineItems = app(InvoiceDisplayLineItemService::class)->forInvoice($invoice);
        $presented = $this->present($invoice)->toArray();

        return array_merge($presented, [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $invoice->date,
            'due_date' => $invoice->due_date
                ?? optional($invoice->stripeInvoiceSync?->invoice_due_date)->toDateString(),
            'operation' => $invoice->operation,
            'status' => (int) $invoice->status,
            'status_label' => $invoice->status_label,
            'gross_amount' => (float) $invoice->gross_amount,
            'discount' => (float) ($invoice->discount ?? 0),
            'total_amount' => (float) $invoice->total_amount,
            'balance' => (float) $invoice->balance,
            'currency_code' => $invoice->currency_code,
            'enterprise_id' => $invoice->enterprise_id,
            'enterprise' => $invoice->enterprise
                ? ['id' => $invoice->enterprise->id, 'name' => $invoice->enterprise->name]
                : null,
            'issuer' => [
                'name' => $invoice->team?->name,
                'email' => $user?->email,
            ],
            'bill_to' => $billTo === null ? null : [
                'name' => $billTo->name,
                'tax_id' => $billTo->taxId,
                'fiscal_condition' => $billTo->fiscalCondition,
                'address' => $billTo->address,
                'locality_line' => $billTo->localityLine,
                'country' => $billTo->country,
                'phone' => $billTo->phone,
                'email' => $billTo->email,
            ],
            'line_items' => $lineItems->values()->all(),
            'payment_url' => $invoice->stripeHostedInvoiceUrl(),
            'pdf_url' => $invoice->stripeInvoicePdfUrl(),
            'stripe_dashboard_url' => $invoice->stripeDashboardUrl(),
            'is_credit_note' => $invoice->isCreditNote(),
            'can_finalize_draft' => $user ? $finalizeService->canFinalize($user, $invoice) : false,
            'can_discard_draft' => $user ? $discardService->canDiscard($user, $invoice) : false,
        ]);
    }
}
