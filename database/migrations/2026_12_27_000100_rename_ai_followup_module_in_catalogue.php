<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A capacidade «IA no Acompanhamento» passa a chamar-se «IA na Evolução do Aluno».
 *
 * É a síntese com IA da página de Evolução de um aluno (planos Pro e Institucional) e não
 * pertence ao módulo «Educação Especial e Inclusão»; o nome antigo sugeria o contrário.
 *
 * SÓ MUDA O NOME MOSTRADO NO CATÁLOGO DE MÓDULOS (`modules.name`, a linha `ai_followup`): a
 * chave, as permissões, os planos e os dados não se tocam. Idempotente — sem a linha (uma base
 * nova, ainda por semear) não faz nada; o `EntitlementsSeeder` já traz o nome novo. `down()`
 * repõe o nome antigo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('modules')->where('key', 'ai_followup')->update(['name' => 'IA na Evolução do Aluno']);
    }

    public function down(): void
    {
        DB::table('modules')->where('key', 'ai_followup')->update(['name' => 'IA no Acompanhamento']);
    }
};
