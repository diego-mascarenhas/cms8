<?php

namespace App\Http\Controllers;

use App\DataTables\ProductDataTable;
use App\Http\Requests\Api\StoreShopProductImageRequest;
use App\Http\Requests\ImportProductCsvRequest;
use App\Http\Requests\StoreLocalProductRequest;
use App\Http\Requests\UpdateLocalProductRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Module;
use App\Models\Product;
use App\Models\Store;
use App\Services\ProductCsvImportService;
use App\Services\ProductImageService;
use App\Services\ProductVariantCatalogService;
use App\Services\WordPressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    /**
     * Constructor to authorize product permissions
     */
    public function __construct()
    {
        // Note: Manual authorization in each method due to non-standard route parameter names
        // Laravel's authorizeResource() expects {product} parameter, but routes use {id}
    }

    /**
     * Display a listing of products (Humano catalogue; standalone from WooCommerce).
     */
    public function index(ProductDataTable $dataTable)
    {
        $this->authorize('viewAny', Product::class);

        $user = auth()->user();
        $team = $user->currentTeam ?? null;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $wordpress = new WordPressService($team);
        $wordpressConfigured = $wordpress->isConfigured();
        $lastSyncedAt = $wordpressConfigured ? $wordpress->getLastSyncedAt() : null;

        Store::ensureMainStoreForTeam((int) $team->id);
        $stores = Store::query()
            ->where('status', true)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get(['id', 'name']);

        $productsModuleId = (int) (Module::query()->where('key', 'products')->value('id') ?? 0);
        $categories = collect();
        if ($productsModuleId > 0)
        {
            $categories = Category::query()
                ->where('team_id', $team->id)
                ->where('module_id', $productsModuleId)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $brands = $this->activeBrands();

        return $dataTable->render('product.list', compact('wordpressConfigured', 'lastSyncedAt', 'stores', 'categories', 'brands'));
    }

    /**
     * Show the form for creating a new product.
     */
    public function create(): View|RedirectResponse
    {
        $this->authorize('create', Product::class);

        $team = auth()->user()->currentTeam;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $currencies = Currency::query()->where('status', true)->orderBy('code')->get();
        $defaultCurrencyId = $currencies->firstWhere('code', 'ARS')?->id ?? $currencies->first()?->id;

        Store::ensureMainStoreForTeam((int) $team->id);
        $stores = Store::query()->where('status', true)->orderByDesc('is_main')->orderBy('name')->get();
        $defaultStoreId = $stores->firstWhere('is_main', true)?->id ?? $stores->first()?->id;

        return view('product.local-form', [
            'product' => null,
            'currencies' => $currencies,
            'stores' => $stores,
            'brands' => $this->activeBrands(),
            'defaultCurrencyId' => $defaultCurrencyId,
            'defaultStoreId' => $defaultStoreId,
        ]);
    }

    /**
     * Show the CSV import screen for the team catalogue.
     */
    public function importForm(): View|RedirectResponse
    {
        $this->authorize('create', Product::class);

        if (! auth()->user()->currentTeam)
        {
            return redirect()->route('error-without-team');
        }

        $importer = app(ProductCsvImportService::class);

        return view('product.import', [
            'requiredColumns' => ProductCsvImportService::REQUIRED_COLUMNS,
            'optionalColumns' => ProductCsvImportService::OPTIONAL_COLUMNS,
            'demoProductCount' => $importer->demoCatalog()['products'],
            'demoCatalogs' => $importer->demoCatalogs(),
        ]);
    }

    /**
     * Create or update products from an uploaded CSV, matching existing rows by `code`.
     */
    public function import(ImportProductCsvRequest $request, ProductCsvImportService $importer): RedirectResponse
    {
        $team = auth()->user()->currentTeam;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $result = $importer->import($request->file('file')->getRealPath(), (int) $team->id);

        if ($result['created'] === 0 && $result['updated'] === 0)
        {
            return redirect()->route('product.import')
                ->with('error', __('No products were imported.'))
                ->with('import_errors', $result['errors']);
        }

        return redirect()->route('product.index')
            ->with('success', __(':created created, :updated updated, :skipped skipped.', [
                'created' => $result['created'],
                'updated' => $result['updated'],
                'skipped' => $result['skipped'],
            ]))
            ->with('import_errors', $result['errors']);
    }

    /**
     * Download a sample CSV with the expected columns.
     */
    public function importTemplate(ProductCsvImportService $importer): StreamedResponse
    {
        $this->authorize('create', Product::class);

        $contents = $importer->templateContents();

        return response()->streamDownload(function () use ($contents)
        {
            echo $contents;
        }, 'cms8-products-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Download the demo catalogue: a full CSV with real product photo URLs.
     */
    public function importSample(Request $request, ProductCsvImportService $importer): StreamedResponse
    {
        $this->authorize('create', Product::class);

        $key = $request->query('catalog');
        $demo = $importer->demoCatalog(is_string($key) ? $key : null);

        return response()->streamDownload(function () use ($demo)
        {
            echo $demo['csv'];
        }, $demo['filename'], ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Show the form for editing the specified product.
     */
    public function edit(string $id): View|RedirectResponse
    {
        $team = auth()->user()->currentTeam;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $product = Product::query()->with(['options.values', 'stores'])->findOrFail($id);
        $this->authorize('update', $product);

        $currencies = Currency::query()->where('status', true)->orderBy('code')->get();
        $defaultCurrencyId = $product->currency_id;

        Store::ensureMainStoreForTeam((int) $team->id);
        $stores = Store::query()->where('status', true)->orderByDesc('is_main')->orderBy('name')->get();
        $defaultStoreId = $stores->firstWhere('is_main', true)?->id ?? $stores->first()?->id;

        return view('product.local-form', [
            'product' => $product,
            'currencies' => $currencies,
            'stores' => $stores,
            'brands' => $this->activeBrands(),
            'defaultCurrencyId' => $defaultCurrencyId,
            'defaultStoreId' => $defaultStoreId,
        ]);
    }

    /**
     * Store a newly created product in Humano.
     */
    public function store(StoreLocalProductRequest $request): RedirectResponse
    {
        $team = auth()->user()->currentTeam;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $validated = $request->validated();

        $product = Product::query()->create(array_merge(
            $this->payloadFromValidatedLocalProduct($validated),
            ['team_id' => $team->id],
        ));
        $product->syncStoreAvailabilityFromValidated($validated, true);
        $this->syncVariants($product, $validated);

        return redirect()->route('product.index')->with('success', __('Product created successfully.'));
    }

    /**
     * Update the specified product in Humano.
     */
    public function update(UpdateLocalProductRequest $request, string $id): RedirectResponse
    {
        $team = auth()->user()->currentTeam;
        if (! $team)
        {
            return redirect()->route('error-without-team');
        }

        $product = Product::query()->findOrFail($id);

        $validated = $request->validated();

        $product->update($this->payloadFromValidatedLocalProduct($validated));
        $product->syncStoreAvailabilityFromValidated($validated);
        $this->syncVariants($product->fresh(), $validated);

        return redirect()->route('product.index')->with('success', __('Product updated successfully.'));
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $product = Product::with(['category', 'currency', 'team', 'store', 'stores', 'brand', 'options.values', 'variants.optionValues.option'])->findOrFail($id);

        $this->authorize('view', $product);

        return view('product.show', compact('product'));
    }

    /**
     * Remove the specified product from storage.
     */
    public function destroy(string $id): RedirectResponse
    {
        $product = Product::query()->findOrFail($id);

        $this->authorize('delete', $product);

        $product->delete();

        return redirect()->route('product.index')->with('success', __('Product deleted successfully.'));
    }

    public function storeImage(StoreShopProductImageRequest $request, ProductImageService $images): JsonResponse
    {
        $team = auth()->user()?->currentTeam;
        if (! $team)
        {
            return response()->json([
                'success' => false,
                'message' => __('The team is required.'),
            ], 422);
        }

        $validated = $request->validated();

        return response()->json([
            'success' => true,
            'data' => $images->store(
                $team,
                $request->file('file'),
                $validated['name'] ?? $request->input('name'),
            ),
        ], 201);
    }

    /**
     * @return Collection<int, Brand>
     */
    private function activeBrands(): Collection
    {
        return Brand::query()
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function payloadFromValidatedLocalProduct(array $validated): array
    {
        $manageStock = (bool) (int) $validated['manage_stock'];

        return [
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
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncVariants(Product $product, array $validated): void
    {
        $catalog = app(ProductVariantCatalogService::class);
        $catalog->sync(
            $product,
            $catalog->optionsFromValidated($validated),
            $validated['variants'] ?? null,
        );
    }
}
