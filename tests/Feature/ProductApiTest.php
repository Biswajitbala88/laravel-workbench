<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_anyone_can_list_products_with_pagination_and_search(): void
    {
        Product::factory()->count(3)->create();
        Product::factory()->create(['name' => 'Blue Widget']);

        $this->getJson('/api/products?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 4);

        $this->getJson('/api/products?search=Widget')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Blue Widget');
    }

    public function test_anyone_can_view_a_product(): void
    {
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $product->id);
    }

    public function test_missing_product_returns_404(): void
    {
        $this->getJson('/api/products/999')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Product not found.']);

        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $this->putJson('/api/products/999', ['name' => 'X'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Product not found.');
        $this->deleteJson('/api/products/999')
            ->assertNotFound()
            ->assertJsonPath('message', 'Product not found.');
    }

    public function test_unknown_api_route_returns_clean_404(): void
    {
        $this->getJson('/api/does-not-exist')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public function test_guest_cannot_create_update_or_delete(): void
    {
        $product = Product::factory()->create();

        $this->postJson('/api/products', ['name' => 'X', 'price' => 1])->assertUnauthorized();
        $this->putJson("/api/products/{$product->id}", ['name' => 'Y'])->assertUnauthorized();
        $this->deleteJson("/api/products/{$product->id}")->assertUnauthorized();
    }

    public function test_authenticated_user_can_create_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products', [
            'name' => 'Laptop',
            'description' => '14 inch',
            'price' => 999.5,
            'stock' => 10,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Laptop')
            ->assertJsonPath('data.price', '999.50')
            ->assertJsonPath('data.stock', 10);

        $this->assertDatabaseHas('products', ['name' => 'Laptop', 'stock' => 10]);
    }

    public function test_create_returns_the_new_resource_location(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $response = $this->postJson('/api/products', ['name' => 'Pen', 'price' => 2])->assertCreated();

        $response->assertHeader('Location', route('products.show', $response->json('data.id')));
    }

    public function test_products_can_be_sorted_and_filtered(): void
    {
        Product::factory()->create(['name' => 'Cheap', 'price' => '5.00', 'stock' => 3]);
        Product::factory()->create(['name' => 'Mid', 'price' => '20.00', 'stock' => 0]);
        Product::factory()->create(['name' => 'Pricey', 'price' => '90.00', 'stock' => 1]);

        $this->getJson('/api/products?sort=price')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Cheap', 'Mid', 'Pricey']);

        $this->getJson('/api/products?sort=-price')
            ->assertJsonPath('data.*.name', ['Pricey', 'Mid', 'Cheap']);

        $this->getJson('/api/products?min_price=10&max_price=50')
            ->assertJsonPath('data.*.name', ['Mid']);

        $this->getJson('/api/products?in_stock=1&sort=name')
            ->assertJsonPath('data.*.name', ['Cheap', 'Pricey']);
    }

    public function test_pagination_links_keep_the_filters(): void
    {
        Product::factory()->count(3)->create();

        $next = $this->getJson('/api/products?sort=price&per_page=2')->json('links.next');

        $this->assertStringContainsString('sort=price', $next);
    }

    public function test_unknown_sort_and_malformed_filters_are_rejected(): void
    {
        $this->getJson('/api/products?sort=password')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/products?sort=price;drop table products')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/products?min_price=abc')->assertUnprocessable()->assertJsonValidationErrors('min_price');
        $this->getJson('/api/products?in_stock=maybe')->assertUnprocessable()->assertJsonValidationErrors('in_stock');
        $this->getJson('/api/products?search[]=x')->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_product_show_supports_conditional_get_with_etag(): void
    {
        $product = Product::factory()->create();

        $etag = $this->getJson("/api/products/{$product->id}")->assertOk()->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson("/api/products/{$product->id}", ['If-None-Match' => $etag])
            ->assertStatus(304)
            ->assertNoContent(304);

        $product->update(['name' => 'Renamed']);

        $this->getJson("/api/products/{$product->id}", ['If-None-Match' => $etag])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed');
    }

    public function test_create_defaults_stock_to_zero(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products', ['name' => 'Pen', 'price' => 2])
            ->assertCreated()
            ->assertJsonPath('data.stock', 0);
    }

    public function test_create_validates_input(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products', ['price' => -5, 'stock' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'price', 'stock']);
    }

    public function test_authenticated_user_can_partially_update_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $product = Product::factory()->create(['name' => 'Old', 'price' => 10]);

        $this->patchJson("/api/products/{$product->id}", ['price' => 15])
            ->assertOk()
            ->assertJsonPath('data.price', '15.00')
            ->assertJsonPath('data.name', 'Old');
    }

    public function test_authenticated_user_can_delete_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $product = Product::factory()->create();

        $this->deleteJson("/api/products/{$product->id}")->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_non_admin_cannot_create_update_or_delete(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $product = Product::factory()->create();

        $this->postJson('/api/products', ['name' => 'X', 'price' => 1])->assertForbidden();
        $this->putJson("/api/products/{$product->id}", ['name' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/products/{$product->id}")->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => $product->name]);
    }

    public function test_non_numeric_ids_do_not_resolve(): void
    {
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}abc")->assertNotFound();
        $this->getJson('/api/products/abc')->assertNotFound();
    }

    public function test_product_response_shape(): void
    {
        $product = Product::factory()->create();

        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonStructure(['data' => ['id', 'name', 'description', 'price', 'stock', 'created_at', 'updated_at']]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'price']], 'links', 'meta' => ['current_page', 'per_page', 'total']]);
    }
}
