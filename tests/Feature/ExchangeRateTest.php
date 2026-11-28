<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'api.frankfurter.dev/*';

    public function test_price_is_converted_with_the_live_rate(): void
    {
        Http::fake([self::API => Http::response(['base' => 'USD', 'date' => '2026-11-27', 'rates' => ['EUR' => 0.91266]])]);
        $product = Product::factory()->create(['price' => '100.00']);

        $this->getJson("/api/products/{$product->id}/price?currency=eur")
            ->assertOk()
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.converted_price', '91.27')
            ->assertJsonPath('data.rate_is_stale', false);

        Http::assertSent(fn ($r) => $r['base'] === 'USD' && $r['symbols'] === 'EUR');
    }

    public function test_rates_are_cached(): void
    {
        Http::fake([self::API => Http::response(['date' => '2026-11-27', 'rates' => ['EUR' => 0.9]])]);
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}/price?currency=EUR")->assertOk();
        $this->getJson("/api/products/{$product->id}/price?currency=EUR")->assertOk();

        Http::assertSentCount(1);
    }

    public function test_outage_serves_the_last_known_rate_marked_stale(): void
    {
        $product = Product::factory()->create(['price' => '10.00']);
        Http::fakeSequence(self::API)
            ->push(['date' => '2026-11-27', 'rates' => ['EUR' => 0.9]])
            ->whenEmpty(fn () => throw new ConnectionException('timed out'));

        $this->getJson("/api/products/{$product->id}/price?currency=EUR")->assertOk();
        $this->travel(2)->hours(); // fresh cache expired, API now down

        $this->getJson("/api/products/{$product->id}/price?currency=EUR")
            ->assertOk()
            ->assertJsonPath('data.converted_price', '9.00')
            ->assertJsonPath('data.rate_is_stale', true);
    }

    public function test_outage_with_no_known_rate_is_503(): void
    {
        Http::fake([self::API => Http::response('bad gateway', 502)]);
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}/price?currency=EUR")
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Exchange rates are temporarily unavailable.']);
    }

    public function test_unknown_currency_is_422_and_input_is_validated(): void
    {
        Http::fake([self::API => Http::response(['message' => 'not found'], 404)]);
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}/price?currency=XXX")->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->getJson("/api/products/{$product->id}/price?currency=EURO")->assertUnprocessable();
        $this->getJson("/api/products/{$product->id}/price")->assertUnprocessable();
        $this->getJson('/api/products/999/price?currency=EUR')->assertNotFound();
    }

    public function test_same_currency_needs_no_api_call(): void
    {
        Http::fake();
        $product = Product::factory()->create(['price' => '5.00']);

        $this->getJson("/api/products/{$product->id}/price?currency=USD")->assertOk()->assertJsonPath('data.converted_price', '5.00');
        Http::assertNothingSent();
    }
}
