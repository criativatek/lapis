<?php

namespace App\Actions\Lessons;

use App\Models\Lesson;
use App\Models\LessonNotHeldCause;
use App\Models\LessonOutcome;
use App\Models\LessonPlan;
use App\Models\LessonSummary;
use App\Models\SchoolClass;
use App\Models\TeacherAbsenceReason;
use App\Models\TeacherStrikeSituation;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Lessons\LessonNumbering;
use App\Services\Lessons\LessonReminders;
use App\Services\Lessons\ShiftLessonPlanning;
use App\Support\Lessons\LessonNumberingFreeze;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Esta aula não aconteceu como planeada» — fechar uma ocorrência como
 * PROFESSOR AUSENTE ou TURMA EM OUTRAS ATIVIDADES LETIVAS (0.146.0).
 * «Lecionada» continua a ser MarkLessonAsTaught.
 *
 * Numa só transação, com a turma bloqueada, e com todas as recusas antes de
 * qualquer escrita:
 *  1. o resultado fica gravado (motivo só por categoria; nota curta só na
 *     atividade da turma);
 *  2. os rascunhos de falta desaparecem — a assiduidade não se aplica;
 *  3. professor ausente: a aula sai da numeração e larga a sua lição. Num
 *     grupo com lição partilhada (T1/T2), a lição passa à ocorrência seguinte
 *     DESSE grupo, e cada uma das seguintes recua uma — o grupo fica
 *     temporariamente atrás do outro, sem alinhamento artificial por data.
 *     UM NÚMERO INDICADO PELO PROFESSOR NÃO GERA SALTOS (0.169.0): a lição que
 *     estava naquela aula passa à seguinte — a próxima unidade da turma, se for
 *     livre, ou, num grupo, a ocorrência seguinte do grupo, com a chave da
 *     lição a levar consigo o número manual;
 *  4. o planeamento desce uma posição (ShiftLessonPlanning);
 *  5. a turma é renumerada — e se isso mexesse no número de uma lecionada, a
 *     transação inteira reverte.
 */
class RecordLessonOutcome
{
    public function __construct(
        protected AuditLog $audit,
        protected LessonNumbering $numbering,
        protected ShiftLessonPlanning $planning,
        protected LessonReminders $reminders,
    ) {}

    public function execute(
        Lesson $lesson,
        LessonOutcome $outcome,
        User $actor,
        ?TeacherAbsenceReason $reason = null,
        ?string $note = null,
        ?LessonNotHeldCause $cause = null,
        ?TeacherStrikeSituation $situation = null,
        ?string $causeNote = null,
        bool $retroactive = false,
    ): Lesson {
        return $this->perform($lesson, $outcome, $actor, $reason, $note, $cause, $situation, $causeNote, $retroactive)['lesson'];
    }

    /**
     * O mesmo que `execute()`, com o TRAÇO do que aconteceu (0.171.0): para onde
     * foi o planeamento e que aulas mudaram de número. É o que deixa «Registar e
     * adiar a preparação» pré-visualizar e dizer o destino REAL — sem uma segunda
     * implementação do deslocamento. Corre na transação de quem chama, se houver.
     *
     * @return array{
     *     lesson: Lesson,
     *     planning: array<string, mixed>,
     *     renumbered: array<int, int|null>,
     *     dropped_attendance_drafts: int,
     * }
     */
    public function perform(
        Lesson $lesson,
        LessonOutcome $outcome,
        User $actor,
        ?TeacherAbsenceReason $reason = null,
        ?string $note = null,
        ?LessonNotHeldCause $cause = null,
        ?TeacherStrikeSituation $situation = null,
        ?string $causeNote = null,
        bool $retroactive = false,
    ): array {
        if ($outcome === LessonOutcome::Taught) {
            throw new \InvalidArgumentException('Lecionada regista-se em MarkLessonAsTaught.');
        }

        return DB::transaction(function () use ($actor, $lesson, $note, $outcome, $reason, $cause, $situation, $causeNote, $retroactive): array {
            SchoolClass::query()->whereKey($lesson->class_id)->lockForUpdate()->first();

            /** @var Lesson $locked */
            $locked = Lesson::query()->lockForUpdate()->findOrFail($lesson->getKey());

            $isRetroactive = $this->guard($locked, $outcome, $reason, $cause, $situation, $causeNote, $retroactive);

            $fromNumber = $locked->lesson_number;

            // A FOTOGRAFIA DA GUARDA, antes de fechar a aula e de mexer nas
            // chaves de lição: as lecionadas coerentes agora têm de o continuar.
            $snapshot = $this->numbering->guardSnapshot($locked->class_id);
            $numbersBefore = $isRetroactive ? $this->numbersOf($locked->class_id) : [];
            $droppedDrafts = $locked->attendances()->delete();

            $locked->outcome = $outcome;
            $locked->outcome_reason = $outcome === LessonOutcome::TeacherAbsent ? $reason : null;
            $locked->outcome_note = $outcome === LessonOutcome::ClassExternalActivity ? $this->cleanNote($note) : null;
            $locked->outcome_cause = $outcome === LessonOutcome::NotHeld ? $cause : null;
            $locked->outcome_teacher_situation = $outcome === LessonOutcome::NotHeld && $cause === LessonNotHeldCause::Strike
                ? $this->declaredSituation($locked, $actor, $situation)
                : null;
            $locked->outcome_cause_note = $outcome === LessonOutcome::NotHeld && $cause === LessonNotHeldCause::Other ? $this->cleanNote($causeNote) : null;
            $locked->outcome_recorded_at = Carbon::now();
            $locked->outcome_recorded_by = $actor->getKey();

            $relinked = 0;
            $manualHandedOver = false;
            $wasManual = false;
            $carriedNumber = null;
            $hadUnitKey = false;
            $leftover = null;

            if (! $outcome->isNumbered()) {
                $wasManual = $locked->lesson_number_manual && $locked->lesson_number !== null;
                $carriedNumber = $locked->lesson_number;
                $hadUnitKey = $locked->class_group_id !== null && $locked->lesson_unit_key !== null;

                ['relinked' => $relinked, 'leftover' => $leftover] = $this->handOverLessonUnit($locked);
                $locked->lesson_number = null;
                $locked->lesson_number_end = null;
                $locked->lesson_number_manual = false;
                $locked->lesson_unit_key = null;
            }

            $locked->save();

            if (! $outcome->isNumbered() && $wasManual && $carriedNumber !== null) {
                // Num grupo com lição partilhada o número viajou com a chave; nos
                // outros casos passa à próxima unidade da turma, se esta for livre.
                $manualHandedOver = $hadUnitKey
                    ? $relinked > 0
                    : $this->numbering->handOverManualNumber($locked, $carriedNumber);
            }

            $planning = $this->planning->from($locked, $actor);

            // A ÚLTIMA CHAVE DESLOCADA DA FILA fica sem aula: se levava um número
            // manual e nenhum parceiro a mantém, o número passa à próxima unidade
            // livre da turma depois da última aula religada — já com a ocorrência
            // que o deslocamento do planeamento possa ter materializado.
            if ($leftover !== null) {
                $manualHandedOver = $this->numbering->handOverManualNumber($leftover['after'], $leftover['number']) || $manualHandedOver;
            }

            // REGISTO RETROATIVO: a aula é vazia e não pertence a nenhuma lição
            // partilhada (guardRetroactive). As abertas depois dela fecham o
            // buraco; as FECHADAS, que não mudam de número, deixam uma lacuna —
            // `resequenceAcceptingGaps` prende, trata o histórico como fixo e
            // verifica antes e depois.
            $renumbered = $isRetroactive
                ? $this->numbering->resequenceAcceptingGaps($locked->class_id)
                : $this->renumber($locked->class_id, $planning['materialized'], $snapshot);

            // ShiftLessonPlanning só retira o sumário da aula fechada quando
            // algum campo tem texto — uma linha totalmente em branco fica
            // para trás. Regra canónica: nenhum resultado que não seja
            // «lecionada» mantém sumário, nem em branco.
            //
            // Apagado pelo MODELO, e não por `summary()->delete()`: o delete do
            // query builder não dispara eventos e deixava `summary_version`
            // parada, de modo que um cartão aberto antes ainda gravava por cima.
            $locked->summary()->first()?->delete();

            // SEM TEXTO: nem a nota da atividade nem nada sobre a pessoa. A
            // categoria do motivo é um código fechado.
            $this->audit->record(
                'lesson.outcome_recorded',
                $locked,
                $actor,
                'Resultado da aula registado.',
                [
                    'outcome' => $outcome->value,
                    'reason' => $locked->outcome_reason?->value,
                    'cause' => $locked->outcome_cause?->value,
                    'has_note' => $locked->outcome_note !== null,
                    'from_lesson_number' => $fromNumber,
                    'dropped_attendance_drafts' => $droppedDrafts,
                    'planning_shifted' => $planning['shifted'],
                    'planning_materialized' => $planning['materialized'],
                    'planning_pending' => $planning['pending'],
                    'lesson_units_relinked' => $relinked,
                    'manual_number_handed_over' => $manualHandedOver,
                    'renumbered_lessons' => count($renumbered),
                    'retroactive' => $isRetroactive,
                    // De → para dos números que mudaram, e as lacunas que ficaram.
                    'renumbered_numbers' => $isRetroactive ? $this->numberChanges($numbersBefore, $this->numbersOf($locked->class_id)) : [],
                    'gaps' => $isRetroactive ? $this->gapsIn($this->numbersOf($locked->class_id)) : [],
                ],
            );

            return [
                'lesson' => $locked->refresh(),
                'planning' => $planning,
                'renumbered' => $renumbered,
                'dropped_attendance_drafts' => $droppedDrafts,
            ];
        });
    }

    /**
     * A renumeração normal, que recusa mexer no número de uma lecionada.
     *
     * UMA EXCEÇÃO: se o deslocamento do planeamento teve de materializar a
     * ocorrência seguinte, essa aula já foi numerada pelo caminho automático
     * (`numberMaterializedLessons`), que cai no plano B quando a ordem estrita
     * colidiria com o histórico. Repetir aqui a renumeração estrita desfaria
     * esse plano B e recusaria justamente o caso T1/T2 dessincronizado. Nesse
     * caso usa-se o mesmo caminho automático; sem materialização, a recusa
     * continua a reverter tudo.
     *
     * @param  array<int, int>  $snapshot  de `LessonNumbering::guardSnapshot()`
     * @return array<int, int|null>
     */
    private function renumber(int $classId, bool $materialized, array $snapshot): array
    {
        if (! $materialized) {
            return $this->numbering->resequence($classId, $snapshot);
        }

        return $this->numbering->numberMaterializedLessons($classId);
    }

    private function guard(
        Lesson $locked,
        LessonOutcome $outcome,
        ?TeacherAbsenceReason $reason,
        ?LessonNotHeldCause $cause,
        ?TeacherStrikeSituation $situation,
        ?string $causeNote,
        bool $retroactive,
    ): bool {
        if ($locked->isClosed()) {
            throw ValidationException::withMessages([
                'outcome' => __('Esta aula já tem resultado registado.'),
            ]);
        }

        $this->guardDetails($outcome, $reason, $cause, $situation, $causeNote);

        if ($locked->attendanceRecorded()) {
            throw ValidationException::withMessages([
                'outcome' => __('A assiduidade desta aula já foi registada: não pode ficar sem assiduidade aplicável.'),
            ]);
        }

        $closedAfter = $this->planning->closedLessonAfter($locked);

        if ($closedAfter !== null && $outcome === LessonOutcome::NotHeld && $retroactive) {
            $this->guardRetroactive($locked, $closedAfter);

            return true;
        }

        if ($closedAfter !== null) {
            throw ValidationException::withMessages([
                'outcome' => __(
                    'A aula de :date, depois desta, já está fechada. Os resultados registam-se por ordem, para que o planeamento não passe por cima do que já aconteceu.',
                    ['date' => $closedAfter->starts_at->setTimezone('Europe/Lisbon')->format('d/m/Y')],
                ),
            ]);
        }

        return false;
    }

    /**
     * A fila de lições do grupo recua uma posição: a lição da aula ausente
     * passa à ocorrência aberta seguinte do mesmo grupo, a dela à seguinte, e
     * assim até à última, cuja lição fica livre — a próxima aula desse grupo a
     * nascer junta-se-lhe pela regra normal de LessonNumbering.
     *
     * Só ocorrências do MESMO tempo ligado (mesmo `split_lesson_key`
     * implícito): as lições são as da fila deste grupo, nunca de outro.
     */
    /**
     * @return array{relinked: int, leftover: array{after: Lesson, number: int}|null}
     */
    private function handOverLessonUnit(Lesson $absent): array
    {
        if ($absent->class_group_id === null || $absent->lesson_unit_key === null) {
            return ['relinked' => 0, 'leftover' => null];
        }

        // A chave leva consigo o que dela depende: o número manual (número e
        // marca) fica na chave, e não na aula onde por acaso estava escrito.
        // O fim de um intervalo legado NÃO viaja (0.172.0): a aula que recebe o
        // número fica com uma só lição, e um número que muda de aula perde-o.
        //
        // COM A NUMERAÇÃO CONGELADA (`LAPIS_LESSON_NUMBERING_FROZEN`) viaja só a
        // chave: os números das aulas que já têm número não mudam.
        $frozen = LessonNumberingFreeze::frozen();
        $carry = [
            'lesson_unit_key' => $absent->lesson_unit_key,
            'lesson_number' => $absent->lesson_number,
            'lesson_number_end' => null,
            'lesson_number_manual' => (bool) $absent->lesson_number_manual,
        ];
        $relinked = 0;
        $after = $absent;

        foreach ($this->planning->openLessonsAfter($absent) as $next) {
            // Uma aula do grupo sem lição partilhada (tempo sem vínculo) é uma
            // lição própria: não entra na fila, e a fila continua na seguinte.
            if ($next->lesson_unit_key === null) {
                continue;
            }

            $displaced = [
                'lesson_unit_key' => $next->lesson_unit_key,
                'lesson_number' => $next->lesson_number,
                'lesson_number_end' => null,
                'lesson_number_manual' => (bool) $next->lesson_number_manual,
            ];
            DB::table('lessons')->where('id', $next->getKey())->update($frozen ? ['lesson_unit_key' => $carry['lesson_unit_key']] : $carry);
            $carry = $displaced;
            $after = $next;
            $relinked++;
        }

        // A chave que sobra da fila: sem nenhuma outra aula que a mantenha (um
        // parceiro T2), o número manual que levava perderia-se em silêncio.
        $leftover = null;

        if (! $frozen && $carry['lesson_number_manual'] && $carry['lesson_number'] !== null && ! Lesson::query()
            ->where('class_id', $absent->class_id)
            ->where('lesson_unit_key', $carry['lesson_unit_key'])
            ->whereKeyNot($absent->getKey())
            ->exists()) {
            $leftover = ['after' => $after, 'number' => (int) $carry['lesson_number']];
        }

        return ['relinked' => $relinked, 'leftover' => $leftover];
    }

    /**
     * O REGISTO RETROATIVO de uma aula não realizada, depois de aulas
     * posteriores já fechadas. Só uma aula ABERTA E VAZIA: não se perde nada
     * (sumário, planeamento, assiduidade) nem se mexe em lições partilhadas, e
     * os números das lecionadas ficam como estão. Tudo o resto recusa com a
     * razão, e remete para o tratamento individual.
     *
     * @throws ValidationException
     */
    private function guardRetroactive(Lesson $locked, Lesson $closedAfter): void
    {
        $reasons = $this->retroactiveObstacles($locked, true);

        if ($reasons === []) {
            return;
        }

        throw ValidationException::withMessages([
            'outcome' => __(
                'A aula de :date, depois desta, já está fechada, e esta aula :reasons. Só uma aula vazia pode ser registada como não realizada depois de aulas fechadas: trata-a individualmente.',
                [
                    'date' => $closedAfter->starts_at->setTimezone('Europe/Lisbon')->format('d/m/Y'),
                    'reasons' => implode(', ', $reasons),
                ],
            ),
        ]);
    }

    /**
     * Porque é que esta aula NÃO pode ser registada retroativamente (vazio =
     * pode). A MESMA lista que a recusa do servidor e que o ecrã mostra antes
     * de o professor tentar — uma só fonte. `$lock` bloqueia o sumário dentro
     * da transação do registo.
     *
     * @return list<string>
     */
    public function retroactiveObstacles(Lesson $locked, bool $lock = false): array
    {
        $reasons = [];

        /** @var LessonSummary|null $summary */
        $summary = ($lock ? $locked->summary()->lockForUpdate() : $locked->summary())->first();

        if ($summary !== null && collect(['content', 'resources', 'homework'])
            ->contains(fn (string $field): bool => is_string($summary->getAttribute($field)) && trim((string) $summary->getAttribute($field)) !== '')) {
            $reasons[] = __('tem sumário ou preparação escritos');
        } elseif ($this->reminders->lessonHasAny($locked)) {
            // Lembretes pessoais de alguém (issue #76): só a existência conta.
            $reasons[] = __('tem sumário ou preparação escritos');
        }

        if (LessonPlan::query()->where('lesson_id', $locked->getKey())->exists()) {
            $reasons[] = __('tem um planeamento pendente');
        }

        if ($locked->attendances()->exists()) {
            $reasons[] = __('tem faltas em rascunho');
        }

        if ($locked->lesson_number_manual || $locked->lesson_number_end !== null) {
            $reasons[] = __('tem um número indicado por si');
        }

        if ($locked->lesson_unit_key !== null) {
            $reasons[] = __('partilha a lição com outro grupo');
        }

        return $reasons;
    }

    /**
     * @return array<int, int|null> lesson_id => número gravado
     */
    private function numbersOf(int $classId): array
    {
        return Lesson::query()
            ->where('class_id', $classId)
            ->orderBy('id')
            ->pluck('lesson_number', 'id')
            ->map(fn (mixed $number): ?int => $number === null ? null : (int) $number)
            ->all();
    }

    /**
     * @param  array<int, int|null>  $before
     * @param  array<int, int|null>  $after
     * @return list<array{from: int|null, to: int|null}>
     */
    private function numberChanges(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $lessonId => $number) {
            if (array_key_exists($lessonId, $before) && $before[$lessonId] !== $number) {
                $changes[] = ['from' => $before[$lessonId], 'to' => $number];
            }
        }

        return $changes;
    }

    /**
     * Os números que faltam entre o 1 e o maior atribuído.
     *
     * @param  array<int, int|null>  $numbers
     * @return list<int>
     */
    private function gapsIn(array $numbers): array
    {
        $present = array_values(array_filter($numbers, fn (?int $number): bool => $number !== null));

        if ($present === []) {
            return [];
        }

        return array_values(array_diff(range(1, max($present)), $present));
    }

    /**
     * Os campos do resultado são válidos para ESTE resultado — a mesma recusa no registo e na
     * correção: o motivo da ausência é obrigatório; a especificação «Aderi» só com a chave ligada;
     * e a coerência de `guardCoherence`.
     *
     * @throws ValidationException
     */
    public function guardDetails(
        LessonOutcome $outcome,
        ?TeacherAbsenceReason $reason,
        ?LessonNotHeldCause $cause,
        ?TeacherStrikeSituation $situation,
        ?string $causeNote,
    ): void {
        if ($outcome === LessonOutcome::TeacherAbsent && $reason === null) {
            throw ValidationException::withMessages([
                'reason' => __('Indique o motivo da ausência.'),
            ]);
        }

        // A especificação «Aderi» é uma declaração do próprio, só com a funcionalidade ligada.
        if ($situation !== null && ! in_array($situation, TeacherStrikeSituation::available(), true)) {
            throw ValidationException::withMessages([
                'situation' => __('Esta especificação não está disponível.'),
            ]);
        }

        $this->guardCoherence($outcome, $reason, $cause, $situation, $causeNote);
    }

    /**
     * A coerência entre resultado, causa, situação e descrição — a mesma que o
     * validador do backup aplica a cada linha. Uma causa só existe em
     * `not_held`; a situação só com `strike`; «outra causa» exige descrição.
     */
    private function guardCoherence(
        LessonOutcome $outcome,
        ?TeacherAbsenceReason $reason,
        ?LessonNotHeldCause $cause,
        ?TeacherStrikeSituation $situation,
        ?string $causeNote,
    ): void {
        if ($outcome !== LessonOutcome::NotHeld) {
            if ($cause !== null || $situation !== null || $this->cleanNote($causeNote) !== null) {
                throw ValidationException::withMessages([
                    'cause' => __('A causa só se indica numa aula não realizada.'),
                ]);
            }

            return;
        }

        if ($reason !== null) {
            throw ValidationException::withMessages([
                'reason' => __('O motivo só se indica numa ausência do professor.'),
            ]);
        }

        if ($cause === null) {
            throw ValidationException::withMessages([
                'cause' => __('Indique a causa da aula não realizada.'),
            ]);
        }

        if ($situation !== null && $cause !== LessonNotHeldCause::Strike) {
            throw ValidationException::withMessages([
                'situation' => __('A situação perante a greve só existe quando a causa é greve.'),
            ]);
        }

        $description = $this->cleanNote($causeNote);

        if ($cause === LessonNotHeldCause::Other && $description === null) {
            throw ValidationException::withMessages([
                'cause_note' => __('Falta descrever brevemente a causa.'),
            ]);
        }

        if ($cause !== LessonNotHeldCause::Other && $description !== null) {
            throw ValidationException::withMessages([
                'cause_note' => __('A descrição só se indica quando a causa é «Outra causa».'),
            ]);
        }
    }

    /**
     * A situação individual perante a greve é do próprio: só quem registou o
     * resultado a declara, e um observador nunca declara. Sem declaração fica
     * `null` — o professor não especificou; nada se infere.
     */
    private function declaredSituation(Lesson $locked, User $actor, ?TeacherStrikeSituation $situation): ?TeacherStrikeSituation
    {
        $isObserver = SchoolClass::query()
            ->whereKey($locked->class_id)
            ->first()
            ?->teachers()
            ->wherePivot('role', 'observer')
            ->whereKey($actor->getKey())
            ->exists() === true;

        return $isObserver ? null : $situation;
    }

    public function cleanNote(?string $note): ?string
    {
        $note = $note === null ? '' : trim($note);

        return $note === '' ? null : mb_substr($note, 0, 160);
    }
}
