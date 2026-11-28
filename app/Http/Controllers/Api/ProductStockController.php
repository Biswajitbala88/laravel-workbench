<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientStockForAdjustmentException;
use App\Exceptions\StaleProductException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\AdjustStockRequest;
use App\Http\Requests\Product\SetStockRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProductStockController extends Controller
{
    // Query-builder updates skip the ProductObserver, so invalidate explicitly.
    public function __construct(private readonly ProductCache $cache) {}

    /**
     * PUT /api/products/{product}/stock — OPTIMISTIC locking.
     *
     * "Set stock to 40, but only if nobody changed the product since I read version 7":
     *   UPDATE products SET stock = 40, version = version + 1 WHERE id = ? AND version = 7
     * No lock is held while the user stares at the edit form. 0 rows → someone
     * else won → 409 with the current data.
     */
    public function set(SetStockRequest $request, Product $product): JsonResponse
    {
        $sentVersion = (int) $request->validated('version');

        $updated = Product::whereKey($product->id)
            ->where('version', $sentVersion)
            ->update([
                'stock' => $request->validated('stock'),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

        $this->cache->forget($product->id);

        if ($updated === 0) {
            throw new StaleProductException($product->refresh(), $sentVersion);
        }

        return response()->json([
            'message' => 'Stock updated successfully.',
            'data' => new ProductResource($product->refresh()),
        ]);
    }

    /**
     * POST /api/products/{product}/stock/adjust — ATOMIC relative update.
     *
     * "Add 10" / "remove 3" doesn't need the current value, so no read and no
     * version: the database does the arithmetic in one statement.
     */
    public function adjust(AdjustStockRequest $request, Product $product): JsonResponse
    {
        $delta = (int) $request->validated('delta');
        $extra = ['version' => DB::raw('version + 1')];

        if ($delta > 0) {
            Product::whereKey($product->id)->increment('stock', $delta, $extra);
        } else {
            // stock is UNSIGNED: "SET stock = stock + -5" errors on MySQL when it would go
            // negative, so removals are a guarded decrement instead:
            //   UPDATE products SET stock = stock - 5 WHERE id = ? AND stock >= 5
            $updated = Product::whereKey($product->id)
                ->where('stock', '>=', -$delta)
                ->decrement('stock', -$delta, $extra);

            if ($updated === 0) {
                throw new InsufficientStockForAdjustmentException(-$delta, (int) $product->refresh()->stock);
            }
        }

        $this->cache->forget($product->id);

        return response()->json([
            'message' => 'Stock adjusted successfully.',
            'data' => new ProductResource($product->refresh()),
        ]);
    }
}
