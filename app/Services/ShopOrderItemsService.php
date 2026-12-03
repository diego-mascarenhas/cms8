<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;

class ShopOrderItemsService
{
    /**
     * Rematch catalog products and refresh selling prices for every line.
     */
    public function refreshPrices(Order $order, EstimatorProductQuoteService $quotes): Order
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $items = is_array($metadata['items'] ?? null) ? $metadata['items'] : [];
        $quotes->prepareCatalogTranslations((int) $order->team_id, array_values(array_filter(
            $items,
            fn (mixed $row): bool => is_array($row),
        )));
        $synced = [];

        foreach ($items as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $name = trim((string) ($row['name'] ?? ''));
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            $product = $productId > 0
                ? Product::withoutGlobalScope('team')
                    ->where('team_id', $order->team_id)
                    ->with('category')
                    ->find($productId)
                : null;

            if ($product === null && $name !== '')
            {
                $product = $quotes->findCatalogProduct((int) $order->team_id, [
                    'name' => $name,
                    'code' => trim((string) ($row['code'] ?? '')),
                ]);
                $product?->loadMissing('category');
            }

            $synced[] = [
                'product_id' => $product?->id,
                'variant_id' => $row['variant_id'] ?? null,
                'name' => $product?->name ?: ($name !== '' ? $name : 'Producto'),
                'quantity' => $quantity,
                'unit_price' => $product ? round((float) $product->currentSellingPrice(), 2) : 0.0,
                'category_name' => $product?->category?->name
                    ?? (isset($row['category_name']) ? (string) $row['category_name'] : null),
            ];
        }

        return $this->sync($order, $synced);
    }

    /**
     * Replace order line items and recompute the total.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function sync(Order $order, array $items): Order
    {
        $normalized = [];

        foreach ($items as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            $product = $productId > 0
                ? Product::withoutGlobalScope('team')
                    ->where('team_id', $order->team_id)
                    ->with('category')
                    ->find($productId)
                : null;
            $variantId = isset($row['variant_id']) ? (int) $row['variant_id'] : 0;
            $variant = $variantId > 0
                ? ProductVariant::query()
                    ->where('team_id', $order->team_id)
                    ->when($product !== null, fn ($query) => $query->where('product_id', $product->id))
                    ->find($variantId)
                : null;

            $variantLabel = $variant?->optionLabel() ?: '';
            if ($variantLabel === '' && filled($variant?->sku))
            {
                $variantLabel = (string) $variant->sku;
            }

            $name = trim((string) ($row['name'] ?? ''));
            if ($variant !== null)
            {
                $base = $product?->name ?: '';
                $name = $variantLabel !== '' ? trim($base.' · '.$variantLabel) : ($base !== '' ? $base : $name);
            } elseif ($name === '')
            {
                $name = $product?->name ?: 'Producto';
            }

            if (array_key_exists('unit_price', $row) && $row['unit_price'] !== null && $row['unit_price'] !== '')
            {
                $unitPrice = (float) $row['unit_price'];
            } elseif ($variant !== null)
            {
                $unitPrice = $variant->currentSellingPrice();
            } else
            {
                $unitPrice = $product ? (float) $product->currentSellingPrice() : 0.0;
            }

            $normalized[] = [
                'product_id' => $product?->id ?? ($productId > 0 ? $productId : null),
                'variant_id' => $variant?->id,
                'variant_label' => $variantLabel !== '' ? $variantLabel : null,
                'name' => $name,
                'quantity' => $quantity,
                'unit_price' => round($unitPrice, 2),
                'line_total' => round($unitPrice * $quantity, 2),
                'category_name' => $product?->category?->name
                    ?? (isset($row['category_name']) ? (string) $row['category_name'] : null),
                'currency_id' => $product?->currency_id ?? $order->currency_id,
            ];
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $metadata['items'] = $normalized;

        $currencyId = $order->currency_id;
        foreach ($normalized as $line)
        {
            if (! empty($line['currency_id']))
            {
                $currencyId = (int) $line['currency_id'];

                break;
            }
        }

        $order->update([
            'metadata' => $metadata,
            'total_amount' => round(array_sum(array_map(
                fn (array $line): float => (float) $line['line_total'],
                $normalized,
            )), 2),
            'currency_id' => $currencyId,
        ]);

        return $order;
    }
}
