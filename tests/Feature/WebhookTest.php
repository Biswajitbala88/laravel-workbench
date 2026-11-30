<?php

namespace Tests\Feature;

use App\Jobs\ProcessPaymentWebhook;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\PaymentReceivedNotification;
use App\Webhooks\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payments.webhook_secret' => self::SECRET]);
        Notification::fake();
        $this->user = User::factory()->create(['phone' => '+15550001111']);
    }

    /** @return array{0: Order, 1: Payment} */
    private function pendingPayment(): array
    {
        Sanctum::actingAs($this->user, ['*']);
        $product = Product::factory()->create(['stock' => 10, 'price' => 10]);
        $orderId = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->json('data.id');
        $this->postJson("/api/orders/{$orderId}/pay")->assertCreated();

        return [Order::find($orderId), Payment::firstOrFail()];
    }

    private function send(array $event, ?string $signature = null)
    {
        $body = json_encode($event);
        $signature ??= (new WebhookSignature(self::SECRET))->sign($body, time());

        return $this->call('POST', '/api/webhooks/payments', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNATURE' => $signature,
        ], $body);
    }

    private function succeeded(Payment $payment, string $eventId = 'evt_1'): array
    {
        return ['id' => $eventId, 'type' => 'payment.succeeded', 'data' => ['payment_id' => $payment->provider_payment_id]];
    }

    public function test_signed_success_event_marks_payment_and_order_paid_and_notifies(): void
    {
        [$order, $payment] = $this->pendingPayment();

        $this->send($this->succeeded($payment))->assertOk()->assertJsonPath('message', 'Event received.');

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertNotNull(WebhookEvent::first()->processed_at);
        Notification::assertSentTo($this->user, PaymentReceivedNotification::class, fn ($n, $channels) => in_array(SmsChannel::class, $channels));
    }

    public function test_redelivered_event_is_acknowledged_but_processed_once(): void
    {
        [, $payment] = $this->pendingPayment();

        $this->send($this->succeeded($payment))->assertOk();
        $this->send($this->succeeded($payment))->assertOk()->assertJsonPath('message', 'Event already received.');

        $this->assertSame(1, WebhookEvent::count());
        Notification::assertSentToTimes($this->user, PaymentReceivedNotification::class, 1);
    }

    public function test_bad_missing_or_old_signatures_are_rejected(): void
    {
        [, $payment] = $this->pendingPayment();
        $event = $this->succeeded($payment);
        $body = json_encode($event);

        $this->send($event, 't='.time().',v1='.str_repeat('0', 64))->assertUnauthorized();
        $this->send($event, (new WebhookSignature('wrong-secret'))->sign($body, time()))->assertUnauthorized();
        // A genuine signature captured 10 minutes ago (replay attack).
        $this->send($event, (new WebhookSignature(self::SECRET))->sign($body, time() - 600))->assertUnauthorized();
        $this->call('POST', '/api/webhooks/payments', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertUnauthorized();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_tampered_body_fails_verification(): void
    {
        [, $payment] = $this->pendingPayment();
        $signature = (new WebhookSignature(self::SECRET))->sign(json_encode($this->succeeded($payment)), time());

        $this->send(['id' => 'evt_1', 'type' => 'payment.succeeded', 'data' => ['payment_id' => 'pi_someone_else']], $signature)
            ->assertUnauthorized();
    }

    public function test_a_late_failed_event_does_not_overwrite_success(): void
    {
        [$order, $payment] = $this->pendingPayment();

        $this->send($this->succeeded($payment, 'evt_ok'))->assertOk();
        $this->send(['id' => 'evt_fail', 'type' => 'payment.failed', 'data' => ['payment_id' => $payment->provider_payment_id, 'reason' => 'card_declined']])->assertOk();

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_failed_event_marks_a_pending_payment_failed(): void
    {
        [$order, $payment] = $this->pendingPayment();

        $this->send(['id' => 'evt_fail', 'type' => 'payment.failed', 'data' => ['payment_id' => $payment->provider_payment_id, 'reason' => 'card_declined']])->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('card_declined', $payment->fresh()->failure_reason);
        $this->assertSame('placed', $order->fresh()->status);
    }

    public function test_paid_order_cannot_be_cancelled(): void
    {
        [$order, $payment] = $this->pendingPayment();
        $this->send($this->succeeded($payment))->assertOk();

        $this->postJson("/api/orders/{$order->id}/cancel")->assertStatus(409);
    }

    public function test_endpoint_only_queues_the_work(): void
    {
        Queue::fake();
        [, $payment] = $this->pendingPayment();

        $this->send($this->succeeded($payment))->assertOk();

        Queue::assertPushedOn('webhooks', ProcessPaymentWebhook::class);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_malformed_event_is_400(): void
    {
        $this->send(['no' => 'id'])->assertStatus(400);
    }
}
