<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\User;

/**
 * A lista «Sínteses» de um aluno acompanhado (E13): rascunhos e finalizadas, com o
 * intervalo, o estado e o autor — para quem o acompanha HOJE (quem chama já o decidiu:
 * StudentPolicy / StudentAccess). Uma consulta; nunca o conteúdo.
 */
final class AccompanimentSyntheses
{
    public const MAX_ROWS = 50;

    /**
     * @return list<array<string, mixed>>
     */
    public function forStudent(Student $student, User $viewer): array
    {
        return array_values(Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('student_id', $student->getKey())
            ->with('author:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS)
            ->get()
            ->map(fn (Report $report): array => [
                'ulid' => $report->ulid,
                'title' => $report->title,
                'status' => $report->status->value,
                'status_label' => $report->status->label(),
                'scope_label' => $report->scope_label,
                'starts_on' => $report->starts_on?->toDateString(),
                'ends_on' => $report->ends_on?->toDateString(),
                'author' => (int) $report->created_by === (int) $viewer->getKey() ? (string) __('Você') : ($report->author->name ?? ''),
                'is_own' => (int) $report->created_by === (int) $viewer->getKey(),
                'finalized_at' => $report->finalized_at?->toIso8601String(),
                'href' => route('accompaniment.syntheses.show', $report->ulid),
            ])
            ->all());
    }

    /**
     * Os alunos que o utilizador acompanha hoje, para o diálogo «Preparar síntese» da
     * «Visão geral» (só a identificação, ordenados por ela).
     *
     * @return list<array{ulid: string, identification: string}>
     */
    public function studentsFor(User $user): array
    {
        return array_values(Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->with('student.identity')
            ->get()
            ->pluck('student')
            ->filter()
            ->unique('id')
            ->map(fn (Student $student): array => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()])
            ->sortBy(fn (array $row): string => mb_strtolower($row['identification']))
            ->values()
            ->all());
    }
}
