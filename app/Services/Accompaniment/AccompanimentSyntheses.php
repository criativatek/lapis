<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportStatus;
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
            // O rascunho de outro autor cuja âncora terminou não passa para quem chega depois
            // (continuidade, §10.19 — a mesma regra de ReportPolicy::view).
            ->where(fn ($query) => $query
                ->where('status', ReportStatus::Finalized->value)
                ->orWhere('created_by', $viewer->getKey())
                ->orWhereIn('accompaniment_id', Accompaniment::query()->current()->select('id')))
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
                'author' => (int) $report->created_by === (int) $viewer->getKey() ? (string) $viewer->name : ($report->author->name ?? ''),
                'is_own' => (int) $report->created_by === (int) $viewer->getKey(),
                'finalized_at' => $report->finalized_at?->toIso8601String(),
                'href' => route('accompaniment.syntheses.show', $report->ulid),
            ])
            ->all());
    }

    /**
     * AS SÍNTESES QUE O PRÓPRIO PREPAROU nos acompanhamentos dados, por acompanhamento (a
     * âncora), das mais recentes para as mais antigas: só as do leitor — nunca as de outro
     * profissional —, sem o conteúdo, numa consulta. Quem chama já decidiu que o leitor as
     * abre (ReportPolicy: acompanha hoje o aluno, ou é o autor e lê a história do aluno —
     * StudentAccess::mayReadAccompanimentHistory).
     *
     * @param  array<int, int>  $accompanimentIds
     * @return array<int, list<array{ulid: string, title: string, status: string, status_label: string, href: string}>>
     */
    public function ownByAccompaniment(User $viewer, array $accompanimentIds): array
    {
        if ($accompanimentIds === []) {
            return [];
        }

        $byAccompaniment = [];

        Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('created_by', $viewer->getKey())
            ->whereIn('accompaniment_id', $accompanimentIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'ulid', 'title', 'status', 'accompaniment_id', 'created_at'])
            ->each(function (Report $report) use (&$byAccompaniment): void {
                $byAccompaniment[(int) $report->accompaniment_id][] = [
                    'ulid' => $report->ulid,
                    'title' => $report->title,
                    'status' => $report->status->value,
                    'status_label' => $report->status->label(),
                    'href' => route('accompaniment.syntheses.show', $report->ulid),
                ];
            });

        return $byAccompaniment;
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
