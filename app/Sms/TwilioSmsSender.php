<?php

namespace App\Sms;

use Illuminate\Http\Client\Factory as Http;

/** https://www.twilio.com/docs/messaging/api/message-resource#create-a-message-resource */
class TwilioSmsSender implements SmsSender
{
    public function __construct(
        private readonly Http $http,
        private readonly string $sid,
        private readonly string $token,
        private readonly string $from,
    ) {}

    public function send(string $to, string $message): void
    {
        $this->http->withBasicAuth($this->sid, $this->token)
            ->asForm()
            ->timeout(10)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->sid}/Messages.json", [
                'To' => $to,
                'From' => $this->from,
                'Body' => $message,
            ])
            ->throw(); // a failure makes the queued notification job retry
    }
}
