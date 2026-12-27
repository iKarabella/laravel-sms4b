<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('s_m_s')) {
            Schema::create('s_m_s', function (Blueprint $table) {
                $table->id();
                $table->string('send_to');
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('message');
                $table->string('status')->nullable();
                $table->string('sms_id')->nullable();
                $table->timestamps();
            });

            return;
        }

        // Таблица уже создана приложением — только добавляем недостающую колонку.
        if (! Schema::hasColumn('s_m_s', 'sms_id')) {
            Schema::table('s_m_s', function (Blueprint $table) {
                $table->string('sms_id')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('s_m_s');
    }
};