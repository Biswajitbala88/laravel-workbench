<?php

namespace Tests\Feature;

use App\Events\OrderCancelled;
use App\Events\OrderPlaced;
use App\Listeners\SendOrderConfirmation;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderPlacedNotification;
use App\Providers\RepositoryServiceProvider;
use App\Repositories\CachedProductRepository;
use App\Repositories\Contracts\ProductRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ArchitectureTest extends TestCase
{
    use RefreshDatabase;

    // ---- Service container & providers -------------------------------------

    public function test_container_binds_the_interface_to_the_cached_decorator_as_a_singleton(): void
    {
        // Declared deferred. (The console kernel — which tests boot through — loads
        // every deferred provider up front, so it is only lazy on HTTP requests.)
        $provider = $this->app->getProvider(RepositoryServiceProvider::class);
        $this->assertTrue($provider->isDeferred());
        $this->assertSame([ProductRepository::class], $provider->provides());

        $repo = $this->app->make(ProductRepository::class);

        $this->assertInstanceOf(CachedProductRepository::class, $repo);
        $this->assertSame($repo, $this->app->make(ProductRepository::class));
    }

    public function test_controller_depends_on_the_abstraction_so_it_can_be_swapped(): void
    {
        $this->app->instance(ProductRepository::class, new class implements ProductRepository
        {
            public function paginate(array $filters, int $perPage): LengthAwarePaginator
            {
                throw new \LogicException('not used');
            }

            public function findOrFail(int $id): Product
            {
                return (new Product)->forceFill(['id' => $id, 'name' => 'From a fake repository', 'price' => '1.00', 'stock' => 0, 'version' => 0]);
            }
        });

        $this->getJson('/api/products/42')
            ->assertOk()
            ->assertJsonPath('data.name', 'From a fake repository');
    }

    // ---- Caching + invalidation --------------------------------------------

    public function test_product_show_is_served_from_cache_on_the_second_read(): void
    {
        $product = Product::factory()->create();
        $this->getJson("/api/products/{$product->id}")->assertOk();

        DB::enableQueryLog();
        $this->getJson("/api/products/{$product->id}")->assertOk()->assertJsonPath('data.id', $product->id);

        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_every_kind_of_write_invalidates_the_cached_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 10, 'price' => 5]);
        $show = fn () => $this->getJson("/api/products/{$product->id}")->json('data');

        $show(); // warm the cache

        $this->patchJson("/api/products/{$product->id}", ['price' => 7])->assertOk();          // Eloquent → observer
        $this->assertSame('7.00', $show()['price']);

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => 5])->assertOk(); // query builder
        $this->assertSame(15, $show()['stock']);

        $orderId = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 3]]])
            ->assertCreated()->json('data.id');                                                  // OrderPlaced listener
        $this->assertSame(12, $show()['stock']);

        $this->postJson("/api/orders/{$orderId}/cancel")->assertOk();                             // OrderCancelled listener
        $this->assertSame(15, $show()['stock']);

        $this->deleteJson("/api/products/{$product->id}")->assertOk();
        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    // ---- Events & listeners -------------------------------------------------

    public function test_placing_and_cancelling_dispatch_domain_events(): void
    {
        Event::fake([OrderPlaced::class, OrderCancelled::class]);
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 5]);

        $id = $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->json('data.id');
        $this->postJson("/api/orders/{$id}/cancel")->assertOk();

        Event::assertDispatched(OrderPlaced::class, fn ($e) => $e->order->id === $id);
        Event::assertDispatched(OrderCancelled::class, fn ($e) => $e->order->id === $id);
    }

    public function test_confirmation_is_sent_through_a_queued_listener(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 5]);

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertCreated();

        Queue::assertPushed(CallQueuedListener::class, fn ($job) => $job->class === SendOrderConfirmation::class);
    }

    public function test_customer_gets_a_confirmation_but_not_for_a_rolled_back_order(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $product = Product::factory()->create(['stock' => 5, 'name' => 'Desk Lamp']);

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertCreated();
        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 99]]])->assertStatus(409);

        Notification::assertSentToTimes($user, OrderPlacedNotification::class, 1);
        Notification::assertSentTo($user, OrderPlacedNotification::class, function ($n) use ($user) {
            $mail = $n->toMail($user);

            return str_contains(implode("\n", $mail->introLines), '2 × Desk Lamp');
        });
    }

    // ---- Middleware ----------------------------------------------------------

    public function test_every_response_gets_a_request_id(): void
    {
        $id = $this->getJson('/api/products')->assertOk()->headers->get('X-Request-Id');
        $this->assertTrue(Str::isUuid($id));

        // Unmatched routes too (global middleware runs before routing).
        $this->assertNotNull($this->getJson('/api/nope')->assertNotFound()->headers->get('X-Request-Id'));
    }

    public function test_a_sane_incoming_request_id_is_kept_and_junk_is_replaced(): void
    {
        $this->withHeader('X-Request-Id', 'gateway-abc-12345')->getJson('/api/products')
            ->assertHeader('X-Request-Id', 'gateway-abc-12345');

        $junk = $this->withHeader('X-Request-Id', "evil\nheader")->getJson('/api/products')->headers->get('X-Request-Id');
        $this->assertTrue(Str::isUuid($junk));
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $this->getJson('/api/products')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeaderMissing('Strict-Transport-Security'); // plain HTTP

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $response = $this->withToken('anything')->getJson('/api/orders');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
