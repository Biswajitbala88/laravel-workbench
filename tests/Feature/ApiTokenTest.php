<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $abilities
     */
    private function tokenFor(User $user, array $abilities): string
    {
        return $user->createToken('test', $abilities)->plainTextToken;
    }

    public function test_a_full_access_token_can_create_a_scoped_expiring_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/auth/tokens', [
            'name' => 'reporting script',
            'abilities' => ['orders:read'],
            'expires_in_days' => 7,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'reporting script')
            ->assertJsonPath('data.abilities', ['orders:read'])
            ->assertJsonPath('data.token_type', 'Bearer');

        $token = PersonalAccessToken::findToken($response->json('data.token'));
        $this->assertTrue($token->tokenable->is($user));
        $this->assertSame(['orders:read'], $token->abilities);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $token->expires_at->timestamp, 5);

        $this->getJson('/api/auth/tokens')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.token');
    }

    public function test_only_grantable_abilities_can_be_requested(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/auth/tokens', ['name' => 'x', 'abilities' => ['*']])
            ->assertUnprocessable()->assertJsonValidationErrors('abilities.0');
        $this->postJson('/api/auth/tokens', ['name' => 'x', 'abilities' => ['tokens:manage']])
            ->assertUnprocessable()->assertJsonValidationErrors('abilities.0');
        $this->postJson('/api/auth/tokens', ['name' => 'x', 'abilities' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('abilities');
        $this->postJson('/api/auth/tokens', ['name' => 'x', 'abilities' => ['orders:read'], 'expires_in_days' => 400])
            ->assertUnprocessable()->assertJsonValidationErrors('expires_in_days');
    }

    public function test_a_scoped_token_cannot_manage_tokens(): void
    {
        $user = User::factory()->create();

        $this->withToken($this->tokenFor($user, ['orders:read', 'orders:write']))
            ->postJson('/api/auth/tokens', ['name' => 'escalate', 'abilities' => ['products:write']])
            ->assertForbidden();

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_read_only_token_can_list_orders_but_not_place_them(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['stock' => 5]);
        $token = $this->tokenFor($user, ['orders:read']);

        $this->withToken($token)->getJson('/api/orders')->assertOk();
        $this->withToken($token)
            ->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertForbidden();

        $this->assertSame(0, Order::count());
    }

    public function test_an_ability_never_grants_more_than_the_user_is_allowed(): void
    {
        $customer = User::factory()->create();

        $this->withToken($this->tokenFor($customer, ['products:write']))
            ->postJson('/api/products', ['name' => 'Hack', 'price' => 1])
            ->assertForbidden();

        $this->assertSame(0, Product::count());
    }

    public function test_each_protected_area_requires_its_ability(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $this->tokenFor($admin, ['orders:read']);

        $this->withToken($token)->postJson('/api/products', ['name' => 'X', 'price' => 1])->assertForbidden();
        $this->withToken($token)->getJson('/api/reports/top-products')->assertForbidden();
        $this->withToken($token)->postJson('/api/reports/sales-exports')->assertForbidden();
        $this->withToken($token)->getJson('/api/admin/failed-jobs')->assertForbidden();
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();
    }

    public function test_users_can_revoke_their_own_tokens_but_not_others(): void
    {
        $user = User::factory()->create();
        $own = $user->createToken('own', ['orders:read'])->accessToken;
        $foreign = User::factory()->create()->createToken('foreign', ['orders:read'])->accessToken;
        Sanctum::actingAs($user, ['*']);

        $this->deleteJson("/api/auth/tokens/{$foreign->id}")->assertNotFound();
        $this->deleteJson("/api/auth/tokens/{$own->id}")->assertOk();

        $this->assertModelMissing($own);
        $this->assertModelExists($foreign);
    }
}
