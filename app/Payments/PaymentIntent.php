<?php

namespace App\Payments;

/** What the gateway gives back; our code never sees vendor SDK objects. */
final readonly class PaymentIntent
{
    public function __construct(
        public string $id,
        public string $status,
        public ?string $clientSecret,
    ) {}
}
