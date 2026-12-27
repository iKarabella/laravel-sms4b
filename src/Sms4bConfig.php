<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Karabella\Sms4b\Exceptions\Sms4bException;
use Karabella\Sms4b\Models\Sms;
use Karabella\Sms4b\Models\WaitCall;

final class Sms4bConfig
{
    /**
     * @param class-string<Sms>      $smsModel
     * @param class-string<WaitCall> $waitCallModel
     */
    public function __construct(
        public readonly string $host = '',
        public readonly string $token = '',
        public readonly string $sender = '',
        public readonly bool $enabled = false,
        public readonly string $webhookSecret = '',
        public readonly int $webhookTolerance = 300,
        public readonly int $timeout = 15,
        public readonly int $connectTimeout = 5,
        public readonly string $smsModel = Sms::class,
        public readonly string $waitCallModel = WaitCall::class,
    ) {
        if (!is_a($this->smsModel, Sms::class, true)) {
            throw new Sms4bException('sms4b.models.sms должен наследовать ' . Sms::class);
        }
        if (!is_a($this->waitCallModel, WaitCall::class, true)) {
            throw new Sms4bException('sms4b.models.wait_call должен наследовать ' . WaitCall::class);
        }
    }

    /** @param array<string, mixed> $config содержимое config('sms4b') */
    public static function fromArray(array $config): self
    {
        $models = (array) ($config['models'] ?? []);

        return new self(
            host: rtrim((string) ($config['host'] ?? ''), '/'),
            token: (string) ($config['token'] ?? ''),
            sender: (string) ($config['sender'] ?? ''),
            enabled: (bool) ($config['enabled'] ?? false),
            webhookSecret: (string) ($config['webhook_secret'] ?? ''),
            webhookTolerance: (int) ($config['webhook_tolerance'] ?? 300),
            timeout: (int) ($config['timeout'] ?? 15),
            connectTimeout: (int) ($config['connect_timeout'] ?? 5),
            smsModel: (string) ($models['sms'] ?? Sms::class),
            waitCallModel: (string) ($models['wait_call'] ?? WaitCall::class),
        );
    }
}