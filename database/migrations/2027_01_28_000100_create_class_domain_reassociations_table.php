<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O registo imutável de cada reassociação dos elementos de avaliação de uma
 * turma aos domínios do perfil em vigor (decisão 9.6). Guarda o estado EXATO
 * das alocações tocadas antes e depois (pergunta, domínio, percentagem), para
 * que nada se perca e se possa reconstituir o que existia. As pontuações, as
 * cotações, os momentos consolidados e as decisões confirmadas não são tocados
 * por esta operação — por isso não há aqui nada deles.
 *
 * Aditiva: só cria uma tabela. Não entra no backup, tal como
 * `class_profile_migrations`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_domain_reassociations')) {
            return;
        }

        Schema::create('class_domain_reassociations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            // A versão do perfil em vigor na turma quando a reassociação foi confirmada.
            $table->foreignId('profile_version_id')->constrained('assessment_profile_versions')->restrictOnDelete();
            // Domínio de origem => domínio de destino (ou null), por id.
            $table->json('mapping');
            $table->json('allocations_before');
            $table->json('allocations_after');
            $table->json('impact_preview');
            $table->unsignedSmallInteger('affected_enrollment_count');
            $table->unsignedInteger('recalculated_result_count');
            $table->string('reason', 500);
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('confirmed_at');
            $table->timestamps();

            $table->index(['organization_id', 'class_id', 'confirmed_at'], 'cdr_org_class_confirmed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_domain_reassociations');
    }
};
