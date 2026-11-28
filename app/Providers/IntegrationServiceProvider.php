<?php

namespace App\Providers;

use App\ExchangeRates\ExchangeRateClient;
use App\Payments\FakePaymentGateway;
use App\Payments\PaymentGateway;
use App\Payments\StripePaymentGateway;
use App\Sms\LogSmsSender;
use App\Sms\SmsSender;
use App\Sms\TwilioSmsSender;
use App\Webhooks\WebhookSignature;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Picks the third-party driver from config, so the rest of the app only
 * knows the interfaces. Tests swap them with $this->app->instance(...) / Http::fake().
 */
class IntegrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, fn ($app) => match (config('services.payments.driver')) {
            'fake' => new FakePaymentGateway,
            'stripe' => new StripePaymentGateway(
                $app->make(Http::class),
                (string) config('services.payments.stripe.secret'),
                (string) config('services.payments.stripe.base_url'),
            ),
            default => throw new InvalidArgumentException('Unknown PAYMENT_DRIVER: '.config('services.payments.driver')),
        });

        $this->app->singleton(SmsSender::class, fn ($app) => match (config('services.sms.driver')) {
            'log' => new LogSmsSender,
            'twilio' => new TwilioSmsSender(
                $app->make(Http::class),
                (string) config('services.sms.twilio.sid'),
                (string) config('services.sms.twilio.token'),
                (string) config('services.sms.twilio.from'),
            ),
            default => throw new InvalidArgumentException('Unknown SMS_DRIVER: '.config('services.sms.driver')),
        });

        $this->app->bind(WebhookSignature::class, fn () => new WebhookSignature(
            (string) config('services.payments.webhook_secret'),
            (int) config('services.payments.webhook_tolerance'),
        ));

        $this->app->bind(ExchangeRateClient::class, fn ($app) => new ExchangeRateClient(
            $app->make(Http::class),
            $app->make(Cache::class),
            (string) config('services.exchange_rates.base_url'),
        ));
    }
}
