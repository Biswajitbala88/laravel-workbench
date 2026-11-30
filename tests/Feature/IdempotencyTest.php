<?php

namespace Tests\Feature;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->product = Product::factory()->create(['stock' => 10]);
        Sanctum::actingAs($this->user, ['*']);
    }

    private function order(string $key, int $quantity = 2)
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/orders', ['items' => [['product_id' => $this->product->id, 'quantity' => $quantity]]]);
    }

    public function test_retry_with_same_key_replays_response_and_does_not_order_twice(): void
    {
        $first = $this->order('key-1')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $retry = $this->order('key-1')->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $retry->json());
        $this->assertSame(1, Order::count());
        $this->assertSame(8, $this->product->fresh()->stock);
    }

    public function test_same_key_with_different_body_is_rejected(): void
    {
        $this->order('key-1', 2)->assertCreated();

        $this->order('key-1', 3)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This Idempotency-Key was already used for a different request.');

        $this->assertSame(1, Order::count());
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $this->order('shared-key')->assertCreated();

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->order('shared-key')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, Order::count());
    }

    public function test_without_header_every_request_runs(): void
    {
        $body = ['items' => [['product_id' => $this->product->id, 'quantity' => 1]]];
        $this->postJson('/api/orders', $body)->assertCreated();
        $this->postJson('/api/orders', $body)->assertCreated();

        $this->assertSame(2, Order::count());
    }

    public function test_client_errors_are_replayed_too(): void
    {
        $this->order('key-1', 50)->assertStatus(409);
        $this->product->update(['stock' => 100]);

        // Same key → same answer, even though it would now succeed. A new attempt needs a new key.
        $this->order('key-1', 50)->assertStatus(409)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(0, Order::count());
    }

    public function test_request_still_in_flight_returns_409(): void
    {
        $this->order('key-1')->assertCreated();
        IdempotencyKey::query()->update(['response_status' => null, 'response_body' => null]);

        $this->order('key-1')->assertStatus(409)->assertHeader('Retry-After', '1');
    }

    public function test_abandoned_claim_is_taken_over_after_timeout(): void
    {
        // A request claimed the key, then the worker crashed before storing a response.
        $fingerprint = hash('sha256', 'POST|api/orders|'.json_encode(['items' => [['product_id' => $this->product->id, 'quantity' => 2]]]));
        IdempotencyKey::create(['user_id' => $this->user->id, 'key' => 'key-1', 'fingerprint' => $fingerprint]);

        $this->travel(2)->minutes();

        $this->order('key-1')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(1, Order::count());
    }

    public function test_server_error_releases_the_key_so_the_client_can_retry(): void
    {
        $fail = true;
        Order::creating(function () use (&$fail) {
            if ($fail) {
                throw new RuntimeException('database went away');
            }
        });

        $this->order('key-1')->assertStatus(500);
        $this->assertSame(0, IdempotencyKey::count());

        $fail = false;
        $this->order('key-1')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_key_longer_than_255_chars_is_rejected(): void
    {
        $this->order(str_repeat('a', 256))->assertStatus(400);
    }

    public function test_old_keys_are_pruned(): void
    {
        $this->order('key-1')->assertCreated();
        $this->travel(25)->hours();

        $this->artisan('model:prune', ['--model' => [IdempotencyKey::class]])->assertSuccessful();

        $this->assertSame(0, IdempotencyKey::count());
    }
}
