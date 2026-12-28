<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;

#[Table('wait_calls')]
#[Fillable([
        'user_id',      // ID пользователя
        'phone',        // Подтверждаемый телефон
        'call_to',      // Номер, на который нужно позвонить
        'status',       // Статус waitcall
        'service',      // Сервис, запросивший подтверждение
        'event_id',     // ID waitcall у провайдера
        'confirmed_at', // Когда телефон подтверждён
        'expires_at',   // До какого времени действует
        'closed_at',    // Когда запись закрыта
])]
class WaitCall extends Model
{
    use HasUlids;

    protected $casts = [
        'expires_at'   => 'immutable_datetime',
        'confirmed_at' => 'immutable_datetime',
        'closed_at'    => 'immutable_datetime',
    ];
}