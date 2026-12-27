<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Facades;

use Illuminate\Support\Facades\Facade;
use Karabella\Sms4b\Sms4bService;

/**
 * @method static int sendSms(string $phone, string $message, ?int $userId = null)
 * @method static array waitcall(string $phone, ?string $service = null, ?int $userId = null)
 * @method static \Illuminate\Http\Response waitcallHandleWebhook(\Illuminate\Http\Request $request)
 *
 * @see \Karabella\Sms4b\Sms4bService
 */
final class Sms4b extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Sms4bService::class;
    }
}