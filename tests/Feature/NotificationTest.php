<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\OrderPlacedNotification;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function order(User $user): void
    {
        Sanctum::actingAs($user, ['*']);
        $product = Product::factory()->create(['stock' => 5]);
        $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertCreated();
    }

    public function test_users_with_a_phone_get_email_and_sms(): void
    {
        Notification::fake();
        $user = User::factory()->create(['phone' => '+919876543210']);
        $this->order($user);

        Notification::assertSentTo($user, OrderPlacedNotification::class, fn ($n, array $channels) => $channels === ['mail', SmsChannel::class]);
    }

    public function test_users_without_a_phone_get_email_only(): void
    {
        Notification::fake();
        $user = User::factory()->create(['phone' => null]);
        $this->order($user);

        Notification::assertSentTo($user, OrderPlacedNotification::class, fn ($n, array $channels) => $channels === ['mail']);
    }

    public function test_sms_channel_sends_through_the_configured_sender(): void
    {
        $sent = [];
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            public function __construct(private array &$sent) {}

            public function send(string $to, string $message): void
            {
                $this->sent[] = [$to, $message];
            }
        });

        $user = User::factory()->create(['phone' => '+919876543210']);
        $this->order($user);

        $this->assertCount(1, $sent);
        $this->assertSame('+919876543210', $sent[0][0]);
        $this->assertStringContainsString('confirmed', $sent[0][1]);
        $this->assertLessThanOrEqual(160, strlen($sent[0][1]));
    }

    public function test_twilio_driver_posts_to_the_messages_api(): void
    {
        config(['services.sms.driver' => 'twilio', 'services.sms.twilio' => ['sid' => 'AC123', 'token' => 't0k', 'from' => '+15005550006']]);
        $this->app->forgetInstance(SmsSender::class);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);

        $this->order(User::factory()->create(['phone' => '+919876543210']));

        Http::assertSent(fn ($r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
            && $r['To'] === '+919876543210' && $r['From'] === '+15005550006');
    }

    public function test_register_accepts_an_optional_e164_phone(): void
    {
        $base = ['name' => 'P', 'password' => 'secret123', 'password_confirmation' => 'secret123'];

        $this->postJson('/api/auth/register', $base + ['email' => 'a@example.com', 'phone' => '+919876543210'])
            ->assertCreated()->assertJsonPath('data.user.phone', '+919876543210');

        $this->postJson('/api/auth/register', $base + ['email' => 'b@example.com', 'phone' => '98765 43210'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
    }
}
