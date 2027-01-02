<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A IDENTIDADE DAS APRENDIZAGENS, NA BIBLIOTECA PEDAGÓGICA QUE JÁ EXISTE (§16).
 *
 * Até aqui, o que uma questão avalia era só o texto livre `instrument_items.label`: sem identidade,
 * duas escritas iguais eram «a mesma aprendizagem» e duas diferentes nunca o eram. Esta migração dá às
 * aprendizagens uma identidade estável (o ulid de uma linha da biblioteca) sem mexer em nada do que
 * já existe:
 *
 *  - `curriculum_sources`: as fontes curriculares oficiais (documento, versão, soma do ficheiro).
 *    Dados de referência do sistema, sem organização; começa vazia. Uma versão nunca se sobrescreve:
 *    uma revisão é uma linha nova, ligada pela anterior (`superseded_by_id`).
 *  - colunas novas em `report_library_entries`, todas nulas: hierarquia (`parent_id`), domínio
 *    habitual (`domain_id`, sugestão e nunca obrigação), ano (`grade_level`), fonte oficial e a
 *    referência tal como a fonte a escreve (só entradas do sistema), e a junção reversível feita pelo
 *    professor (`merged_into_id`). As aprendizagens são linhas de tipos novos (`learning_*`): os
 *    leitores atuais filtram pelos seus tipos e nunca as veem. `descriptor_key` fica NULL nelas (o
 *    índice único dos descritores fundiria homónimas de disciplinas ou anos diferentes).
 *  - `library_entry_aliases`: outras designações de uma entrada, só para pesquisa.
 *  - `revision` nas entradas e `entry_revision` nas associações: a revisão da entrada que a associação
 *    viu. Uma alteração à entrada sobe a revisão e nunca muda o que uma associação antiga registou.
 *  - `learning_links`: a associação questão ↔ aprendizagem (ou grupo/elemento ↔ aprendizagem).
 *    Desassociar nunca apaga: marca `removed_at`/`removed_by`. A designação do dia da associação fica
 *    em `entry_label_snapshot`, e a entrada é `nullOnDelete`: quando uma biblioteca pessoal sai com a
 *    conta, a associação fica com a designação, sem dados de alunos.
 *
 * O MOTOR DE CÁLCULO NÃO LÊ NADA DISTO. Classificações, cotações, pesos, propostas e histórico ficam
 * iguais. Nenhuma linha existente é convertida: `label` continua a ser o que era, e associar o que já
 * foi escrito é sempre um gesto do professor.
 *
 * REGRAS NA BASE DE DADOS (MySQL). O papel, a origem e a percentagem têm CHECK. A regra «o alvo é a
 * questão, senão o grupo, senão o elemento» e «quem desassociou só com a data» ficam na aplicação: o
 * MySQL não aceita CHECK sobre colunas com ação referencial (ON DELETE CASCADE / SET NULL).
 *
 * COMO SE ESTENDE (sem migração destrutiva): docs/aprendizagens.md.
 *
 * Aditiva. A REVERSÃO RECUSA-SE, sem tocar em nada, se já houver aprendizagens, associações ou fontes:
 * seriam apagadas caladas. Sem dados, remove exatamente o que acrescentou.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array LEARNING_KINDS = ['learning_content', 'learning_competence', 'learning_essential'];

    /** @var list<string> */
    private const array LIBRARY_COLUMNS = ['parent_id', 'domain_id', 'grade_level', 'curriculum_source_id', 'official_reference', 'merged_into_id', 'revision', 'restored_from_ulid'];

    public function up(): void
    {
        if (! Schema::hasTable('curriculum_sources')) {
            Schema::create('curriculum_sources', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->string('title', 300);
                $table->string('publisher', 200)->nullable();
                $table->string('subject_name', 150)->nullable();
                $table->string('grade_level', 16)->nullable();
                $table->string('version_label', 64)->nullable();
                $table->date('published_on')->nullable();
                $table->string('url', 500)->nullable();
                $table->char('document_sha256', 64)->nullable();
                $table->timestamp('imported_at')->nullable();
                $table->foreignId('superseded_by_id')->nullable()->constrained('curriculum_sources')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('report_library_entries', 'parent_id')) {
            Schema::table('report_library_entries', function (Blueprint $table): void {
                $table->foreignId('parent_id')->nullable()->after('user_id')->constrained('report_library_entries')->nullOnDelete();
                $table->foreignId('domain_id')->nullable()->after('subject_id')->constrained()->nullOnDelete();
                $table->string('grade_level', 16)->nullable()->after('domain_id');
                $table->foreignId('curriculum_source_id')->nullable()->after('grade_level')->constrained()->nullOnDelete();
                $table->string('official_reference', 64)->nullable()->after('curriculum_source_id');
                $table->foreignId('merged_into_id')->nullable()->after('official_reference')->constrained('report_library_entries')->nullOnDelete();
                // Sobe quando o que a entrada diz muda (tipo, designação, texto): a associação guarda a
                // revisão que viu (`learning_links.entry_revision`), para uma alteração nunca se passar por
                // aquilo que foi avaliado antes dela.
                $table->unsignedInteger('revision')->default(1)->after('merged_into_id');
                // A identidade no ficheiro de onde um restauro a recriou com um ulid novo (o original era de
                // outra organização): um segundo restauro do mesmo ficheiro reconhece-a por aqui, nunca pelo nome.
                $table->char('restored_from_ulid', 26)->nullable()->after('revision');
                $table->index(['organization_id', 'user_id', 'restored_from_ulid'], 'report_library_restored_from_idx');
            });
        }

        if (! Schema::hasTable('library_entry_aliases')) {
            Schema::create('library_entry_aliases', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignId('entry_id')->constrained('report_library_entries')->cascadeOnDelete();
                $table->string('text', 200);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                // Sem índice único: a aplicação já não repete uma designação (sem distinguir maiúsculas nem
                // acentos, `ReportLibraryEntry::aliasKey()`), e um único por `text` dependeria da collation.
                $table->index('entry_id', 'library_entry_aliases_entry_idx');
                $table->index(['organization_id', 'text'], 'library_entry_aliases_org_text_idx');
            });
        }

        if (! Schema::hasTable('learning_links')) {
            Schema::create('learning_links', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignId('instrument_id')->constrained()->cascadeOnDelete();
                $table->foreignId('instrument_group_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('instrument_item_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('entry_id')->nullable()->constrained('report_library_entries')->nullOnDelete();
                // NULL = associação simples. `primary`, `complementary` ou `component`.
                $table->string('role', 16)->nullable();
                // Só num `component`, definida pelo professor. NULL = sem distribuição: a questão é
                // evidência partilhada das aprendizagens associadas e não reparte a cotação.
                $table->decimal('share_percent', 5, 2)->nullable();
                // Facultativa; os valores só depois de decididos.
                $table->string('complexity', 16)->nullable();
                $table->string('entry_label_snapshot', 200);
                $table->unsignedInteger('entry_revision')->default(1);
                $table->string('source_version_label', 64)->nullable();
                $table->string('origin', 24)->default('teacher');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('removed_at')->nullable();
                $table->timestamps();

                $table->index(['instrument_id', 'removed_at'], 'learning_links_instrument_idx');
                $table->index(['instrument_item_id', 'removed_at'], 'learning_links_item_idx');
                $table->index(['entry_id', 'removed_at'], 'learning_links_entry_idx');
            });

            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE learning_links ADD CONSTRAINT learning_links_role_check CHECK (role IS NULL OR role IN ('primary','complementary','component'))");
                DB::statement("ALTER TABLE learning_links ADD CONSTRAINT learning_links_origin_check CHECK (origin IN ('teacher','batch','copy','accepted_suggestion'))");
                DB::statement("ALTER TABLE learning_links ADD CONSTRAINT learning_links_share_check CHECK (share_percent IS NULL OR (role = 'component' AND share_percent > 0 AND share_percent <= 100))");
            }
        }
    }

    public function down(): void
    {
        // Antes de qualquer DDL: com dados do professor, a reversão para e não apaga nada.
        if (Schema::hasTable('learning_links') && DB::table('learning_links')->exists()) {
            throw new RuntimeException('Cannot roll back the learning identity: learning_links has rows.');
        }

        if (DB::table('report_library_entries')->whereIn('kind', self::LEARNING_KINDS)->exists()) {
            throw new RuntimeException('Cannot roll back the learning identity: report_library_entries has learning entries.');
        }

        if (Schema::hasTable('curriculum_sources') && DB::table('curriculum_sources')->exists()) {
            throw new RuntimeException('Cannot roll back the learning identity: curriculum_sources has rows.');
        }

        if (Schema::hasTable('library_entry_aliases') && DB::table('library_entry_aliases')->exists()) {
            throw new RuntimeException('Cannot roll back the learning identity: library_entry_aliases has rows.');
        }

        Schema::dropIfExists('learning_links');
        Schema::dropIfExists('library_entry_aliases');

        if (Schema::hasColumn('report_library_entries', 'parent_id')) {
            Schema::table('report_library_entries', function (Blueprint $table): void {
                $table->dropIndex('report_library_restored_from_idx');
                $table->dropForeign(['parent_id']);
                $table->dropForeign(['domain_id']);
                $table->dropForeign(['curriculum_source_id']);
                $table->dropForeign(['merged_into_id']);
                $table->dropColumn(self::LIBRARY_COLUMNS);
            });
        }

        Schema::dropIfExists('curriculum_sources');
    }
};
