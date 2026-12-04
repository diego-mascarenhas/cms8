<?php

namespace App\Http\Controllers\Api\Shop;

use App\Http\Controllers\Api\Shop\Concerns\FormatsShopResources;
use App\Http\Controllers\Api\Shop\Concerns\ResolvesShopTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\BriefOrderFromDocumentRequest;
use App\Http\Requests\Api\SendShopOrderWhatsAppQuoteRequest;
use App\Http\Requests\Api\StoreShopBriefOrderRequest;
use App\Http\Requests\Api\UpdateShopOrderRequest;
use App\Jobs\GenerateShopBriefOrderJob;
use App\Models\Order;
use App\Services\CommercialDocumentInterpreter;
use App\Services\EstimatorProductQuoteService;
use App\Services\ShopBriefOrderService;
use App\Services\ShopOrderItemsService;
use App\Services\ShopOrderPublicLinkService;
use App\Services\ShopOrderWhatsAppQuoteService;
use App\Support\SearchNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    use FormatsShopResources;
    use ResolvesShopTeam;

    public function store(Request $request, ShopBriefOrderService $orders): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('create', Order::class);

        $validated = $request->validate([
            'contact_id' => ['nullable', 'integer'],
        ]);
        $contact = $orders->resolveContact($team, isset($validated['contact_id']) ? (int) $validated['contact_id'] : null);
        $order = $orders->createBlank($team, $contact?->id);

        return response()->json([
            'data' => $this->formatOrder($order->fresh(['contact', 'currency']) ?? $order),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('viewAny', Order::class);

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'payment_status' => 'nullable|string|max:32',
            'delivery_status' => 'nullable|string|max:32',
            'store_id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $query = Order::query()->with(['contact', 'currency', 'store']);

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '')
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, ['order_number'], $search);
        }

        if (! empty($validated['payment_status']))
        {
            $query->where('payment_status', $validated['payment_status']);
        }

        if (! empty($validated['delivery_status']))
        {
            $query->where('delivery_status', $validated['delivery_status']);
        }

        if (! empty($validated['store_id']))
        {
            $query->where('store_id', $validated['store_id']);
        }

        $paginator = $query->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $items = $paginator->getCollection()
            ->map(fn (Order $order): array => $this->formatOrder($order))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'pagination' => $this->pagination($paginator),
        ]);
    }

    public function storeFromBrief(StoreShopBriefOrderRequest $request, ShopBriefOrderService $orders): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('create', Order::class);

        $contact = $orders->resolveContact(
            $team,
            $request->validated('contact_id') !== null ? (int) $request->validated('contact_id') : null,
        );

        $token = Str::random(48);
        Cache::put(GenerateShopBriefOrderJob::cacheKey($token), [
            'status' => 'processing',
            'team_id' => $team->id,
        ], now()->addHour());

        GenerateShopBriefOrderJob::dispatchAfterResponse(
            $token,
            (int) $team->id,
            (string) $request->validated('brief'),
            $contact?->id,
        );

        return response()->json([
            'success' => true,
            'status' => 'processing',
            'poll_token' => $token,
        ]);
    }

    public function briefFromDocument(
        BriefOrderFromDocumentRequest $request,
        CommercialDocumentInterpreter $documents,
        ShopBriefOrderService $orders,
    ): JsonResponse {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('create', Order::class);
        ignore_user_abort(true);
        set_time_limit(180);

        $file = $request->file('file');
        try
        {
            $document = $documents->interpret(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (int) $team->id,
            );
        } catch (\RuntimeException $exception)
        {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        $brief = $orders->briefFromDocument($document);
        if (trim($brief) === '')
        {
            return response()->json([
                'success' => false,
                'message' => __('No products were found in the document.'),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'brief' => $brief,
                'kind' => $document['kind'] ?? null,
                'lines' => $document['lines'] ?? [],
            ],
        ]);
    }

    public function briefStatus(Request $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('viewAny', Order::class);

        $token = trim((string) $request->query('poll_token', ''));
        $state = $token !== '' ? Cache::get(GenerateShopBriefOrderJob::cacheKey($token)) : null;
        if (! is_array($state) || (int) ($state['team_id'] ?? 0) !== (int) $team->id)
        {
            return response()->json([
                'success' => false,
                'message' => __('Invalid or expired quote. Please generate a new estimate.'),
            ], 422);
        }

        $status = (string) ($state['status'] ?? 'processing');
        if ($status === 'failed')
        {
            return response()->json([
                'success' => false,
                'status' => 'failed',
                'message' => (string) ($state['message'] ?? __('Could not generate the estimate. Please try again.')),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'status' => $status,
            'order_id' => $state['order_id'] ?? null,
            'order_number' => $state['order_number'] ?? null,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $order = Order::query()->with(['contact', 'currency', 'store'])->find($id);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => __('Order not found'),
            ], 404);
        }

        $this->authorize('view', $order);

        return response()->json([
            'success' => true,
            'data' => $this->formatOrder($order),
        ]);
    }

    public function update(UpdateShopOrderRequest $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $order = Order::query()->find($id);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => __('Order not found'),
            ], 404);
        }

        $order->loadMissing('currency');
        $previousCode = strtoupper((string) ($order->currency?->code ?? ''));
        $validated = $request->validated();
        $items = $validated['items'] ?? null;
        unset($validated['items']);
        $currencyChanging = array_key_exists('currency_id', $validated)
            && (int) $validated['currency_id'] !== (int) $order->currency_id;

        if ($validated !== [])
        {
            $order->fill($validated);
            $order->unsetRelation('currency');
            $order->load('currency');
        }

        if (is_array($items))
        {
            app(ShopOrderItemsService::class)->sync($order, $items, $previousCode);
        } elseif ($currencyChanging)
        {
            app(ShopOrderItemsService::class)->convertStoredPrices($order, $previousCode);
        } elseif ($order->isDirty())
        {
            $order->save();
        }

        $order->refresh()->load(['contact', 'currency', 'store']);

        return response()->json([
            'success' => true,
            'data' => $this->formatOrder($order),
        ]);
    }

    public function refreshPrices(
        Request $request,
        int $id,
        ShopOrderItemsService $items,
        EstimatorProductQuoteService $quotes,
    ): JsonResponse {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $order = Order::query()->find($id);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => __('Order not found'),
            ], 404);
        }

        $this->authorize('update', $order);
        ignore_user_abort(true);
        set_time_limit(180);

        $items->refreshPrices($order, $quotes);
        $order->refresh()->load(['contact', 'currency', 'store']);

        return response()->json([
            'success' => true,
            'message' => __('Prices updated from the catalog.'),
            'data' => $this->formatOrder($order),
        ]);
    }

    public function sendWhatsAppQuote(SendShopOrderWhatsAppQuoteRequest $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $order = Order::query()->with(['contact', 'currency', 'store'])->find($id);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => __('Order not found'),
            ], 404);
        }

        $user = $request->user();
        if (! $user)
        {
            return response()->json([
                'success' => false,
                'message' => __('Unauthenticated.'),
            ], 401);
        }

        $sent = app(ShopOrderWhatsAppQuoteService::class)->send(
            $order,
            $user,
            $request->validated('items'),
        );

        $order->refresh()->load(['contact', 'currency', 'store']);

        return response()->json([
            'success' => true,
            'message' => __('Cotización enviada por WhatsApp.'),
            'data' => $this->formatOrder($order),
            'quote' => $sent,
        ]);
    }

    public function showPublic(Request $request, string $token, ShopOrderPublicLinkService $links): JsonResponse
    {
        $order = $links->findByToken($token);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => 'No encontramos este pedido.',
            ], 404);
        }

        $viewer = $request->user('sanctum');
        $links->recordView($order, $viewer instanceof \App\Models\User ? $viewer : null);

        return response()->json([
            'success' => true,
            'data' => $links->payload($order->fresh() ?? $order),
        ]);
    }

    public function acceptPublic(string $token, ShopOrderPublicLinkService $links): JsonResponse
    {
        $order = $links->findByToken($token);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => 'No encontramos este pedido.',
            ], 404);
        }

        $order = $links->accept($order);

        return response()->json([
            'success' => true,
            'data' => $links->payload($order->fresh() ?? $order),
        ]);
    }

    public function publicLink(Request $request, int $id, ShopOrderPublicLinkService $links): JsonResponse
    {
        $order = $this->editableOrder($request, $id);
        if ($order instanceof JsonResponse)
        {
            return $order;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $links->ensureToken($order),
                'public_url' => $links->publicUrl($order),
            ],
        ]);
    }

    public function sendEmail(Request $request, int $id, ShopOrderPublicLinkService $links): JsonResponse
    {
        $order = $this->editableOrder($request, $id);
        if ($order instanceof JsonResponse)
        {
            return $order;
        }

        $user = $request->user();
        if (! $user)
        {
            return response()->json([
                'success' => false,
                'message' => __('Unauthenticated.'),
            ], 401);
        }

        $appLogoUrl = $request->input('app_logo_url');
        $sent = $links->sendEmail($order, $user, is_string($appLogoUrl) ? $appLogoUrl : null);

        return response()->json([
            'success' => true,
            'message' => 'Pedido enviado por email.',
            'data' => [
                'email' => $sent['email'],
                'public_url' => $sent['public_url'],
            ],
        ]);
    }

    private function editableOrder(Request $request, int $id): Order|JsonResponse
    {
        $team = $this->shopTeam($request, 'orders');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $order = Order::query()->with(['contact', 'currency', 'store', 'team'])->find($id);
        if (! $order)
        {
            return response()->json([
                'success' => false,
                'message' => __('Order not found'),
            ], 404);
        }

        $this->authorize('update', $order);

        return $order;
    }
}
