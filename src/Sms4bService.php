<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Karabella\Sms4b\Contracts\PhoneVerifier;
use Karabella\Sms4b\Contracts\SmsSender;

class Sms4bService
{
    public function __construct(
        private readonly SmsSender $sms,
        private readonly PhoneVerifier $waitCall,
    ) {
    }

    /** @throws \Karabella\Sms4b\Exceptions\Sms4bException */
    public function sendSms(string $phone, string $message, ?int $userId = null): int
    {
        return $this->sms->send($phone, $message, $userId);
    }

    /** @throws \Karabella\Sms4b\Exceptions\Sms4bException */
    public function waitcall(string $phone, ?string $service = null, ?int $userId = null): array
    {
        return $this->waitCall->init($phone, $service, $userId);
    }

    public function waitcallHandleWebhook(Request $request): Response
    {
        return $this->waitCall->handleWebhook($request);
    }

    public function checkWaitCallStatus(string $waitcall_id): array
    {
        return $this->waitCall->checkWaitCallStatus($waitcall_id);
    }
}