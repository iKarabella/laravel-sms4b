<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Karabella\Sms4b\Contracts\PhoneVerifier;
use Karabella\Sms4b\Exceptions\Sms4bConnectionException;
use Karabella\Sms4b\Exceptions\Sms4bException;
use Karabella\Sms4b\Exceptions\Sms4bProviderException;
use Karabella\Sms4b\Models\WaitCall;
use Psr\Log\LoggerInterface;
use Throwable;

final class WaitCallService implements PhoneVerifier
{
    /** Терминальные статусы: запись больше не активна и вебхук обязан её закрыть. */
    private const TERMINAL_STATUSES = [
        'confirmed', 'failed', 'expired', 'payment_failed', 'provider_failed', 'cancelled', 'rejected', 'timeout', 'uncertain',
    ];

    private readonly string $url;

    public function __construct(
        private readonly Sms4bConfig $config,
        private readonly WebhookSignature $signature,
        private readonly LoggerInterface $log,
    ) {
        $this->url = $this->config->host . '/waitcall/confirmations';
    }

    /**
     * Инициализация проверки телефона звонком.
     *
     * @return array{call_to: string, expires_at: \DateTimeInterface, code: string}
     *
     * @throws Sms4bConnectionException|Sms4bProviderException|Sms4bException
     */
    public function init(string $phone, ?string $service = null, ?int $userId = null): array
    {
        $this->assertConfigured();

        $phone   = Phone::normalize($phone);
        $service = $service ?? '';

        if ($existing = $this->findActive($phone, $service, $userId)) {
            return $this->payload($existing);
        }

        $this->closeStale($phone, $service, $userId);

        try {
            /** @var WaitCall $waitcall */
            $waitcall = $this->query()->create([
                'phone'   => $phone,
                'service' => $service,
                'user_id' => $userId,
            ]);
        } catch (QueryException $e) {
            // Параллельный запрос успел создать активную запись (уникальный индекс).
            if ($existing = $this->findActive($phone, $service, $userId)) {
                return $this->payload($existing);
            }

            throw new Sms4bException('Не удалось создать запрос подтверждения', 0, $e);
        }

        try {
            $response = Http::withHeaders([
                    'Authorization'   => $this->config->token,
                    'Idempotency-Key' => (string) $waitcall->id,
                ])
                ->asJson()
                ->acceptJson()
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->post($this->url, [
                    'phone'       => $phone,
                    'external_id' => (string) $waitcall->id,
                ]);
        } catch (ConnectionException $e) {
            $this->close($waitcall, 'failed');
            $this->log->error('WaitCall: ошибка соединения', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);

            throw new Sms4bConnectionException('Ошибка соединения с WaitCall-провайдером', 0, $e);
        } catch (Throwable $e) {
            $this->close($waitcall, 'failed');
            $this->log->error('WaitCall: ошибка выполнения запроса', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);

            throw new Sms4bException('Не удалось инициировать звонок подтверждения', 0, $e);
        }

        $answer = $response->json();
        $data   = is_array($answer) ? ($answer['data'] ?? null) : null;

        if (
            $response->status() != 201 ||
            !is_array($data) ||
            empty($data['call_to']) ||
            empty($data['expires_at'])
        ) {
            $this->log->error('WaitCall: некорректный ответ провайдера', [
                'waitcall_id' => $waitcall->id,
                'http_status' => $response->status(),
                'answer'      => is_array($answer) ? $answer : mb_substr((string) $response->body(), 0, 500),
            ]);
            $this->close($waitcall, 'failed');

            throw new Sms4bProviderException('Ошибка при создании звонка подтверждения');
        }

        $callTo = '+' . ltrim((string) $data['call_to'], '+');

        try {
            $waitcall->forceFill([
                'call_to'    => $callTo,
                'status'     => isset($data['status']) ? Str::lower((string) $data['status']) : null,
                'event_id'   => isset($data['id']) ? (string) $data['id'] : null,
                'expires_at' => $this->toAppTime((string) $data['expires_at']),
            ])->save();
        } catch (Throwable $e) {
            $this->log->critical('WaitCall: не удалось сохранить данные звонка', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);
            $this->close($waitcall, 'failed');

            throw new Sms4bException('Не удалось сохранить запрос подтверждения', 0, $e);
        }

        return $this->payload($waitcall);
    }

    /**
     * Проверка статуса WaitCall.
     *
     * Терминальные записи не запрашиваются у провайдера — возвращается сохранённый статус.
     * Для активных записей актуальное состояние запрашивается по event_id и сохраняется
     * в модель так же, как при обработке вебхука.
     *
     * @return array{result: bool, status: string|null, waitcall_id: string}
     * @throws Sms4bException
     */
    public function checkWaitCallStatus(string $waitcall_id): array
    {
        $this->assertConfigured();

        /** @var WaitCall|null $waitcall */
        $waitcall = $this->query()->whereKey($waitcall_id)->first();

        if ($waitcall === null) {
            throw new Sms4bException('Запрос подтверждения не найден');
        }

        $currentStatus = $waitcall->status !== null ? Str::lower((string) $waitcall->status) : null;

        // Терминальный статус — запись уже закрыта, запрос к провайдеру не нужен.
        if ($currentStatus !== null && in_array($currentStatus, self::TERMINAL_STATUSES, true)) {
            return [
                'result'      => true,
                'status'      => $currentStatus,
                'waitcall_id' => $waitcall_id,
            ];
        }

        // В event_id хранится id операции у провайдера (data.id из ответа на создание).
        $eventId = $waitcall->event_id !== null ? (string) $waitcall->event_id : '';

        if ($eventId === '') {
            $this->log->warning('WaitCall: отсутствует event_id для проверки статуса', [
                'waitcall_id' => $waitcall->id,
            ]);

            return [
                'result'      => false,
                'status'      => null,
                'waitcall_id' => $waitcall_id,
            ];
        }

        try {
            $response = Http::withHeaders([
                    'Authorization' => $this->config->token,
                ])
                ->acceptJson()
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->get($this->url . '/' . rawurlencode($eventId));
        } catch (ConnectionException $e) {
            $this->log->error('WaitCall: ошибка соединения при проверке статуса', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);

            return [
                'result'      => false,
                'status'      => null,
                'waitcall_id' => $waitcall_id,
            ];
        } catch (Throwable $e) {
            $this->log->error('WaitCall: ошибка выполнения запроса статуса', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);

            return [
                'result'      => false,
                'status'      => null,
                'waitcall_id' => $waitcall_id,
            ];
        }

        $answer = $response->json();
        $data   = is_array($answer) ? ($answer['data'] ?? null) : null;

        if (
            $response->status() !== 200 ||
            !is_array($data) ||
            empty($data['status'])
        ) {
            $this->log->error('WaitCall: некорректный ответ провайдера при проверке статуса', [
                'waitcall_id' => $waitcall->id,
                'http_status' => $response->status(),
                'answer'      => is_array($answer) ? $answer : mb_substr((string) $response->body(), 0, 500),
            ]);

            return [
                'result'      => false,
                'status'      => null,
                'waitcall_id' => $waitcall_id,
            ];
        }

        $status      = Str::lower((string) $data['status']);
        $confirmedAt = !empty($data['confirmed_at']) ? $this->toAppTime((string) $data['confirmed_at']) : null;

        $updates = ['status' => $status];
        if ($confirmedAt !== null) {
            $updates['confirmed_at'] = $confirmedAt;
        }
        if ($confirmedAt !== null || in_array($status, self::TERMINAL_STATUSES, true)) {
            $updates['closed_at'] = Carbon::now();
        }

        try {
            $connection = $this->query()->getModel()->getConnection();

            /** @var WaitCall|null $updated */
            $updated = $connection->transaction(function () use ($waitcall, $updates): ?WaitCall {
                /** @var WaitCall|null $fresh */
                $fresh = $this->query()
                    ->whereKey($waitcall->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($fresh === null) {
                    return null;
                }

                $freshStatus = $fresh->status !== null ? Str::lower((string) $fresh->status) : null;

                // Запись уже закрыта терминальным статусом (например, вебхуком) — не перетираем.
                if ($freshStatus !== null && in_array($freshStatus, self::TERMINAL_STATUSES, true)) {
                    return $fresh;
                }

                $fresh->forceFill($updates)->save();

                return $fresh;
            });
        } catch (Throwable $e) {
            $this->log->error('WaitCall: не удалось обновить статус в БД', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);

            // Ответ провайдера получен — возвращаем статус, даже если сохранить не удалось.
            return [
                'result'      => true,
                'status'      => $status,
                'waitcall_id' => $waitcall_id,
            ];
        }

        if ($updated === null) {
            return [
                'result'      => true,
                'status'      => $status,
                'waitcall_id' => $waitcall_id,
            ];
        }

        return [
            'result'      => true,
            'status'      => $updated->status !== null ? Str::lower((string) $updated->status) : $status,
            'waitcall_id' => $waitcall_id,
        ];
    }

    /**
     * Вебхук провайдера.
     *
     * Ответы: 204 — обработано (в том числе повторно), 401 — неверная подпись/replay,
     * 422 — некорректное тело (ValidationException), 500 — ошибка на нашей стороне
     * (провайдер повторит запрос).
     */
    public function handleWebhook(Request $request): Response
    {
        try {
            $valid = $this->signature->isValid($request);
        } catch (Throwable $e) {
            $this->log->critical('SMS4B webhook: ошибка проверки подписи', ['exception' => $e->getMessage()]);

            return new Response('', 500);
        }

        if (!$valid) {
            $this->log->critical('SMS4B webhook: неверная подпись запроса.');
            return new Response('', 401);
        }

        $data = Validator::make($request->all(), [
            'external_id'  => ['required', 'string', 'ulid'],
            'phone'        => ['required', 'string', 'max:32'],
            'status'       => ['required', 'string', 'max:32'],
            'confirmed_at' => ['nullable', 'date'],
        ])->validate();

        $status      = Str::lower((string) $data['status']);
        $confirmedAt = isset($data['confirmed_at']) ? $this->toAppTime((string) $data['confirmed_at']) : null;

        $updates = ['status' => $status];
        if ($confirmedAt !== null) {
            $updates['confirmed_at'] = $confirmedAt;
        }
        if ($confirmedAt !== null || in_array($status, self::TERMINAL_STATUSES, true)) {
            $updates['closed_at'] = Carbon::now();
        }

        $candidates = array_values(array_unique(array_filter([
            (string) $data['phone'],
            Phone::tryNormalize((string) $data['phone']),
        ])));

        try {
            $connection = $this->query()->getModel()->getConnection();

            /** @var WaitCall|null $waitcall */
            $waitcall = $connection->transaction(function () use ($data, $candidates, $updates): ?WaitCall {
                /** @var WaitCall|null $waitcall */
                $waitcall = $this->query()
                    ->whereKey((string) $data['external_id'])
                    ->whereIn('phone', $candidates)
                    ->whereNull('closed_at')
                    ->whereNotNull('call_to')
                    ->lockForUpdate()
                    ->first();

                if ($waitcall === null) return null;

                $waitcall->forceFill($updates)->save();

                return $waitcall;
            });
        } catch (Throwable $e) {
            $this->log->error('WaitCall: не удалось обновить запись в БД', [
                'external_id' => (string) $data['external_id'],
                'exception'   => $e->getMessage(),
            ]);

            return new Response('', 500);
        }

        if ($waitcall === null) {
            $this->log->warning('WaitCall: вебхук не обновил активную запись', [
                'external_id' => (string) $data['external_id'],
                'status'      => $status,
                'phone'       => Phone::mask((string) $data['phone']),
            ]);
        }

        return new Response('', 204);
    }

    private function query(): Builder
    {
        $model = $this->config->waitCallModel;

        return $model::query();
    }

    /** Время провайдера приводим к часовому поясу приложения: в БД оно хранится без смещения. */
    private function toAppTime(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(date_default_timezone_get());
    }

    private function scoped(string $phone, string $service, ?int $userId): Builder
    {
        return $this->query()
            ->where('phone', $phone)
            ->where('service', $service)
            ->when(
                $userId === null,
                fn ($q) => $q->whereNull('user_id'),
                fn ($q) => $q->where('user_id', $userId)
            )
            ->whereNull('closed_at')
            ->whereNotNull('call_to');
    }

    private function findActive(string $phone, string $service, ?int $userId): ?WaitCall
    {
        return $this->scoped($phone, $service, $userId)
            ->where('expires_at', '>', Carbon::now())
            ->where(function ($q) {
                $q->whereNull('status')->orWhereNotIn('status', self::TERMINAL_STATUSES);
            })
            ->orderByDesc('id')
            ->first();
    }

    /** Закрывает истёкшие и терминальные записи, чтобы не блокировать создание новой. */
    private function closeStale(string $phone, string $service, ?int $userId): void
    {
        $this->scoped($phone, $service, $userId)
            ->where(function ($q) {
                $q->where('expires_at', '<=', Carbon::now())
                  ->orWhereIn('status', self::TERMINAL_STATUSES);
            })
            ->update(['closed_at' => Carbon::now()]);
    }

    private function close(WaitCall $waitcall, string $status): void
    {
        try {
            $waitcall->forceFill([
                'status'    => $status,
                'closed_at' => Carbon::now(),
            ])->save();
        } catch (Throwable $e) {
            $this->log->critical('WaitCall: не удалось закрыть запись', [
                'waitcall_id' => $waitcall->id,
                'exception'   => $e->getMessage(),
            ]);
        }
    }

    private function assertConfigured(): void
    {
        if ($this->config->host === '' || $this->config->token === '') {
            throw new Sms4bException('WaitCallService: неполная конфигурация (host/token)');
        }
    }

    private function payload(WaitCall $waitcall): array
    {
        return [
            'call_to'    => $waitcall->call_to,
            'expires_at' => $waitcall->expires_at,
            'code'       => $waitcall->id
        ];
    }
}