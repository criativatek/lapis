<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Accompaniment\StudentAccess;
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

        $taught = SchoolClass::query()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $enrollments = Enrollment::query()
            ->where('student_id', $student->getKey())
            ->with(['schoolClass.subject', 'schoolClass.academicYear', 'schoolClass.teachers:id,name'])
            ->orderBy('enrolled_on')
            ->orderBy('id')
            ->get();

        return [
            'student' => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
                'pseudonym' => $student->pseudonym_code,
            ],
            'own' => $this->ownBlock($own),
            'classes' => $enrollments->map(fn (Enrollment $enrollment): array => $this->classRow($enrollment, $taught))->values()->all(),
            'measures' => $this->measures->forStudents([(int) $student->getKey()], $viewer, withConcretisation: true)[(int) $student->getKey()] ?? [],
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
                'professional' => (int) $row->user_id === (int) $viewer->getKey() ? (string) __('Você') : $row->professional->name,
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
