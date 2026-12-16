<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Accompaniment\SupportStudentSlice;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Support\Facades\Gate;

/**
 * O QUE O PROFESSOR VÊ AO LADO DE UMA REVISÃO (E17, P5): o que já está registado sobre a medida —
 * o antes e depois (quando ela nasceu de uma leitura), as exceções escritas à aplicação das
 * adaptações e as sessões do Diário que lhe foram ligadas. A implementação, a adequação e as notas
 * das revisões anteriores já vêm com a página.
 *
 * SÓ REÚNE. Não sugere, não pré-preenche e não pede nada: a apreciação é de quem revê. A falta de
 * uma exceção ou de uma sessão não diz que a medida foi (ou não foi) aplicada.
 *
 * QUEM LÊ O QUÊ, como no resto da aplicação: resultados e exceções só a quem leciona a turma e lê
 * resultados; numa medida da turma o Diário é o de quem está a ver (só as suas sessões); numa do
 * acompanhamento, a fatia do aluno que já lê (`SupportStudentSlice::linkedToMeasure`).
 */
final class MeasureReviewContext
{
    public function __construct(
        private readonly MeasureDomainComparison $comparison,
        private readonly AdaptationExceptions $exceptions,
        private readonly SupportStudentSlice $sessions,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @return array{comparison: array<string, mixed>|null, exceptions: list<array<string, mixed>>, sessions: list<array<string, mixed>>}
     */
    public function forClassMeasure(Intervention $intervention, SchoolClass $class, User $viewer): array
    {
        $intervention->loadMissing('participants');

        $enrollments = $class->enrollments()->with('student.identity')->get()
            ->filter(fn (Enrollment $enrollment): bool => MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->getKey()));

        $names = [];
        foreach ($enrollments as $enrollment) {
            $names[(int) $enrollment->student_id] = (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)'));
        }

        return [
            'comparison' => $this->comparison->for($intervention, $class),
            'exceptions' => $this->entitlements->canRead('instruments') ? $this->exceptions->ofMeasure($intervention, $class) : [],
            'sessions' => $this->sessions->ownLinkedToMeasure($intervention, $viewer, $names),
        ];
    }

    /**
     * @return array{comparison: null, exceptions: list<array<string, mixed>>, sessions: list<array<string, mixed>>}
     */
    public function forAnchoredMeasure(Intervention $intervention, User $viewer): array
    {
        $student = $intervention->student()->firstOrFail();
        $exceptions = [];

        if ($this->entitlements->canRead('instruments')) {
            $enrollments = $student->enrollments()->where('status', EnrollmentStatus::Active)->with('schoolClass')->get();

            foreach ($enrollments as $enrollment) {
                $class = $enrollment->schoolClass;

                if ($class instanceof SchoolClass && Gate::forUser($viewer)->allows('view', $class)) {
                    $exceptions = [...$exceptions, ...$this->exceptions->ofMeasure($intervention, $class)];
                }
            }
        }

        return [
            'comparison' => null,
            'exceptions' => $exceptions,
            'sessions' => array_map(fn (array $session): array => [
                'occurs_on' => $session['occurs_on'],
                'modality_label' => $session['modality_label'],
                'status_label' => $session['status_label'],
                'professional' => $session['professional'],
                'students' => [['name' => null, 'presence_label' => $session['presence_label'], 'appraisal_label' => $session['appraisal_label']]],
            ], $this->sessions->linkedToMeasure($student, $intervention, $viewer)),
        ];
    }
}
