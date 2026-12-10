<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banco de recursos e estratégias (E13, EE17, primeira versão; docs/domain-model.md §10.23).
 *
 * A BIBLIOTECA PESSOAL DE QUEM ACOMPANHA, AO LADO DAS ETIQUETAS DO DIÁRIO. Um recurso é uma
 * estratégia, atividade, material, ligação/referência externa ou modelo que o profissional
 * guarda para reutilizar — nunca um registo sobre um aluno, nunca um ficheiro: a aplicação
 * não guarda anexos nem copia conteúdo externo; regista o título, a descrição, a ligação
 * (http/https) e, se houver, a fonte e a nota de licença que o próprio escreve.
 *
 *  - `pedagogical_resources`: de UMA pessoa numa organização (`user_id`, `organization_id`,
 *    `restrict`). Privado por omissão; numa instituição o dono pode partilhá-lo com a escola
 *    (`shared_at`), e deixar de partilhar. Arquivar nunca apaga (`archived_at`): as ligações a
 *    objetivos e sessões continuam a lê-lo como história. O título só é nulo depois do
 *    encerramento de uma conta pessoal (os textos saem, o esqueleto fica).
 *  - `pedagogical_resource_tags`: a organização do recurso por FACETAS — área (a lista
 *    `GoalArea` dos objetivos), necessidade pedagógica, competência, objetivo e etiqueta livre.
 *    Nunca por diagnóstico: não há faceta nem filtro de diagnóstico.
 *  - `pedagogical_resource_favourites`: favorito por pessoa e organização — também nos recursos
 *    partilhados por colegas. Configuração pessoal.
 *  - `student_goal_resources` e `timetable_activity_session_resources`: a REFERÊNCIA a um
 *    recurso num objetivo ou numa sessão do diário. É por ela — e só por ela — que quem lê o
 *    objetivo vê o título, o tipo e a ligação do recurso (partilha contextual). O objetivo e a
 *    sessão são `cascade` (a ligação é deles); o recurso é `restrict`.
 *
 * Aditiva: nenhuma tabela existente muda. Com dados gravados a reversão RECUSA-SE.
 */
return new class extends Migration
{
    public function up(): void
    {
        // As CHECK só se acrescentam às tabelas criadas AGORA: correr `up()` duas vezes nunca
        // tenta repetir uma restrição que já existe.
        $createdResources = ! Schema::hasTable('pedagogical_resources');
        $createdTags = ! Schema::hasTable('pedagogical_resource_tags');

        if ($createdResources) {
            Schema::create('pedagogical_resources', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('kind', 20);
                $table->string('title', 150)->nullable();
                $table->text('description')->nullable();
                $table->string('url', 2048)->nullable();
                $table->string('source', 300)->nullable();
                $table->string('licence_note', 300)->nullable();
                $table->timestamp('shared_at')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->index(['organization_id', 'user_id'], 'pedagogical_resources_org_user_idx');
                $table->index(['organization_id', 'shared_at'], 'pedagogical_resources_org_shared_idx');
            });
        }

        if ($createdTags) {
            Schema::create('pedagogical_resource_tags', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('pedagogical_resource_id')->constrained('pedagogical_resources', 'id', 'prt_resource_fk')->cascadeOnDelete();
                $table->string('facet', 20);
                $table->string('value', 60);

                $table->unique(['pedagogical_resource_id', 'facet', 'value'], 'pedagogical_resource_tags_unique');
                $table->index(['facet', 'value'], 'pedagogical_resource_tags_facet_value_idx');
            });
        }

        if (! Schema::hasTable('pedagogical_resource_favourites')) {
            Schema::create('pedagogical_resource_favourites', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('pedagogical_resource_id')->constrained('pedagogical_resources', 'id', 'prf_resource_fk')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['organization_id', 'user_id', 'pedagogical_resource_id'], 'pedagogical_resource_favourites_unique');
            });
        }

        if (! Schema::hasTable('student_goal_resources')) {
            Schema::create('student_goal_resources', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('student_goal_id')->constrained('student_goals', 'id', 'sgr_goal_fk')->cascadeOnDelete();
                $table->foreignId('pedagogical_resource_id')->constrained('pedagogical_resources', 'id', 'sgr_resource_fk')->restrictOnDelete();
                $table->foreignId('added_by')->nullable()->constrained('users', 'id', 'sgr_added_by_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['student_goal_id', 'pedagogical_resource_id'], 'student_goal_resources_unique');
                $table->index('pedagogical_resource_id', 'student_goal_resources_resource_idx');
            });
        }

        if (! Schema::hasTable('timetable_activity_session_resources')) {
            Schema::create('timetable_activity_session_resources', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('timetable_activity_session_id')->constrained('timetable_activity_sessions', 'id', 'tasr_session_fk')->cascadeOnDelete();
                $table->foreignId('pedagogical_resource_id')->constrained('pedagogical_resources', 'id', 'tasr_resource_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['timetable_activity_session_id', 'pedagogical_resource_id'], 'timetable_activity_session_resources_unique');
                $table->index('pedagogical_resource_id', 'timetable_activity_session_resources_resource_idx');
            });
        }

        // Listas fechadas, na base de produção. (O SQLite dos testes não as aplica; os pedidos e
        // as ações validam em qualquer motor.)
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            if ($createdResources) {
                DB::statement("ALTER TABLE pedagogical_resources ADD CONSTRAINT pedagogical_resources_kind_check CHECK (kind IN ('strategy','activity','material','external_link','template'))");
                DB::statement("ALTER TABLE pedagogical_resources ADD CONSTRAINT pedagogical_resources_url_check CHECK (url IS NULL OR url LIKE 'http://%' OR url LIKE 'https://%')");
            }

            if ($createdTags) {
                DB::statement("ALTER TABLE pedagogical_resource_tags ADD CONSTRAINT pedagogical_resource_tags_facet_check CHECK (facet IN ('area','need','competence','objective','free'))");
            }
        }
    }

    /**
     * Com recursos, favoritos ou referências gravados a reversão RECUSA-SE: são a única cópia
     * desse registo. O rollback é só de código.
     */
    public function down(): void
    {
        foreach (['pedagogical_resources', 'pedagogical_resource_favourites', 'student_goal_resources', 'timetable_activity_session_resources'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    'O banco de recursos e estratégias tem registos: a migration não é reversível com dados. O rollback é só de código.'
                );
            }
        }

        Schema::dropIfExists('timetable_activity_session_resources');
        Schema::dropIfExists('student_goal_resources');
        Schema::dropIfExists('pedagogical_resource_favourites');
        Schema::dropIfExists('pedagogical_resource_tags');
        Schema::dropIfExists('pedagogical_resources');
    }
};
