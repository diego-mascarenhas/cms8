<?php

namespace App\Http\Controllers\Api\Shop;

use App\Http\Controllers\Api\Shop\Concerns\FormatsShopResources;
use App\Http\Controllers\Api\Shop\Concerns\ResolvesShopTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreShopProductRequest;
use App\Http\Requests\Api\UpdateShopProductRequest;
use App\Http\Requests\ImportProductCsvRequest;
use App\Models\Product;
use App\Models\Store;
use App\Models\Team;
use App\Services\ProductCsvImportService;
use App\Services\ProductVariantCatalogService;
use App\Support\SearchNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    use FormatsShopResources;
    use ResolvesShopTeam;

    public function index(Request $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('viewAny', Product::class);

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'store_id' => 'nullable|integer',
            'category_id' => 'nullable|integer',
            'category' => 'nullable|string|max:255',
            'brand_id' => 'nullable|integer',
            'catalog_status' => 'nullable|string|max:32',
            'stock_status' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $query = Product::query()->with(['category', 'currency', 'store', 'stores', 'brand', 'options.values', 'variants.optionValues.option']);

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '')
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, ['name', 'code'], $search);
        }

        if (! empty($validated['store_id']))
        {
            $query->availableAt((int) $validated['store_id']);
        }

        if (! empty($validated['category_id']))
        {
            $query->where('category_id', $validated['category_id']);
        }

        $categoryName = trim((string) ($validated['category'] ?? ''));
        if ($categoryName !== '')
        {
            $needle = mb_strtolower($categoryName);
            $singular = str_ends_with($needle, 's') ? mb_substr($needle, 0, -1) : $needle;
            $query->whereHas('category', function ($category) use ($needle, $singular)
            {
                $category->where(function ($names) use ($needle, $singular)
                {
                    $names->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes($needle, '%_').'%'])
                        ->orWhereRaw('LOWER(name) LIKE ?', ['%'.addcslashes($singular, '%_').'%']);
                });
            });
        }

        if (! empty($validated['brand_id']))
        {
            $query->where('brand_id', $validated['brand_id']);
        }

        if (! empty($validated['catalog_status']))
        {
            $query->where('catalog_status', $validated['catalog_status']);
        }

        if (! empty($validated['stock_status']))
        {
            $query->where('stock_status', $validated['stock_status']);
        }

        $paginator = $query->orderBy('name')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $items = $paginator->getCollection()
            ->map(fn (Product $product): array => $this->formatProduct($product))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'pagination' => $this->pagination($paginator),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $product = Product::query()->with(['category', 'currency', 'store', 'stores', 'brand', 'options.values', 'variants.optionValues.option'])->find($id);
        if (! $product)
        {
            return response()->json([
                'success' => false,
                'message' => __('Product not found'),
            ], 404);
        }

        $this->authorize('view', $product);

        return response()->json([
            'success' => true,
            'data' => $this->formatProduct($product),
        ]);
    }

    public function store(StoreShopProductRequest $request): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        Store::ensureMainStoreForTeam((int) $team->id);

        $validated = $request->validated();
        $product = Product::query()->create(array_merge(
            $this->withDefaultMarkup($this->productPayload($validated), $team),
            ['team_id' => $team->id],
        ));
        $product->syncStoreAvailabilityFromValidated($validated, true);
        app(ProductVariantCatalogService::class)->sync(
            $product,
            app(ProductVariantCatalogService::class)->optionsFromValidated($validated),
            $validated['variants'] ?? null,
        );

        $product->load(['category', 'currency', 'store', 'stores', 'brand', 'options.values', 'variants.optionValues.option']);

        return response()->json([
            'success' => true,
            'data' => $this->formatProduct($product),
        ], 201);
    }

    public function update(UpdateShopProductRequest $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $product = Product::query()->find($id);
        if (! $product)
        {
            return response()->json([
                'success' => false,
                'message' => __('Product not found'),
            ], 404);
        }

        $validated = $request->validated();
        $product->update($this->withDefaultMarkup($this->productPayload($validated), $team, $product));
        $product->syncStoreAvailabilityFromValidated($validated);
        app(ProductVariantCatalogService::class)->sync(
            $product->fresh(),
            app(ProductVariantCatalogService::class)->optionsFromValidated($validated),
            $validated['variants'] ?? null,
        );
        $product->load(['category', 'currency', 'store', 'stores', 'brand', 'options.values', 'variants.optionValues.option']);

        return response()->json([
            'success' => true,
            'data' => $this->formatProduct($product),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $product = Product::query()->find($id);
        if (! $product)
        {
            return response()->json([
                'success' => false,
                'message' => __('Product not found'),
            ], 404);
        }

        $this->authorize('delete', $product);
        $product->delete();

        return response()->json([
            'success' => true,
        ]);
    }

    public function importSchema(Request $request, ProductCsvImportService $importer): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $this->authorize('create', Product::class);

        return response()->json([
            'success' => true,
            'data' => [
                'required_columns' => ProductCsvImportService::REQUIRED_COLUMNS,
                'optional_columns' => ProductCsvImportService::OPTIONAL_COLUMNS,
                'sample_csv' => $importer->templateContents(),
                'products_count' => Product::query()->count(),
            ],
        ]);
    }

    public function import(ImportProductCsvRequest $request, ProductCsvImportService $importer): JsonResponse
    {
        $team = $this->shopTeam($request, 'products');
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $result = $importer->import($request->file('file')->getRealPath(), (int) $team->id);
        $imported = $result['created'] + $result['updated'];

        return response()->json([
            'success' => $imported > 0,
            'message' => $imported > 0
                ? __(':created created, :updated updated, :skipped skipped.', [
                    'created' => $result['created'],
                    'updated' => $result['updated'],
                    'skipped' => $result['skipped'],
                ])
                : __('No products were imported.'),
            'data' => array_merge($result, [
                'products_count' => Product::query()->count(),
            ]),
        ], $imported > 0 ? 200 : 422);
    }

    /**
     * A cost without its own markup uses the product's percent, or the team default.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withDefaultMarkup(array $payload, Team $team, ?Product $existing = null): array
    {
        $hasCost = array_key_exists('cost', $payload) && $payload['cost'] !== null && $payload['cost'] !== '';
        $hasMarkup = array_key_exists('markup_percent', $payload) && $payload['markup_percent'] !== null && $payload['markup_percent'] !== '';

        if ($hasCost && ! $hasMarkup)
        {
            $payload['markup_percent'] = $existing?->markup_percent ?? $team->shopDefaultMarkupPercent();
        }

        return $payload;
    }
}
