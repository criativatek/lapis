<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O módulo «Acompanhamento» passa a chamar-se «Educação Especial e Inclusão» (0.238.2).
 *
 * SÓ MUDA O NOME MOSTRADO NO CATÁLOGO DE MÓDULOS (`modules.name`, a linha `accompaniment`): a
 * chave, as rotas (`/acompanhamento`), as concessões e os dados não se tocam. Idempotente — sem
 * a linha (uma base nova, ainda por semear) não faz nada; o `EntitlementsSeeder` já traz o nome
 * novo. `down()` repõe o nome antigo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('modules')->where('key', 'accompaniment')->update(['name' => 'Educação Especial e Inclusão']);
    }

    public function down(): void
    {
        DB::table('modules')->where('key', 'accompaniment')->update(['name' => 'Acompanhamento']);
    }
};
