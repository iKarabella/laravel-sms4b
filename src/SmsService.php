<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Karabella\Sms4b\Contracts\SmsSender;
use Karabella\Sms4b\Exceptions\Sms4bConnectionException;
use Karabella\Sms4b\Exceptions\Sms4bException;
use Karabella\Sms4b\Exceptions\Sms4bProviderException;
use Karabella\Sms4b\Models\Sms;
use Psr\Log\LoggerInterface;
use Throwable;

final class SmsService implements SmsSender
{
    private readonly string $url;

    public function __construct(
        private readonly Sms4bConfig $config,
        private readonly LoggerInterface $log,
    ) {
        $this->url = $this->config->host . '/sms';
    }

    /**
     * Отправка СМС сообщения.
     *
     * @throws Sms4bConnectionException провайдер недоступен по сети
     * @throws Sms4bProviderException провайдер вернул ошибку/некорректный ответ
     * @throws Sms4bException ошибка конфигурации или БД
     */
    public function send(string $phone, string $message, ?int $userId = null): int
    {
        $enabled = $this->config->enabled;

        if ($enabled) {
            $this->assertConfigured();
        }

        $model = $this->config->smsModel;

        /** @var Sms $sms */
        $sms = $model::query()->create([
            'send_to' => $phone,
            'message' => $message,
            'user_id' => $userId,
            'status'  => $enabled ? 'pending' : 'skipped',
            'sms_id'  => null,
        ]);

        if (!$enabled) {
            return (int) $sms->id;
        }

        $data = [
            'sender'   => $this->config->sender,
            'messages' => [[
                'number' => $phone,
                'text'   => $message,
            ]],
        ];

        try {
            $response = Http::withHeaders(['Authorization' => $this->config->token])
                ->asJson()
                ->acceptJson()
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->post($this->url, $data);
        } catch (ConnectionException $e) {
            $this->markFailed($sms, 'ошибка соединения', ['exception' => $e->getMessage()]);

            throw new Sms4bConnectionException('Ошибка соединения с SMS-провайдером', 0, $e);
        } catch (Throwable $e) {
            $this->markFailed($sms, 'ошибка выполнения запроса', ['exception' => $e->getMessage()]);

            throw new Sms4bException('Не удалось выполнить запрос к SMS-провайдеру', 0, $e);
        }

        $answer     = $response->json();
        $providerId = is_array($answer) ? ($answer['id'] ?? null) : null;

        if (!$response->successful() || empty($providerId)) {
            $this->markFailed($sms, 'ошибка отправки', [
                'http_status' => $response->status(),
                'answer'      => is_array($answer) ? $answer : mb_substr((string) $response->body(), 0, 500),
            ]);

            throw new Sms4bProviderException('Ошибка при отправке SMS');
        }

        try {
            $sms->forceFill([
                'status' => 'sent',
                'sms_id' => (string) $providerId,
            ])->save();
        } catch (Throwable $e) {
            // SMS уже ушло: не бросаем, чтобы вызывающий код не сделал дубль.
            $this->log->critical('SMS отправлено, но статус не сохранён', [
                'sms_id'      => $sms->id,
                'provider_id' => $providerId,
                'exception'   => $e->getMessage(),
            ]);
        }

        return (int) $sms->id;
    }

    private function assertConfigured(): void
    {
        if ($this->config->host === '' || $this->config->token === '' || $this->config->sender === '') {
            throw new Sms4bException('SmsService: неполная конфигурация (host/token/sender)');
        }
    }

    private function markFailed(Sms $sms, string $reason, array $context): void
    {
        try {
            $sms->forceFill(['status' => 'failed'])->save();
        } catch (Throwable $e) {
            $this->log->critical('SMS: не удалось обновить статус записи', [
                'sms_id'    => $sms->id,
                'exception' => $e->getMessage(),
            ]);
        }

        $this->log->error('SMS: ' . $reason, ['sms_id' => $sms->id] + $context);
    }
}