<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Repositories\Contracts\ProductRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    // Constructor injection: the container builds the controller and passes
    // whatever ProductRepository is bound (cached Eloquent repo by default).
    public function __construct(private readonly ProductRepository $products) {}

    /** Allowed values for ?sort= ("-" prefix = descending). */
    public const SORTS = ['name', '-name', 'price', '-price', 'created_at', '-created_at'];

    /**
     * GET /products?search=&sort=-price&min_price=10&max_price=50&in_stock=1&per_page=15
     *
     * Unknown sort values and malformed filters are a 422, not silently ignored:
     * a client typo should fail loudly instead of returning the wrong order.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(self::SORTS)],
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'min:0'],
            'in_stock' => ['sometimes', 'boolean'],
        ]);

        if (isset($filters['in_stock'])) {
            $filters['in_stock'] = $request->boolean('in_stock');
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        return ProductResource::collection($this->products->paginate($filters, $perPage));
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = Product::create($request->validated());

        // 201 + Location: where the new resource lives.
        return response()->json([
            'message' => 'Product created successfully.',
            'data' => new ProductResource($product->refresh()),
        ], 201)->header('Location', route('products.show', $product->id));
    }

    /**
     * int, not Product: no route-model binding, so the read can come from the cache.
     *
     * Conditional GET: the ETag changes whenever the product does (its version
     * is bumped on every write). A client that sends it back in If-None-Match
     * gets an empty 304 instead of the body when nothing changed.
     */
    public function show(Request $request, int $product): JsonResponse
    {
        $product = $this->products->findOrFail($product);

        $response = response()->json(['data' => new ProductResource($product)])
            ->setEtag("product-{$product->id}-v{$product->version}", weak: true)
            ->setPublic()
            ->setMaxAge(0);

        $response->isNotModified($request);

        return $response;
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $product->update($request->validated());

        return response()->json([
            'message' => 'Product updated successfully.',
            'data' => new ProductResource($product),
        ]);
    }

    public function destroy(Product $product): JsonResponse
    {
        Gate::authorize('delete', $product);

        $product->delete();

        return response()->json(['message' => 'Product deleted successfully.']);
    }
}
