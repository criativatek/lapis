<?php

namespace App\Services\Students;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Services\EnrollmentHistory;
use App\Support\Privacy\BlindIndex;
use App\Support\Students\StudentLikeness;
use App\Support\Students\StudentReferences;
use Illuminate\Support\Facades\DB;

/**
 * DECIDE O QUE UNIR DOIS REGISTOS DE ALUNO FARIA, sem escrever nada (docs/domain-model.md §10.25).
 *
 * É a única fonte do «o que passa, o que pede atenção, o que impede»: o ecrã de revisão mostra o
 * resultado e MergeStudents recalcula-o, dentro da transação e com os alunos bloqueados, antes
 * de executar. A `signature` do plano resume o estado de que ele depende — se mudou entretanto,
 * a execução recusa.
 *
 * Todas as leituras são por `DB::table()` com ids: incluem as linhas com eliminação lógica
 * (`evidence_records`, `student_notebook_entries`, …), que continuam a ter a chave para o aluno
 * e a fazer o DELETE falhar.
 */
class PlanStudentMerge
{
    public function __construct(protected EnrollmentHistory $history) {}

    public function plan(Student $kept, Student $absorbed): StudentMergePlan
    {
        $keptIdentity = $this->identity((int) $kept->getKey());
        $absorbedIdentity = $this->identity((int) $absorbed->getKey());
        $blockers = [];
        $attention = [];
        $notes = [];

        // ---- Inscrições: a mesma turma nos dois registos ----
        [$removed, $enrollmentBlockers, $enrollmentNotes] = $this->planEnrollments((int) $kept->getKey(), (int) $absorbed->getKey());
        $blockers = [...$blockers, ...$enrollmentBlockers];
        $notes = [...$notes, ...$enrollmentNotes];

        // ---- Participantes de sessão em duplicado ----
        [$pairs, $sessionBlockers] = $this->planSessionParticipants((int) $kept->getKey(), (int) $absorbed->getKey());
        $blockers = [...$blockers, ...$sessionBlockers];

        if ($pairs !== []) {
            $notes[] = __('Em :count sessões de apoio os dois registos eram participantes: fica uma linha por sessão, a que tem mais informação, e o texto das observações junta-se.', ['count' => count($pairs)]);
        }

        // ---- Acompanhamentos do mesmo profissional ao mesmo tempo ----
        if ($this->overlappingAccompaniments((int) $kept->getKey(), (int) $absorbed->getKey())) {
            $notes[] = __('Os dois têm um acompanhamento do mesmo profissional ao mesmo tempo: ficam os dois, cada um com a sua história.');
        }

        if ($this->sharedSupportActivity((int) $kept->getKey(), (int) $absorbed->getKey())) {
            $attention[] = __('O aluno fica inscrito duas vezes no mesmo apoio do horário: confirme depois qual das duas vigências se mantém.');
        }

        // ---- Perfil pedagógico ----
        $keptProfile = DB::table('student_pedagogical_profiles')->where('student_id', $kept->getKey())->value('id');
        $absorbedProfile = DB::table('student_pedagogical_profiles')->where('student_id', $absorbed->getKey())->value('id');
        $profile = $absorbedProfile === null ? 'none' : ($keptProfile === null ? 'move' : 'merge');

        if ($profile === 'merge') {
            $attention[] = __('Os dois têm perfil pedagógico: os textos juntam-se, sem apagar nenhum, e as atividades ficam todas.');
        }

        // ---- Identificação ----
        $identity = $this->planIdentity($keptIdentity, $absorbedIdentity);

        if ($identity['process_number'] === 'conflict') {
            $attention[] = __('Os números de processo são diferentes: escolha qual fica. O outro fica guardado, cifrado, no registo da união.');
        }

        if ($identity['birth_date'] === 'conflict') {
            $attention[] = __('As datas de nascimento são diferentes: escolha qual fica. A outra fica guardada, cifrada, no registo da união.');
        }

        if ($identity['photo'] === 'both') {
            $attention[] = __('Os dois têm fotografia: escolha qual fica. A outra é apagada do armazenamento só depois de a união terminar.');
        }

        if ($keptIdentity !== null && $absorbedIdentity !== null && StudentLikeness::ofIdentities($keptIdentity, $absorbedIdentity) === null) {
            $attention[] = __('Pelos dados de identificação, estes dois registos podem não ser a mesma pessoa. Confirme antes de unir.');
        }

        if ($this->markedAsDifferent((int) $kept->getKey(), (int) $absorbed->getKey())) {
            $attention[] = __('Tinha marcado estes dois registos como alunos diferentes. Ao unir, essa marca deixa de existir.');
        }

        $keptCard = $this->card($kept, $keptIdentity);
        $absorbedCard = $this->card($absorbed, $absorbedIdentity);

        $moved = $this->movedCounts((int) $absorbed->getKey(), $removed, $pairs);

        $suggestedName = $this->suggestedName($keptIdentity, $absorbedIdentity);

        $signature = hash('sha256', json_encode([
            (int) $kept->getKey(), (int) $absorbed->getKey(),
            $this->stateFingerprint((int) $kept->getKey()), $this->stateFingerprint((int) $absorbed->getKey()),
            $removed, $pairs, $blockers, $profile,
            $this->identityFingerprint($keptIdentity), $this->identityFingerprint($absorbedIdentity),
        ], JSON_THROW_ON_ERROR));

        return new StudentMergePlan(
            keptId: (int) $kept->getKey(),
            absorbedId: (int) $absorbed->getKey(),
            kept: $keptCard,
            absorbed: $absorbedCard,
            identity: $identity,
            blockers: array_values(array_unique($blockers)),
            attention: $attention,
            notes: $notes,
            removedEnrollmentIds: $removed,
            sessionPairs: $pairs,
            moved: $moved,
            profile: $profile,
            suggestedName: $suggestedName,
            signature: $signature,
        );
    }

    /**
     * @return array<string, int>
     */
    public function counts(int $studentId): array
    {
        $enrollmentIds = DB::table('enrollments')->where('student_id', $studentId)->pluck('id')->all();

        $ofEnrollments = fn (string $table): int => $enrollmentIds === []
            ? 0
            : DB::table($table)->whereIn('enrollment_id', $enrollmentIds)->count();

        $measureIds = DB::table('interventions')->where('student_id', $studentId)->pluck('id')
            ->merge($enrollmentIds === [] ? [] : DB::table('intervention_enrollment')->whereIn('enrollment_id', $enrollmentIds)->pluck('intervention_id'))
            ->unique()->count();

        return [
            'classes' => DB::table('enrollments')->where('student_id', $studentId)->distinct()->count('class_id'),
            'accompaniments' => DB::table('accompaniments')->where('student_id', $studentId)->count(),
            'measures' => $measureIds,
            'goals' => DB::table('student_goals')->where('student_id', $studentId)->count(),
            'supports' => DB::table('timetable_activity_participants')->where('student_id', $studentId)->count(),
            'sessions' => DB::table('timetable_activity_session_participants')->where('student_id', $studentId)->count(),
            'records' => $ofEnrollments('evidence_records') + DB::table('student_notebook_entries')->where('student_id', $studentId)->count(),
            'assessments' => $ofEnrollments('student_item_scores') + $ofEnrollments('classifications'),
            'reports' => DB::table('reports')->where(fn ($query) => $query
                ->where('student_id', $studentId)
                ->when($enrollmentIds !== [], fn ($inner) => $inner->orWhereIn('enrollment_id', $enrollmentIds)))->count(),
            'attendance' => DB::table('lesson_attendances')->where('student_id', $studentId)->count(),
            'collaborations' => DB::table('collaboration_requests')->where('student_id', $studentId)->count()
                + DB::table('direct_collaboration_request_links')->where('student_id', $studentId)->count(),
            'handovers' => DB::table('support_handovers')->where('student_id', $studentId)->count(),
        ];
    }

    /**
     * @return array{list<int>, list<string>, list<string>} inscrições a remover, o que impede, o que se diz
     */
    protected function planEnrollments(int $keptId, int $absorbedId): array
    {
        $rows = DB::table('enrollments')->whereIn('student_id', [$keptId, $absorbedId])->orderBy('id')->get();
        $removed = [];
        $blockers = [];
        $notes = [];

        foreach ($rows->groupBy('class_id') as $classId => $inClass) {
            $mine = $inClass->where('student_id', $keptId)->values();
            $theirs = $inClass->where('student_id', $absorbedId)->values();

            if ($mine->isEmpty() || $theirs->isEmpty()) {
                continue;
            }

            $label = (string) (SchoolClass::query()->withoutGlobalScope('organization')->whereKey($classId)->value('label') ?? '');
            $collided = false;

            foreach ($mine as $a) {
                foreach ($theirs as $b) {
                    if (! $this->collide($a, $b)) {
                        continue;
                    }

                    $collided = true;
                    // Uma inscrição ATIVA nunca sai para ficar só uma que já terminou: o aluno
                    // deixava de estar na turma.
                    $emptyA = $this->hasNoHistory((int) $a->id) && ($a->status !== EnrollmentStatus::Active->value || $b->status === EnrollmentStatus::Active->value);
                    $emptyB = $this->hasNoHistory((int) $b->id) && ($b->status !== EnrollmentStatus::Active->value || $a->status === EnrollmentStatus::Active->value);

                    if ($emptyB) {
                        $removed[] = (int) $b->id;
                        $notes[] = $this->removalNote($label, (int) $b->id, 'absorbed');
                    } elseif ($emptyA) {
                        $removed[] = (int) $a->id;
                        $notes[] = $this->removalNote($label, (int) $a->id, 'kept');
                    } else {
                        $blockers[] = __('Na turma «:class» os dois registos têm uma inscrição que não se pode juntar (uma com :a; a outra com :b). Para não misturar a história de duas inscrições, resolva primeiro na turma qual delas se mantém.', [
                            'class' => $label,
                            'a' => $this->describeHistory((int) $a->id),
                            'b' => $this->describeHistory((int) $b->id),
                        ]);
                    }
                }
            }

            if (! $collided) {
                $notes[] = __('Na turma «:class» os dois registos têm inscrições em datas diferentes: ficam as duas, como o histórico de uma reentrada.', ['class' => $label]);
            }
        }

        $removed = array_values(array_unique($removed));
        sort($removed);

        // O que sobra de cada turma não pode voltar a colidir (várias inscrições do mesmo lado).
        // Só se pergunta quando nada impediu já: senão a mesma turma seria recusada duas vezes.
        $remaining = $rows->reject(fn (object $row): bool => in_array((int) $row->id, $removed, true))->groupBy('class_id');

        foreach ($blockers === [] ? $remaining : [] as $inClass) {
            $actives = $inClass->where('status', EnrollmentStatus::Active->value);

            if ($actives->count() > 1 || $inClass->pluck('enrolled_on')->map(fn ($date) => substr((string) $date, 0, 10))->duplicates()->isNotEmpty()) {
                $blockers[] = __('Depois de unir, uma turma ficaria com duas inscrições ativas ou com a mesma data de entrada. Resolva-o primeiro na turma.');
            }
        }

        return [$removed, $blockers, $notes];
    }

    protected function collide(object $a, object $b): bool
    {
        $a = (array) $a;
        $b = (array) $b;

        return substr((string) $a['enrolled_on'], 0, 10) === substr((string) $b['enrolled_on'], 0, 10)
            || ($a['status'] === EnrollmentStatus::Active->value && $b['status'] === EnrollmentStatus::Active->value);
    }

    protected function enrollment(int $id): Enrollment
    {
        return Enrollment::query()->withoutGlobalScope('organization')->findOrFail($id);
    }

    /** Sem nada escrito: nem o que impede de remover, nem o que só sai com confirmação. */
    protected function hasNoHistory(int $enrollmentId): bool
    {
        $enrollment = $this->enrollment($enrollmentId);

        return $this->history->blocking($enrollment) === [] && $this->history->needsConfirmation($enrollment) === [];
    }

    protected function describeHistory(int $enrollmentId): string
    {
        $enrollment = $this->enrollment($enrollmentId);
        $labels = [...$this->history->blocking($enrollment), ...$this->history->needsConfirmation($enrollment)];

        return $labels === [] ? __('sem registos') : implode(', ', $labels);
    }

    protected function removalNote(string $class, int $enrollmentId, string $side): string
    {
        $with = $this->history->accompanyingLabels($this->enrollment($enrollmentId));
        $whose = $side === 'absorbed' ? __('do registo que se absorve') : __('do registo que se mantém');
        $suffix = $with === [] ? '' : ' '.__('Sai com ela: :what.', ['what' => implode(', ', $with)]);

        return __('Na turma «:class» os dois estão inscritos ao mesmo tempo (ou na mesma data) e a inscrição :whose não tem história nenhuma: sai, e fica a outra.', ['class' => $class, 'whose' => $whose]).$suffix;
    }

    /**
     * @return array{list<array{keep: int, drop: int}>, list<string>}
     */
    protected function planSessionParticipants(int $keptId, int $absorbedId): array
    {
        $kept = DB::table('timetable_activity_session_participants')->where('student_id', $keptId)->get()->keyBy('timetable_activity_session_id');
        $absorbed = DB::table('timetable_activity_session_participants')->where('student_id', $absorbedId)->get()->keyBy('timetable_activity_session_id');
        $pairs = [];
        $blockers = [];

        foreach ($absorbed as $sessionId => $theirs) {
            $mine = $kept->get($sessionId);

            if ($mine === null) {
                continue;
            }

            if ($mine->presence !== $theirs->presence) {
                $date = DB::table('timetable_activity_sessions')->where('id', $sessionId)->value('occurs_on');
                $blockers[] = __('Na sessão de apoio de :date os dois registos têm uma presença diferente. Resolva primeiro qual é a certa.', ['date' => $date === null ? '' : substr((string) $date, 0, 10)]);

                continue;
            }

            if ($mine->appraisal !== null && $theirs->appraisal !== null && $mine->appraisal !== $theirs->appraisal) {
                $date = DB::table('timetable_activity_sessions')->where('id', $sessionId)->value('occurs_on');
                $blockers[] = __('Na sessão de apoio de :date os dois registos têm uma apreciação diferente. Resolva primeiro qual é a certa.', ['date' => $date === null ? '' : substr((string) $date, 0, 10)]);

                continue;
            }

            $pairs[] = $this->informationScore($mine) >= $this->informationScore($theirs)
                ? ['keep' => (int) $mine->id, 'drop' => (int) $theirs->id]
                : ['keep' => (int) $theirs->id, 'drop' => (int) $mine->id];
        }

        return [$pairs, $blockers];
    }

    protected function informationScore(object $participant): int
    {
        $participant = (array) $participant;

        return ($participant['observation'] !== null && $participant['observation'] !== '' ? 2 : 0)
            + ($participant['appraisal'] !== null ? 1 : 0)
            + ($participant['share_with_class_teachers'] ? 1 : 0);
    }

    protected function overlappingAccompaniments(int $keptId, int $absorbedId): bool
    {
        $mine = DB::table('accompaniments')->where('student_id', $keptId)->get(['user_id', 'starts_on', 'ends_on']);
        $theirs = DB::table('accompaniments')->where('student_id', $absorbedId)->get(['user_id', 'starts_on', 'ends_on']);

        foreach ($mine as $a) {
            foreach ($theirs as $b) {
                if ((int) $a->user_id !== (int) $b->user_id) {
                    continue;
                }

                $aEnds = $a->ends_on === null ? '9999-12-31' : substr((string) $a->ends_on, 0, 10);
                $bEnds = $b->ends_on === null ? '9999-12-31' : substr((string) $b->ends_on, 0, 10);

                if (substr((string) $a->starts_on, 0, 10) <= $bEnds && substr((string) $b->starts_on, 0, 10) <= $aEnds) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function sharedSupportActivity(int $keptId, int $absorbedId): bool
    {
        $mine = DB::table('timetable_activity_participants')->where('student_id', $keptId)->pluck('timetable_activity_id');

        return $mine->isNotEmpty()
            && DB::table('timetable_activity_participants')->where('student_id', $absorbedId)->whereIn('timetable_activity_id', $mine)->exists();
    }

    protected function markedAsDifferent(int $keptId, int $absorbedId): bool
    {
        [$low, $high] = $keptId < $absorbedId ? [$keptId, $absorbedId] : [$absorbedId, $keptId];

        return DB::table('student_distinctions')->where('student_low_id', $low)->where('student_high_id', $high)->exists();
    }

    protected function identity(int $studentId): ?StudentIdentity
    {
        return StudentIdentity::query()->withoutGlobalScope('organization')->where('student_id', $studentId)->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function planIdentity(?StudentIdentity $kept, ?StudentIdentity $absorbed): array
    {
        $field = function (?string $a, ?string $b): string {
            $a = $a === null || trim($a) === '' ? null : $a;
            $b = $b === null || trim($b) === '' ? null : $b;

            return match (true) {
                $a === null && $b === null => 'none',
                $b === null => 'kept',
                $a === null => 'filled',
                $a === $b => 'same',
                default => 'conflict',
            };
        };

        $photo = match (true) {
            $absorbed?->photo_path === null && $kept?->photo_path === null => 'none',
            $absorbed?->photo_path === null => 'kept',
            $kept?->photo_path === null => 'filled',
            default => 'both',
        };

        $bothNamed = $kept !== null && $absorbed !== null
            && trim($kept->display_name) !== '' && trim($absorbed->display_name) !== ''
            && BlindIndex::of($kept->display_name) !== BlindIndex::of($absorbed->display_name);

        return [
            'name_choice' => $bothNamed,
            'process_number' => $field($kept?->school_number, $absorbed?->school_number),
            'birth_date' => $field($kept?->birth_date?->toDateString(), $absorbed?->birth_date?->toDateString()),
            'photo' => $photo,
        ];
    }

    protected function suggestedName(?StudentIdentity $kept, ?StudentIdentity $absorbed): string
    {
        if ($kept === null || $absorbed === null) {
            return 'kept';
        }

        $words = fn (string $name): int => count(array_filter(preg_split('/[\s.]+/u', trim($name)) ?: [], fn (string $word): bool => mb_strlen($word) > 1));

        return match (true) {
            $words($absorbed->display_name) > $words($kept->display_name) => 'absorbed',
            $words($absorbed->display_name) === $words($kept->display_name) && mb_strlen($absorbed->display_name) > mb_strlen($kept->display_name) => 'absorbed',
            default => 'kept',
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function card(Student $student, ?StudentIdentity $identity): array
    {
        $classes = DB::table('enrollments')
            ->join('classes', 'classes.id', '=', 'enrollments.class_id')
            ->where('enrollments.student_id', $student->getKey())
            ->orderBy('classes.label')
            ->orderBy('enrollments.enrolled_on')
            ->get(['classes.label', 'enrollments.status', 'enrollments.enrolled_on']);

        return [
            'ulid' => $student->ulid,
            'pseudonym' => $student->pseudonym_code,
            'name' => $identity?->display_name,
            'process_number' => $identity?->school_number,
            'birth_date' => $identity?->birth_date?->toDateString(),
            'has_photo' => $identity?->photo_path !== null,
            'classes' => $classes->map(fn (object $row): array => [
                'label' => (string) $row->label,
                'status' => (string) $row->status,
                'enrolled_on' => substr((string) $row->enrolled_on, 0, 10),
            ])->all(),
            'counts' => $this->counts((int) $student->getKey()),
            'has_profile' => DB::table('student_pedagogical_profiles')->where('student_id', $student->getKey())->exists(),
        ];
    }

    /**
     * @param  list<int>  $removed
     * @param  list<array{keep: int, drop: int}>  $pairs
     * @return array<string, int>
     */
    protected function movedCounts(int $absorbedId, array $removed, array $pairs): array
    {
        $moved = [];

        foreach (StudentReferences::MOVED as $table) {
            $moved[$table] = DB::table($table)->where('student_id', $absorbedId)->count();
        }

        $moved['enrollments'] -= count(array_filter($removed, fn (int $id): bool => DB::table('enrollments')->where('id', $id)->where('student_id', $absorbedId)->exists()));
        $moved['timetable_activity_session_participants'] -= count($pairs);

        return $moved;
    }

    protected function stateFingerprint(int $studentId): string
    {
        $parts = [];

        foreach (StudentReferences::MOVED as $table) {
            $parts[$table] = DB::table($table)->where('student_id', $studentId)->orderBy('id')->pluck('id')->all();
        }

        $parts['profile'] = DB::table('student_pedagogical_profiles')->where('student_id', $studentId)->value('lock_version');
        $parts['enrollment_status'] = DB::table('enrollments')->where('student_id', $studentId)->orderBy('id')->pluck('status', 'id')->all();

        return md5(json_encode($parts, JSON_THROW_ON_ERROR));
    }

    protected function identityFingerprint(?StudentIdentity $identity): ?string
    {
        return $identity === null ? null : hash('sha256', json_encode([
            $identity->display_name, $identity->school_number, $identity->birth_date?->toDateString(), $identity->photo_path,
        ], JSON_THROW_ON_ERROR));
    }
}
