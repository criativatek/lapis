<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * O registo dos avisos de fim do período experimental Pro: uma linha por
 * período experimental e por etapa (7, 3 e 1 dia antes, e o fim). Migração
 * aditiva, sem texto livre e sem dados de alunos.
 *
 * A UNICIDADE (organization_subscription_id, stage) É A GARANTIA de que cada
 * etapa só se comunica uma vez, mesmo com reinícios, falhas ou duas passagens
 * em simultâneo: quem chega em segundo encontra a linha e não envia nada.
 *
 * Em cascata com a subscrição e a organização: é um registo SOBRE aquele
 * período experimental, e desaparece com ele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trial_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_subscription_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 16);
            // O fim do período a que a etapa se referia quando foi registada.
            $table->timestamp('trial_ends_at');
            $table->timestamp('notified_at');
            // Dispensado no Painel (o aviso inteiro) / só na faixa do topo.
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('strip_dismissed_at')->nullable();
            $table->string('email_status', 16)->nullable();
            $table->unsignedTinyInteger('email_attempts')->default(0);
            $table->timestamp('email_sent_at')->nullable();
            $table->timestamp('email_failed_at')->nullable();
            // Só a classe da exceção (p. ex. «TransportException»): nunca a
            // mensagem, que pode trazer o endereço.
            $table->string('email_failure', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_subscription_id', 'stage'], 'trial_reminders_one_per_stage');
            $table->index(['organization_id', 'stage'], 'trial_reminders_organization');
            $table->index(['email_status'], 'trial_reminders_email_status');
        });

        // Em MySQL, a base de dados também guarda os valores fechados.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE trial_reminders ADD CONSTRAINT trial_reminders_stage_check CHECK (stage IN ('seven_days','three_days','one_day','ended'))");
            DB::statement("ALTER TABLE trial_reminders ADD CONSTRAINT trial_reminders_email_status_check CHECK (email_status IS NULL OR email_status IN ('pending','sending','sent','failed','skipped'))");
        }
    }

    public function down(): void
    {
        // Derivado e sem dados de alunos, mas é a prova de que um aviso foi
        // enviado: uma reversão com registos para, em vez de os apagar calada.
        if (Schema::hasTable('trial_reminders') && DB::table('trial_reminders')->exists()) {
            throw new RuntimeException('Cannot drop trial_reminders: it contains records.');
        }

        Schema::dropIfExists('trial_reminders');
    }
};
