<?php

namespace App\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

interface SmsSender
{
    /** @throws RequestException|ConnectionException */
    public function send(string $to, string $message): void;
}
