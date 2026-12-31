<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Uma recusa da plataforma impede a ativação autónoma da área até a administração a levantar. O
 * pedido recusado continua recusado (um pedido decidido não muda de estado): ficam só registados
 * quando e por quem a recusa foi levantada.
 *
 * Migração ADITIVA e IDEMPOTENTE: duas colunas novas, ambas NULL, sem tocar nas linhas existentes
 * nem nas regras CHECK; cada passo só se faz se ainda faltar. Sintaxe do construtor de esquema
 * (MySQL 8.0+ e 9.x, SQLite nos testes).
 *
 * Reversível enquanto nenhuma recusa tiver sido levantada. Com recusas levantadas, recusa-se a
 * reverter: voltariam a bloquear contas que a administração já desbloqueou.
 */
return new class extends Migration
{
    private const TABLE = 'experimental_access_requests';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'decline_lifted_at')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->timestamp('decline_lifted_at')->nullable()->after('decided_at');
            });
        }

        if (! Schema::hasColumn(self::TABLE, 'decline_lifted_by')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unsignedBigInteger('decline_lifted_by')->nullable()->after('decline_lifted_at');
            });
        }

        // A chave estrangeira à parte: em MySQL cada ALTER confirma-se sozinho, e uma execução que
        // falhe entre a coluna e a chave cria só a chave na seguinte.
        if (! $this->hasForeign()) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreign('decline_lifted_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(self::TABLE, 'decline_lifted_at')
            && DB::table(self::TABLE)->whereNotNull('decline_lifted_at')->exists()) {
            throw new RuntimeException('Cannot revert: experimental_access_requests has lifted declines.');
        }

        if ($this->hasForeign()) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropForeign(['decline_lifted_by']);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'decline_lifted_by')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('decline_lifted_by');
            });
        }

        if (Schema::hasColumn(self::TABLE, 'decline_lifted_at')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('decline_lifted_at');
            });
        }
    }

    private function hasForeign(): bool
    {
        return collect(Schema::getForeignKeys(self::TABLE))
            ->contains(fn (array $key): bool => $key['columns'] === ['decline_lifted_by']);
    }
};
