# karabella/laravel-sms4b

Клиент SMS4B для Laravel: отправка SMS и подтверждение телефона входящим звонком (WaitCall).

## Требования

PHP 8.4+, Laravel 12–13.

## Установка

```bash
composer require karabella/laravel-sms4b
php artisan migrate
```

Сервис-провайдер и фасад `Sms4b` подключаются автоматически.
Пакет создаёт таблицы `s_m_s` и `wait_calls` (существующие таблицы не трогает,
в существующую `s_m_s` добавляет колонку `sms_id`).

Опубликовать конфиг (необязательно):

```bash
php artisan vendor:publish --tag=sms4b-config
```

## Настройка (.env)

| Переменная | Назначение | По умолчанию |
|---|---|---|
| `SMS4B_API_HOST` | Базовый URL API | — |
| `SMS4B_API_TOKEN` | Токен (заголовок `Authorization`) | — |
| `SMS4B_API_SENDER` | Имя отправителя SMS | — |
| `SMS4B_API_ENABLED` | Реальная отправка SMS; при `false` запись сохраняется со статусом `skipped` | `false` |
| `SMS4B_WAITCALL_SECRET` | Секрет подписи вебхука | — |
| `SMS4B_LOG_CHANNEL` | Канал логов; если канала нет в `config/logging.php`, используется канал по умолчанию | `sms4b` |
| `SMS4B_LOAD_MIGRATIONS` | Подключать миграции пакета | `true` |

## Использование

```php
use Karabella\Sms4b\Exceptions\Sms4bException;
use Karabella\Sms4b\Facades\Sms4b;

try {
    $smsId = Sms4b::sendSms('+79991112233', 'Код: 1234', $userId);

    // ['call_to' => '+7800...', 'expires_at' => CarbonImmutable]
    $call = Sms4b::waitcall('+79991112233', 'registration', $userId);
} catch (Sms4bException $e) {
    // Sms4bConnectionException — провайдер недоступен,
    // Sms4bProviderException — провайдер вернул ошибку.
}
```

## Методы

Отправка СМС:
```php
Sms4b::sendSms($phone, $message);
```

Инициализация подтверждения номера телефона по звонку:
```php
Sms4b::waitcall($phone);
```

Запрос статуса инициализированного WaitCall в Sms4B:
```php
Sms4b::checkWaitCallStatus($waitcall_id);
```

Вместо фасада можно внедрять `Karabella\Sms4b\Sms4bService` либо контракты
`Contracts\SmsSender` и `Contracts\PhoneVerifier`.

## Вебхук WaitCall

Маршрут пакет не регистрирует — добавьте его в приложении (без CSRF, например в `routes/api.php`):

```php
use Illuminate\Http\Request;
use Karabella\Sms4b\Sms4bService;

Route::post('/sms4b/waitcall/webhook', fn (Request $request, Sms4bService $sms4b)
    => $sms4b->waitcallHandleWebhook($request));
```

Ответы: 
`204` — обработано, `401` — неверная подпись или повтор nonce,
`422` — некорректное тело, `500` — ошибка на нашей стороне.

Подпись: 
заголовки `X-Sms4b-Timestamp`, `X-Sms4b-Nonce` (32 hex-символа) и
`X-Sms4b-Signature: sha256=HMAC_SHA256("{timestamp}.{nonce}.{body}", secret)`.

## Свои модели

Унаследуйте модели пакета и укажите классы в `config/sms4b.php` (`models.sms`, `models.wait_call`).

## Тесты

```bash
composer test
```

## Лицензия

MIT