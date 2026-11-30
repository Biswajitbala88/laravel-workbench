<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function countQueries(callable $callback): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $callback();

        return $count;
    }

    private function buy(Product $product, int $quantity): int
    {
        return $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => $quantity]]])
            ->assertCreated()->json('data.id');
    }

    // ---- N+1 -----------------------------------------------------------------

    public function test_lazy_loading_a_relation_throws_outside_production(): void
    {
        $user = User::factory()->create();
        $user->orders()->createMany([['total' => 1], ['total' => 2]]);

        $this->expectException(LazyLoadingViolationException::class);

        foreach (Order::all() as $order) {
            $order->items; // N+1: one query per order — caught instead of shipped
        }
    }

    public function test_orders_index_runs_the_same_number_of_queries_for_1_or_20_orders(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $product = Product::factory()->create(['stock' => 1000]);

        $this->buy($product, 1);
        $one = $this->countQueries(fn () => $this->getJson('/api/orders')->assertOk());

        for ($i = 0; $i < 19; $i++) {
            $this->buy($product, 1);
        }
        $twenty = $this->countQueries(fn () => $this->getJson('/api/orders')->assertOk()->assertJsonCount(15, 'data'));

        $this->assertSame($one, $twenty);
    }

    // ---- Query optimization + caching -----------------------------------------

    public function test_top_products_report_aggregates_in_one_query_and_ignores_cancelled_orders(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        [$lamp, $desk, $chair] = Product::factory()->count(3)->sequence(
            ['name' => 'Lamp', 'price' => 10, 'stock' => 100],
            ['name' => 'Desk', 'price' => 200, 'stock' => 100],
            ['name' => 'Chair', 'price' => 50, 'stock' => 100],
        )->create();

        $this->buy($lamp, 5);
        $this->buy($lamp, 3);
        $this->buy($desk, 2);
        $cancelled = $this->buy($chair, 50);
        $this->postJson("/api/orders/{$cancelled}/cancel")->assertOk();

        $queries = $this->countQueries(function () {
            $this->getJson('/api/reports/top-products?limit=5')
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.product_name', 'Lamp')
                ->assertJsonPath('data.0.units', 8)
                ->assertJsonPath('data.0.revenue', '80.00')
                ->assertJsonPath('data.0.orders', 2)
                ->assertJsonPath('data.1.product_name', 'Desk');
        });

        // token lookup + token last_used_at update + the single report query
        $this->assertLessThanOrEqual(3, $queries);
    }

    public function test_report_is_cached(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 100]);
        $this->buy($product, 1);

        $this->getJson('/api/reports/top-products')->assertJsonPath('data.0.units', 1);
        $this->buy($product, 4);

        // Served from cache: still 1 (fresh for 5 min by design; reports tolerate staleness).
        $this->getJson('/api/reports/top-products')->assertJsonPath('data.0.units', 1);

        $this->travel(11)->minutes();
        $this->getJson('/api/reports/top-products')->assertJsonPath('data.0.units', 5);
    }

    public function test_report_is_admin_only_and_validated(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson('/api/reports/top-products')->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $this->getJson('/api/reports/top-products?limit=500')->assertUnprocessable()->assertJsonValidationErrors('limit');
    }
}
