<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Contracts;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

interface PhoneVerifier
{
    public function init(string $phone, ?string $service = null, ?int $userId = null): array;
    
    public function checkWaitCallStatus(string $waitcall_id): array;

    public function handleWebhook(Request $request): Response;
}