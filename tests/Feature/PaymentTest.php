<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Payments\PaymentGateway;
use App\Payments\StripePaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private function placeOrder(int $quantity = 2): int
    {
        $product = Product::factory()->create(['stock' => 10, 'price' => '12.50']);

        return $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => $quantity]]])
            ->assertCreated()->json('data.id');
    }

    public function test_paying_an_order_creates_a_pending_payment_and_returns_a_client_secret(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();

        $this->postJson("/api/orders/{$orderId}/pay")
            ->assertCreated()
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.payment.amount', '25.00')
            ->assertJsonPath('data.payment.provider', 'fake')
            ->assertJsonStructure(['data' => ['client_secret']]);
    }

    public function test_paying_again_reuses_the_pending_payment(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();

        $first = $this->postJson("/api/orders/{$orderId}/pay")->assertCreated()->json('data.payment');
        $second = $this->postJson("/api/orders/{$orderId}/pay")->assertOk()->json('data.payment');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['provider_payment_id'], $second['provider_payment_id']);
        $this->assertSame(1, Payment::count());
    }

    public function test_cancelled_orders_and_other_users_orders_cannot_be_paid(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();
        $this->postJson("/api/orders/{$orderId}/cancel")->assertOk();

        $this->postJson("/api/orders/{$orderId}/pay")
            ->assertStatus(409)
            ->assertJsonPath('message', "Order #{$orderId} is cancelled and cannot be paid.");

        $other = $this->placeOrder();
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->postJson("/api/orders/{$other}/pay")->assertNotFound();
    }

    public function test_stripe_driver_sends_amount_in_cents_with_an_idempotency_key(): void
    {
        config(['services.payments.driver' => 'stripe', 'services.payments.stripe.secret' => 'sk_test_123']);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::fake(['api.stripe.com/*' => Http::response([
            'id' => 'pi_123', 'status' => 'requires_payment_method', 'client_secret' => 'pi_123_secret_abc',
        ])]);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();

        $this->postJson("/api/orders/{$orderId}/pay")
            ->assertCreated()
            ->assertJsonPath('data.payment.provider', 'stripe')
            ->assertJsonPath('data.payment.provider_payment_id', 'pi_123')
            ->assertJsonPath('data.client_secret', 'pi_123_secret_abc');

        $this->assertInstanceOf(StripePaymentGateway::class, $this->app->make(PaymentGateway::class));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.stripe.com/v1/payment_intents'
            && $r['amount'] === 2500
            && $r['currency'] === 'usd'
            && $r->hasHeader('Authorization', 'Bearer sk_test_123')
            && str_starts_with($r->header('Idempotency-Key')[0], 'payment-'));
    }

    public function test_provider_outage_returns_502_and_a_retry_reuses_the_payment(): void
    {
        config(['services.payments.driver' => 'stripe', 'services.payments.stripe.secret' => 'sk_test_123']);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::fakeSequence('api.stripe.com/*')
            ->push(['error' => 'down'], 503)->push(['error' => 'down'], 503)->push(['error' => 'down'], 503)
            ->push(['id' => 'pi_9', 'status' => 'requires_payment_method', 'client_secret' => 's']);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();

        // 3 attempts (with retry) all 503 → our API says 502 Bad Gateway, not 500.
        $this->postJson("/api/orders/{$orderId}/pay")->assertStatus(502)->assertHeader('Retry-After', '5');
        $this->assertSame('placed', Order::find($orderId)->status);

        $this->postJson("/api/orders/{$orderId}/pay")->assertOk()->assertJsonPath('data.payment.provider_payment_id', 'pi_9');
        $this->assertSame(1, Payment::count());
    }

    public function test_stripe_4xx_is_not_retried(): void
    {
        config(['services.payments.driver' => 'stripe', 'services.payments.stripe.secret' => 'sk_bad']);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $orderId = $this->placeOrder();

        $this->postJson("/api/orders/{$orderId}/pay")->assertStatus(502);
        Http::assertSentCount(1);
    }
}
