<?php

namespace App\Services\Accompaniment;

use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * As medidas ATIVAS e as adaptações à avaliação de um ou mais alunos, lidas para
 * quem os ACOMPANHA (E13, D6): designação, nível, estado e datas — nunca o
 * motivo, a descrição, o objetivo nem as notas de revisão, a não ser que quem lê
 * leccione também a turma da medida (StudentReadingTable::MEASURE_DETAIL).
 *
 * O ÚNICO LEITOR DESTA PÁGINA e da ficha individual: a lista agrupada por aluno
 * e a ficha de um aluno só diferem no filtro. Lê SÓ pelos campos públicos do
 * modelo `Intervention`.
 *
 * USA O LEITOR PARTILHADO DAS MEDIDAS: quem a medida alcança vem de
 * MeasuresReachingEnrollment (individual, grupo só participantes, turma inteira),
 * e o que conta como ativo segue AssessmentAdaptations — «Planeada» ou «Em curso»,
 * com a vigência (`expected_end_on`) por terminar —, para a área do acompanhamento e
 * os avisos do lado da turma nunca discordarem.
 */
class AccompaniedMeasures
{
    /**
     * @param  array<int, int>  $studentIds
     * @return array<int, list<array<string, mixed>>> medidas por id de aluno
     */
    public function forStudents(array $studentIds, User $viewer): array
    {
        if ($studentIds === []) {
            return [];
        }

        $enrollments = Enrollment::query()
            ->whereIn('student_id', $studentIds)
            ->get(['id', 'student_id', 'class_id']);

        if ($enrollments->isEmpty()) {
            return [];
        }

        $taught = SchoolClass::query()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $today = Carbon::today();

        // ESTADOS E VIGÊNCIA COMO AS ADAPTAÇÕES DA TURMA (AssessmentAdaptations): «Planeada» e
        // «Em curso», e a vigência (`expected_end_on`) ainda não terminada hoje. Assim a área
        // do acompanhamento e os avisos do lado da turma nunca discordam.
        $interventions = Intervention::query()
            ->whereIn('class_id', $enrollments->pluck('class_id')->unique()->all())
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->where(fn (Builder $query) => $query
                ->whereNull('expected_end_on')
                ->orWhereDate('expected_end_on', '>=', $today))
            ->where(fn (Builder $query) => $query
                ->whereNotNull('support_measure_code')
                ->orWhereNotNull('evaluation_adaptation_code')
                ->orWhereHas('supportMeasures'))
            ->with(['supportMeasures', 'participants', 'schoolClass.subject', 'schoolClass.academicYear'])
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();

        $result = [];

        foreach ($interventions as $intervention) {
            $row = $this->row($intervention, in_array((int) $intervention->class_id, $taught, true));

            // QUEM A MEDIDA ALCANÇA: a regra única de MeasuresReachingEnrollment (individual,
            // grupo só participantes, turma inteira), dentro da turma da medida.
            foreach ($enrollments as $enrollment) {
                if ((int) $enrollment->class_id === (int) $intervention->class_id
                    && MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->id)) {
                    $result[(int) $enrollment->student_id][$intervention->ulid] = $row;
                }
            }
        }

        return array_map('array_values', $result);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Intervention $intervention, bool $teachesIt): array
    {
        $designations = [];

        if ($intervention->support_measure_code !== null) {
            $designations[$intervention->support_measure_code->value] = [
                'level' => $intervention->support_measure_level?->label(),
                'label' => $intervention->support_measure_code->label(),
            ];
        }

        foreach ($intervention->supportMeasures as $measure) {
            $designations[$measure->support_measure_code->value] ??= [
                'level' => $measure->support_measure_level->label(),
                'label' => $measure->support_measure_code->label(),
            ];
        }

        $class = $intervention->schoolClass;

        $row = [
            'ulid' => $intervention->ulid,
            'measures' => array_values($designations),
            'adaptation' => $intervention->evaluation_adaptation_code?->label(),
            'status' => $intervention->status->value,
            'status_label' => $intervention->status->label(),
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            'class_label' => $class->label,
            'subject' => $class->subject->name,
            'academic_year' => $class->academicYear->label,
        ];

        // O pormenor (porquê e para quê) é de quem leciona a turma da medida.
        if ($teachesIt) {
            $row['detail'] = [
                'motive' => $intervention->motive_label,
                'objective' => $intervention->objective,
            ];
        }

        return $row;
    }
}
