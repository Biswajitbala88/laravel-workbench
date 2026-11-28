<?php

namespace App\Sms;

use Illuminate\Support\Facades\Log;

/** Local/dev driver: "sends" by writing to storage/logs/laravel.log. */
class LogSmsSender implements SmsSender
{
    public function send(string $to, string $message): void
    {
        Log::info('SMS', ['to' => $to, 'message' => $message]);
    }
}
