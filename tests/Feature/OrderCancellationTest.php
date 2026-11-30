<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderCancellationTest extends TestCase
{
    use RefreshDatabase;

    private function placeOrder(array $items): int
    {
        return $this->postJson('/api/orders', ['items' => $items])->assertCreated()->json('data.id');
    }

    public function test_cancelling_restores_stock_and_marks_order_cancelled(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $a = Product::factory()->create(['stock' => 5]);
        $b = Product::factory()->create(['stock' => 3]);

        $orderId = $this->placeOrder([
            ['product_id' => $a->id, 'quantity' => 2],
            ['product_id' => $b->id, 'quantity' => 3],
        ]);
        $this->assertSame(3, $a->fresh()->stock);
        $this->assertSame(0, $b->fresh()->stock);

        $this->postJson("/api/orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('message', 'Order cancelled successfully.');

        $this->assertSame(5, $a->fresh()->stock);
        $this->assertSame(3, $b->fresh()->stock);
        $this->assertNotNull(Order::find($orderId)->cancelled_at);
    }

    public function test_cancelling_twice_restores_stock_only_once(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 5]);
        $orderId = $this->placeOrder([['product_id' => $product->id, 'quantity' => 2]]);

        $this->postJson("/api/orders/{$orderId}/cancel")->assertOk();
        $this->postJson("/api/orders/{$orderId}/cancel")
            ->assertStatus(409)
            ->assertExactJson(['message' => "Order #{$orderId} is already cancelled and cannot be cancelled."]);

        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_items_whose_product_was_deleted_are_skipped(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $kept = Product::factory()->create(['stock' => 5]);
        $deleted = Product::factory()->create(['stock' => 5]);
        $orderId = $this->placeOrder([
            ['product_id' => $kept->id, 'quantity' => 1],
            ['product_id' => $deleted->id, 'quantity' => 1],
        ]);
        $deleted->delete();

        $this->postJson("/api/orders/{$orderId}/cancel")->assertOk();

        $this->assertSame(5, $kept->fresh()->stock);
    }

    public function test_cannot_cancel_someone_elses_order(): void
    {
        $product = Product::factory()->create(['stock' => 5]);
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder([['product_id' => $product->id, 'quantity' => 2]]);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->postJson("/api/orders/{$orderId}/cancel")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Order not found.']);

        $this->assertSame(3, $product->fresh()->stock);
        $this->assertSame('placed', Order::find($orderId)->status);
    }

    public function test_guest_cannot_cancel(): void
    {
        $this->postJson('/api/orders/1/cancel')->assertUnauthorized();
    }
}
