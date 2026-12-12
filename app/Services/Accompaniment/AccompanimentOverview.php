<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Organization;
use App\Models\SupportHandover;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use App\Models\User;
use App\Services\Dashboard\UpcomingEvents;
use App\Services\Timetable\SupportDiaryPresenter;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * A «Visão geral» da área Acompanhamento (E13, incremento E; EE02, EE18; D10): o
 * dia, as pendências e os prazos de QUEM ACOMPANHA, lidos da base de dados no
 * pedido — nenhum contador guardado, nenhuma pontuação, nenhuma comparação entre
 * alunos, professores ou turmas, e nada que premeie a quantidade.
 *
 * SÓ O QUE É DO PRÓPRIO. Os alunos chegam por acompanhamento VIGENTE do utilizador
 * (`Accompaniment::current`), e os apoios são os que ele próprio criou. Terminar
 * um acompanhamento retira o aluno de todas as secções no pedido seguinte. O que
 * se lê de cada aluno é a identificação que cada utilizador escolheu e, das
 * medidas, a designação e as datas (AccompaniedMeasures) — nunca o conteúdo
 * escrito por outros profissionais.
 *
 * REUTILIZA, não copia: a agenda dos apoios (`SupportAgenda`, partilhada com o
 * Painel), a linha do diário (`SupportDiaryPresenter`, a mesma do Diário), os
 * estados do dia (`ItemState`), os acontecimentos pessoais do calendário
 * (`UpcomingEvents`) e a regra de medidas a rever (`Intervention::needingReview`).
 *
 * CONSTANTE EM CONSULTAS: cada secção é lida de uma vez para todos os alunos; o
 * número de alunos acompanhados não muda o número de consultas.
 *
 * A QUEM SE MOSTRA O QUÊ: quem não acompanha ninguém nem tem apoios não vê
 * conteúdo; o responsável de uma instituição que não acompanha ninguém vê só o
 * que gere (as atribuições), nunca o conteúdo delas.
 */
final class AccompanimentOverview
{
    /** Quantos dias à frente se avisa de um acompanhamento que termina. */
    public const ENDING_DAYS = 30;

    public function __construct(
        private readonly SupportAgenda $agenda,
        private readonly SupportDiaryPresenter $diary,
        private readonly AccompaniedMeasures $measures,
        private readonly UpcomingEvents $events,
        private readonly Entitlements $entitlements,
        private readonly StudentGoalReader $goals,
        private readonly CollaborationRequestAccess $requests,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Organization $organization, CarbonImmutable $now): array
    {
        $today = $now->startOfDay();

        $accompaniments = Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->with('student.identity')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();

        $hasSupports = $this->agenda->hasSupports($user);

        $management = $this->management($user, $organization, $today);
        $hasWork = $accompaniments->isNotEmpty() || $hasSupports;

        $base = [
            'hasWork' => $hasWork,
            'todayDate' => $today->toDateString(),
            'management' => $management,
            'accompanied' => [],
            'todaySupports' => [],
            'pendingSupports' => [],
            'upcomingSupports' => [],
            'measuresToReview' => [],
            'goalsToReview' => [],
            'deadlines' => ['ending' => [], 'withoutSupport' => [], 'toSchedule' => [], 'events' => [], 'goals' => []],
            // Prazos dos pedidos de colaboração (§10.23): SÓ CONTAGENS — nunca alunos nem texto.
            // Fora de `hasWork`: quem pede a partir de uma turma pode não acompanhar ninguém.
            'requestDeadlines' => $this->requestDeadlines($user, $today),
        ];

        if (! $hasWork) {
            return $base;
        }

        $agenda = $this->agenda->for($user, $now);

        // Uma só leitura enriquecida de todas as linhas (os participantes, as
        // medidas ligadas): as três listas partem dela.
        $enriched = $this->diary->enrich($user, [...$agenda['today'], ...$agenda['pending'], ...$agenda['upcoming']]);
        $byKey = [];

        foreach ($enriched as $row) {
            $byKey[(string) $row['key']] = $row;
        }

        $pick = fn (array $rows): array => array_values(array_map(fn (array $row): array => $byKey[(string) $row['key']], $rows));

        $studentIds = array_values(array_unique(array_map(fn ($id): int => (int) $id, $accompaniments->pluck('student_id')->all())));
        $toSchedule = $this->toSchedule($user);

        return [
            ...$base,
            'accompanied' => $this->accompanied($accompaniments),
            'todaySupports' => $pick($agenda['today']),
            'pendingSupports' => $pick($agenda['pending']),
            'upcomingSupports' => $pick($agenda['upcoming']),
            'measuresToReview' => $this->measuresToReview($accompaniments, $studentIds, $user, $now),
            // Objetivos «Por rever» de acompanhamentos terminados (§10.19): só o número, por aluno.
            'goalsToReview' => $this->goals->toReviewByStudent($accompaniments->pluck('student')->unique('id')->values(), $today),
            'deadlines' => [
                'ending' => $this->ending($accompaniments, $today),
                // Um aluno com um apoio por agendar (reatribuição, §10.19) aparece uma vez, como tal.
                'withoutSupport' => array_values(array_filter(
                    $this->withoutSupport($accompaniments, $studentIds, $user, $today),
                    fn (array $row): bool => ! in_array($row['student_ulid'], array_column($toSchedule, 'student_ulid'), true),
                )),
                'toSchedule' => $toSchedule,
                'events' => $this->personalEvents($user, $today),
                // Objetivos «em curso» com o prazo nos próximos 30 dias ou já passado (EE10).
                'goals' => $this->goals->deadlines($studentIds, $today),
            ],
        ];
    }

    /**
     * Os prazos dos pedidos de colaboração como pendência derivada: quantos COMPROMISSOS do
     * utilizador têm o prazo a chegar (7 dias) ou ultrapassado, e quantos pedidos SEUS, ainda
     * abertos, têm o prazo ultrapassado. Nula quando não há nenhum. Nada se guarda nem se envia.
     *
     * @return array{commitments: int, overdue_sent: int, commitments_href: string, sent_href: string}|null
     */
    private function requestDeadlines(User $user, CarbonImmutable $today): ?array
    {
        $counts = $this->requests->deadlineCounts($user, $today);

        if ($counts['commitments'] === 0 && $counts['overdue_sent'] === 0) {
            return null;
        }

        return [
            ...$counts,
            'commitments_href' => route('accompaniment.requests.index'),
            'sent_href' => route('accompaniment.requests.index', ['separador' => 'enviados']),
        ];
    }

    /**
     * Os acompanhamentos vigentes, pela identificação (a ordem nunca é de volume).
     *
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @return list<array<string, mixed>>
     */
    private function accompanied(Collection $accompaniments): array
    {
        return array_values($accompaniments
            ->map(fn (Accompaniment $accompaniment): array => [
                'ulid' => $accompaniment->ulid,
                'student_ulid' => $accompaniment->student->ulid,
                'identification' => $accompaniment->student->identificationLabel(),
                'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
                'href' => route('accompaniment.students.show', $accompaniment->student->ulid),
            ])
            ->sortBy(fn (array $row): string => mb_strtolower((string) $row['identification']))
            ->all());
    }

    /**
     * Medidas a rever dos alunos acompanhados. Só se rever onde a medida vive: se
     * quem lê leciona a turma e pode abrir as medidas, a linha leva às «Estratégias
     * e Medidas» dessa turma; senão é informação, sem ação (a rever pela turma).
     *
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @param  list<int>  $studentIds
     * @return list<array<string, mixed>>
     */
    private function measuresToReview(Collection $accompaniments, array $studentIds, User $user, CarbonImmutable $now): array
    {
        $byStudent = $this->measures->needingReviewForStudents($studentIds, $user, $now);

        if ($byStudent === []) {
            return [];
        }

        $mayOpen = $this->entitlements->canRead('interventions');
        $students = $accompaniments->keyBy(fn (Accompaniment $accompaniment): int => (int) $accompaniment->student_id);
        $rows = [];

        foreach ($byStudent as $studentId => $measures) {
            /** @var Accompaniment|null $accompaniment */
            $accompaniment = $students->get($studentId);

            if ($accompaniment === null) {
                continue;
            }

            foreach ($measures as $measure) {
                $parts = array_map(fn (array $designation): string => (string) $designation['label'], (array) $measure['measures']);

                if ($measure['adaptation'] !== null) {
                    $parts[] = (string) $measure['adaptation'];
                }

                $reviewDue = $measure['review_on'] !== null && $measure['review_on'] <= $now->toDateString();
                // Uma medida ancorada no aluno (incremento F) revê-se na página das medidas do
                // aluno no acompanhamento, onde quem acompanha a escreve.
                $manageHref = $measure['manage_href'] ?? null;
                $actionable = $manageHref !== null || ($measure['teaches'] === true && $mayOpen);
                $rows[] = [
                    'ulid' => $measure['ulid'].'-'.$accompaniment->student->ulid,
                    'student_ulid' => $accompaniment->student->ulid,
                    'identification' => $accompaniment->student->identificationLabel(),
                    'designation' => $parts === [] ? (string) __('Medida') : implode(' · ', $parts),
                    'class_label' => $measure['class_label'] ?? (string) __('Acompanhamento'),
                    // A data que pede a revisão: a que o professor marcou, se já chegou; senão o fim da vigência.
                    'due_on' => $reviewDue ? $measure['review_on'] : $measure['expected_end_on'],
                    'reason' => $reviewDue ? 'review_due' : 'validity_ended',
                    'actionable' => $actionable,
                    'href' => $manageHref ?? ($actionable
                        ? route('interventions.show', ['class' => $measure['class_ulid'], 'needs_review' => 1])
                        : null),
                ];
            }
        }

        usort($rows, fn (array $a, array $b): int => [(string) $a['due_on'], $a['identification'], $a['designation']] <=> [(string) $b['due_on'], $b['identification'], $b['designation']]);

        return $rows;
    }

    /**
     * Os acompanhamentos que terminam nos próximos 30 dias.
     *
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @return list<array<string, mixed>>
     */
    private function ending(Collection $accompaniments, CarbonImmutable $today): array
    {
        $limit = $today->addDays(self::ENDING_DAYS)->toDateString();

        return array_values($accompaniments
            ->filter(fn (Accompaniment $accompaniment): bool => $accompaniment->ends_on !== null && $accompaniment->ends_on->toDateString() <= $limit)
            ->sortBy(fn (Accompaniment $accompaniment): string => $accompaniment->ends_on?->toDateString().'|'.mb_strtolower($accompaniment->student->identificationLabel()))
            ->map(fn (Accompaniment $accompaniment): array => [
                'ulid' => $accompaniment->ulid,
                'student_ulid' => $accompaniment->student->ulid,
                'identification' => $accompaniment->student->identificationLabel(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
                'days_left' => (int) $today->diffInDays(CarbonImmutable::parse((string) $accompaniment->ends_on?->toDateString()), false),
                'href' => route('accompaniment.students.show', $accompaniment->student->ulid),
            ])
            ->all());
    }

    /**
     * Os acompanhamentos em que ALGUMA das responsabilidades IMPLICA sessões de apoio
     * (`Accompaniment::involvesSupportSessions`, sobre
     * `AccompanimentResponsibility::involvesSupportSessions`: apoio direto e
     * coadjuvação em sala) e cujo aluno não está em nenhum apoio marcado do
     * próprio (a decorrer ou por começar). A tutoria, a direção de turma, a
     * coordenação do plano e a consulta não ganham um «aviso» por não terem
     * horário.
     *
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @param  list<int>  $studentIds
     * @return list<array<string, mixed>>
     */
    private function withoutSupport(Collection $accompaniments, array $studentIds, User $user, CarbonImmutable $today): array
    {
        $day = $today->toDateString();

        $scheduled = TimetableActivityParticipant::query()
            ->whereIn('student_id', $studentIds)
            ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->whereHas('activity', fn (Builder $activities) => $activities
                ->where('user_id', $user->getKey())
                ->where('kind', TimetableActivityKind::StudentSupport->value)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day)))
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values($accompaniments
            ->filter(fn (Accompaniment $accompaniment): bool => $accompaniment->involvesSupportSessions()
                && ! in_array((int) $accompaniment->student_id, $scheduled, true))
            ->map(fn (Accompaniment $accompaniment): array => [
                'ulid' => $accompaniment->ulid,
                'student_ulid' => $accompaniment->student->ulid,
                'identification' => $accompaniment->student->identificationLabel(),
                'href' => route('accompaniment.supports.index'),
            ])
            ->sortBy(fn (array $row): string => mb_strtolower((string) $row['identification']))
            ->all());
    }

    /**
     * APOIOS POR AGENDAR (§10.19): os alunos que passaram para o utilizador numa reatribuição e
     * ainda não estão num apoio dele (SupportHandover::scopePendingFor). Uma linha por aluno.
     *
     * @return list<array{ulid: string, student_ulid: string, identification: string, modality_label: string|null, since: string, href: string}>
     */
    private function toSchedule(User $user): array
    {
        return array_values(SupportHandover::query()
            ->pendingFor($user)
            ->with('student.identity')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->unique('student_id')
            ->map(fn (SupportHandover $handover): array => [
                'ulid' => $handover->ulid,
                'student_ulid' => $handover->student->ulid,
                'identification' => $handover->student->identificationLabel(),
                'modality_label' => $handover->modality?->label(),
                'since' => $handover->starts_on->toDateString(),
                'href' => route('accompaniment.supports.index'),
            ])
            ->sortBy(fn (array $row): string => mb_strtolower($row['identification']))
            ->all());
    }

    /**
     * Os acontecimentos PESSOAIS do calendário do próprio nos próximos dias: o que
     * já existe na aplicação, e só o do utilizador (o privado continua privado).
     *
     * @return list<array<string, mixed>>
     */
    private function personalEvents(User $user, CarbonImmutable $today): array
    {
        if (! $this->entitlements->canRead('calendar')) {
            return [];
        }

        return $this->events->personalFor($user, $today, $today, $today->addDays(SupportAgenda::UPCOMING_DAYS));
    }

    /**
     * O que o responsável de uma instituição gere — SÓ números e a ligação, nunca
     * o conteúdo das atribuições. `null` para quem não gere atribuições.
     *
     * @return array{current: int, ending_soon: int, href: string}|null
     */
    private function management(User $user, Organization $organization, CarbonImmutable $today): ?array
    {
        if (! Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $organization])) {
            return null;
        }

        $limit = $today->addDays(self::ENDING_DAYS)->toDateString();

        return [
            'current' => Accompaniment::query()->current()->count(),
            'ending_soon' => Accompaniment::query()->current()
                ->whereNotNull('ends_on')
                ->whereDate('ends_on', '<=', $limit)
                ->count(),
            'href' => route('accompaniment.organization'),
        ];
    }
}
