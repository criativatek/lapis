<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Interventions\AssessmentAdaptations;
use App\Services\StudentEnrollmentService;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use Illuminate\Support\Collection;

/**
 * A ficha contextualizada de um aluno ACOMPANHADO (E13, D6): o que quem o
 * acompanha lê, e nada mais. Cada bloco corresponde a uma linha de
 * StudentReadingTable — acrescentar aqui um dado que a tabela não prevê é
 * mudar a promessa, e muda-se primeiro lá.
 *
 * NÃO DUPLICA NADA PEDAGÓGICO. Quando quem lê leciona também uma turma do aluno,
 * a ficha aponta para a «Evolução do aluno» DESSA turma em vez de repetir o que
 * lá está. Os apoios previstos e as intervenções realizadas são a fatia DESTE
 * aluno nos apoios de qualquer autor (SupportStudentSlice).
 */
class AccompaniedStudentPayload
{
    public function __construct(
        protected StudentAccess $access,
        protected AccompaniedMeasures $measures,
        protected SupportStudentSlice $supportSlice,
        protected AssessmentAdaptations $adaptations,
        protected AccompanimentNotice $notice,
        protected AccompaniedStudentProfile $profile,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Student $student, User $viewer, Accompaniment $own): array
    {
        $student->loadMissing('identity');

        $taught = SchoolClass::query()->inSchool()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $enrollments = Enrollment::query()
            ->inSchool()
            ->where('student_id', $student->getKey())
            ->with(['schoolClass.subject', 'schoolClass.academicYear', 'schoolClass.teachers:id,name'])
            ->orderBy('enrolled_on')
            ->orderBy('id')
            ->get();

        $measures = $this->measures->forStudents([(int) $student->getKey()], $viewer, withConcretisation: true)[(int) $student->getKey()] ?? [];

        return [
            'student' => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
                'pseudonym' => $student->pseudonym_code,
            ],
            'own' => $this->ownBlock($own),
            'classes' => $enrollments->map(fn (Enrollment $enrollment): array => $this->classRow($enrollment, $taught))->values()->all(),
            'measures' => $measures,
            // «Medidas registadas nas turmas» (0.277.0): só leitura, à parte das do acompanhamento, e
            // de todas as turmas do aluno, com a ligação à turma só para quem a pode abrir.
            'classMeasures' => $this->classMeasures($measures, $enrollments, $taught),
            // «Adicionar a uma turma»: as turmas onde quem lê pode inscrever alunos e onde este ainda não está.
            'enrollableClasses' => $this->enrollableClasses($student, $viewer),
            // O mapa de adaptações ao processo de avaliação (incremento F): as da turma e as
            // do acompanhamento, pela mesma fonte do aviso (AssessmentAdaptations).
            'assessmentAdaptations' => $this->adaptations->forStudent($student),
            'accompaniments' => $this->history($student, $viewer),
            // Apoios previstos e intervenções realizadas (incremento D): a fatia deste
            // aluno, nunca o diário dos outros (StudentReadingTable, `SUPPORT_*`).
            'supports' => $this->supportSlice->planned($student, $viewer),
            'interventions' => $this->supportSlice->interventions($student, $viewer),
            // A ficha individual (contributo 1, decisão 5): o que faltava resumir — ano,
            // potencialidades e interesses das turmas que quem lê leciona, contagens do diário
            // e o horário da semana. O resto da ficha compõe-se, no ecrã, dos blocos acima.
            'profile' => $this->profile->for($student, $viewer, $enrollments, $taught, Accompaniment::tenantToday()),
        ];
    }

    /**
     * As medidas ancoradas na TURMA, de todas as turmas do aluno, com o pormenor que a regra
     * existente dá a cada leitor (o motivo e o objetivo só a quem leciona a turma da medida). Cada
     * linha leva a turma de origem e `can_open`: a ligação à turma só se mostra a quem a pode abrir
     * (quem a leciona, observador incluído). Nada se copia nem se escreve a partir daqui.
     *
     * @param  list<array<string, mixed>>  $measures
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  array<int, int>  $taught
     * @return list<array<string, mixed>>
     */
    private function classMeasures(array $measures, Collection $enrollments, array $taught): array
    {
        $readable = $enrollments
            ->filter(fn (Enrollment $enrollment): bool => in_array((int) $enrollment->class_id, $taught, true))
            ->map(fn (Enrollment $enrollment): string => $enrollment->schoolClass->ulid)
            ->unique()
            ->flip();

        $rows = [];

        foreach ($measures as $row) {
            if (($row['anchor'] ?? null) === 'class') {
                $rows[] = $row + ['can_open' => $readable->has($row['class_ulid'] ?? '')];
            }
        }

        return $rows;
    }

    /**
     * Vazio sem acesso ao módulo de turmas. As turmas onde quem lê pode inscrever alunos (`SchoolClassPolicy::manageRoster`: leciona sem ser
     * observador e a turma não está arquivada), da organização atual, e onde o aluno não tem já uma
     * inscrição ativa. A data de entrada sugerida é a de «Adicionar aluno existente».
     *
     * @return list<array<string, mixed>>
     */
    private function enrollableClasses(Student $student, User $viewer): array
    {
        // A mesma porta da rota `existing-students` (módulo de turmas): sem ela, nada a oferecer.
        if (! app(Entitlements::class)->allows('classes')) {
            return [];
        }

        $service = app(StudentEnrollmentService::class);

        $rows = SchoolClass::query()
            ->inSchool()
            ->writtenBy($viewer)
            ->whereNull('archived_at')
            ->whereDoesntHave('activeEnrollments', fn ($enrollments) => $enrollments->where('student_id', $student->getKey()))
            ->with(['subject', 'academicYear'])
            ->get()
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => $b->academicYear->starts_on <=> $a->academicYear->starts_on,
                fn (SchoolClass $a, SchoolClass $b): int => strcmp($a->label, $b->label),
                fn (SchoolClass $a, SchoolClass $b): int => (int) $a->getKey() <=> (int) $b->getKey(),
            ])
            ->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'entry_date' => $service->entryDateFor($class),
            ])
            ->values()
            ->all();

        return array_values($rows);
    }

    /**
     * O que o próprio escreveu — a única linha em que a finalidade se lê.
     *
     * @return array<string, mixed>
     */
    private function ownBlock(Accompaniment $own): array
    {
        return [
            'ulid' => $own->ulid,
            'responsibility_label' => $own->responsibilitiesLabel(),
            'starts_on' => $own->starts_on->toDateString(),
            'ends_on' => $own->ends_on?->toDateString(),
            'purpose' => $own->purpose,
            'shared_note' => $own->shared_note,
        ];
    }

    /**
     * @param  array<int, int>  $taught
     * @return array<string, mixed>
     */
    private function classRow(Enrollment $enrollment, array $taught): array
    {
        $class = $enrollment->schoolClass;
        $teaches = in_array((int) $class->getKey(), $taught, true);

        return [
            'label' => $class->label,
            'subject' => $class->subject->name,
            'academic_year' => $class->academicYear->label,
            'grade_level' => $class->grade_level,
            // Inscrição de hoje (ativa, turma não arquivada): é o «ano e turma» da ficha.
            'current' => AccompaniedStudentProfile::isCurrent($enrollment),
            'status_label' => $enrollment->status->label(),
            'teachers' => $class->teachers->pluck('name')->values()->all(),
            // Leciona esta turma: a leitura pedagógica vive lá, não aqui.
            'evolution_href' => $teaches ? "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}" : null,
        ];
    }

    /**
     * A história das atribuições deste aluno na organização: quem, com que
     * responsabilidade, entre que datas e a informação que partilhou. NUNCA a
     * finalidade de outro profissional (StudentReadingTable::OTHERS_PURPOSE).
     *
     * As que NÃO estão terminadas (em curso ou agendadas) leem-se aqui; as já
     * terminadas vêm do leitor único da história (`AccompanimentNotice::previous`,
     * decisão de 2026-12-09), com o que partilharam item a item enquanto
     * vigoravam. Quem chega aqui acompanha hoje o aluno.
     *
     * @return array<int, array<string, mixed>>
     */
    private function history(Student $student, User $viewer): array
    {
        if (! $this->access->mayReadAccompanimentHistory($viewer, $student)) {
            return [];
        }

        $previous = $this->notice->previous($student, $viewer, withKeys: true);
        $ended = array_flip(array_column($previous, 'ulid'));

        /** @var Collection<int, Accompaniment> $rows */
        $rows = Accompaniment::query()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $open = $rows
            ->reject(fn (Accompaniment $row): bool => isset($ended[$row->ulid]) || ($row->ended_at !== null && ! $row->isCurrent()))
            ->map(fn (Accompaniment $row): array => [
                'ulid' => $row->ulid,
                'professional' => (int) $row->user_id === (int) $viewer->getKey() ? (string) $viewer->name : $row->professional->name,
                'is_own' => (int) $row->user_id === (int) $viewer->getKey(),
                'responsibility_label' => $row->responsibilitiesLabel(),
                'starts_on' => $row->starts_on->toDateString(),
                'ends_on' => $row->ends_on?->toDateString(),
                'current' => $row->isCurrent(),
                'shared_note' => $row->shared_note,
                'shared' => [],
            ])
            ->values()
            ->all();

        $all = [...$open, ...$previous];
        usort($all, fn (array $a, array $b): int => strcmp((string) $b['starts_on'], (string) $a['starts_on']));

        return $all;
    }
}
