<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Karabella\Sms4b\Contracts\PhoneVerifier;
use Karabella\Sms4b\Contracts\SmsSender;
use Psr\Log\LoggerInterface;

final class Sms4bServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/sms4b.php', 'sms4b');

        $this->app->singleton(Sms4bConfig::class, static fn (Application $app) => Sms4bConfig::fromArray(
            (array) $app->make('config')->get('sms4b', [])
        ));

        $this->app->singleton(SmsService::class, fn (Application $app) => new SmsService(
            $app->make(Sms4bConfig::class),
            $this->logger($app),
        ));

        $this->app->singleton(WebhookSignature::class, fn (Application $app) => new WebhookSignature(
            $app->make(Sms4bConfig::class),
            $this->logger($app),
        ));

        $this->app->singleton(WaitCallService::class, fn (Application $app) => new WaitCallService(
            $app->make(Sms4bConfig::class),
            $app->make(WebhookSignature::class),
            $this->logger($app),
        ));

        $this->app->bind(SmsSender::class, SmsService::class);
        $this->app->bind(PhoneVerifier::class, WaitCallService::class);

        $this->app->singleton(Sms4bService::class);
    }

    public function boot(): void
    {
        if ((bool) $this->app->make('config')->get('sms4b.load_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/sms4b.php' => $this->app->configPath('sms4b.php'),
            ], 'sms4b-config');
        }
    }

    /** Канал из конфига, а если он не описан в logging.channels — логгер по умолчанию. */
    private function logger(Application $app): LoggerInterface
    {
        $config  = $app->make('config');
        $channel = $config->get('sms4b.log_channel');
        $log     = $app->make('log');

        if (is_string($channel) && $channel !== '' && $config->get('logging.channels.' . $channel) !== null) {
            return $log->channel($channel);
        }

        return $log;
    }
}