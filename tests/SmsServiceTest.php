<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Tests;

use Illuminate\Support\Facades\Http;
use Karabella\Sms4b\Exceptions\Sms4bProviderException;
use Karabella\Sms4b\Facades\Sms4b;
use Karabella\Sms4b\Models\Sms;

final class SmsServiceTest extends TestCase
{
    public function test_disabled_mode_stores_skipped_record_without_http_call(): void
    {
        config()->set('sms4b.enabled', false);
        Http::fake();

        $id = Sms4b::sendSms('+79991112233', 'Код: 1234');

        Http::assertNothingSent();
        $this->assertSame('skipped', Sms::query()->findOrFail($id)->status);
    }

    public function test_successful_send_marks_record_as_sent(): void
    {
        Http::fake(['*' => Http::response(['id' => 'abc-123'], 200)]);

        $id = Sms4b::sendSms('+79991112233', 'Код: 1234');

        $sms = Sms::query()->findOrFail($id);
        $this->assertSame('sent', $sms->status);
        $this->assertSame('abc-123', $sms->sms_id);

        Http::assertSent(fn ($request) => $request->url() === 'https://sms4b.test/api/sms'
            && $request->hasHeader('Authorization', 'test-token')
            && $request['sender'] === 'TestSender'
            && $request['messages'][0]['number'] === '+79991112233');
    }

    public function test_provider_error_marks_record_as_failed(): void
    {
        Http::fake(['*' => Http::response(['error' => 'bad request'], 400)]);

        try {
            Sms4b::sendSms('+79991112233', 'Код: 1234');
            $this->fail('Ожидалось исключение Sms4bProviderException');
        } catch (Sms4bProviderException) {
            $this->assertSame('failed', Sms::query()->firstOrFail()->status);
        }
    }
}