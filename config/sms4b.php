<?php

declare(strict_types=1);

return [
    'host'    => (string) env('SMS4B_API_HOST', ''),
    'token'   => (string) env('SMS4B_API_TOKEN', ''),
    'sender'  => (string) env('SMS4B_API_SENDER', ''),

    // false — SMS не отправляются, запись сохраняется со статусом "skipped".
    'enabled' => (bool) env('SMS4B_API_ENABLED', false),

    'webhook_secret'    => (string) env('SMS4B_WAITCALL_SECRET', ''),
    'webhook_tolerance' => 300,

    'timeout'         => 15,
    'connect_timeout' => 5,

    // Если канала нет в config/logging.php, используется канал по умолчанию.
    'log_channel' => env('SMS4B_LOG_CHANNEL', 'sms4b'),

    // false — приложение само управляет таблицами s_m_s и wait_calls.
    'load_migrations' => (bool) env('SMS4B_LOAD_MIGRATIONS', true),

    // Свои классы обязаны наследовать модели пакета.
    'models' => [
        'sms'       => Karabella\Sms4b\Models\Sms::class,
        'wait_call' => Karabella\Sms4b\Models\WaitCall::class,
    ],
];