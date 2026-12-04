<?php

namespace App\Http\Controllers\Api\Shop;

use App\Http\Controllers\Api\Shop\Concerns\ResolvesShopTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForgetProductNameAliasRequest;
use App\Http\Requests\Api\StoreProductNameAliasRequest;
use App\Models\Product;
use App\Models\ProductNameAlias;
use App\Support\ProductSupplierNames;
use Illuminate\Http\JsonResponse;

class ProductNameAliasController extends Controller
{
    use ResolvesShopTeam;

    public function store(StoreProductNameAliasRequest $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $product = Product::query()->with('currency')->findOrFail($request->integer('product_id'));
        $source = trim((string) $request->validated('source'));
        ProductNameAlias::remember((int) $team->id, $source, $product);

        $supplier = ProductSupplierNames::latestForProducts((int) $team->id, [$product->id])[$product->id] ?? null;
        $supplierName = is_array($supplier) ? trim($supplier['name']) : '';

        return response()->json([
            'success' => true,
            'message' => __('The name was linked to the catalog.'),
            'data' => [
                'source' => $source,
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'price' => $product->currentSellingPrice(),
                'supplier_name' => $supplierName !== '' ? $supplierName : null,
                'supplier_price' => is_array($supplier) ? $supplier['unit_cost'] : null,
                'currency' => $product->currency ? [
                    'id' => $product->currency->id,
                    'code' => $product->currency->code,
                    'symbol' => $product->currency->symbol,
                ] : null,
            ],
        ]);
    }

    public function destroy(ForgetProductNameAliasRequest $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        ProductNameAlias::forget((int) $team->id, trim((string) $request->validated('source')));

        return response()->json([
            'success' => true,
        ]);
    }
}
