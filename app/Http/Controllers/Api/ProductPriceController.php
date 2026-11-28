<?php

namespace App\Http\Controllers\Api;

use App\ExchangeRates\ExchangeRateClient;
use App\Http\Controllers\Controller;
use App\Repositories\Contracts\ProductRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductPriceController extends Controller
{
    /** GET /api/products/{id}/price?currency=EUR */
    public function __invoke(Request $request, int $product, ProductRepository $products, ExchangeRateClient $rates): JsonResponse
    {
        $currency = strtoupper((string) $request->validate([
            'currency' => ['required', 'string', 'size:3', 'alpha'],
        ])['currency']);

        $model = $products->findOrFail($product);
        $base = config('services.payments.currency');
        $fx = $rates->rate($base, $currency);

        $cents = (int) round(((float) $model->price) * 100);

        return response()->json([
            'data' => [
                'product_id' => $model->id,
                'price' => $model->price,
                'base_currency' => $base,
                'currency' => $currency,
                'rate' => $fx['rate'],
                'converted_price' => number_format(round($cents * $fx['rate']) / 100, 2, '.', ''),
                'rate_date' => $fx['date'],
                'rate_is_stale' => $fx['stale'],
            ],
        ]);
    }
}
