<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductStockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
    }

    public function test_set_stock_with_current_version_succeeds_and_bumps_version(): void
    {
        $product = Product::factory()->create(['stock' => 10]);

        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 40, 'version' => 0])
            ->assertOk()
            ->assertJsonPath('data.stock', 40)
            ->assertJsonPath('data.version', 1);
    }

    public function test_set_stock_with_stale_version_is_rejected_with_current_state(): void
    {
        $product = Product::factory()->create(['stock' => 10]);

        // Two admins opened the edit form at version 0. Admin A saves first.
        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 40, 'version' => 0])->assertOk();

        // Admin B still holds version 0: their write must not silently overwrite A's.
        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 5, 'version' => 0])
            ->assertStatus(409)
            ->assertJsonPath('data.stock', 40)
            ->assertJsonPath('data.version', 1);

        $this->assertSame(40, $product->fresh()->stock);
    }

    public function test_eloquent_update_and_orders_also_bump_the_version(): void
    {
        $product = Product::factory()->create(['stock' => 10]);

        $this->patchJson("/api/products/{$product->id}", ['price' => 5])->assertJsonPath('data.version', 1);

        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(2, $product->fresh()->version);

        // A client that read version 1 (before the order) is now stale.
        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 100, 'version' => 1])->assertStatus(409);
    }

    public function test_version_is_required(): void
    {
        $product = Product::factory()->create();

        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('version');
    }

    public function test_adjust_adds_and_removes_atomically(): void
    {
        $product = Product::factory()->create(['stock' => 10]);

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => 5])
            ->assertOk()->assertJsonPath('data.stock', 15);

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => -15])
            ->assertOk()->assertJsonPath('data.stock', 0)->assertJsonPath('data.version', 2);
    }

    public function test_adjust_cannot_take_stock_below_zero(): void
    {
        $product = Product::factory()->create(['stock' => 2]);

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => -3])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Cannot remove 3 units: only 2 in stock.');

        $this->assertSame(2, $product->fresh()->stock);
    }

    public function test_adjust_rejects_zero_and_non_admins(): void
    {
        $product = Product::factory()->create();

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => 0])->assertUnprocessable();

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->postJson("/api/products/{$product->id}/stock/adjust", ['delta' => 1])->assertForbidden();
        $this->putJson("/api/products/{$product->id}/stock", ['stock' => 1, 'version' => 0])->assertForbidden();
    }
}
