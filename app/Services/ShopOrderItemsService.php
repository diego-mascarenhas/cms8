<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Currency\QuoteMoneyConverter;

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
                'price_currency_id' => $product?->currency_id,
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
    public function sync(Order $order, array $items, ?string $amountCurrency = null): Order
    {
        $this->ensureQuoteCurrency($order, $items);
        $order->unsetRelation('currency');
        $order->load('currency');

        $normalized = [];
        $targetCode = strtoupper((string) ($order->currency?->code ?? ''));
        $converter = app(QuoteMoneyConverter::class);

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

            $priceCurrencyId = isset($row['price_currency_id']) ? (int) $row['price_currency_id'] : 0;
            if (array_key_exists('unit_price', $row) && $row['unit_price'] !== null && $row['unit_price'] !== '')
            {
                $unitPrice = (float) $row['unit_price'];
            } elseif ($variant !== null)
            {
                $unitPrice = $variant->currentSellingPrice();
                $priceCurrencyId = $priceCurrencyId > 0 ? $priceCurrencyId : (int) ($product?->currency_id ?? 0);
            } else
            {
                $unitPrice = $product ? (float) $product->currentSellingPrice() : 0.0;
                $priceCurrencyId = $priceCurrencyId > 0 ? $priceCurrencyId : (int) ($product?->currency_id ?? 0);
            }

            $fromCode = $priceCurrencyId > 0
                ? $this->currencyCode($priceCurrencyId)
                : strtoupper(trim((string) $amountCurrency));
            if ($fromCode !== '' && $targetCode !== '')
            {
                $unitPrice = $converter->convert($unitPrice, $fromCode, $targetCode);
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
                'currency_id' => $order->currency_id,
            ];
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $metadata['items'] = $normalized;

        $order->update([
            'metadata' => $metadata,
            'total_amount' => round(array_sum(array_map(
                fn (array $line): float => (float) $line['line_total'],
                $normalized,
            )), 2),
            'currency_id' => $order->currency_id,
        ]);

        return $order;
    }

    /**
     * Reprice lines already stored on the order into its current currency.
     */
    public function convertStoredPrices(Order $order, string $fromCode): Order
    {
        $order->unsetRelation('currency');
        $order->load('currency');
        $toCode = strtoupper((string) ($order->currency?->code ?? ''));
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $items = is_array($metadata['items'] ?? null) ? $metadata['items'] : [];
        $converter = app(QuoteMoneyConverter::class);
        $normalized = [];

        foreach ($items as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $unitPrice = $converter->convert((float) ($row['unit_price'] ?? 0), $fromCode, $toCode);
            $row['unit_price'] = $unitPrice;
            $row['line_total'] = round($unitPrice * $quantity, 2);
            $row['currency_id'] = $order->currency_id;
            $normalized[] = $row;
        }

        $metadata['items'] = $normalized;
        $order->update([
            'metadata' => $metadata,
            'total_amount' => round(array_sum(array_map(
                fn (array $line): float => (float) $line['line_total'],
                $normalized,
            )), 2),
            'currency_id' => $order->currency_id,
        ]);

        return $order;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function ensureQuoteCurrency(Order $order, array $items): void
    {
        if ($order->currency_id)
        {
            return;
        }

        foreach ($items as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $currencyId = isset($row['price_currency_id']) ? (int) $row['price_currency_id'] : 0;
            if ($currencyId < 1)
            {
                $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
                $currencyId = $productId > 0
                    ? (int) (Product::withoutGlobalScope('team')
                        ->where('team_id', $order->team_id)
                        ->whereKey($productId)
                        ->value('currency_id') ?? 0)
                    : 0;
            }

            if ($currencyId > 0)
            {
                $order->currency_id = $currencyId;

                return;
            }
        }
    }

    private function currencyCode(int $currencyId): string
    {
        if ($currencyId < 1)
        {
            return '';
        }

        return strtoupper((string) (Currency::query()->whereKey($currencyId)->value('code') ?? ''));
    }
}
