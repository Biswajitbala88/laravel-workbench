<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpireUnpaidOrdersTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->product = Product::factory()->create(['stock' => 10, 'price' => '5.00']);
    }

    private function placeOrder(int $hoursAgo): int
    {
        $id = $this->postJson('/api/orders', ['items' => [['product_id' => $this->product->id, 'quantity' => 2]]])
            ->assertCreated()->json('data.id');

        Order::whereKey($id)->update(['created_at' => now()->subHours($hoursAgo)]);

        return $id;
    }

    public function test_old_unpaid_orders_are_cancelled_and_restocked(): void
    {
        $old = $this->placeOrder(25);
        $recent = $this->placeOrder(1);

        $this->artisan('orders:expire-unpaid', ['--hours' => 24])
            ->expectsOutput('Expired 1 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame(Order::STATUS_CANCELLED, Order::find($old)->status);
        $this->assertSame(Order::STATUS_PLACED, Order::find($recent)->status);
        $this->assertSame(8, $this->product->refresh()->stock);
    }

    public function test_orders_being_paid_or_already_paid_are_left_alone(): void
    {
        $beingPaid = $this->placeOrder(25);
        $this->postJson("/api/orders/{$beingPaid}/pay")->assertCreated();
        $paid = $this->placeOrder(25);
        Order::whereKey($paid)->update(['status' => Order::STATUS_PAID]);

        $this->artisan('orders:expire-unpaid')->expectsOutput('Expired 0 unpaid order(s).')->assertSuccessful();

        $this->assertSame(Order::STATUS_PLACED, Order::find($beingPaid)->status);
        $this->assertSame(Order::STATUS_PAID, Order::find($paid)->status);
        $this->assertSame(6, $this->product->refresh()->stock);
    }

    public function test_running_twice_restocks_only_once(): void
    {
        $this->placeOrder(25);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->artisan('orders:expire-unpaid')->expectsOutput('Expired 0 unpaid order(s).')->assertSuccessful();

        $this->assertSame(10, $this->product->refresh()->stock);
    }

    public function test_hours_must_be_positive(): void
    {
        $this->artisan('orders:expire-unpaid', ['--hours' => 0])->assertFailed();
    }
}
