<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Laravel\Sanctum\Sanctum;
use PDOException;
use Tests\TestCase;

/**
 * DatabaseMigrations instead of RefreshDatabase on purpose: RefreshDatabase
 * wraps each test in a transaction, which makes the app's transaction a
 * nested one, and Laravel never retries nested transactions.
 */
class DeadlockHandlingTest extends TestCase
{
    use DatabaseMigrations;

    private function deadlock(): QueryException
    {
        return new QueryException('sqlite', 'insert into "orders" ...', [], new PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'
        ));
    }

    private function placeOrder(Product $product)
    {
        return $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]]]);
    }

    public function test_a_deadlock_is_retried_and_the_order_succeeds_once(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 10]);

        $attempts = 0;
        Order::creating(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw $this->deadlock();
            }
        });

        $this->placeOrder($product)->assertCreated();

        $this->assertSame(2, $attempts);
        // The first attempt's stock decrement was rolled back, not applied twice.
        $this->assertSame(8, $product->fresh()->stock);
        $this->assertSame(1, Order::count());
    }

    public function test_deadlock_on_every_attempt_returns_503_with_retry_after(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 10]);

        $attempts = 0;
        Order::creating(function () use (&$attempts) {
            $attempts++;
            throw $this->deadlock();
        });

        $this->placeOrder($product)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertExactJson(['message' => 'The server is busy. Please retry the request.']);

        $this->assertSame(3, $attempts);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(0, Order::count());
    }
}
