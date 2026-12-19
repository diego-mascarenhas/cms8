<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Shop\LookupController;
use App\Http\Controllers\Api\Shop\OrderController as ShopOrderController;
use App\Http\Controllers\Api\Shop\SupplierPriceListController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AuthorizeProjectBudgetRequest;
use App\Http\Requests\Api\BriefOrderFromDocumentRequest;
use App\Http\Requests\Api\ConfirmSupplierPriceListRequest;
use App\Http\Requests\Api\InterpretQuoteDocumentRequest;
use App\Http\Requests\Api\StoreProjectFromBriefRequest;
use App\Http\Requests\Api\StoreShopBriefOrderRequest;
use App\Http\Requests\Api\UpdateProjectApiRequest;
use App\Http\Requests\Api\UpdateShopOrderRequest;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\List60;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\TaskBoard;
use App\Models\User;
use App\Services\CollaboratorAvailabilityService;
use App\Services\CommercialDocumentInterpreter;
use App\Services\DocumentOcrService;
use App\Services\ProjectBudgetQuoteMailService;
use App\Services\ProjectBudgetSpecService;
use App\Services\ShopBriefOrderService;
use App\Services\SupplierPriceListImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class GrowhitCommercialController extends Controller
{
    public function showProject(Request $request, string $id, ProjectController $projects, ProjectBudgetSpecService $budgetService): JsonResponse
    {
        $response = $projects->show($request, $id);
        if ($response->getStatusCode() !== 200)
        {
            return $response;
        }

        $project = Project::query()->with(['client', 'status', 'responsible', 'collaborators'])->findOrFail($id);

        return response()->json($this->projectPayload($project, $budgetService));
    }

    public function storeProjectFromBrief(StoreProjectFromBriefRequest $request, ProjectController $projects): JsonResponse
    {
        return $projects->storeFromBrief($request);
    }

    public function updateProject(UpdateProjectApiRequest $request, string $id, ProjectController $projects, ProjectBudgetSpecService $budgetService): JsonResponse
    {
        $response = $projects->update($request, $id);
        if ($response->getStatusCode() !== 200)
        {
            return $response;
        }

        $project = Project::query()->with(['client', 'status', 'responsible', 'collaborators'])->findOrFail($id);

        return response()->json($this->projectPayload($project, $budgetService, __('Project updated successfully.')));
    }

    public function generateProjectBudget(Request $request, string $id, ProjectBudgetSpecService $budgetService): JsonResponse
    {
        $user = $request->user();
        $project = Project::query()->with(['enterprise', 'client', 'status', 'responsible', 'collaborators'])->findOrFail($id);
        $this->authorize('update', $project);
        $this->authorize('manageBudget', $project);

        if (data_get($project->data, 'budget_client_response.status') === 'accepted' || $project->isBudgetApproved())
        {
            return response()->json([
                'success' => false,
                'error' => __('This quote was already answered.'),
            ], 422);
        }

        $validated = $request->validate([
            'brief' => ['required', 'string', 'min:10', 'max:16000'],
        ]);

        $timeout = max(60, (int) config('ai.budget_spec_timeout', 180));
        set_time_limit($timeout + 30);
        $budgetService->applyTeamTokenPricing($user->currentTeam);

        try
        {
            $spec = $budgetService->generate(trim((string) $validated['brief']), $user->currentTeam, $user);
        } catch (RuntimeException $e)
        {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 422);
        }

        $includedTasks = is_array($spec['suggested_tasks'] ?? null) ? $spec['suggested_tasks'] : [];
        $data = array_merge((array) ($project->data ?? []), [
            'budget_given' => trim((string) $validated['brief']),
            'client_summary' => $spec['client_summary'] ?? '',
            'ai_interpretation' => $spec['ai_interpretation'] ?? '',
            'dimension' => $spec['dimension'] ?? '',
            'estimated_times' => $spec['estimated_times'] ?? '',
            'resources' => $spec['resources'] ?? '',
            'token_consumption' => $spec['token_consumption'] ?? null,
            'suggested_tasks' => $includedTasks,
            'ai_suggested_tasks' => $includedTasks,
            'quote_finalized' => false,
            'ai_usage_percent' => $budgetService->aiUsagePercentFromTokenModel($budgetService->resolvedTokenModel())
                ?? ProjectBudgetSpecService::DEFAULT_AI_USAGE_PERCENT,
            'token_include' => $budgetService->includesTokenCharges(),
            'token_discriminate' => $budgetService->showsTokenLines(),
            'token_model' => $budgetService->resolvedTokenModel(),
        ]);
        $data = $budgetService->hydrateProjectBudgetData($data) ?? $data;
        $totals = $budgetService->computeQuoteTotals($project->fill(['data' => $data]));

        $project->fill([
            'description' => $spec['ai_interpretation'] ?? $project->description,
            'data' => $data,
            'price' => ($totals['grand_total'] ?? 0) > 0 ? $totals['grand_total'] : $project->price,
            'status_id' => ProjectStatus::STATUS_BUDGETED,
        ])->save();
        $project->load(['client', 'status', 'responsible', 'collaborators']);

        return response()->json($this->projectPayload($project, $budgetService, __('Budget generated.')));
    }

    public function authorizeProjectBudget(
        AuthorizeProjectBudgetRequest $request,
        string $id,
        ProjectController $projects,
    ): JsonResponse {
        return $projects->authorizeBudget(
            $request,
            $id,
            app(ProjectBudgetQuoteMailService::class),
            app(ProjectBudgetSpecService::class),
        );
    }

    public function collaborators(Request $request, string $id, CollaboratorAvailabilityService $availability): JsonResponse
    {
        $project = Project::query()->with('collaborators')->findOrFail($id);
        $this->authorize('view', $project);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'delivery_date' => ['nullable', 'date'],
        ]);

        $assignedIds = $project->collaborators->pluck('id')->map(fn ($collaboratorId): int => (int) $collaboratorId)->all();
        $query = Contact::query()
            ->with(['weeklyAvailability', 'absences', 'user.roles'])
            ->excludeRemovedFromProject($project->id)
            ->where(function ($collaborators): void
            {
                $collaborators
                    ->where(function ($legacy): void
                    {
                        $legacy->whereHas('languageVariants')->whereHas('fares');
                    })
                    ->orWhereHas('user.roles', fn ($roles) => $roles->where('name', 'collaborator'));
            });

        $days = isset($validated['days']) ? (int) $validated['days'] : 0;
        $deliveryDate = isset($validated['delivery_date']) ? (string) $validated['delivery_date'] : '';
        $endDate = $deliveryDate !== '' ? $availability->resolveEndDate($deliveryDate) : null;
        $startDate = now()->addDay()->format('Y-m-d');

        if ($days > 0 && $deliveryDate !== '')
        {
            $availableIds = $availability->availableIds($days, $deliveryDate);
            $query->whereIn('id', $availableIds !== [] ? $availableIds : [0]);
        }

        $collaborators = $query->orderBy('name')->limit(80)->get()->map(function (Contact $contact) use ($assignedIds, $availability, $startDate, $endDate): array
        {
            $availableDays = $endDate ? $availability->availableDays($contact, $startDate, $endDate) : null;

            return [
                'id' => $contact->id,
                'name' => trim($contact->name.' '.$contact->surname),
                'email' => $contact->email,
                'assigned' => in_array((int) $contact->id, $assignedIds, true),
                'available_days' => $availableDays,
                'hours' => $contact->weeklyAvailability?->hoursLabel(),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $collaborators,
            'assigned' => $project->collaborators->map(fn (Contact $contact): array => [
                'id' => $contact->id,
                'name' => trim($contact->name.' '.$contact->surname),
            ])->values(),
        ]);
    }

    public function assignCollaborators(Request $request, string $id): JsonResponse
    {
        $project = Project::query()->findOrFail($id);
        $this->authorize('update', $project);

        $validated = $request->validate([
            'collaborator_ids' => ['required', 'array', 'min:1', 'max:40'],
            'collaborator_ids.*' => ['integer', 'exists:contacts,id'],
        ]);

        $ids = Contact::query()
            ->whereIn('id', $validated['collaborator_ids'])
            ->pluck('id')
            ->all();

        $project->collaborators()->syncWithoutDetaching($ids);
        $project->load('collaborators');

        return response()->json([
            'success' => true,
            'data' => $project->collaborators->map(fn (Contact $contact): array => [
                'id' => $contact->id,
                'name' => trim($contact->name.' '.$contact->surname),
            ])->values(),
        ]);
    }

    public function showOpportunity(Request $request, string $id): JsonResponse
    {
        $entry = List60::query()
            ->whereHas(
                'contact',
                fn ($contact) => $contact->withoutGlobalScope('ownership')->where('team_id', $request->user()->currentTeam->id),
            )
            ->with([
                'contact' => fn ($contact) => $contact->withoutGlobalScope('ownership')->with('currentEnterprise'),
                'responsible:id,name',
                'status:id,name',
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->followUpPayload($entry),
        ]);
    }

    public function budgetFromOpportunity(Request $request, string $id, ProjectBudgetSpecService $budgetService): JsonResponse
    {
        $user = $request->user();
        $opportunity = Opportunity::query()
            ->withoutGlobalScope('ownership')
            ->where('team_id', $user->currentTeam->id)
            ->with(['contact' => fn ($contact) => $contact->withoutGlobalScope('ownership')->with('currentEnterprise')])
            ->findOrFail($id);

        if ($opportunity->won_project_id)
        {
            $project = Project::query()->with(['client', 'status', 'responsible', 'collaborators'])->findOrFail($opportunity->won_project_id);

            return response()->json($this->projectPayload($project, $budgetService, __('Opportunity already linked to a project.')));
        }

        $this->authorize('create', Project::class);
        $this->authorize('createBudget', Project::class);

        $validated = $request->validate([
            'brief' => ['nullable', 'string', 'min:10', 'max:16000'],
        ]);

        $brief = trim((string) ($validated['brief'] ?? ''));
        if ($brief === '')
        {
            $brief = trim(implode("\n\n", array_filter([
                $opportunity->name,
                $opportunity->description,
                $opportunity->offering_summary,
                $opportunity->estimated_amount ? 'Importe estimado: '.$opportunity->estimated_amount : null,
            ])));
        }
        if (mb_strlen($brief) < 10)
        {
            return response()->json([
                'success' => false,
                'error' => __('The budget text is required.'),
            ], 422);
        }

        $enterprise = $this->opportunityEnterprise($opportunity);
        if (! $enterprise instanceof Enterprise)
        {
            return response()->json([
                'success' => false,
                'error' => __('The opportunity needs a client company before creating a budget.'),
            ], 422);
        }

        $timeout = max(60, (int) config('ai.budget_spec_timeout', 180));
        set_time_limit($timeout + 30);
        $budgetService->applyTeamTokenPricing($user->currentTeam);

        try
        {
            $spec = $budgetService->generate($brief, $user->currentTeam, $user);
        } catch (RuntimeException $e)
        {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 422);
        }

        $project = $this->persistBudgetProject($user, [
            'name' => $opportunity->name ?: $enterprise->name,
            'enterprise_id' => $enterprise->id,
            'description' => (string) ($spec['ai_interpretation'] ?? $brief),
            'data' => [
                'budget_given' => $brief,
                'client_summary' => $spec['client_summary'] ?? '',
                'ai_interpretation' => $spec['ai_interpretation'] ?? '',
                'dimension' => $spec['dimension'] ?? '',
                'estimated_times' => $spec['estimated_times'] ?? '',
                'resources' => $spec['resources'] ?? '',
                'token_consumption' => is_array($spec['token_consumption'] ?? null) ? $spec['token_consumption'] : null,
                'suggested_tasks' => is_array($spec['suggested_tasks'] ?? null) ? $spec['suggested_tasks'] : [],
                'ai_suggested_tasks' => is_array($spec['suggested_tasks'] ?? null) ? $spec['suggested_tasks'] : [],
                'quote_finalized' => false,
            ],
        ], $budgetService);

        if ($opportunity->estimated_amount && ! $project->price)
        {
            $project->update(['price' => $opportunity->estimated_amount]);
        }

        $opportunity->update(['won_project_id' => $project->id]);
        $project->load(['client', 'status', 'responsible', 'collaborators']);

        return response()->json($this->projectPayload($project, $budgetService, __('Project created successfully.')), 201);
    }

    public function storeOrder(Request $request, ShopOrderController $orders, ShopBriefOrderService $briefOrders): JsonResponse
    {
        return $orders->store($request, $briefOrders);
    }

    public function storeOrderFromBrief(StoreShopBriefOrderRequest $request, ShopOrderController $orders, ShopBriefOrderService $briefOrders): JsonResponse
    {
        return $orders->storeFromBrief($request, $briefOrders);
    }

    public function orderBriefFromDocument(
        BriefOrderFromDocumentRequest $request,
        ShopOrderController $orders,
        CommercialDocumentInterpreter $documents,
        ShopBriefOrderService $briefOrders,
    ): JsonResponse {
        return $orders->briefFromDocument($request, $documents, $briefOrders);
    }

    public function orderBriefStatus(Request $request, ShopOrderController $orders): JsonResponse
    {
        return $orders->briefStatus($request);
    }

    public function showOrder(Request $request, int $id, ShopOrderController $orders): JsonResponse
    {
        return $orders->show($request, $id);
    }

    public function updateOrder(UpdateShopOrderRequest $request, int $id, ShopOrderController $orders): JsonResponse
    {
        return $orders->update($request, $id);
    }

    public function shopLookups(Request $request, LookupController $lookups): JsonResponse
    {
        return $lookups->index($request);
    }

    public function supplierLists(Request $request, SupplierPriceListController $lists): JsonResponse
    {
        return $lists->index($request);
    }

    public function previewSupplierList(
        InterpretQuoteDocumentRequest $request,
        SupplierPriceListController $lists,
    ): JsonResponse {
        return $lists->preview(
            $request,
            app(SupplierPriceListImportService::class),
            app(CommercialDocumentInterpreter::class),
            app(DocumentOcrService::class),
        );
    }

    public function previewSupplierListStatus(Request $request, SupplierPriceListController $lists): JsonResponse
    {
        return $lists->previewStatus($request);
    }

    public function confirmSupplierList(ConfirmSupplierPriceListRequest $request, SupplierPriceListController $lists): JsonResponse
    {
        return $lists->confirm($request, app(SupplierPriceListImportService::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function projectPayload(Project $project, ProjectBudgetSpecService $budgetService, string $message = ''): array
    {
        $data = is_array($project->data) ? $project->data : [];

        return [
            'success' => true,
            'message' => $message,
            'data' => [
                'id' => $project->id,
                'name' => $project->name,
                'price' => $project->price,
                'description' => $project->description,
                'date_end' => $project->date_end?->format('Y-m-d'),
                'client' => $project->client?->only(['id', 'name']),
                'status' => $project->status?->only(['id', 'name']),
                'responsible' => $project->responsible?->only(['id', 'name']),
                'budget_given' => $data['budget_given'] ?? '',
                'client_summary' => $data['client_summary'] ?? '',
                'suggested_tasks' => is_array($data['suggested_tasks'] ?? null) ? $data['suggested_tasks'] : [],
                'quote_products' => is_array($data['quote_products'] ?? null) ? $data['quote_products'] : [],
                'quote_finalized' => (bool) ($data['quote_finalized'] ?? false),
                'collaborators' => $project->collaborators->map(fn (Contact $contact): array => [
                    'id' => $contact->id,
                    'name' => trim($contact->name.' '.$contact->surname),
                ])->values(),
            ],
            'totals' => $budgetService->computeQuoteTotals($project),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function followUpPayload(List60 $entry): array
    {
        $contact = $entry->contact;
        $notes = trim((string) ($entry->notes ?? ''));

        return [
            'id' => $entry->id,
            'name' => trim(($contact?->name ?? '').' '.($contact?->surname ?? '')),
            'notes' => $notes !== '' ? $notes : null,
            'status' => $entry->status?->name,
            'date_next' => $entry->date_next?->format('Y-m-d'),
            'responsible' => $entry->responsible?->name,
            'contact' => $contact ? [
                'id' => $contact->id,
                'name' => trim($contact->name.' '.$contact->surname),
                'email' => $contact->email,
                'enterprise' => $contact->currentEnterprise?->only(['id', 'name']),
            ] : null,
        ];
    }

    private function opportunityEnterprise(Opportunity $opportunity): ?Enterprise
    {
        $contact = $opportunity->contact;
        if ($contact?->current_enterprise_id)
        {
            return Enterprise::query()->find($contact->current_enterprise_id);
        }

        $name = trim((string) ($contact?->name.' '.$contact?->surname));
        if ($name === '')
        {
            return null;
        }

        $this->authorize('create', Enterprise::class);

        return Enterprise::query()->create([
            'team_id' => $opportunity->team_id,
            'name' => $name,
            'type_id' => 1,
            'creator_id' => $opportunity->responsible_id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistBudgetProject(User $user, array $data, ProjectBudgetSpecService $budgetService): Project
    {
        $data['team_id'] = $user->currentTeam->id;
        $data['real_name'] = $data['real_name'] ?? $data['name'];
        $data['responsible_id'] = $data['responsible_id'] ?? $user->id;
        $data['status_id'] = $data['status_id'] ?? ProjectStatus::STATUS_BUDGET;
        $data['data'] = $budgetService->hydrateProjectBudgetData($data['data'] ?? null);

        $project = Project::create($data);
        $board = TaskBoard::create([
            'team_id' => $user->currentTeam->id,
            'name' => "Project: {$project->name}",
            'description' => "Task board for project: {$project->name}",
            'is_default' => false,
            'order' => 0,
        ]);
        $project->update(['board_id' => $board->id]);

        $totals = $budgetService->computeQuoteTotals($project->fresh());
        if (($totals['grand_total'] ?? 0) > 0)
        {
            $project->update(['price' => $totals['grand_total']]);
        }

        return $project->fresh(['client', 'status', 'responsible', 'collaborators']);
    }
}
