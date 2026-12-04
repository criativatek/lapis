<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Momento de consolidação» — o CABEÇALHO de um momento histórico da avaliação.
 *
 * NÃO GUARDA UMA TERCEIRA CÓPIA DOS RESULTADOS. O conteúdo congelado já existe
 * e já tem hash: as duas Pautas guardadas (período e acumulado) em
 * `evaluation_sheet_exports`, ou a fotografia estatística em
 * `interim_assessments`. Este registo identifica o momento, diz que conteúdo é
 * o seu, e guarda o que o conteúdo não diz sozinho — a fundamentação — mais a
 * cadeia de versões (retificação, ADR-0018 aplicado aos momentos).
 *
 * UMA SÓ FONTE. Um momento nunca é lido de dois sítios com resultados
 * diferentes: as chaves para o conteúdo são RESTRICT, e o conteúdo é imutável.
 *
 * Os CHECKs só existem em MySQL/MariaDB, como nas tabelas vizinhas; o SQLite
 * dos testes não os aplica e é o serviço que garante as mesmas invariantes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_moments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            // Reservado para momentos futuros sem período; nesta versão vai
            // sempre preenchido.
            $table->foreignId('academic_period_id')->nullable()->constrained()->restrictOnDelete();

            $table->string('kind', 16);
            $table->string('label', 200);
            $table->date('reference_date');
            // O intervalo da leitura circunscrita: cópia das datas do período
            // no momento da consolidação, porque o período pode ser alterado.
            $table->date('interval_starts_on');
            $table->date('interval_ends_on');
            // Que fluxo existente o confirmou.
            $table->string('origin', 24);

            // O CONTEÚDO: ou as duas pautas, ou a fotografia intercalar.
            $table->foreignId('period_sheet_id')->nullable()->constrained('evaluation_sheet_exports')->restrictOnDelete();
            $table->foreignId('accumulated_sheet_id')->nullable()->constrained('evaluation_sheet_exports')->restrictOnDelete();
            $table->foreignId('interim_assessment_id')->nullable()->constrained('interim_assessments')->restrictOnDelete();

            // A FUNDAMENTAÇÃO: o que não está já nos payloads.
            $table->foreignId('assessment_profile_version_id')->nullable()->constrained('assessment_profile_versions', indexName: 'assessment_moments_profile_version_fk')->restrictOnDelete();
            $table->json('basis');
            $table->char('basis_hash', 64);

            // AS VERSÕES.
            $table->unsignedSmallInteger('version')->default(1);
            $table->unsignedBigInteger('root_id')->nullable();
            $table->unsignedBigInteger('rectifies_id')->nullable()->unique('assessment_moments_rectifies_unique');
            $table->text('rectification_reason')->nullable();
            $table->string('status', 16)->default('valid');
            $table->dateTime('superseded_at')->nullable();

            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('confirmed_at');

            // As cadeias apontam para a própria tabela.
            $table->foreign('root_id', 'assessment_moments_root_fk')->references('id')->on('assessment_moments')->restrictOnDelete();
            $table->foreign('rectifies_id', 'assessment_moments_rectifies_fk')->references('id')->on('assessment_moments')->restrictOnDelete();

            $table->index(['organization_id', 'class_id', 'reference_date'], 'assessment_moments_org_class_date_idx');
            $table->index(['class_id', 'academic_period_id', 'kind', 'status'], 'assessment_moments_class_period_kind_idx');
        });

        $this->addCheck('assessment_moments_kind_check', "kind IN ('interim', 'period_final', 'year_final', 'custom')");
        $this->addCheck('assessment_moments_origin_check', "origin IN ('evaluation_sheet', 'inovar_export', 'interim_assessment')");
        $this->addCheck('assessment_moments_status_check', "status IN ('valid', 'superseded')");
        // Ou as DUAS pautas e nenhuma intercalar, ou a intercalar e nenhuma pauta.
        $this->addCheck(
            'assessment_moments_content_check',
            '(period_sheet_id IS NOT NULL AND accumulated_sheet_id IS NOT NULL AND interim_assessment_id IS NULL)'
            .' OR (period_sheet_id IS NULL AND accumulated_sheet_id IS NULL AND interim_assessment_id IS NOT NULL)',
        );
        // Uma retificação tem sempre motivo, e a primeira versão nunca tem.
        $this->addCheck(
            'assessment_moments_rectification_check',
            '(rectifies_id IS NULL AND rectification_reason IS NULL AND root_id IS NULL AND version = 1)'
            .' OR (rectifies_id IS NOT NULL AND rectification_reason IS NOT NULL AND root_id IS NOT NULL AND version > 1)',
        );
        $this->addCheck(
            'assessment_moments_superseded_check',
            "(status = 'valid' AND superseded_at IS NULL) OR (status = 'superseded' AND superseded_at IS NOT NULL)",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_moments');
    }

    protected function addCheck(string $name, string $expression): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE assessment_moments ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
