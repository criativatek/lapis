<?php

namespace App\Http\Controllers;

use App\Actions\Timetable\SaveActivitySession;
use App\Models\Accompaniment;
use App\Models\SessionNotHeldReason;
use App\Models\SessionPresence;
use App\Models\Student;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\TimetableActivitySessionStatus;
use App\Models\User;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Audit\AuditLog;
use App\Services\Timetable\ActivitySessionHistory;
use App\Services\Timetable\ActivitySessionPresenter;
use App\Services\Timetable\ActivitySessionWeek;
use App\Services\Timetable\SupportDiaryPresenter;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Diário» (E13, incremento D; EE09): as sessões de apoio do
 * próprio utilizador para registar — as de hoje, as por registar e as da semana
 * — e o histórico com filtros.
 *
 * O DIÁRIO NASCE DO HORÁRIO. Não há formulário para «criar uma entrada»: a
 * sessão prevista é a ocorrência do apoio, e guardá-la (a ação «Realizada —
 * todos presentes» é um único pedido, sem nenhum campo) é o que a cria — o
 * mesmo `SaveActivitySession` e a mesma idempotência de «Outras atividades»,
 * herdados de ActivitySessionController. Só muda o módulo que protege as rotas.
 *
 * É do autor, e só dele: a política responde 404 a toda a gente, o responsável
 * da organização e os colegas que acompanham o mesmo aluno incluídos. O que os
 * outros leem é a fatia do aluno (SupportStudentSlice), noutro sítio.
 */
class AccompanimentDiaryController extends ActivitySessionController
{
    /** No Diário da área, o ficheiro chama-se pelo que é: o diário dos apoios. */
    protected function exportStem(): string
    {
        return 'diario-dos-apoios';
    }

    /** Quantos dias para trás se procuram sessões por registar. */
    private const PENDING_DAYS = 14;

    public function __construct(
        CurrentOrganization $currentOrganization,
        SaveActivitySession $save,
        ActivitySessionHistory $history,
        ActivitySessionPresenter $presenter,
        AuditLog $audit,
        protected ActivitySessionWeek $week,
        protected SupportDiaryPresenter $diary,
    ) {
        parent::__construct($currentOrganization, $save, $history, $presenter, $audit);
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
        [$activity, $from, $to] = $this->filters($request);
        ['student' => $student, 'status' => $status] = $this->supportFilters($request);

        $timezone = $this->currentOrganization->get()->timezone;
        $today = $this->currentOrganization->get()->today();
        $weekStart = isset($validated['week']) ? CarbonImmutable::parse($validated['week'], $timezone)->startOfWeek() : $today->startOfWeek();
        $weekEnd = $weekStart->endOfWeek();

        // Uma só leitura do intervalo que interessa (de há duas semanas ao fim da
        // semana mostrada) e três vistas dela: hoje, por registar, e a semana.
        $horizonStart = $today->subDays(self::PENDING_DAYS)->lessThan($weekStart) ? $today->subDays(self::PENDING_DAYS) : $weekStart;
        $horizonEnd = $weekEnd->greaterThan($today) ? $weekEnd : $today;

        $rows = collect($this->week->between($user, $horizonStart, $horizonEnd))
            ->filter(fn (array $row): bool => $row['kind'] === TimetableActivityKind::StudentSupport->value)
            ->values()
            ->all();

        $todayKey = $today->toDateString();

        $selected = array_values(array_filter($rows, fn (array $row): bool => $row['occurs_on'] === $todayKey
            || ($row['occurs_on'] < $todayKey && $row['status'] === TimetableActivitySessionStatus::Planned->value && $row['registrable'])
            || ($row['occurs_on'] >= $weekStart->toDateString() && $row['occurs_on'] <= $weekEnd->toDateString())));

        $enriched = collect($this->diary->enrich($user, $selected))->keyBy('key');

        $pick = fn (callable $test): array => $enriched->filter(fn (array $row): bool => $test($row))->values()->all();

        $page = $this->history
            ->query($user, $activity, $from, $to, $student, $status, supportsOnly: true)
            ->paginate(40)
            ->withQueryString();

        $history = $this->diary->enrich($user, array_values(array_map(
            fn (TimetableActivitySession $session): array => $this->presenter->session($session),
            $page->items(),
        )));

        return Inertia::render('accompaniment/Diary', [
            'today' => $pick(fn (array $row): bool => $row['occurs_on'] === $todayKey),
            'pending' => $pick(fn (array $row): bool => $row['occurs_on'] < $todayKey && $row['status'] === TimetableActivitySessionStatus::Planned->value && $row['registrable']),
            'weekItems' => $pick(fn (array $row): bool => $row['occurs_on'] >= $weekStart->toDateString() && $row['occurs_on'] <= $weekEnd->toDateString()),
            'history' => $history,
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'previous_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
            ],
            'filters' => ['student' => $student, 'status' => $status, 'from' => $from, 'to' => $to],
            'studentOptions' => $this->studentOptions($user),
            'statusOptions' => array_map(
                fn (TimetableActivitySessionStatus $case): array => ['value' => $case->value, 'label' => $case->label()],
                TimetableActivitySessionStatus::cases(),
            ),
            'reasons' => SessionNotHeldReason::options(),
            // As etiquetas do diário de quem regista (decisão 4): favoritas e recentes primeiro.
            'diaryTags' => app(DiaryTagLibrary::class)->forPicker($user),
            'presences' => array_map(
                fn (SessionPresence $case): array => ['value' => $case->value, 'label' => $case->label()],
                SessionPresence::cases(),
            ),
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekEnd->toDateString(),
                'is_current' => $weekStart->equalTo($today->startOfWeek()),
            ],
            'todayDate' => $todayKey,
            // `from`/`to` vazios vão no pedido de propósito (todo o período).
            'exportUrl' => '/acompanhamento/diario/exportar?'.http_build_query(array_filter(
                ['student' => $student, 'status' => $status, 'from' => $from ?? '', 'to' => $to ?? ''],
                fn (?string $value, string $key): bool => in_array($key, ['from', 'to'], true) || ($value !== null && $value !== ''),
                ARRAY_FILTER_USE_BOTH,
            )),
            'area' => ['organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()])],
        ]);
    }

    /**
     * Os alunos que o filtro do histórico oferece: os que já passaram por
     * alguma sessão do utilizador, ou estão em algum apoio seu.
     *
     * @return list<array{ulid: string, identification: string}>
     */
    private function studentOptions(User $user): array
    {
        $viaSessions = TimetableActivitySessionParticipant::query()
            ->whereHas('session', fn ($sessions) => $sessions->where('user_id', $user->getKey()))
            ->pluck('student_id');
        $viaActivities = TimetableActivityParticipant::query()
            ->whereHas('activity', fn ($activities) => $activities->where('user_id', $user->getKey()))
            ->pluck('student_id');

        $ids = $viaSessions->merge($viaActivities)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return array_values(Student::query()->whereIn('id', $ids)->with('identity')->get()
            ->sortBy(fn (Student $student): string => $student->identificationLabel())
            ->map(fn (Student $student): array => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()])
            ->all());
    }
}
