<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Services\InventoryService;
use App\Services\PriceCalculator;
use App\Services\ProductSeoOptimizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class ProductController extends Controller
{
    private const CARD_COLUMNS = [
        'id', 'category_id', 'name', 'slug', 'short_description', 'image',
        'price', 'compare_at_price', 'available_stock', 'stock_unlimited',
        'is_active', 'is_featured', 'is_free', 'sold_count',
    ];

    public function index(Request $request): View|RedirectResponse
    {
        $search = trim((string) $request->query('q', ''));

        if (! $request->filled('category') && $search === '' && $request->header('X-SMT-Filter') !== '1' && ($request->query->has('seed') || $request->integer('page', 1) > 1)) {
            return redirect()->route('home', [], 301);
        }

        if ($request->user()?->is_reseller) {
            $request->user()->loadMissing('resellerProductPrices');
        }

        $categories = $this->activeCategories();

        $activeCategory = $request->filled('category')
            ? $categories->firstWhere('slug', $request->string('category')->toString())
            : null;

        $homeSort = (string) setting('home_default_sort', 'random');
        if (! in_array($homeSort, ['random', 'alpha', 'popular', 'price_asc', 'price_desc', 'newest'], true)) {
            $homeSort = 'random';
        }
        $seed = $homeSort === 'random' ? (int) date('YmdH') : null;

        $products = $this->catalogQuery($activeCategory, $search, $homeSort, false, $seed)
            ->paginate($request->boolean('all') ? 500 : 12)
            ->withQueryString();

        return view('store.home', compact('categories', 'activeCategory', 'products', 'search'));
    }

    public function shop(Request $request): View
    {
        if ($request->user()?->is_reseller) {
            $request->user()->loadMissing('resellerProductPrices');
        }

        $categories = $this->activeCategories();

        $activeCategory = $request->filled('category')
            ? $categories->firstWhere('slug', $request->string('category')->toString())
            : null;

        $search = trim((string) $request->query('q', ''));
        $defaultShopSort = (string) setting('shop_default_sort', 'alpha');
        if (! in_array($defaultShopSort, ['alpha', 'random', 'popular', 'price_asc', 'price_desc', 'newest'], true)) {
            $defaultShopSort = 'alpha';
        }

        $requestedSort = $request->string('sort', '')->toString();
        $sort = ($requestedSort === '' || $requestedSort === 'featured') ? $defaultShopSort : $requestedSort;
        $inStockOnly = $request->boolean('in_stock');
        $seed = $sort === 'random' ? (int) date('YmdH') : null;

        $products = $this->catalogQuery($activeCategory, $search, $sort, $inStockOnly, $seed)
            ->paginate($request->boolean('all') ? 500 : 24)
            ->withQueryString();

        return view('store.shop', compact('categories', 'activeCategory', 'products', 'search', 'sort', 'inStockOnly'));
    }

    public function category(Request $request, Category $category): View
    {
        abort_unless($category->is_active, 404);

        if ($request->user()?->is_reseller) {
            $request->user()->loadMissing('resellerProductPrices');
        }

        $categories = $this->activeCategories();

        $activeCategory = $category;
        $search = trim((string) $request->query('q', ''));
        $homeSort = (string) setting('home_default_sort', 'random');
        if (! in_array($homeSort, ['random', 'alpha', 'popular', 'price_asc', 'price_desc', 'newest'], true)) {
            $homeSort = 'random';
        }
        $seed = $homeSort === 'random' ? (int) date('YmdH') : null;

        $products = $this->catalogQuery($activeCategory, $search, $homeSort, false, $seed)
            ->paginate($request->boolean('all') ? 500 : 12)
            ->withQueryString();

        return view('store.home', compact('categories', 'activeCategory', 'products', 'search'));
    }

    private function activeCategories()
    {
        $fetch = fn (): array => Category::query()
            ->where('is_active', true)
            ->withCount(['products' => fn ($q) => $q->visible()])
            ->orderBy('sort')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'icon', 'sort', 'is_active', 'meta_title', 'meta_description'])
            ->map(fn (Category $cat): array => [
                'id' => (int) $cat->id,
                'name' => (string) $cat->name,
                'slug' => (string) $cat->slug,
                'icon' => $cat->icon,
                'sort' => (int) $cat->sort,
                'is_active' => (bool) $cat->is_active,
                'meta_title' => $cat->meta_title,
                'meta_description' => $cat->meta_description,
                'products_count' => (int) ($cat->products_count ?? 0),
            ])
            ->all();

        $rows = Cache::remember('smt_active_categories_v2', 60, $fetch);

        return Category::hydrate(is_array($rows) ? $rows : []);
    }

    private function catalogQuery(?Category $activeCategory, string $search, string $sort = 'featured', bool $inStockOnly = false, ?int $seed = null)
    {
        ProductSeoOptimizer::syncCatalogOnce();
        Product::seedInitialReviewsOnce();

        if (! app()->runningUnitTests() && Cache::add('smt_inventory_reconcile_tick', 1, 300)) {
            defer(static function (): void {
                try {
                    $pricing = app(PriceCalculator::class);
                    $inventory = app(InventoryService::class);
                    Product::query()
                        ->where('is_active', true)
                        ->with(['activeSources.supplier'])
                        ->each(function (Product $p) use ($pricing, $inventory): void {
                            $pricing->refresh($p);
                            $inventory->refresh($p);
                        });
                } catch (\Throwable) {
                }
            });
        }

        $tokens = collect(preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $t) => addcslashes($t, '%_'))
            ->filter()
            ->values();

        $query = Product::query()
            ->select(self::CARD_COLUMNS)
            ->visible()
            ->with('category:id,name,slug')
            ->withCount('approvedReviews')
            ->withAvg('approvedReviews', 'rating')
            ->when($activeCategory, fn ($q) => $q->where('category_id', $activeCategory->id))
            ->when($inStockOnly, fn ($q) => $q->where(fn ($sub) => $sub->where('available_stock', '>', 0)->orWhere('stock_unlimited', true)))
            ->when($tokens->isNotEmpty(), function ($q) use ($tokens) {
                foreach ($tokens as $token) {
                    $q->where(fn ($sub) => $sub
                        ->where('name', 'like', "%{$token}%")
                        ->orWhere('short_description', 'like', "%{$token}%"));
                }
            })
            // Always push out-of-stock (0 stock) products to the very end
            ->orderByRaw('CASE WHEN available_stock > 0 OR stock_unlimited = 1 THEN 0 ELSE 1 END');

        return match ($sort) {
            'alpha', 'featured' => $query
                ->orderBy('name')
                ->orderBy('id'),
            'alpha_desc' => $query
                ->orderByDesc('name')
                ->orderBy('id'),
            'price_asc' => $query
                ->orderBy('price')
                ->orderBy('id'),
            'price_desc' => $query
                ->orderByDesc('price')
                ->orderBy('id'),
            'popular' => $query
                ->orderByDesc('sold_count')
                ->orderByDesc('is_featured'),
            'newest' => $query
                ->orderByDesc('id'),
            default => $query
                ->inRandomOrder($seed ?: ''),
        };
    }

    public function show(Request $request, string $slug): View|RedirectResponse
    {
        Product::ensureFreeAndStockColumnsExist();
        ProductSeoOptimizer::syncCatalogOnce();
        Product::seedInitialReviewsOnce();

        $product = Product::query()->where('slug', $slug)->first();

        if (! $product && is_numeric($slug)) {
            $byId = Product::query()->where('is_active', true)->find((int) $slug);
            if ($byId) {
                return redirect()->route('products.show', $byId, 301);
            }
        }

        if (! $product) {
            $legacyMatch = Product::query()
                ->where('is_active', true)
                ->whereJsonContains('legacy_slugs', $slug)
                ->first();

            if ($legacyMatch) {
                return redirect()->route('products.show', $legacyMatch, 301);
            }

            $trashed = Product::onlyTrashed()
                ->with('category')
                ->where(fn ($q) => $q->where('slug', $slug)->orWhereJsonContains('legacy_slugs', $slug))
                ->first();

            if ($trashed) {
                if ($trashed->category?->is_active) {
                    return redirect()->route('categories.show', $trashed->category, 301);
                }

                return redirect()->route('shop', [], 301);
            }

            if ($slug === 'test-reseller-api-elite') {
                return redirect()->route('shop', [], 301);
            }

            if (preg_match('/^express-?vpn-/i', $slug)) {
                $vpnCategory = Category::query()->where('slug', 'vpn-security')->where('is_active', true)->first();

                return $vpnCategory
                    ? redirect()->route('categories.show', $vpnCategory, 301)
                    : redirect()->route('shop', [], 301);
            }

            abort(404);
        }

        if (! $product->is_active && preg_match('/^express-?vpn-/i', $slug)) {
            $vpnCategory = Category::query()->where('slug', 'vpn-security')->where('is_active', true)->first();

            return $vpnCategory
                ? redirect()->route('categories.show', $vpnCategory, 301)
                : redirect()->route('shop', [], 301);
        }

        abort_unless($product->is_active, 404);

        try {
            app(PriceCalculator::class)->refresh($product);
            app(InventoryService::class)->refresh($product);
        } catch (\Throwable) {
        }

        if ($request->user()?->is_reseller) {
            $request->user()->loadMissing('resellerProductPrices');
        }

        $product->load(['category', 'approvedReviews']);
        if ($product->approvedReviews->count() < 25) {
            $product->ensureInitialReviewsSeeded();
            $product->load('approvedReviews');
        }
        $product->setAttribute('approved_reviews_count', $product->approvedReviews->count());
        $product->setAttribute('approved_reviews_avg_rating', round((float) ($product->approvedReviews->avg('rating') ?? 5.0), 2));

        $related = Product::query()
            ->select(self::CARD_COLUMNS)
            ->visible()
            ->whereKeyNot($product->id)
            ->with('category:id,name,slug')
            ->withCount('approvedReviews')
            ->withAvg('approvedReviews', 'rating')
            ->when($product->category_id, fn ($q) => $q->where('category_id', $product->category_id))
            ->orderByRaw('CASE WHEN available_stock > 0 OR stock_unlimited = 1 THEN 0 ELSE 1 END')
            ->inRandomOrder()
            ->limit(4)
            ->get();

        return view('store.product', compact('product', 'related'));
    }

    public function storeReview(Request $request, Product $product): RedirectResponse
    {
        abort_unless($product->is_active, 404);

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:80'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['required', 'string', 'min:3', 'max:600'],
        ]);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $request->user()?->id,
            'customer_name' => $data['customer_name'],
            'rating' => (int) $data['rating'],
            'comment' => $data['comment'],
            'is_approved' => true,
        ]);

        return redirect()->to(route('products.show', $product).'#reviews')->with('success', 'Thank you for your review!');
    }
}
