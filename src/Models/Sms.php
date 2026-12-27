<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Отправленные СМС.
 */
class Sms extends Model
{
    protected $table = 's_m_s';

    protected $fillable = ['send_to', 'user_id', 'message', 'status', 'sms_id'];
}