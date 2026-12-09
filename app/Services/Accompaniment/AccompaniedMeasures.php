<?php

namespace App\Services\Accompaniment;

use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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
 * TODO(incremento B): substituir pelo leitor partilhado «medidas que chegam a uma
 * inscrição», quando a consolidação das medidas o trouxer. Até lá, esta consulta
 * é local e a regra é a mais conservadora: uma intervenção chega a uma inscrição
 * se a nomeia (`enrollment_id`) ou a tem como participante; as de «toda a turma»
 * não entram, porque não nomeiam o aluno.
 *
 * Ativa = «Planeada» ou «Em curso»; uma suspensa, concluída ou cancelada é
 * história e não se lê por esta via.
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

        $enrollmentIds = $enrollments->pluck('id')->all();

        if ($enrollmentIds === []) {
            return [];
        }

        $taught = SchoolClass::query()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $interventions = Intervention::query()
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->where(fn (Builder $query) => $query
                ->whereIn('enrollment_id', $enrollmentIds)
                ->orWhereHas('participants', fn (Builder $participants) => $participants->whereIn('enrollments.id', $enrollmentIds)))
            ->where(fn (Builder $query) => $query
                ->whereNotNull('support_measure_code')
                ->orWhereNotNull('evaluation_adaptation_code')
                ->orWhereHas('supportMeasures'))
            ->with(['supportMeasures', 'participants', 'schoolClass.subject', 'schoolClass.academicYear'])
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();

        $studentByEnrollment = $enrollments->pluck('student_id', 'id');
        $result = [];

        foreach ($interventions as $intervention) {
            $reached = $intervention->participants->pluck('id')->push($intervention->enrollment_id)->filter()->unique();
            $students = $reached->map(fn ($id) => $studentByEnrollment->get($id))->filter()->unique();
            $teachesIt = in_array((int) $intervention->class_id, $taught, true);
            $row = $this->row($intervention, $teachesIt);

            foreach ($students as $studentId) {
                $result[(int) $studentId][] = $row;
            }
        }

        return $result;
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
