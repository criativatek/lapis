<?php

namespace App\Http\Controllers;

use App\Actions\Timetable\CopyTimetableActivity;
use App\Actions\Timetable\MoveTimetableActivity;
use App\Actions\Timetable\ReconcileActivitySessions;
use App\Actions\Timetable\RemoveTimetableActivity;
use App\Actions\Timetable\SyncActivityParticipants;
use App\Models\Accompaniment;
use App\Models\SessionNotHeldReason;
use App\Models\SupportHandover;
use App\Models\SupportModality;
use App\Models\User;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Accompaniment\OwnSupportSchedule;
use App\Services\Timetable\DefaultValidity;
use App\Services\Timetable\SupportScheduleOverlap;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Horários e apoios» (E13, incremento D; EE08): os apoios do
 * próprio utilizador — as suas «outras atividades» do tipo apoio a alunos, com
 * modalidade, local e participantes.
 *
 * NÃO HÁ HORÁRIO PARALELO. É a mesma tabela, a mesma validação e as mesmas
 * ações do Horário (herdadas de TimetableActivityController); só muda o módulo
 * que protege as rotas — `accompaniment` em vez de `lessons` — para que uma
 * organização que tem a área do acompanhamento e não tem as aulas também possa
 * ter os seus apoios. Quando tem as duas, são as mesmas linhas, vistas nos
 * dois sítios, uma só vez cada.
 *
 * Quem pode ser participante decide-se em SyncActivityParticipants (um aluno de
 * uma turma que o autor leciona sem ser como observador, ou que acompanha hoje);
 * as rotas com `{timetableActivity}` respondem 404 a quem não é o dono.
 */
class AccompanimentSupportController extends TimetableActivityController
{
    public function __construct(
        ReconcileActivitySessions $reconcile,
        RemoveTimetableActivity $remove,
        SyncActivityParticipants $participants,
        SupportScheduleOverlap $overlap,
        MoveTimetableActivity $mover,
        CopyTimetableActivity $copier,
        protected CurrentOrganization $currentOrganization,
        protected OwnSupportSchedule $schedule,
        protected DefaultValidity $defaultValidity,
    ) {
        parent::__construct($reconcile, $remove, $participants, $overlap, $mover, $copier);
    }

    /**
     * @return list<string>
     */
    public static function middleware(): array
    {
        return ['module:accompaniment'];
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $validated = $request->validate(['week' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        $timezone = $this->currentOrganization->get()->timezone;
        $today = $this->currentOrganization->get()->today();
        $weekStart = isset($validated['week']) ? CarbonImmutable::parse($validated['week'], $timezone)->startOfWeek() : $today->startOfWeek();
        $weekEnd = $weekStart->endOfWeek();

        // A ocorrência da semana de cada bloco, numa só consulta e sem criar sessões: clicar num apoio
        // ou numa atividade abre o registo dessa data (o mesmo do Horário do Professor).
        $occurrences = $this->schedule->occurrences($user, $weekStart);
        $hasSupportOccurrence = collect($occurrences)->contains(fn (array $item): bool => ($item['is_support'] ?? false) === true);

        return Inertia::render('accompaniment/Supports', [
            'activities' => $this->schedule->supports($user, $weekStart, null, $occurrences),
            // O resto do horário do próprio (aulas e outras atividades), para a grelha mostrar o que
            // está mesmo livre e o diálogo avisar antes de guardar (0.267.0). Só se consulta aqui.
            'commitments' => $this->schedule->commitments($user, $weekStart, $timezone, $occurrences),
            'modalities' => SupportModality::options(),
            'classes' => $this->schedule->classes($user),
            'candidates' => $this->schedule->candidates($user),
            // APOIOS POR AGENDAR (§10.19): alunos que passaram para o utilizador numa reatribuição,
            // à espera de um apoio no seu horário. Só a identificação, a modalidade e a data.
            'toSchedule' => $this->toSchedule($user, $today),
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekEnd->toDateString(),
                'is_current' => $weekStart->equalTo($today->startOfWeek()),
            ],
            'today' => $today->toDateString(),
            // Sem ano letivo (quem só acompanha alunos, sem turmas), o apoio novo vale desde HOJE: sem
            // isto, nascia «sem limite» e o Diário pedia logo sessões das semanas anteriores à adesão.
            'defaultValidity' => $this->defaultValidity->forRequest($request) ?? $this->defaultValidity->fromToday(),
            'area' => ['organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()])],
            // Só quando a semana tem um apoio com participantes (como no Horário do Professor).
            ...($hasSupportOccurrence ? [
                'supportReasons' => SessionNotHeldReason::options(),
                'supportDiaryTags' => app(DiaryTagLibrary::class)->forPicker($user),
            ] : []),
        ]);
    }

    /**
     * @return list<array{ulid: string, student: array{ulid: string, identification: string}, modality: string|null, modality_label: string|null, since: string, starts_on: string}>
     */
    private function toSchedule(User $user, CarbonImmutable $today): array
    {
        return array_values(SupportHandover::query()
            ->pendingFor($user)
            ->with('student.identity')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (SupportHandover $handover): array => [
                'ulid' => $handover->ulid,
                'student' => ['ulid' => $handover->student->ulid, 'identification' => $handover->student->identificationLabel()],
                'modality' => $handover->modality?->value,
                'modality_label' => $handover->modality?->label(),
                'since' => $handover->starts_on->toDateString(),
                // A entrada no apoio novo: hoje — nunca antes da passagem.
                'starts_on' => max($today->toDateString(), $handover->starts_on->toDateString()),
            ])
            ->all());
    }
}
