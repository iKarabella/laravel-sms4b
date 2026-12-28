<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Karabella\Sms4b\Exceptions\Sms4bProviderException;
use Karabella\Sms4b\Facades\Sms4b;
use Karabella\Sms4b\Models\WaitCall;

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

    private function fakeProvider(): void
    {
        Http::fake(['*' => Http::response([
            'data' => [
                'id'         => 'evt-1',
                'call_to'    => '78005553535',
                'status'     => 'PENDING',
                'expires_at' => now()->addMinutes(5)->toIso8601String(),
            ],
        ], 201)]);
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
}