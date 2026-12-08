<?php

namespace App\Services;

use App\Enums\ProductCatalogStatus;
use App\Helpers\WhatsAppNaturalCartPhrase;
use App\Models\Category;
use App\Models\Product;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Public site chat catalog and orders. The embed model has no shop tools,
 * so these turns read the published catalog and the visitor's session cart.
 */
class SiteAssistantShopReplyService
{
    public function __construct(
        protected ShoppingCartService $carts,
        protected WhatsAppCheckoutOrderService $orders,
    ) {}

    public function reply(Team $team, string $sessionKey, string $message): ?string
    {
        $sessionKey = trim($sessionKey);
        $ascii = $this->ascii($message);
        if ($sessionKey === '' || $ascii === '' || $this->isAppointment($ascii))
        {
            return null;
        }

        if (WhatsAppNaturalCartPhrase::isViewCart($message))
        {
            return $this->viewCart($team, $sessionKey);
        }

        if ($this->isConfirm($ascii))
        {
            return $this->confirm($team, $sessionKey);
        }

        $removal = $this->removalNeedle($ascii);
        if ($removal !== null)
        {
            return $this->remove($team, $sessionKey, $removal);
        }

        $add = $this->addCommand($message, $ascii);
        if ($add !== null)
        {
            return $this->add($team, $sessionKey, $add['quantity'], $add['needle']);
        }

        if ($this->isCatalogAsk($ascii))
        {
            return $this->catalog($team, $sessionKey, null);
        }

        $shown = $this->showNeedle($ascii);
        if ($shown !== null)
        {
            return $this->catalog($team, $sessionKey, $shown);
        }

        return null;
    }

    private function catalog(Team $team, string $sessionKey, ?string $needle): string
    {
        $query = $this->published($team);
        $total = (clone $query)->count();
        if ($total === 0)
        {
            return 'No hay productos publicados en el catálogo.';
        }

        if ($needle !== null && $needle !== '')
        {
            $category = $this->matchingCategory($team, $needle);
            if ($category !== null)
            {
                $products = (clone $query)
                    ->where('category_id', $category['id'])
                    ->orderBy('name')
                    ->limit(8)
                    ->get();

                return $this->formatProducts($team, $sessionKey, $products, $category['name'], (int) $category['count']);
            }

            $products = (clone $query)
                ->where('name', 'like', '%'.$needle.'%')
                ->orderBy('name')
                ->limit(8)
                ->get();
            if ($products->isEmpty())
            {
                return 'No encontré «'.$needle.'» en el catálogo. Decí ver el catálogo para ver las categorías.';
            }

            return $this->formatProducts($team, $sessionKey, $products, $needle, $products->count());
        }

        if ($total <= 8)
        {
            return $this->formatProducts($team, $sessionKey, $query->orderBy('name')->limit(8)->get(), null, $total);
        }

        return $this->formatCategories($team, $total);
    }

    private function formatCategories(Team $team, int $total): string
    {
        $rows = $this->published($team)
            ->selectRaw('category_id, COUNT(*) as products_count')
            ->groupBy('category_id')
            ->orderByDesc('products_count')
            ->limit(20)
            ->get();

        $names = Category::withoutGlobalScopes()
            ->whereIn('id', $rows->pluck('category_id')->filter())
            ->pluck('name', 'id');

        $lines = ['Hay '.$total.' productos publicados. Elegí una categoría:'];
        foreach ($rows as $row)
        {
            $name = (string) ($names[$row->category_id] ?? 'Sin categoría');
            $count = (int) $row->products_count;
            $lines[] = $name.', '.$count.' '.($count === 1 ? 'producto' : 'productos').'. Mostrame '.$name;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function formatProducts(Team $team, string $sessionKey, Collection $products, ?string $label, int $total): string
    {
        if ($products->isEmpty())
        {
            $where = $label !== null && $label !== '' ? ' en '.$label : '';

            return 'No hay productos publicados'.$where.'.';
        }

        $products->loadMissing('currency');
        $this->rememberOffered($team, $sessionKey, $products);

        $lines = [$label !== null && $label !== ''
            ? 'En '.$label.' hay '.$total.' '.($total === 1 ? 'producto' : 'productos').':'
            : 'Encontré estos productos:'];
        foreach ($products as $product)
        {
            $lines[] = '';
            $lines[] = (string) $product->name;
            $price = $this->money($product);
            if ($price !== '')
            {
                $lines[] = $price;
            }
            $lines[] = 'Agregar';
        }
        if ($total > $products->count())
        {
            $lines[] = '';
            $lines[] = 'Hay más. Decí el nombre o Mostrame y otra categoría.';
        }
        $lines[] = '';
        $lines[] = 'Tocá Agregar o decí quiero pedir y el nombre.';

        return implode("\n", $lines);
    }

    private function add(Team $team, string $sessionKey, int $quantity, string $needle): string
    {
        $product = $this->resolveProduct($team, $sessionKey, $needle);
        if (! $product instanceof Product)
        {
            return $product;
        }

        $cart = $this->carts->forPublicShop((int) $team->id, $sessionKey);
        $this->carts->addProduct($cart, $product, $quantity);
        $this->rememberOffered($team, $sessionKey, collect([$product]));

        $price = $this->money($product);
        $text = 'Sumé '.$quantity.' × '.$product->name.' al carrito.';
        if ($price !== '')
        {
            $text .= ' '.$price.'.';
        }
        $text .= "\n\nPara verlo, decí ver el carrito. Para confirmar, decí confirmá el pedido.";

        return $text;
    }

    private function viewCart(Team $team, string $sessionKey): string
    {
        $cart = $this->carts->findPublicShop((int) $team->id, $sessionKey);
        $lines = $this->carts->linesOrEmpty($cart);
        if ($lines->isEmpty())
        {
            return 'El carrito está vacío. Decí ver el catálogo para elegir un producto.';
        }

        $rows = ['Esto hay en el carrito:'];
        foreach ($lines as $item)
        {
            $price = number_format((float) $item->price, 2, ',', '.');
            $rows[] = (int) $item->quantity.' × '.$item->name.', $ '.$price;
        }
        $rows[] = '';
        $rows[] = 'Total: $ '.number_format($this->carts->total($cart), 2, ',', '.').'.';
        $rows[] = 'Para confirmar, decí confirmá el pedido.';

        return implode("\n", $rows);
    }

    private function confirm(Team $team, string $sessionKey): string
    {
        $cart = $this->carts->findPublicShop((int) $team->id, $sessionKey);
        $lines = $this->carts->linesOrEmpty($cart);
        if ($lines->isEmpty() || $cart === null)
        {
            return 'El carrito está vacío. Sumá un producto antes de confirmar.';
        }

        try
        {
            $order = $this->orders->createFromPublicShopCart(
                (int) $team->id,
                $lines,
                (float) $this->carts->total($cart),
            );
        } catch (InvalidArgumentException $e)
        {
            return 'No pude confirmar el pedido. El carrito sigue igual.';
        }

        $this->carts->clear($cart);

        return 'Pedido confirmado. Número '.$order->order_number.'. Total: $ '.number_format((float) $order->total_amount, 2, ',', '.').'.';
    }

    private function remove(Team $team, string $sessionKey, string $needle): string
    {
        $cart = $this->carts->findPublicShop((int) $team->id, $sessionKey);
        if ($cart === null)
        {
            return 'El carrito está vacío.';
        }

        $product = $this->findByName($team, $needle);
        if ($product === null)
        {
            return 'No encontré «'.$needle.'» para sacarlo.';
        }

        $this->carts->removeProduct($cart, (int) $product->id);

        return 'Saqué '.$product->name.' del carrito.';
    }

    private function resolveProduct(Team $team, string $sessionKey, string $needle): Product|string
    {
        if ($needle !== '')
        {
            $matches = $this->published($team)
                ->where('name', 'like', '%'.$needle.'%')
                ->orderBy('name')
                ->limit(8)
                ->get();
            if ($matches->count() === 1)
            {
                return $matches->first();
            }
            if ($matches->count() > 1)
            {
                return $this->formatProducts($team, $sessionKey, $matches, $needle, $matches->count());
            }

            return 'No encontré «'.$needle.'» en el catálogo.';
        }

        $offered = $this->offered($team, $sessionKey);
        if ($offered->count() === 1)
        {
            return $offered->first();
        }
        if ($offered->count() > 1)
        {
            return 'Decime cuál. Por ejemplo: quiero pedir y el nombre.';
        }

        return 'Decime qué producto querés. Podés decir ver el catálogo.';
    }

    /**
     * @return array{id: int, name: string, count: int}|null
     */
    private function matchingCategory(Team $team, string $needle): ?array
    {
        $wanted = $this->ascii($needle);
        if ($wanted === '')
        {
            return null;
        }

        $rows = $this->published($team)
            ->selectRaw('category_id, COUNT(*) as products_count')
            ->groupBy('category_id')
            ->get();
        $names = Category::withoutGlobalScopes()
            ->whereIn('id', $rows->pluck('category_id')->filter())
            ->pluck('name', 'id');

        $best = null;
        foreach ($rows as $row)
        {
            $name = (string) ($names[$row->category_id] ?? '');
            $ascii = $this->ascii($name);
            if ($ascii === '' || $ascii !== $wanted && ! str_contains($ascii, $wanted) && ! str_contains($wanted, $ascii))
            {
                continue;
            }
            $score = $ascii === $wanted ? 1000 : mb_strlen($ascii);
            if ($best === null || $score > $best['score'])
            {
                $best = [
                    'score' => $score,
                    'id' => (int) $row->category_id,
                    'name' => $name !== '' ? $name : 'Sin categoría',
                    'count' => (int) $row->products_count,
                ];
            }
        }

        if ($best === null)
        {
            return null;
        }

        unset($best['score']);

        return $best;
    }

    private function findByName(Team $team, string $needle): ?Product
    {
        return $this->published($team)
            ->where('name', 'like', '%'.$needle.'%')
            ->orderBy('name')
            ->first();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Product>
     */
    private function published(Team $team): \Illuminate\Database\Eloquent\Builder
    {
        return Product::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('catalog_status', ProductCatalogStatus::Publish);
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function rememberOffered(Team $team, string $sessionKey, Collection $products): void
    {
        $ids = $products->pluck('id')->map(fn ($id): int => (int) $id)->filter()->values()->all();
        Cache::put($this->offeredKey((int) $team->id, $sessionKey), $ids, now()->addHours(6));
    }

    /**
     * @return Collection<int, Product>
     */
    private function offered(Team $team, string $sessionKey): Collection
    {
        $ids = Cache::get($this->offeredKey((int) $team->id, $sessionKey), []);
        if (! is_array($ids) || $ids === [])
        {
            return collect();
        }

        return $this->published($team)->whereIn('id', $ids)->get();
    }

    private function offeredKey(int $teamId, string $sessionKey): string
    {
        return 'site-assistant-shop:'.$teamId.':'.sha1($sessionKey);
    }

    private function money(Product $product): string
    {
        if (! $product->catalogShowsPrice())
        {
            return '';
        }

        $product->loadMissing('currency');
        $symbol = $product->currency?->symbol ?? '$';

        return $symbol.' '.number_format($product->currentSellingPrice(), 2, ',', '.');
    }

    /**
     * @return array{quantity: int, needle: string}|null
     */
    private function addCommand(string $message, string $ascii): ?array
    {
        if (preg_match('/^quiero pedir\s+(.+)$/u', $ascii, $match) === 1)
        {
            $message = 'comprar '.$match[1];
        }

        $parsed = WhatsAppNaturalCartPhrase::addToCartCommand($message);
        if ($parsed === null)
        {
            return null;
        }

        return [
            'quantity' => (int) $parsed['quantity'],
            'needle' => (string) $parsed['needle'],
        ];
    }

    private function removalNeedle(string $ascii): ?string
    {
        if (preg_match('/^(sacar|quitar|eliminar|borrar)\s+(.+)$/u', $ascii, $match) !== 1)
        {
            return null;
        }

        $needle = trim($match[2]);

        return $needle !== '' ? $needle : null;
    }

    private function isConfirm(string $ascii): bool
    {
        return in_array($ascii, [
            'finalizar',
            'confirmar',
            'confirmo',
            'confirma',
            'confirma el pedido',
            'confirmar el pedido',
            'confirmar pedido',
            'cerrar el pedido',
            'hacer el pedido',
            'quiero confirmar',
        ], true);
    }

    private function isCatalogAsk(string $ascii): bool
    {
        if (preg_match('/\b(agregar|agregame|comprar|pedir|carrito|finalizar|confirmar|sacar|quitar)\b/u', $ascii) === 1)
        {
            return false;
        }

        if (preg_match('/\bcatalogo\b/u', $ascii) === 1)
        {
            return true;
        }

        if (preg_match('/\b(que venden|que tienen|que hay)\b/u', $ascii) === 1)
        {
            return true;
        }

        return preg_match('/\b(ver|mostrar|mostrame|quiero)\b.*\bproductos\b/u', $ascii) === 1
            || in_array($ascii, ['productos', 'ver productos', 'los productos'], true);
    }

    private function showNeedle(string $ascii): ?string
    {
        if (preg_match('/^(mostrame|mostrar|ver)\s+(.+)$/u', $ascii, $match) !== 1)
        {
            return null;
        }

        $rest = trim($match[2]);
        $rest = preg_replace('/^(el|la|los|las)\s+/u', '', $rest) ?? $rest;
        if ($rest === '' || in_array($rest, ['catalogo', 'productos'], true))
        {
            return null;
        }

        return $rest;
    }

    private function isAppointment(string $ascii): bool
    {
        return preg_match('/\b(cita|turno|reunion|agenda)\b/u', $ascii) === 1;
    }

    private function ascii(string $message): string
    {
        $ascii = mb_strtolower(trim(Str::ascii($message, 'es')), 'UTF-8');
        $ascii = preg_replace('/\s+/u', ' ', $ascii) ?? $ascii;

        return trim($ascii, " \t\n\r\0\x0B!?.¡¿,");
    }
}
