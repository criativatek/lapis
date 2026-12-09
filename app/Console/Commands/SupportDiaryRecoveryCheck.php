<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionStatus;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;

/**
 * Que recuperação se aplica aos apoios e ao diário de intervenção (E13,
 * incremento D), dito a partir dos próprios dados (docs/activity-sessions-recovery.md,
 * secção «Apoios e diário»). SÓ LEITURA: conta e sai, nunca escreve.
 *
 * O que o incremento escreve que o código anterior NÃO sabe ler:
 *
 *  - as tabelas dos participantes e as colunas novas ficam INERTES no código
 *    anterior: ninguém as lê e os dados ficam intactos;
 *  - o estado `partial` («parcialmente realizada») REBENTA: o enum anterior não o
 *    conhece e falha ao ler a sessão (o Horário e «Aulas e Sumários» deixam de abrir);
 *  - uma sessão COM PARTICIPANTES guarda o sumário cifrado (o código anterior
 *    mostraria o texto cifrado e uma edição sua devolvê-lo-ia a claro), e a sua
 *    chave é RESTRICT: o encerramento de conta do autor, no código anterior,
 *    falharia em vez de a preservar.
 *
 * Por isso:
 *
 *  - sem sessões «parcialmente realizadas» nem sessões com participantes (sai 0):
 *    um rollback só de código é seguro;
 *  - com alguma (sai 1): nunca repor código abaixo desta versão — corrigir para a
 *    frente.
 *
 * SÓ CONTAGENS E IDS DE ORGANIZAÇÃO: nunca títulos, nomes de alunos nem texto.
 */
class SupportDiaryRecoveryCheck extends Command
{
    protected $signature = 'lapis:support-diary-recovery-check';

    protected $description = 'Say whether a code-only rollback of the supports and the intervention diary is safe: counts the partial sessions, the sessions with students and the supports with participants (read-only)';

    public function handle(CurrentOrganization $currentOrganization): int
    {
        $partial = 0;
        $withStudents = 0;
        $supports = 0;

        $this->line('Apoios e diário de intervenção — recuperação');

        foreach (Organization::query()->withoutGlobalScope('organization')->orderBy('id')->get() as $organization) {
            $currentOrganization->runFor($organization, function () use ($organization, &$partial, &$withStudents, &$supports): void {
                $organizationPartial = TimetableActivitySession::query()->where('status', TimetableActivitySessionStatus::Partial->value)->count();
                $organizationWithStudents = TimetableActivitySession::query()->where('has_participants', true)->count();
                $organizationSupports = TimetableActivity::query()->whereIn('id', TimetableActivityParticipant::query()->select('timetable_activity_id'))->count();

                if ($organizationPartial === 0 && $organizationWithStudents === 0 && $organizationSupports === 0) {
                    return;
                }

                $partial += $organizationPartial;
                $withStudents += $organizationWithStudents;
                $supports += $organizationSupports;

                $this->line("  organização #{$organization->id}: sessões parcialmente realizadas: {$organizationPartial}; sessões com participantes: {$organizationWithStudents}; apoios com participantes: {$organizationSupports}");
            });
        }

        $this->line("  sessões parcialmente realizadas: {$partial}");
        $this->line("  sessões com participantes: {$withStudents}");
        $this->line("  apoios com participantes: {$supports}");

        if ($partial === 0 && $withStudents === 0) {
            $this->info('Sem sessões parcialmente realizadas nem sessões com participantes: o rollback só de código é seguro. As tabelas e as colunas novas ficam inertes e os registos ficam intactos.');

            return self::SUCCESS;
        }

        $this->warn('Há sessões que o código anterior não sabe ler ou proteger (parcialmente realizadas, ou com participantes). Não repor código abaixo desta versão — corrigir para a frente.');

        return self::FAILURE;
    }
}
