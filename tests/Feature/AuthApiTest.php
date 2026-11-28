<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Jane',
            'email' => 'jane@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated()
            ->assertJsonStructure([
                'message',
                'data' => ['user' => ['id', 'name', 'email', 'is_admin'], 'token', 'token_type', 'expires_at'],
            ])
            ->assertJsonPath('data.user.is_admin', false)
            ->assertJsonMissingPath('data.user.password');

        $this->assertDatabaseHas('users', ['email' => 'jane@example.com', 'is_admin' => false]);
    }

    public function test_register_cannot_self_assign_admin(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'is_admin' => true,
        ])->assertCreated()->assertJsonPath('data.user.is_admin', false);
    }

    public function test_register_validates_input(): void
    {
        $this->postJson('/api/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_user_can_login_and_access_me_and_logout(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);

        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertOk()->json('data.token');

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('data.id', $user->id);

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->assertCount(0, $user->tokens()->get());
    }

    public function test_login_fails_with_wrong_password_or_unknown_email(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'secret123'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_tokens_expire(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = User::factory()->create(['password' => 'secret123']);

        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'secret123'])->assertOk();
        $this->assertNotNull($response->json('data.expires_at'));
        $token = $response->json('data.token');

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->travel(61)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_me_requires_auth(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_protected_route_without_accept_header_returns_401_not_500(): void
    {
        $this->get('/api/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->post('/api/products', ['name' => 'X', 'price' => 1])
            ->assertUnauthorized();
    }

    public function test_forgot_and_reset_password(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->createToken('old');

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$token, $user) {
            $token = $n->token;
            $this->assertStringContainsString('/reset-password?token=', $n->toMail($user)->actionUrl);

            return true;
        });

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertOk();

        $this->assertTrue(Hash::check('newpass123', $user->fresh()->password));
        $this->assertCount(0, $user->tokens()->get());
    }

    public function test_forgot_password_response_is_identical_for_unknown_known_and_resend(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com']);
        $first = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        $resend = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);

        foreach ([$unknown, $first, $resend] as $response) {
            $response->assertOk()->assertExactJson([
                'message' => 'If that email is registered, a password reset link has been sent.',
            ]);
        }

        // Laravel's 60s resend window still applies, silently.
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_reset_fails_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/auth/reset-password', [
            'token' => 'bad-token',
            'email' => $user->email,
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertUnprocessable();
    }

    public function test_failed_logins_do_not_block_password_reset_or_other_accounts(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $other = User::factory()->create(['password' => 'secret123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        }

        // 6th attempt on the same account is throttled...
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');

        // ...but another account from the same IP can still log in,
        $this->postJson('/api/auth/login', ['email' => $other->email, 'password' => 'secret123'])->assertOk();

        // ...and forgot-password has its own bucket.
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
    }
}
