<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Karabella\Sms4b\Exceptions\Sms4bProviderException;
use Karabella\Sms4b\Facades\Sms4b;
use Karabella\Sms4b\Models\WaitCall;
use Karabella\Sms4b\Exceptions\Sms4bException;

final class WaitCallServiceTest extends TestCase
{
    private const PHONE = '+79991112233';
    private const EXTERNAL_ID = '01arz3ndektsv4rrffq69g5fav';
    private const ULID_PATTERN = '/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i';

    public function test_init_creates_active_record_and_returns_payload(): void
    {
        $this->fakeProvider();

        $payload = Sms4b::waitcall('8 (999) 111-22-33', 'registration');

        $this->assertSame('+78005553535', $payload['call_to']);
        $this->assertNotNull($payload['expires_at']);

        $waitcall = WaitCall::query()->firstOrFail();
        $this->assertIsString($waitcall->id);
        $this->assertMatchesRegularExpression(self::ULID_PATTERN, $waitcall->id);
        $this->assertSame(self::PHONE, $waitcall->phone);
        $this->assertSame('pending', $waitcall->status);
        $this->assertSame('evt-1', $waitcall->event_id);
        $this->assertNull($waitcall->closed_at);
    }

    public function test_repeated_init_reuses_active_record(): void
    {
        $this->fakeProvider();

        $first  = Sms4b::waitcall(self::PHONE, 'registration');
        $second = Sms4b::waitcall(self::PHONE, 'registration');

        $this->assertSame($first['call_to'], $second['call_to']);
        $this->assertSame(1, WaitCall::query()->count());
        Http::assertSentCount(1);
    }

    public function test_provider_error_closes_record(): void
    {
        Http::fake(['*' => Http::response(['error' => 'bad request'], 400)]);

        try {
            Sms4b::waitcall(self::PHONE);
            $this->fail('Ожидалось исключение Sms4bProviderException');
        } catch (Sms4bProviderException) {
            $waitcall = WaitCall::query()->firstOrFail();
            $this->assertSame('failed', $waitcall->status);
            $this->assertNotNull($waitcall->closed_at);
        }
    }

    public function test_webhook_confirms_and_closes_record(): void
    {
        $this->fakeProvider();
        Sms4b::waitcall(self::PHONE);
        $id = WaitCall::query()->firstOrFail()->id;

        $this->assertMatchesRegularExpression(self::ULID_PATTERN, $id);

        $response = Sms4b::waitcallHandleWebhook($this->signedRequest([
            'external_id'  => $id,
            'phone'        => self::PHONE,
            'status'       => 'confirmed',
            'confirmed_at' => now()->toIso8601String(),
        ]));

        $this->assertSame(204, $response->getStatusCode());

        $waitcall = WaitCall::query()->findOrFail($id);
        $this->assertSame($id, $waitcall->id);
        $this->assertSame('confirmed', $waitcall->status);
        $this->assertNotNull($waitcall->confirmed_at);
        $this->assertNotNull($waitcall->closed_at);
    }

    public function test_webhook_with_invalid_signature_is_rejected(): void
    {
        $request = $this->signedRequest(
            ['external_id' => self::EXTERNAL_ID, 'phone' => self::PHONE, 'status' => 'confirmed'],
            'wrong-secret'
        );

        $this->assertSame(401, Sms4b::waitcallHandleWebhook($request)->getStatusCode());
    }

    public function test_webhook_replay_is_rejected(): void
    {
        $payload = ['external_id' => self::EXTERNAL_ID, 'phone' => self::PHONE, 'status' => 'pending'];
        $nonce   = bin2hex(random_bytes(16));

        $first  = Sms4b::waitcallHandleWebhook($this->signedRequest($payload, 'test-secret', $nonce));
        $second = Sms4b::waitcallHandleWebhook($this->signedRequest($payload, 'test-secret', $nonce));

        $this->assertSame(204, $first->getStatusCode());
        $this->assertSame(401, $second->getStatusCode());
    }

    private function signedRequest(array $payload, string $secret = 'test-secret', ?string $nonce = null): Request
    {
        $body      = (string) json_encode($payload);
        $timestamp = (string) now()->getTimestamp();
        $nonce     = $nonce ?? bin2hex(random_bytes(16));
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $nonce . '.' . $body, $secret);

        return Request::create('/sms4b/waitcall/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_SMS4B_TIMESTAMP' => $timestamp,
            'HTTP_X_SMS4B_NONCE'     => $nonce,
            'HTTP_X_SMS4B_SIGNATURE' => $signature,
        ], $body);
    }

    public function test_check_status_updates_record_and_returns_provider_status(): void
    {
        $this->fakeProvider([
            'data' => [
                'id'           => 'evt-1',
                'status'       => 'CONFIRMED',
                'confirmed_at' => now()->toIso8601String(),
            ],
        ]);

        Sms4b::waitcall(self::PHONE, 'registration');
        $id = WaitCall::query()->firstOrFail()->id;

        $result = $this->checkStatus($id);

        $this->assertTrue($result['result']);
        $this->assertSame('confirmed', $result['status']);
        $this->assertSame($id, $result['waitcall_id']);

        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/waitcall/confirmations/evt-1'));

        $waitcall = WaitCall::query()->findOrFail($id);
        $this->assertSame('confirmed', $waitcall->status);
        $this->assertNotNull($waitcall->confirmed_at);
        $this->assertNotNull($waitcall->closed_at);
    }

    public function test_check_status_pending_keeps_record_open(): void
    {
        $this->fakeProvider([
            'data' => ['id' => 'evt-1', 'status' => 'RINGING'],
        ]);

        Sms4b::waitcall(self::PHONE);
        $id = WaitCall::query()->firstOrFail()->id;

        $result = $this->checkStatus($id);

        $this->assertTrue($result['result']);
        $this->assertSame('ringing', $result['status']);

        $waitcall = WaitCall::query()->findOrFail($id);
        $this->assertSame('ringing', $waitcall->status);
        $this->assertNull($waitcall->closed_at);
    }

    public function test_check_status_returns_stored_status_for_terminal_record(): void
    {
        $this->fakeProvider();
        Sms4b::waitcall(self::PHONE);
        $waitcall = WaitCall::query()->firstOrFail();
        $waitcall->forceFill(['status' => 'confirmed', 'closed_at' => now()])->save();

        // Повторный fake() сбрасывает историю запросов, чтобы проверить, что GET не ушёл.
        Http::fake();

        $result = $this->checkStatus($waitcall->id);

        $this->assertTrue($result['result']);
        $this->assertSame('confirmed', $result['status']);
        $this->assertSame($waitcall->id, $result['waitcall_id']);
        Http::assertNothingSent();
    }

    public function test_check_status_returns_false_when_event_id_missing(): void
    {
        $this->fakeProvider();
        Sms4b::waitcall(self::PHONE);
        $waitcall = WaitCall::query()->firstOrFail();
        $waitcall->forceFill(['event_id' => null])->save();

        Http::fake();

        $result = $this->checkStatus($waitcall->id);

        $this->assertFalse($result['result']);
        $this->assertNull($result['status']);
        $this->assertSame($waitcall->id, $result['waitcall_id']);
        Http::assertNothingSent();
    }

    public function test_check_status_returns_false_on_provider_error(): void
    {
        $this->fakeProvider();
        Sms4b::waitcall(self::PHONE);
        $waitcall = WaitCall::query()->firstOrFail();

        Http::fake(['*/evt-1' => Http::response(['error' => 'internal'], 500)]);

        $result = $this->checkStatus($waitcall->id);

        $this->assertFalse($result['result']);
        $this->assertNull($result['status']);

        $waitcall->refresh();
        $this->assertSame('pending', $waitcall->status);
        $this->assertNull($waitcall->closed_at);
    }

    public function test_check_status_does_not_overwrite_record_closed_concurrently(): void
    {
        // «Пока идёт HTTP-запрос статуса», запись закрывается вебхуком.
        $this->fakeProvider(function () {
            WaitCall::query()->update([
                'status'    => 'confirmed',
                'closed_at' => now(),
            ]);

            return ['data' => ['id' => 'evt-1', 'status' => 'PENDING']];
        });

        Sms4b::waitcall(self::PHONE);
        $id = WaitCall::query()->firstOrFail()->id;

        $result = $this->checkStatus($id);

        $this->assertTrue($result['result']);
        $this->assertSame('confirmed', $result['status']);

        $waitcall = WaitCall::query()->findOrFail($id);
        $this->assertSame('confirmed', $waitcall->status);
        $this->assertNotNull($waitcall->closed_at);
    }

    public function test_check_status_throws_for_unknown_record(): void
    {
        $this->expectException(Sms4bException::class);

        $this->checkStatus(self::EXTERNAL_ID);
    }

    private function checkStatus(string $id): array
    {
        return Sms4b::checkWaitCallStatus($id);
    }

    /**
     * @param array|callable|null $status Ответ эндпоинта проверки статуса (data целиком) или null.
     */
    private function fakeProvider(array|callable|null $status = null, int $statusCode = 200): void
    {
        Http::fake(function ($request) use ($status, $statusCode) {
            if ($request->method() === 'GET') {
                if ($status === null) {
                    return Http::response(['error' => 'unexpected status request'], 500);
                }

                $body = is_callable($status) ? $status($request) : $status;

                return Http::response($body, $statusCode);
            }

            return Http::response([
                'data' => [
                    'id'         => 'evt-1',
                    'call_to'    => '78005553535',
                    'status'     => 'PENDING',
                    'expires_at' => now()->addMinutes(5)->toIso8601String(),
                ],
            ], 201);
        });
    }
}