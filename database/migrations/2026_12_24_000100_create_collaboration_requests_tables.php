<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de colaboração (E14, primeira versão; docs/domain-model.md §10.22).
 *
 * UM PEDIDO É CONTEXTUAL: um aluno a que quem pede JÁ chega (leciona a turma sem ser
 * observador, ou acompanha-o hoje) e o contexto que o autoriza — a turma OU o
 * acompanhamento, exatamente um. O destinatário é um membro nomeado, quem acompanha hoje
 * o aluno (com uma responsabilidade, ou qualquer uma), ou — só numa conta pessoal — uma
 * pessoa de fora, em texto livre: aí a aplicação não envia nada, guarda o texto preparado
 * e o seguimento.
 *
 * NÃO HÁ CHAT. O pedido tem estados fechados e cada transição é um EVENTO, com autor,
 * hora e uma nota opcional cifrada. Notificação (só uma contagem), pedido (pendente),
 * compromisso (aceite) e intervenção concretizada (concluído) são coisas distintas e o
 * esquema não as funde.
 *
 * TEXTO CIFRADO (`encrypted`): finalidade, observações relevantes, estratégias já
 * tentadas, o destinatário externo e as notas dos eventos. Nada clínico, nenhum anexo.
 * Os textos são nulos só depois do encerramento de uma conta pessoal (o esqueleto fica);
 * a aplicação exige a finalidade sempre.
 *
 * CHAVES `restrict`: um pedido nunca se apaga — a história e a autoria ficam.
 */
return new class extends Migration
{
    public function up(): void
    {
        // As CHECK só se acrescentam a tabelas acabadas de criar: correr `up()` duas vezes
        // não as tenta acrescentar de novo (o MySQL recusaria o nome repetido).
        $created = ! Schema::hasTable('collaboration_requests');

        if ($created) {
            Schema::create('collaboration_requests', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_id')->constrained()->restrictOnDelete();
                $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
                // O contexto que autoriza o pedido: exatamente um (CHECK em MySQL).
                $table->foreignId('context_class_id')->nullable()->constrained('classes')->restrictOnDelete();
                $table->foreignId('context_accompaniment_id')->nullable()->constrained('accompaniments')->restrictOnDelete();
                // Pedido a partir de uma medida (opcional): só para quem pede se orientar.
                $table->foreignId('intervention_id')->nullable()->constrained('interventions')->restrictOnDelete();
                $table->string('kind', 40);
                $table->string('recipient_type', 20);
                $table->foreignId('recipient_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('recipient_responsibility', 30)->nullable();
                $table->text('external_recipient')->nullable();
                // Quem respondeu e assumiu o pedido (o membro nomeado, ou quem acompanha).
                $table->foreignId('assignee_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('purpose')->nullable();
                $table->text('observations')->nullable();
                $table->text('strategies_tried')->nullable();
                $table->date('due_on')->nullable();
                $table->string('status', 30);
                $table->timestamp('status_changed_at')->nullable();
                // A conclusão pode referir um acompanhamento de quem concluiu; nunca o cria.
                $table->foreignId('completed_accompaniment_id')->nullable()->constrained('accompaniments')->restrictOnDelete();
                $table->timestamps();

                $table->index(['organization_id', 'requester_id', 'status'], 'collaboration_requests_requester_idx');
                $table->index(['organization_id', 'recipient_id', 'status'], 'collaboration_requests_recipient_idx');
                $table->index(['organization_id', 'student_id', 'status'], 'collaboration_requests_student_idx');
                $table->index(['organization_id', 'assignee_id', 'status'], 'collaboration_requests_assignee_idx');
            });
        }

        if (! Schema::hasTable('collaboration_request_events')) {
            Schema::create('collaboration_request_events', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('collaboration_request_id')->constrained()->restrictOnDelete();
                $table->string('type', 30);
                $table->string('from_status', 30)->nullable();
                $table->string('to_status', 30)->nullable();
                // O autor. Nulo só num restauro em que o autor original não se identifica.
                $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('note')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();

                $table->index(['collaboration_request_id', 'occurred_at'], 'collaboration_request_events_request_idx');
            });
        }

        // Listas fechadas e coerência, na base de produção (o SQLite dos testes não as
        // aplica; os pedidos e as ações validam em qualquer motor).
        if ($created && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $responsibilities = "'direct_support','co_teaching','tutoring','class_direction','plan_coordination','consultation'";
            $statuses = "'prepared','sent','accepted','unavailable','alternative_proposed','answered','completed','withdrawn'";

            DB::statement("ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_kind_check CHECK (kind IN ('observation','consultation','support','collaboration','needs_appraisal','assessment_adaptations'))");
            DB::statement("ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_status_check CHECK (status IN ({$statuses}))");
            DB::statement("ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_responsibility_check CHECK (recipient_responsibility IS NULL OR recipient_responsibility IN ({$responsibilities}))");
            DB::statement('ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_context_check CHECK ((context_class_id IS NOT NULL AND context_accompaniment_id IS NULL) OR (context_class_id IS NULL AND context_accompaniment_id IS NOT NULL))');
            DB::statement("ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_recipient_check CHECK ((recipient_type = 'member' AND recipient_id IS NOT NULL AND recipient_responsibility IS NULL) OR (recipient_type = 'accompaniers' AND recipient_id IS NULL) OR (recipient_type = 'external' AND recipient_id IS NULL AND recipient_responsibility IS NULL AND assignee_id IS NULL))");
            DB::statement("ALTER TABLE collaboration_requests ADD CONSTRAINT collaboration_requests_prepared_check CHECK (status <> 'prepared' OR recipient_type = 'external')");
            DB::statement("ALTER TABLE collaboration_request_events ADD CONSTRAINT collaboration_request_events_type_check CHECK (type IN ('created','marked_sent','accepted','unavailable','alternative_proposed','alternative_accepted','answered','completed','withdrawn','follow_up'))");
            DB::statement("ALTER TABLE collaboration_request_events ADD CONSTRAINT collaboration_request_events_status_check CHECK ((from_status IS NULL OR from_status IN ({$statuses})) AND (to_status IS NULL OR to_status IN ({$statuses})))");
        }
    }

    /**
     * Com pedidos gravados a reversão RECUSA-SE: as tabelas são a única cópia dessa
     * história e dos textos cifrados. O rollback é só de código.
     */
    public function down(): void
    {
        foreach (['collaboration_request_events', 'collaboration_requests'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "{$table} tem registos: a migration não é reversível com dados. O rollback é só de código."
                );
            }
        }

        Schema::dropIfExists('collaboration_request_events');
        Schema::dropIfExists('collaboration_requests');
    }
};
