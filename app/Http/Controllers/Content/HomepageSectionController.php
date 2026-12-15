<?php

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use App\Models\Content\HomepageSection;
use App\Models\Product\Brand;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductBundling;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class HomepageSectionController extends Controller
{
    public function index()
    {
        $sections = HomepageSection::orderBy('sort_order')->get();
        return view('pages.content.homepage.index', compact('sections'));
    }

    public function create()
    {
        $brands = Brand::where('deleted', false)->orderBy('name')->get();
        $categories = Category::where('deleted', false)->orderBy('name')->get();
        $products = Product::where('deleted', false)
            ->where('status', true)
            ->where(function ($q) {
                $q->where('show_on_web', true)->orWhereNull('show_on_web');
            })
            ->where(function ($q) {
                $q->where('is_bundle', false)->orWhereNull('is_bundle');
            })
            ->whereHas('variants', function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->where('sell_price', '>', 0);
            })
            ->with([
                'images' => fn($q) => $q->orderBy('sort_order'),
                'brand:id,name',
                'category:id,name',
                'variants' => fn($q) => $q->where('deleted', false)->where('status', true)->where('sell_price', '>', 0)->select(['id', 'product_id', 'variant_name', 'sell_price']),
            ])
            ->orderBy('name')
            ->get();

        $bundles = ProductBundling::where('deleted', false)
            ->where('is_active', true)
            ->with([
                'items.product.images' => fn($q) => $q->orderBy('sort_order'),
            ])
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'image_url', 'banner_image']);

        return view('pages.content.homepage.create', compact('brands', 'categories', 'products', 'bundles'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'sort_order' => 'required|integer',
            'platform' => 'required|in:web,mobile,all',
            'content_type' => 'required|in:product,category,brand,combination',
        ]);

        $title = $request->input('title');
        $sectionKey = $request->input('section_key');
        if (empty($sectionKey)) {
            $sectionKey = Str::slug($title, '_');
        } else {
            $sectionKey = Str::slug($sectionKey, '_');
        }

        $originalKey = $sectionKey;
        $counter = 1;
        while (HomepageSection::where('section_key', $sectionKey)->exists()) {
            $sectionKey = "{$originalKey}_{$counter}";
            $counter++;
        }

        $meta = [
            'platform' => $request->input('platform', 'all'),
            'content_type' => $request->input('content_type', 'product'),
            'selected_products' => (array) $request->input('selected_products', []),
            'selected_bundles' => (array) $request->input('selected_bundles', []),
            'selected_brands' => (array) $request->input('selected_brands', []),
            'selected_categories' => (array) $request->input('selected_categories', []),
            'custom_note' => $request->input('custom_note'),
        ];

        HomepageSection::create([
            'title' => $title,
            'section_key' => $sectionKey,
            'sort_order' => (int) $request->input('sort_order', 0),
            'is_visible' => $request->has('is_visible'),
            'meta' => $meta,
        ]);

        return redirect()->route('content.homepage.index')->with('success', 'Homepage section created successfully.');
    }

    protected function isRecommendationSection(HomepageSection $section): bool
    {
        $key = strtolower((string) $section->section_key);
        return in_array($key, ['rekomendasi', 'recommended', 'recommendations'], true)
            || str_contains($key, 'rekomendasi')
            || str_contains($key, 'recommend');
    }

    protected function isNewArrivalSection(HomepageSection $section): bool
    {
        $key = strtolower((string) $section->section_key);
        return in_array($key, ['new_arrival', 'new_arrivals'], true)
            || str_contains($key, 'new_arrival');
    }

    public function edit($id)
    {
        $section = HomepageSection::findOrFail($id);
        $selectedProductIds = (array) ($section->meta['selected_products'] ?? []);
        $brands = Brand::where('deleted', false)->orderBy('name')->get();
        $categories = Category::where('deleted', false)->orderBy('name')->get();
        $isRecommendationSection = $this->isRecommendationSection($section);
        $isNewArrivalSection = $this->isNewArrivalSection($section);

        $productsQuery = Product::where('deleted', false)
            ->where('status', true)
            ->where(function ($q) {
                $q->where('show_on_web', true)->orWhereNull('show_on_web');
            })
            ->where(function ($q) {
                $q->where('is_bundle', false)->orWhereNull('is_bundle');
            })
            ->whereHas('variants', function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->where('sell_price', '>', 0);
            });

        if ($isRecommendationSection) {
            $productsQuery
                ->where(function ($q) {
                    $q->where('is_new', false)->orWhereNull('is_new');
                })
                ->where(function ($q) {
                    $q->where('best_seller', false)->orWhereNull('best_seller');
                })
                ->whereDoesntHave('tags', function ($tq) {
                    $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS', 'BEST SELLER', 'BEST SELLERS', 'BESTSELLER')");
                });
        } elseif ($isNewArrivalSection) {
            $productsQuery->where(function ($q) {
                $q->where('is_new', true)
                  ->orWhereHas('tags', fn($tq) => $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS')"));
            });
        }

        $products = $productsQuery
            ->with([
                'images' => fn($q) => $q->orderBy('sort_order'),
                'brand:id,name',
                'category:id,name',
                'variants' => fn($q) => $q->where('deleted', false)->where('status', true)->where('sell_price', '>', 0)->select(['id', 'product_id', 'variant_name', 'sell_price']),
            ])
            ->orderBy('name')
            ->get();

        $eligibleProductIds = $products->pluck('id')->toArray();
        $ineligibleSelectedIds = array_values(array_diff($selectedProductIds, $eligibleProductIds));
        $ineligibleProducts = !empty($ineligibleSelectedIds)
            ? Product::withoutGlobalScopes()->whereIn('id', $ineligibleSelectedIds)->get(['id', 'name', 'code'])
            : collect();

        $bundles = ProductBundling::where('deleted', false)
            ->where('is_active', true)
            ->with([
                'items.product.images' => fn($q) => $q->orderBy('sort_order'),
            ])
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'image_url', 'banner_image']);

        return view('pages.content.homepage.edit', compact('section', 'brands', 'categories', 'products', 'bundles', 'ineligibleProducts', 'isRecommendationSection', 'isNewArrivalSection'));
    }

    public function update(Request $request, $id)
    {
        $section = HomepageSection::findOrFail($id);

        $request->validate([
            'title' => 'required|string|max:255',
            'sort_order' => 'required|integer',
            'platform' => 'required|in:web,mobile,all',
            'content_type' => 'required|in:product,category,brand,combination',
        ]);

        $selectedProductIds = (array) $request->input('selected_products', []);
        if (!empty($selectedProductIds)) {
            if ($this->isRecommendationSection($section)) {
                $selectedProductIds = Product::whereIn('id', $selectedProductIds)
                    ->where(function ($q) {
                        $q->where('is_new', false)->orWhereNull('is_new');
                    })
                    ->where(function ($q) {
                        $q->where('best_seller', false)->orWhereNull('best_seller');
                    })
                    ->whereDoesntHave('tags', function ($tq) {
                        $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS', 'BEST SELLER', 'BEST SELLERS', 'BESTSELLER')");
                    })
                    ->pluck('id')
                    ->toArray();
            } elseif ($this->isNewArrivalSection($section)) {
                $selectedProductIds = Product::whereIn('id', $selectedProductIds)
                    ->where(function ($q) {
                        $q->where('is_new', true)
                          ->orWhereHas('tags', fn($tq) => $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS')"));
                    })
                    ->pluck('id')
                    ->toArray();
            }
        }

        $meta = is_array($section->meta) ? $section->meta : [];
        $meta['platform'] = $request->input('platform', 'all');
        $meta['content_type'] = $request->input('content_type', 'product');
        $meta['selected_products'] = array_values($selectedProductIds);
        $meta['selected_bundles'] = (array) $request->input('selected_bundles', []);
        $meta['selected_brands'] = (array) $request->input('selected_brands', []);
        $meta['selected_categories'] = (array) $request->input('selected_categories', []);
        if ($request->has('custom_note')) {
            $meta['custom_note'] = $request->input('custom_note');
        }

        $section->update([
            'title' => $request->input('title'),
            'sort_order' => (int) $request->input('sort_order', 0),
            'is_visible' => $request->has('is_visible'),
            'meta' => $meta,
        ]);

        return redirect()->route('content.homepage.index')->with('success', 'Homepage section updated successfully.');
    }

    public function destroy($id)
    {
        $section = HomepageSection::findOrFail($id);
        $section->delete();
        return redirect()->route('content.homepage.index')->with('success', 'Homepage section deleted successfully.');
    }

    public function updateOrder(Request $request, $id)
    {
        $section = HomepageSection::findOrFail($id);
        $request->validate(['sort_order' => 'required|integer']);
        $section->update(['sort_order' => $request->sort_order]);

        return response()->json(['success' => true, 'message' => 'Order updated successfully.']);
    }
}
