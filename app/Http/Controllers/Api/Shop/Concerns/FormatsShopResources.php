<?php

namespace App\Http\Controllers\Api\Shop\Concerns;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\ProductImageService;
use App\Services\ShopOrderPublicLinkService;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use App\Support\ProductSupplierNames;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

trait FormatsShopResources
{
    /**
     * @return array<string, int>
     */
    protected function pagination(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatProduct(Product $product): array
    {
        $product->loadMissing([
            'category',
            'currency',
            'store',
            'stores',
            'brand',
            'options.values',
            'variants.optionValues.option',
        ]);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'code' => $product->code,
            'barcode' => $product->barcode,
            'oem' => $product->oem,
            'description' => $product->description,
            'short_description' => $product->short_description,
            'cost' => $product->cost !== null ? (float) $product->cost : null,
            'markup_percent' => $product->markup_percent !== null ? (float) $product->markup_percent : null,
            'price' => (float) $product->price,
            'sale_price' => $product->sale_price !== null ? (float) $product->sale_price : null,
            'selling_price' => $product->currentSellingPrice(),
            'currency_id' => $product->currency_id,
            'currency' => $product->currency ? [
                'id' => $product->currency->id,
                'code' => $product->currency->code,
                'symbol' => $product->currency->symbol,
                'name' => $product->currency->name,
            ] : null,
            'store_id' => $product->store_id,
            'store' => $product->store ? [
                'id' => $product->store->id,
                'name' => $product->store->name,
            ] : null,
            'available_in_all_stores' => (bool) $product->available_in_all_stores,
            'store_ids' => $product->availableStoreIds(),
            'stores' => $product->available_in_all_stores
                ? []
                : $product->stores
                    ->map(fn (Store $store): array => [
                        'id' => $store->id,
                        'name' => $store->name,
                    ])
                    ->values()
                    ->all(),
            'availability_label' => $product->availabilityLabel(),
            'category_id' => $product->category_id,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
            ] : null,
            'brand_id' => $product->brand_id,
            'brand' => $product->brand ? [
                'id' => $product->brand->id,
                'name' => $product->brand->name,
                'logo' => $product->brand->logo,
            ] : null,
            'catalog_status' => $product->catalog_status?->value,
            'catalog_status_label' => $product->catalog_status?->label(),
            'stock_status' => $product->stock_status?->value,
            'stock_status_label' => $product->stock_status?->label(),
            'manage_stock' => (bool) $product->manage_stock,
            'stock_quantity' => $product->stock_quantity,
            'assortment_size' => $product->assortment_size,
            'options' => $product->options
                ->map(fn (ProductOption $option): array => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'values' => $option->values->pluck('value')->values()->all(),
                ])
                ->values()
                ->all(),
            'variants' => $product->variants
                ->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'price' => (float) $variant->price,
                    'sale_price' => $variant->sale_price !== null ? (float) $variant->sale_price : null,
                    'selling_price' => $variant->currentSellingPrice(),
                    'stock_status' => $variant->stock_status?->value,
                    'manage_stock' => (bool) $variant->manage_stock,
                    'stock_quantity' => $variant->stock_quantity,
                    'is_default' => (bool) $variant->is_default,
                    'option_label' => $variant->optionLabel(),
                    'option_values' => $variant->optionValues
                        ->mapWithKeys(fn ($value): array => [
                            (string) $value->option?->name => $value->value,
                        ])
                        ->all(),
                ])
                ->values()
                ->all(),
            'whatsapp_enabled' => (bool) $product->whatsapp_enabled,
            'is_featured' => (bool) $product->is_featured,
            'image' => $product->image,
            'images' => app(ProductImageService::class)->variantsForUrl($product->image),
            'status' => (bool) $product->status,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatStore(Store $store): array
    {
        return [
            'id' => $store->id,
            'name' => $store->name,
            'code' => $store->code,
            'address' => $store->address,
            'status' => (bool) $store->status,
            'is_main' => (bool) $store->is_main,
            'products_count' => $store->products_count ?? $store->products()->count(),
            'checkout_payment_methods' => $store->enabledCheckoutPaymentMethods(),
            'checkout_fulfillment_types' => $store->enabledCheckoutFulfillmentTypes(),
            'phone' => data_get($store->data, 'phone'),
            'whatsapp' => data_get($store->data, 'whatsapp'),
            'show_prices' => $store->showsPrices(),
            'whatsapp_enabled' => $store->whatsappEnabled(),
            'hours' => $store->openingHours(),
            'notes' => data_get($store->data, 'notes'),
            'maps_url' => data_get($store->data, 'maps_url'),
            'delivery_area' => data_get($store->data, 'delivery.area'),
            'delivery_notes' => data_get($store->data, 'delivery.notes'),
            'delivery_cost' => data_get($store->data, 'delivery.cost'),
            'banner' => data_get($store->data, 'banner'),
            'updated_at' => $store->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatOrder(Order $order): array
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $customerPhone = isset($metadata['phone'])
            ? (string) $metadata['phone']
            : ($order->contact?->phone ? (string) $order->contact->phone : '');
        $whatsappSession = app(WhatsAppCustomerServiceWindow::class)->describe($customerPhone);

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'total_amount' => (float) $order->total_amount,
            'currency_id' => $order->currency_id,
            'currency' => $order->currency ? [
                'id' => $order->currency->id,
                'code' => $order->currency->code,
                'symbol' => $order->currency->symbol,
            ] : null,
            'store_id' => $order->store_id,
            'store' => $order->store ? [
                'id' => $order->store->id,
                'name' => $order->store->name,
            ] : null,
            'contact_id' => $order->contact_id,
            'contact' => $order->contact ? [
                'id' => $order->contact->id,
                'name' => trim($order->contact->name.' '.($order->contact->surname ?? '')),
                'email' => $order->contact->email,
                'phone' => $order->contact->phone ? (string) $order->contact->phone : null,
            ] : null,
            'customer_phone' => $customerPhone !== '' ? $customerPhone : null,
            'whatsapp_session_open' => $whatsappSession['open'],
            'whatsapp_session_last_inbound_at' => $whatsappSession['last_inbound_at'],
            'checkout_chosen_fulfillment_label' => is_array($metadata['checkout_offered'] ?? null)
                ? ($metadata['checkout_offered']['chosen_fulfillment_label'] ?? null)
                : null,
            'checkout_chosen_payment_label' => is_array($metadata['checkout_offered'] ?? null)
                ? ($metadata['checkout_offered']['chosen_payment_label'] ?? null)
                : null,
            'payment_status' => $order->payment_status,
            'payment_status_label' => $order->payment_status_label,
            'delivery_status' => $order->delivery_status,
            'delivery_status_label' => $order->delivery_status_label,
            'notes' => $order->notes === 'Order placed via WhatsApp'
                ? 'Pedido realizado por WhatsApp'
                : $order->notes,
            'items' => $this->itemsWithSupplierNames(
                $order,
                is_array($metadata['items'] ?? null) ? $metadata['items'] : [],
            ),
            'metadata' => $metadata,
            'checkout_payment_method_labels' => $order->checkoutPaymentMethodDisplayLabels(),
            'checkout_fulfillment_labels' => $order->checkoutFulfillmentDisplayLabels(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'public_activity' => app(ShopOrderPublicLinkService::class)->activity($order),
        ];
    }

    /**
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    protected function itemsWithSupplierNames(Order $order, array $items): array
    {
        $productIds = [];
        foreach ($items as $item)
        {
            if (is_array($item))
            {
                $productIds[] = (int) ($item['product_id'] ?? 0);
            }
        }

        $suppliers = ProductSupplierNames::latestForProducts((int) $order->team_id, $productIds);

        return array_map(function (mixed $item) use ($suppliers): mixed
        {
            if (! is_array($item))
            {
                return $item;
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $supplier = $suppliers[$productId] ?? null;
            $item['supplier_name'] = $supplier !== null && $supplier['name'] !== '' ? $supplier['name'] : null;
            $item['supplier_price'] = $supplier['unit_cost'] ?? null;

            return $item;
        }, $items);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function productPayload(array $validated): array
    {
        $manageStock = (bool) (int) $validated['manage_stock'];

        $payload = [
            'name' => $validated['name'],
            'code' => $validated['code'],
            'barcode' => $validated['barcode'] ?? null,
            'oem' => $validated['oem'] ?? null,
            'description' => $validated['description'] ?? '',
            'short_description' => $validated['short_description'] ?? null,
            'price' => $validated['price'],
            'sale_price' => $validated['sale_price'] ?? null,
            'currency_id' => (int) $validated['currency_id'],
            'store_id' => isset($validated['store_id']) && $validated['store_id'] !== '' ? (int) $validated['store_id'] : null,
            'category_id' => (int) $validated['category_id'],
            'brand_id' => isset($validated['brand_id']) && $validated['brand_id'] !== '' ? (int) $validated['brand_id'] : null,
            'catalog_status' => $validated['catalog_status'],
            'stock_status' => $validated['stock_status'],
            'manage_stock' => $manageStock,
            'stock_quantity' => $manageStock ? (int) $validated['stock_quantity'] : null,
            'assortment_size' => isset($validated['assortment_size']) && $validated['assortment_size'] !== ''
                ? (int) $validated['assortment_size']
                : null,
            'whatsapp_enabled' => (bool) (int) $validated['whatsapp_enabled'],
            'is_featured' => (bool) (int) ($validated['is_featured'] ?? 0),
            'image' => $validated['image'] ?? null,
        ];

        if (array_key_exists('cost', $validated))
        {
            $payload['cost'] = $validated['cost'];
        }

        if (array_key_exists('markup_percent', $validated))
        {
            $payload['markup_percent'] = $validated['markup_percent'];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function storePayload(array $validated, ?Store $existing): array
    {
        return Store::attributesFromValidated($validated, $existing);
    }
}
