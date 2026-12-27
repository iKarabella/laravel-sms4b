<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Karabella\Sms4b\Exceptions\Sms4bException;
use Psr\Log\LoggerInterface;

final class WebhookSignature
{
    public function __construct(
        private readonly Sms4bConfig $config,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * Проверяет подпись, временное окно и одноразовость nonce.
     *
     * @throws Sms4bException если секрет не настроен (это ошибка конфигурации, а не клиента)
     */
    public function isValid(Request $request): bool
    {
        $secret = $this->config->webhookSecret;
        if ($secret === '') {
            throw new Sms4bException('SMS4B webhook: не настроен webhook_secret');
        }

        $timestamp = (string) $request->header('X-Sms4b-Timestamp', '');
        $nonce     = (string) $request->header('X-Sms4b-Nonce', '');
        $signature = (string) $request->header('X-Sms4b-Signature', '');
        $tolerance = $this->config->webhookTolerance;

        $expected = 'sha256=' . hash_hmac(
            'sha256',
            $timestamp . '.' . $nonce . '.' . $request->getContent(),
            $secret
        );

        $valid = $timestamp !== ''
            && strlen($timestamp) <= 10
            && ctype_digit($timestamp)
            && abs(Carbon::now()->getTimestamp() - (int) $timestamp) <= $tolerance
            && preg_match('/^[a-f0-9]{32}$/D', $nonce) === 1
            && hash_equals($expected, $signature);

        if (!$valid) {
            return false;
        }

        // Защита от replay: nonce действителен в пределах окна.
        if (!Cache::add('sms4b:waitcall:nonce:' . $nonce, true, $tolerance * 2)) {
            $this->log->warning('SMS4B webhook: повторный nonce', ['nonce' => $nonce]);

            return false;
        }

        return true;
    }
}