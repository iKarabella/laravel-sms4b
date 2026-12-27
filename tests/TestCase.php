<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Karabella\Sms4b\Sms4bServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [Sms4bServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];

        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        $config->set('cache.default', 'array');
        $config->set('logging.default', 'null');

        $config->set('sms4b.host', 'https://sms4b.test/api');
        $config->set('sms4b.token', 'test-token');
        $config->set('sms4b.sender', 'TestSender');
        $config->set('sms4b.enabled', true);
        $config->set('sms4b.webhook_secret', 'test-secret');
    }
}