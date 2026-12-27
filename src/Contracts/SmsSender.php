<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Contracts;

interface SmsSender
{
    public function send(string $phone, string $message, ?int $userId = null): int;
}