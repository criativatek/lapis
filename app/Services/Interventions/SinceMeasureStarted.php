<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Accompaniment\SupportStudentSlice;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * «DESDE O INÍCIO DESTA MEDIDA» (docs/domain-model.md §10.1): o que já existe na aplicação e
 * aconteceu enquanto uma adaptação esteve em vigor, para apoiar a revisão que já existe.
 *
 * NÃO CONCLUI NADA: não compara, não calcula eficácia, não cria pendências e não escreve. O
 * resultado de cada elemento é a célula da grelha (BuildResultsAnalysis::officialCells), sem
 * segunda conta.
 *
 * QUEM LÊ O QUÊ (D6): os resultados são da turma — só os recebe quem a leciona
 * (SchoolClassPolicy::view), também quando a medida é do acompanhamento. Quem acompanha sem
 * lecionar lê as sessões do Diário ligadas à medida, na fatia do aluno que já lê
 * (SupportStudentSlice), e nenhuma classificação sai do servidor.
 *
 * EM QUE ELEMENTOS: a regra única de vigência, com a data de cada elemento
 * (AssessmentAdaptations::elementsUnder).
 */
final class SinceMeasureStarted
{
    /** Os mais recentes: cada elemento pede o cálculo da turma, e a leitura é para rever, não um arquivo. */
    public const MAX_ELEMENTS = 12;

    public function __construct(
        private readonly AssessmentAdaptations $adaptations,
        private readonly BuildResultsAnalysis $results,
        private readonly SupportStudentSlice $sessions,
        private readonly Entitlements $entitlements,
        private readonly AdaptationExceptions $exceptions,
    ) {}

    /**
     * Uma medida da turma, para quem a leciona. Só elementos: o Diário não é da turma.
     *
     * @return array{started_on: string, reads_results: bool, total_elements: int, elements: list<array<string, mixed>>, sessions: null}
     */
    public function forClassMeasure(Intervention $intervention, SchoolClass $class): array
    {
        $intervention->loadMissing(['supportMeasures', 'participants.student.identity']);
        $names = [];

        foreach ($intervention->participants as $participant) {
            $names[(int) $participant->getKey()] = $participant;
        }

        $enrollments = array_values(array_filter(array_map(
            fn (int $id): ?Enrollment => $names[$id] ?? $class->enrollments()->with('student.identity')->find($id),
            MeasuresReachingEnrollment::participantIds($intervention),
        )));

        return [
            'started_on' => $intervention->started_on->toDateString(),
            'reads_results' => $this->entitlements->canRead('instruments'),
            ...$this->elements($intervention, [[$class, $enrollments]], named: $intervention->target_type === InterventionTargetType::Group),
            'sessions' => null,
        ];
    }

    /**
     * Uma medida ancorada no aluno, para quem o acompanha hoje.
     *
     * @return array{started_on: string, reads_results: bool, total_elements: int, elements: list<array<string, mixed>>, sessions: list<array<string, mixed>>}
     */
    public function forAnchoredMeasure(Intervention $intervention, User $viewer): array
    {
        $intervention->loadMissing(['supportMeasures', 'accompaniment']);
        $student = $intervention->student()->firstOrFail();

        $taught = [];
        $enrollments = $student->enrollments()
            ->where('status', EnrollmentStatus::Active)
            ->with(['schoolClass.subject', 'student.identity'])
            ->get();

        foreach ($enrollments as $enrollment) {
            $class = $enrollment->schoolClass;

            if ($class instanceof SchoolClass && Gate::forUser($viewer)->allows('view', $class)) {
                $taught[] = [$class, [$enrollment]];
            }
        }

        return [
            'started_on' => $intervention->started_on->toDateString(),
            'reads_results' => $taught !== [] && $this->entitlements->canRead('instruments'),
            ...$this->elements($intervention, $taught, withClass: true),
            'sessions' => $this->sessions->linkedToMeasure($student, $intervention, $viewer),
        ];
    }

    /**
     * @param  list<array{0: SchoolClass, 1: list<Enrollment>}>  $classes
     * @return array{total_elements: int, elements: list<array<string, mixed>>}
     */
    private function elements(Intervention $intervention, array $classes, bool $named = false, bool $withClass = false): array
    {
        if (! $this->entitlements->canRead('instruments')) {
            return ['total_elements' => 0, 'elements' => []];
        }

        $found = [];

        foreach ($classes as [$class, $enrollments]) {
            /** @var Collection<int, Instrument> $elements */
            $elements = $this->adaptations->elementsUnder($intervention, $class, $class->organization->today());

            foreach ($elements as $element) {
                $present = array_values(array_filter($enrollments, fn (Enrollment $enrollment): bool => ! $enrollment->enrolled_on->greaterThan($element->applied_on)));

                if ($present !== []) {
                    $found[] = [$element, $class, $present];
                }
            }
        }

        usort($found, fn (array $a, array $b): int => [$b[0]->applied_on, $b[0]->getKey()] <=> [$a[0]->applied_on, $a[0]->getKey()]);

        $rows = [];
        $shown = array_slice($found, 0, self::MAX_ELEMENTS);
        // Só dos elementos cujos resultados quem lê já pode ler. Sem registo não se diz nada.
        $exceptions = $this->exceptions->forMeasure($intervention, array_map(fn (array $row): int => (int) $row[0]->getKey(), $shown));

        foreach ($shown as [$element, $class, $enrollments]) {
            $element->setRelation('schoolClass', $class);
            $cells = $this->results->officialCells($element)['students'];

            $rows[] = [
                'title' => $element->title,
                'applied_on' => $element->applied_on->toDateString(),
                'href' => route('instruments.show', $element->ulid),
                'class_label' => $withClass ? $class->label.' · '.$class->subject->name : null,
                'provisional' => ! $element->status->isConcluded(),
                'results' => array_map(fn (Enrollment $enrollment): array => [
                    'name' => $named ? (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')) : null,
                    // Cortada à casa mostrada, a partir do valor exato (domain-model §6), nunca o `value` arredondado.
                    'value' => PercentageDisplay::truncate($cells[$enrollment->getKey()]['global']['exact'] ?? null),
                    'band' => $cells[$enrollment->getKey()]['global']['band']['label'] ?? null,
                    'status_label' => $cells[$enrollment->getKey()]['status_label'] ?? null,
                    'exceptions' => $exceptions[(int) $element->getKey()][(int) $enrollment->getKey()] ?? [],
                ], $enrollments),
            ];
        }

        return ['total_elements' => count($found), 'elements' => $rows];
    }
}
