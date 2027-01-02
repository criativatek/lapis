<?php

namespace App\Console\Commands;

use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Ai\Budget\AiExemptAccounts;
use App\Support\Commercial\CommercialFilters;
use App\Support\Commercial\CommercialListing;
use App\Support\Commercial\CommercialMetrics;
use App\Support\Commercial\EffectiveSubscriptions;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Usage\UsageClassification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Confere a conta de demonstração interna, SÓ A LER (docs/conta-demonstracao-interna.md).
 *
 * Diz, em linhas `chave=valor`, se a organização marcada existe e está como deve
 * (uma só, um só membro, fora da equipa e das exceções da IA, Pro, marca de
 * teste, «Teste e demonstração»), se os dados são os fictícios esperados, e se
 * as exclusões se verificam NOS DADOS: nenhuma linha nos indicadores
 * comerciais, nas métricas de utilização, nos avisos do período experimental,
 * na colaboração, na partilha nem nos convites.
 *
 * Termina com `RESULTADO=OK` (código 0) ou `RESULTADO=NAO_CONFORME` (código 1),
 * com um `problema=` por cada falha. Nunca imprime nomes, emails nem palavra-passe.
 */
class VerifyInternalDemoAccount extends Command
{
    protected $signature = 'lapis:demo-account:verify';

    protected $description = 'Confere, só a ler, a conta de demonstração interna e as exclusões (indicadores, métricas, comunicações, isolamento)';

    /** @var list<string> */
    private array $problems = [];

    public function handle(
        CurrentOrganization $currentOrganization,
        CommercialListing $listing,
        CommercialMetrics $metrics,
        EffectiveSubscriptions $effective,
        AiExemptAccounts $exempt,
    ): int {
        $marked = Organization::query()->where('is_internal_demo', true)->orderBy('id')->get();
        $this->out('organizacoes_marcadas', $marked->count());

        if ($marked->count() !== 1) {
            $this->problems[] = $marked->isEmpty() ? 'não existe organização marcada' : 'há mais do que uma organização marcada';

            return $this->finish();
        }

        /** @var Organization $organization */
        $organization = $marked->first();
        $owner = $organization->owner;
        $memberIds = DB::table('organization_memberships')->where('organization_id', $organization->getKey())->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();

        $this->out('organizacao_id', (int) $organization->getKey());
        $this->out('organizacao_ulid', (string) $organization->ulid);
        $this->out('conta_id', $owner === null ? '-' : (int) $owner->getKey());

        // A conta e a organização.
        $this->check('membros', count($memberIds), 1);
        $this->check('conta_membro_de_outras', $owner === null ? 0 : DB::table('organization_memberships')->where('user_id', $owner->getKey())->where('organization_id', '!=', $organization->getKey())->count(), 0);
        $this->check('conta_equipa', (int) ($owner !== null && ($owner->isPlatformAdmin() || $owner->is_support_technician)), 0);
        $this->check('conta_excecionada_ia', (int) $exempt->includes($owner), 0);
        $this->check('conta_email_reservado', (int) ($owner !== null && str_ends_with(mb_strtolower((string) $owner->email), '.invalid')), 1);
        $this->check('marca_teste', (int) $organization->is_test_account, 1);
        $this->check('classificacao_utilizacao_teste', (int) ($organization->usage_classification === UsageClassification::Test->value), 1);
        $inForce = $effective->inForce([$organization->getKey()])->get($organization->getKey());
        $this->check('plano_pro_em_vigor', (int) ($inForce instanceof OrganizationSubscription && $inForce->plan?->key === 'pro'), 1);

        // Os dados fictícios.
        $currentOrganization->runFor($organization, function (): void {
            $class = SchoolClass::query()->with('academicYear')->where('label', ProvisionInternalDemoAccount::CLASS_LABEL)->latest('id')->first();
            $this->check('turma_existe', (int) ($class !== null), 1);

            if ($class === null) {
                return;
            }

            $this->out('turma_ulid', (string) $class->ulid);
            $this->check('turma_apoio', (int) $class->is_support_class, 0);
            $this->check('turma_superior', (int) ($class->academicYear?->isHigherEducation() ?? false), 0);
            $this->out('alunos', $class->enrollments()->count());
            // Todos os alunos da ORGANIZAÇÃO, e não só os da turma: nenhum nome que não seja fictício.
            $names = StudentIdentity::query()->pluck('display_name')->all();
            $this->out('alunos_na_organizacao', count($names));
            $fictitious = $names !== [] && collect($names)->every(fn (mixed $name): bool => preg_match('/^Fict[ií]ci[oa] \d+$/u', (string) $name) === 1);
            $this->check('alunos_todos_ficticios', (int) $fictitious, 1);
            $this->out('elementos_de_avaliacao', $class->instruments()->count());
            $enrollment = $class->enrollments()->orderBy('class_number')->first();
            $this->out('aluno_ulid', $enrollment === null ? '-' : (string) $enrollment->ulid);
            $report = Report::query()->where('class_id', $class->getKey())->get()->first(fn (Report $report): bool => $report->isDraft());
            $this->check('relatorio_rascunho', (int) ($report !== null), 1);
            $this->out('relatorio_ulid', $report === null ? '-' : (string) $report->ulid);
        });

        // Indicadores comerciais.
        $this->check('comercial_na_listagem_e_csv', $listing->query(new CommercialFilters)->where('organization_id', $organization->getKey())->count(), 0);
        $realOrganizations = Organization::query()->where('is_internal_demo', false)->whereNull('sandbox_of_user_id')->count();
        $this->check('comercial_total_sem_demo', (int) ($metrics->accounts()['total'] === $realOrganizations), 1);
        $this->check('comercial_lugar_fundador', DB::table('founder_seats')->where('organization_id', $organization->getKey())->count(), 0);
        $this->check('comercial_pagamentos', DB::table('subscription_payments')->where('organization_id', $organization->getKey())->count(), 0);
        $this->check('trial_excluida_dos_avisos', (int) TrialNotices::isTestOrInternal($organization), 1);
        $this->check('trial_avisos_registados', DB::table('trial_reminders')->where('organization_id', $organization->getKey())->count(), 0);

        // Métricas de utilização.
        $this->check('utilizacao_eventos', DB::table('usage_events')->where('organization_id', $organization->getKey())->count(), 0);
        $this->check('utilizacao_agregados', DB::table('usage_daily_rollups')->where('organization_id', $organization->getKey())->count(), 0);
        $this->check('utilizacao_estados', DB::table('usage_user_states')->whereIn('user_id', $memberIds)->count(), 0);

        // Comunicações e isolamento.
        $this->check('convites_colaboracao', DB::table('collaboration_invitations')->where(fn ($query) => $query->whereIn('inviter_id', $memberIds)->orWhereIn('invitee_id', $memberIds))->count(), 0);
        $this->check('relacoes_colaboracao', DB::table('collaboration_relationships')->where(fn ($query) => $query->whereIn('user_one_id', $memberIds)->orWhereIn('user_two_id', $memberIds))->count(), 0);
        $this->check('partilhas_entre_contas', DB::table('cross_account_shares')->where(fn ($query) => $query->whereIn('sender_id', $memberIds)->orWhereIn('recipient_id', $memberIds)->orWhere('source_organization_id', $organization->getKey()))->count(), 0);
        $emails = User::query()->whereIn('id', $memberIds)->pluck('email')->map(fn (mixed $email): string => mb_strtolower((string) $email))->all();
        $this->check('convites_organizacao', DB::table('organization_invitations')->where(fn ($query) => $query->where('organization_id', $organization->getKey())->orWhereIn(DB::raw('LOWER(email)'), $emails))->count(), 0);
        $this->check('pesquisa_de_colegas_encontra', (int) DB::table('personal_collaboration_settings')->whereIn('user_id', $memberIds)->where('findable_by_name', true)->exists(), 0);
        $this->check('regra_isolamento_ativa', (int) ($owner !== null && InternalDemo::involvesUser($owner)), 1);

        return $this->finish();
    }

    private function out(string $key, int|string $value): void
    {
        $this->line($key.'='.$value);
    }

    private function check(string $key, int $value, int $expected): void
    {
        $this->out($key, $value);

        if ($value !== $expected) {
            $this->problems[] = $key.' é '.$value.' (esperado '.$expected.')';
        }
    }

    private function finish(): int
    {
        foreach ($this->problems as $problem) {
            $this->line('problema='.$problem);
        }

        $this->line($this->problems === [] ? 'RESULTADO=OK' : 'RESULTADO=NAO_CONFORME');

        return $this->problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
