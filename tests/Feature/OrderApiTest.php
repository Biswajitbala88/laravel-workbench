<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_place_an_order(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $laptop = Product::factory()->create(['name' => 'Laptop', 'price' => '999.99', 'stock' => 5]);
        $mouse = Product::factory()->create(['name' => 'Mouse', 'price' => '0.10', 'stock' => 10]);

        $this->postJson('/api/orders', ['items' => [
            ['product_id' => $laptop->id, 'quantity' => 2],
            ['product_id' => $mouse->id, 'quantity' => 3],
        ]])->assertCreated()
            ->assertJsonPath('data.status', 'placed')
            ->assertJsonPath('data.total', '2000.28') // 2×999.99 + 3×0.10, exact in cents
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.product_name', 'Laptop')
            ->assertJsonPath('data.items.0.line_total', '1999.98');

        $this->assertSame(3, $laptop->fresh()->stock);
        $this->assertSame(7, $mouse->fresh()->stock);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_out_of_stock_rolls_back_the_whole_order(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $inStock = Product::factory()->create(['stock' => 5]);
        $lowStock = Product::factory()->create(['name' => 'Rare Item', 'stock' => 1]);

        $this->postJson('/api/orders', ['items' => [
            ['product_id' => $inStock->id, 'quantity' => 2],   // succeeds first...
            ['product_id' => $lowStock->id, 'quantity' => 3],  // ...then this fails
        ]])->assertStatus(409)
            ->assertJsonPath('message', 'Not enough stock for Rare Item: requested 3, available 1.');

        // The first decrement was rolled back; nothing was half-written.
        $this->assertSame(5, $inStock->fresh()->stock);
        $this->assertSame(1, $lowStock->fresh()->stock);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_failure_after_writes_rolls_back_stock_and_order(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 5]);

        // Simulate a crash after stock was decremented and the order row inserted.
        Order::created(fn () => throw new RuntimeException('Simulated failure mid-transaction'));

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]]]);
            $this->fail('Expected the simulated failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure mid-transaction', $e->getMessage());
        }

        $this->assertSame(5, $product->fresh()->stock);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_duplicate_lines_are_merged_and_checked_together(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 4]);

        // 3 + 2 = 5 > 4: must fail even though each line alone would fit.
        $this->postJson('/api/orders', ['items' => [
            ['product_id' => $product->id, 'quantity' => 3],
            ['product_id' => $product->id, 'quantity' => 2],
        ]])->assertStatus(409);

        $this->assertSame(4, $product->fresh()->stock);

        $this->postJson('/api/orders', ['items' => [
            ['product_id' => $product->id, 'quantity' => 1],
            ['product_id' => $product->id, 'quantity' => 2],
        ]])->assertCreated()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.quantity', 3);
    }

    public function test_stock_can_reach_exactly_zero_but_never_below(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 2]);

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertCreated();
        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertStatus(409);

        $this->assertSame(0, $product->fresh()->stock);
    }

    public function test_order_keeps_price_snapshot_when_product_changes_or_is_deleted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $product = Product::factory()->create(['name' => 'Old Name', 'price' => '10.00', 'stock' => 5]);

        $orderId = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertCreated()->json('data.id');

        $product->update(['name' => 'New Name', 'price' => '99.00']);

        $this->getJson("/api/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_name', 'Old Name')
            ->assertJsonPath('data.items.0.unit_price', '10.00');

        $product->delete();

        $this->getJson("/api/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', null)
            ->assertJsonPath('data.total', '10.00');
    }

    public function test_validation(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/orders', [])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', ['items' => [['product_id' => 999, 'quantity' => 0]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id', 'items.0.quantity']);
    }

    public function test_guest_cannot_order(): void
    {
        $this->postJson('/api/orders', ['items' => []])->assertUnauthorized();
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_users_only_see_their_own_orders(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $product = Product::factory()->create(['stock' => 10]);

        Sanctum::actingAs($alice, ['*']);
        $aliceOrder = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->json('data.id');

        Sanctum::actingAs($bob, ['*']);
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/orders/{$aliceOrder}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Order not found.']);

        Sanctum::actingAs($alice, ['*']);
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
    }

    public function test_listing_orders_does_not_run_a_query_per_order(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $product = Product::factory()->create(['stock' => 100]);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]]);
        }

        DB::enableQueryLog();
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(5, 'data');
        $selectsOnItems = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "order_items"'));

        $this->assertCount(1, $selectsOnItems, 'Items should be eager loaded in a single query.');
    }
}
