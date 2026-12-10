<?php

namespace App\Actions\DataExports;

use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\User;

/**
 * Schema v38 (E13, contributo 1, decisão 1) — as sínteses de avaliação FINALIZADAS que o
 * exportador escreveu, como os relatórios da turma viajam: o documento congelado e o seu
 * hash, nunca as linhas do rascunho. Um rascunho não viaja (também não viaja um relatório
 * por finalizar); uma síntese de outro profissional também não.
 *
 * A âncora viaja pelo acompanhamento (`accompaniment_ulid`, na coleção `accompaniments` do
 * mesmo ficheiro): o aluno resolve-se por ele. O autor viaja como o email do exportador.
 * Nunca `id`, `organization_id`, `student_id` nem ids de utilizadores.
 */
class AccompanimentSynthesisBackupRows
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(User $user): array
    {
        $reports = Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('status', ReportStatus::Finalized->value)
            ->where('created_by', $user->getKey())
            ->whereNotNull('accompaniment_id')
            ->with(['accompaniment:id,ulid,user_id', 'basedOn:id,ulid,type,created_by'])
            ->orderBy('id')
            ->get();

        return array_values($reports
            // Só as ancoradas num acompanhamento DO PRÓPRIO (é o que o ficheiro leva).
            ->filter(fn (Report $report): bool => $report->accompaniment !== null && (int) $report->accompaniment->user_id === (int) $user->getKey())
            ->map(fn (Report $report): array => [
                'ulid' => $report->ulid,
                'accompaniment_ulid' => $report->accompaniment?->ulid,
                'author_email' => $user->email,
                'title' => $report->title,
                'scope_label' => $report->scope_label,
                'starts_on' => $report->starts_on?->toDateString(),
                'ends_on' => $report->ends_on?->toDateString(),
                'created_at' => $report->created_at->toIso8601String(),
                'finalized_at' => $report->finalized_at?->toIso8601String(),
                'document_version' => $report->document_version,
                'document' => $report->document,
                'document_hash' => $report->document_hash,
                'based_on_ulid' => $report->basedOn !== null && $report->basedOn->isAccompanimentSynthesis() && (int) $report->basedOn->created_by === (int) $user->getKey()
                    ? $report->basedOn->ulid
                    : null,
            ])
            ->all());
    }
}
