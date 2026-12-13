<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Colaboração direta entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md;
 * docs/domain-model.md §10.23, «Colaboração direta entre contas pessoais»).
 *
 * FORA DO ISOLAMENTO POR ORGANIZAÇÃO, E POR ISSO SEM NADA PEDAGÓGICO DE NENHUMA ORGANIZAÇÃO.
 * Nenhuma destas tabelas tem `organization_id`: ligam PESSOAS (como os pedidos de suporte,
 * ADR-0011), e o que guardam é só o que foi escrito para ser lido pelas duas partes. Nenhuma
 * chave aponta para alunos, turmas, acompanhamentos ou qualquer linha de uma organização.
 *
 *  - `personal_collaboration_settings`: as preferências de cada pessoa (avisos por email,
 *    receber convites). Só existe linha para quem mudou alguma coisa.
 *  - `collaboration_invitations`: o convite, dirigido a um ENDEREÇO (índice cego + o endereço
 *    cifrado, que se apaga quando deixa de ser preciso para entregar o aviso) ou a um CÓDIGO
 *    (só o hash). A linha de apresentação é cifrada.
 *  - `collaboration_relationships`: a relação entre duas pessoas, com o par ordenado
 *    (`user_one_id` < `user_two_id`) e `active_key` preenchida só enquanto vigora — o índice
 *    único garante uma única relação em vigor por par sem impedir as anteriores.
 *  - `collaboration_blocks`: quem bloqueou quem. Silencioso.
 *  - `direct_collaboration_requests` e `..._events`: o ENVELOPE de troca — os mesmos tipos,
 *    estados e eventos dos pedidos internos (CollaborationRequestKind/Status/EventType), e o
 *    texto que as duas partes leem, cifrado. O aluno, se houver, é só a identificação mínima
 *    que quem pede escreveu (`student_label`, cifrada), nunca uma chave.
 *
 * NÃO ESCREVE EM DADOS EXISTENTES: só cria tabelas. As CHECK só se acrescentam a tabelas
 * acabadas de criar (correr `up()` duas vezes não faz nada de novo).
 *
 * A reversão RECUSA-SE com qualquer linha gravada: são a única cópia dessa história. O rollback
 * é só de código.
 */
return new class extends Migration
{
    /** @var list<string> pela ordem em que se largam */
    private const TABLES = [
        'direct_collaboration_request_events',
        'direct_collaboration_requests',
        'collaboration_blocks',
        'collaboration_relationships',
        'collaboration_invitations',
        'personal_collaboration_settings',
    ];

    public function up(): void
    {
        $created = [];

        if (! Schema::hasTable('personal_collaboration_settings')) {
            Schema::create('personal_collaboration_settings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
                $table->boolean('email_notices')->default(true);
                $table->boolean('accepts_invitations')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('collaboration_invitations')) {
            $created[] = 'collaboration_invitations';

            Schema::create('collaboration_invitations', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('inviter_id')->constrained('users')->restrictOnDelete();
                $table->string('channel', 10);
                // O endereço: índice cego (para o reconhecer sem o guardar em claro) e o endereço
                // cifrado, só enquanto é preciso para entregar o aviso.
                $table->char('email_hash', 64)->nullable();
                $table->text('email')->nullable();
                $table->char('code_hash', 64)->nullable()->unique();
                $table->text('introduction')->nullable();
                $table->string('status', 12);
                $table->foreignId('invitee_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('expires_at');
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();

                $table->index(['inviter_id', 'created_at'], 'collaboration_invitations_inviter_idx');
                $table->index(['email_hash', 'status'], 'collaboration_invitations_email_idx');
            });
        }

        if (! Schema::hasTable('collaboration_relationships')) {
            $created[] = 'collaboration_relationships';

            Schema::create('collaboration_relationships', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('user_one_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('user_two_id')->constrained('users')->restrictOnDelete();
                // «um:dois» enquanto vigora; nulo depois do termo. Única: uma relação em vigor por par.
                $table->string('active_key', 50)->nullable()->unique();
                $table->foreignId('invitation_id')->nullable()->constrained('collaboration_invitations')->nullOnDelete();
                $table->timestamp('started_at');
                $table->timestamp('ended_at')->nullable();
                $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['user_one_id', 'ended_at'], 'collaboration_relationships_one_idx');
                $table->index(['user_two_id', 'ended_at'], 'collaboration_relationships_two_idx');
            });
        }

        if (! Schema::hasTable('collaboration_blocks')) {
            $created[] = 'collaboration_blocks';

            Schema::create('collaboration_blocks', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('blocker_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('blocked_id')->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['blocker_id', 'blocked_id'], 'collaboration_blocks_pair_unique');
            });
        }

        if (! Schema::hasTable('direct_collaboration_requests')) {
            $created[] = 'direct_collaboration_requests';

            Schema::create('direct_collaboration_requests', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('relationship_id')->constrained('collaboration_relationships')->restrictOnDelete();
                $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
                $table->string('kind', 40);
                // Só o que quem pede escreveu (iniciais, pseudónimo, referência combinada) — opcional.
                $table->text('student_label')->nullable();
                $table->text('purpose')->nullable();
                $table->text('observations')->nullable();
                $table->text('strategies_tried')->nullable();
                $table->date('due_on')->nullable();
                $table->string('status', 30);
                $table->timestamp('status_changed_at')->nullable();
                $table->date('completed_on')->nullable();
                $table->timestamps();

                $table->index(['requester_id', 'status'], 'direct_collaboration_requests_requester_idx');
                $table->index(['recipient_id', 'status'], 'direct_collaboration_requests_recipient_idx');
            });
        }

        if (! Schema::hasTable('direct_collaboration_request_events')) {
            $created[] = 'direct_collaboration_request_events';

            Schema::create('direct_collaboration_request_events', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                // Nome explícito: o gerado passa dos 64 carateres que o MySQL aceita.
                $table->foreignId('direct_collaboration_request_id')->constrained('direct_collaboration_requests', 'id', 'direct_collaboration_events_request_fk')->restrictOnDelete();
                $table->string('type', 30);
                $table->string('from_status', 30)->nullable();
                $table->string('to_status', 30)->nullable();
                $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('note')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();

                $table->index(['direct_collaboration_request_id', 'occurred_at'], 'direct_collaboration_events_request_idx');
            });
        }

        // Listas fechadas e coerência, na base de produção (o SQLite dos testes não as aplica;
        // as ações validam em qualquer motor).
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $statuses = "'sent','accepted','unavailable','alternative_proposed','answered','completed','withdrawn'";

        if (in_array('collaboration_invitations', $created, true)) {
            DB::statement("ALTER TABLE collaboration_invitations ADD CONSTRAINT collaboration_invitations_status_check CHECK (status IN ('pending','accepted','declined','revoked','expired'))");
            DB::statement("ALTER TABLE collaboration_invitations ADD CONSTRAINT collaboration_invitations_channel_check CHECK ((channel = 'email' AND email_hash IS NOT NULL AND code_hash IS NULL) OR (channel = 'code' AND email_hash IS NULL AND email IS NULL AND code_hash IS NOT NULL))");
            DB::statement("ALTER TABLE collaboration_invitations ADD CONSTRAINT collaboration_invitations_invitee_check CHECK (status NOT IN ('accepted','declined') OR invitee_id IS NOT NULL)");
        }

        if (in_array('collaboration_relationships', $created, true)) {
            DB::statement('ALTER TABLE collaboration_relationships ADD CONSTRAINT collaboration_relationships_pair_check CHECK (user_one_id < user_two_id)');
            DB::statement('ALTER TABLE collaboration_relationships ADD CONSTRAINT collaboration_relationships_active_check CHECK ((ended_at IS NULL AND active_key IS NOT NULL) OR (ended_at IS NOT NULL AND active_key IS NULL))');
        }

        if (in_array('collaboration_blocks', $created, true)) {
            DB::statement('ALTER TABLE collaboration_blocks ADD CONSTRAINT collaboration_blocks_self_check CHECK (blocker_id <> blocked_id)');
        }

        if (in_array('direct_collaboration_requests', $created, true)) {
            DB::statement("ALTER TABLE direct_collaboration_requests ADD CONSTRAINT direct_collaboration_requests_kind_check CHECK (kind IN ('observation','consultation','support','collaboration','needs_appraisal','assessment_adaptations'))");
            DB::statement("ALTER TABLE direct_collaboration_requests ADD CONSTRAINT direct_collaboration_requests_status_check CHECK (status IN ({$statuses}))");
            DB::statement('ALTER TABLE direct_collaboration_requests ADD CONSTRAINT direct_collaboration_requests_parties_check CHECK (requester_id <> recipient_id)');
        }

        if (in_array('direct_collaboration_request_events', $created, true)) {
            DB::statement("ALTER TABLE direct_collaboration_request_events ADD CONSTRAINT direct_collaboration_events_type_check CHECK (type IN ('created','accepted','unavailable','alternative_proposed','alternative_accepted','answered','completed','withdrawn','follow_up','commitment_cancelled','due_changed','student_changed'))");
            DB::statement("ALTER TABLE direct_collaboration_request_events ADD CONSTRAINT direct_collaboration_events_status_check CHECK ((from_status IS NULL OR from_status IN ({$statuses})) AND (to_status IS NULL OR to_status IN ({$statuses})))");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "{$table} tem registos: a migration não é reversível com dados. O rollback é só de código."
                );
            }
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
