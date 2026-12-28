<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Таблица уже создана приложением — ничего не делаем.
        if (Schema::hasTable('wait_calls')) {
            return;
        }

        Schema::create('wait_calls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('phone', 32);
            $table->string('call_to', 32)->nullable();
            $table->string('status', 32)->nullable();
            $table->string('service', 64)->default('');
            $table->string('event_id', 64)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            // Выборка активной записи и закрытие устаревших.
            $table->index(['phone', 'service', 'closed_at'], 'wait_calls_phone_service_closed_idx');
            $table->index(['expires_at', 'closed_at'], 'wait_calls_expires_closed_idx');
        });

        $this->createActiveUniqueIndex();
    }

    public function down(): void
    {
        // Индексы и сгенерированная колонка удаляются вместе с таблицей.
        Schema::dropIfExists('wait_calls');
    }

    /**
     * Одновременно активной может быть только одна запись на (phone, service, user_id).
     * Учитываются записи с call_to IS NOT NULL: черновики в процессе init()
     * друг друга не блокируют.
     */
    private function createActiveUniqueIndex(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql' || $driver === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX wait_calls_active_unique
                ON wait_calls (phone, service, COALESCE(user_id, 0))
                WHERE closed_at IS NULL AND call_to IS NOT NULL
            SQL);

            return;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            // Частичных индексов нет — используем сгенерированную колонку:
            // NULL для неактивных записей (несколько NULL в уникальном индексе разрешены).
            DB::statement(<<<'SQL'
                ALTER TABLE wait_calls
                    ADD COLUMN active_key VARCHAR(128)
                        GENERATED ALWAYS AS (
                            CASE
                                WHEN closed_at IS NULL AND call_to IS NOT NULL
                                    THEN CONCAT(phone, '|', service, '|', COALESCE(user_id, 0))
                            END
                        ) STORED,
                    ADD UNIQUE INDEX wait_calls_active_unique (active_key)
            SQL);
        }

        // Прочие драйверы: уникальность обеспечивается логикой сервиса.
    }
};