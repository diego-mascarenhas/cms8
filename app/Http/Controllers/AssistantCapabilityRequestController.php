<?php

namespace App\Http\Controllers;

use App\DataTables\AssistantCapabilityRequestDataTable;
use App\Enums\AssistantCapabilityRequestCategory;
use App\Enums\AssistantCapabilityRequestSource;
use App\Enums\AssistantCapabilityRequestStatus;
use App\Http\Requests\StoreAssistantCapabilityRequest;
use App\Http\Requests\UpdateAssistantCapabilityRequest;
use App\Models\AssistantCapabilityRequest;
use App\Models\AssistantToolInvocation;
use App\Services\AssistantCapabilityGapCaptureService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AssistantCapabilityRequestController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next)
        {
            $user = $request->user();
            abort_unless($user !== null && $user->hasAnyRole(['admin', 'root']), 403);

            return $next($request);
        });
    }

    public function index(AssistantCapabilityRequestDataTable $dataTable)
    {
        $since = now()->subDays(30);
        $topTools = AssistantToolInvocation::query()
            ->selectRaw('tool_name, COUNT(*) as total')
            ->where('created_at', '>=', $since)
            ->groupBy('tool_name')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        $topFailures = AssistantToolInvocation::query()
            ->selectRaw('tool_name, COUNT(*) as total')
            ->where('created_at', '>=', $since)
            ->where('success', false)
            ->groupBy('tool_name')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        return $dataTable->render('assistant-capability-request.index', [
            'statuses' => AssistantCapabilityRequestStatus::cases(),
            'categories' => AssistantCapabilityRequestCategory::cases(),
            'topTools' => $topTools,
            'topFailures' => $topFailures,
        ]);
    }

    public function create(): View
    {
        return view('assistant-capability-request.form', [
            'categories' => AssistantCapabilityRequestCategory::cases(),
            'row' => null,
        ]);
    }

    public function store(
        StoreAssistantCapabilityRequest $request,
        AssistantCapabilityGapCaptureService $capture,
    ): RedirectResponse {
        $validated = $request->validated();
        $user = $request->user();

        $capture->upsert(
            userMessage: (string) $validated['user_message'],
            assistantReplyExcerpt: $validated['assistant_reply_excerpt'] ?? null,
            source: AssistantCapabilityRequestSource::tryFrom((string) ($validated['source'] ?? ''))
                ?? AssistantCapabilityRequestSource::Manual,
            teamId: $user?->currentTeam?->id,
            userId: $user?->id,
            category: isset($validated['category'])
                ? AssistantCapabilityRequestCategory::tryFrom((string) $validated['category'])
                : $capture->guessCategory((string) $validated['user_message']),
            notes: $validated['notes'] ?? null,
        );

        return redirect()
            ->route('assistant-capability-request.index')
            ->with('success', __('Pedido de capacidad registrado.'));
    }

    public function show(AssistantCapabilityRequest $assistantCapabilityRequest): View
    {
        $assistantCapabilityRequest->load(['team:id,name', 'user:id,name,email']);

        return view('assistant-capability-request.show', [
            'row' => $assistantCapabilityRequest,
            'statuses' => AssistantCapabilityRequestStatus::cases(),
            'categories' => AssistantCapabilityRequestCategory::cases(),
        ]);
    }

    public function update(
        UpdateAssistantCapabilityRequest $request,
        AssistantCapabilityRequest $assistantCapabilityRequest,
    ): RedirectResponse {
        $validated = $request->validated();

        $assistantCapabilityRequest->fill([
            'status' => $validated['status'],
            'category' => $validated['category'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'external_url' => $validated['external_url'] ?? null,
        ])->save();

        return redirect()
            ->route('assistant-capability-request.show', $assistantCapabilityRequest)
            ->with('success', __('Pedido actualizado.'));
    }

    public function destroy(AssistantCapabilityRequest $assistantCapabilityRequest): RedirectResponse
    {
        $assistantCapabilityRequest->delete();

        return redirect()
            ->route('assistant-capability-request.index')
            ->with('success', __('Pedido eliminado.'));
    }
}
