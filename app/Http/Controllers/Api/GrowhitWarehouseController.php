<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitWarehouseRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SearchNormalizer;
use Illuminate\Http\JsonResponse;

class GrowhitWarehouseController extends Controller
{
    public function stock(GrowhitWarehouseRequest $request): JsonResponse
    {
        $teamId = $request->user()->currentTeam->id;
        $catalog = Product::query()->where('team_id', $teamId);
        $query = (clone $catalog)->with(['brand:id,name', 'category:id,name', 'variants.optionValues.option']);
        foreach (['brand', 'category'] as $field)
        {
            if ($request->filled($field))
            {
                $query->where($field.'_id', $request->integer($field) ?: null);
            }
        }
        if ($request->filled('search'))
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, ['name', 'code'], $request->validated('search'));
        }

        $page = $query->orderBy('name')->orderBy('id')->paginate(20);
        $products = $page->getCollection()->map(function (Product $product): array
        {
            $variants = $product->variants->map(fn (ProductVariant $variant): array => [
                'name' => $variant->optionLabel() ?: ($variant->sku ?: 'Variante #'.$variant->id),
                'code' => $variant->sku,
                'quantity' => $variant->manage_stock ? $variant->stock_quantity : null,
                'status' => $variant->stock_status?->value,
            ]);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'brand' => $product->brand?->name,
                'category' => $product->category?->name,
                'stock' => $variants->isNotEmpty() ? $variants : [[
                    'name' => $product->name, 'code' => $product->code,
                    'quantity' => $product->manage_stock ? $product->stock_quantity : null,
                    'status' => $product->stock_status?->value,
                ]],
            ];
        });

        return response()->json([
            'brands' => Brand::query()->where('team_id', $teamId)->whereIn('id', (clone $catalog)->select('brand_id'))
                ->orderBy('name')->get(['id', 'name']),
            'categories' => Category::query()->where('team_id', $teamId)->whereIn('id', (clone $catalog)->select('category_id'))
                ->orderBy('name')->get(['id', 'name']),
            'products' => $products, 'total' => $page->total(), 'pages' => $page->lastPage(),
        ]);
    }

    public function orders(GrowhitWarehouseRequest $request): JsonResponse
    {
        $statuses = match ($request->validated('filter'))
        {
            'processing' => ['processing'],
            'shipping' => ['dispatched', 'out_for_delivery'],
            'delivered' => ['delivered'],
            default => ['processing', 'dispatched', 'out_for_delivery'],
        };
        $query = Order::query()->where('team_id', $request->user()->currentTeam->id)
            ->whereIn('delivery_status', $statuses)->whereNotIn('payment_status', ['failed', 'refunded', 'cancelled'])
            ->with('contact:id,name,surname');
        if ($request->filled('search'))
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, ['order_number'], $request->validated('search'));
        }
        $page = $query->orderByDesc('id')->paginate(20);

        return response()->json([
            'orders' => $page->getCollection()->map(fn (Order $order): array => $this->summary($order)),
            'total' => $page->total(), 'pages' => $page->lastPage(),
        ]);
    }

    public function advance(GrowhitWarehouseRequest $request, int $id): JsonResponse
    {
        return (new Order)->getConnection()->transaction(function () use ($request, $id): JsonResponse
        {
            $order = Order::query()->where('team_id', $request->user()->currentTeam->id)
                ->with('contact:id,name,surname')->lockForUpdate()->findOrFail($id);
            $this->authorize('update', $order);
            $current = $this->summary($order);
            $next = $request->validated('next');
            abort_unless($current['revision'] === $request->validated('revision') && $current['next'] === $next, 409);
            if ($next === 'ready')
            {
                $checked = array_map('intval', $request->validated('checked'));
                sort($checked);
                abort_unless($checked === array_keys($current['items']), 422);
            }

            $metadata = $order->metadata ?? [];
            if (in_array($next, ['packing', 'ready'], true))
            {
                $metadata['growhit_packing'] = ['stage' => $next, 'fingerprint' => $this->fingerprint($order)];
            } else
            {
                unset($metadata['growhit_packing']);
                $order->delivery_status = $next;
            }
            $order->metadata = $metadata;
            $order->save();

            return response()->json($this->summary($order));
        });
    }

    private function fingerprint(Order $order): string
    {
        return hash('sha256', json_encode([$order->contact_id, $order->store_id, $order->metadata['items'] ?? []], JSON_THROW_ON_ERROR));
    }

    private function summary(Order $order): array
    {
        $fingerprint = $this->fingerprint($order);
        $stage = $order->delivery_status;
        $packing = $order->metadata['growhit_packing'] ?? [];
        if ($stage === 'processing' && ($packing['fingerprint'] ?? null) === $fingerprint)
        {
            $stage = $packing['stage'] ?? 'processing';
        }
        $rows = $order->metadata['items'] ?? [];
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $row)
        {
            if (! is_array($row) || ! is_string($row['name'] ?? null) || blank($row['name'])
                || ! filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
            {
                $items = [];
                break;
            }
            $items[] = ['name' => $row['name'], 'quantity' => (int) $row['quantity']];
        }
        $next = match ($stage)
        {
            'processing' => 'packing',
            'packing' => 'ready',
            'ready' => 'dispatched',
            'dispatched', 'out_for_delivery' => 'delivered',
            default => null,
        };
        $allowed = $items !== [] && in_array($order->payment_status, ['pending', 'paid'], true)
            && auth()->user()->can('update', $order);

        return [
            'id' => $order->id, 'number' => $order->order_number,
            'customer' => trim($order->contact?->name.' '.$order->contact?->surname),
            'payment' => $order->payment_status_label,
            'items' => $items, 'stage' => $stage, 'next' => $allowed ? $next : null,
            'revision' => hash('sha256', $order->id.':'.$stage.':'.$order->payment_status.':'.$fingerprint),
        ];
    }
}
