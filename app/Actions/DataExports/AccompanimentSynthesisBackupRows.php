<?php

namespace App\Actions\DataExports;

use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\User;

/**
 * As sínteses de avaliação que o exportador escreveu (E13, contributo 1, decisão 1).
 *
 * Schema v38 — as FINALIZADAS, como os relatórios da turma viajam: o documento congelado e
 * o seu hash, nunca as linhas do rascunho.
 *
 * Schema v40 — também os RASCUNHOS DO PRÓPRIO (`status: draft`), com as secções tal como
 * estão (o texto composto, o texto do profissional, os factos, a inclusão e a ordem): são
 * trabalho dele, e um restauro que os perdesse perdia o que escreveu. As mesmas regras das
 * finalizadas — só os do exportador, só ancorados num acompanhamento DELE —; restauram-se
 * como rascunhos, nunca finalizados. Um rascunho de outro profissional nunca viaja.
 *
 * O conteúdo vai EM CLARO no ficheiro (lido pelo modelo), como os outros textos cifrados do
 * acompanhamento; na base de dados guarda-se cifrado, e o restauro volta a cifrá-lo.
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
            ->whereIn('status', [ReportStatus::Finalized->value, ReportStatus::Draft->value])
            ->where('created_by', $user->getKey())
            ->whereNotNull('accompaniment_id')
            ->with(['accompaniment:id,ulid,user_id', 'basedOn:id,ulid,type,created_by', 'sections'])
            ->orderBy('id')
            ->get();

        return array_values($reports
            // Só as ancoradas num acompanhamento DO PRÓPRIO (é o que o ficheiro leva).
            ->filter(fn (Report $report): bool => $report->accompaniment !== null && (int) $report->accompaniment->user_id === (int) $user->getKey())
            ->map(fn (Report $report): array => $report->isFinalized() ? $this->finalizedRow($report, $user) : $this->draftRow($report, $user))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function finalizedRow(Report $report, User $user): array
    {
        return [
            'ulid' => $report->ulid,
            'status' => ReportStatus::Finalized->value,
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
            'based_on_ulid' => $this->basedOnUlid($report, $user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function draftRow(Report $report, User $user): array
    {
        $preset = $report->option('preset');

        return [
            'ulid' => $report->ulid,
            'status' => ReportStatus::Draft->value,
            'accompaniment_ulid' => $report->accompaniment?->ulid,
            'author_email' => $user->email,
            'title' => $report->title,
            'scope_label' => $report->scope_label,
            'starts_on' => $report->starts_on?->toDateString(),
            'ends_on' => $report->ends_on?->toDateString(),
            'created_at' => $report->created_at->toIso8601String(),
            'preset' => is_string($preset) ? $preset : null,
            'based_on_ulid' => $this->basedOnUlid($report, $user),
            'sections' => array_values($report->sections->map(fn (ReportSection $section): array => [
                'key' => $section->key,
                'heading' => $section->heading,
                'position' => $section->position,
                'included' => $section->included,
                'body' => $section->body,
                'generated_body' => $section->generated_body,
                'edited' => $section->edited,
                'sources' => $section->sources,
                'data' => $section->data,
            ])->all()),
        ];
    }

    private function basedOnUlid(Report $report, User $user): ?string
    {
        return $report->basedOn !== null && $report->basedOn->isAccompanimentSynthesis() && (int) $report->basedOn->created_by === (int) $user->getKey()
            ? $report->basedOn->ulid
            : null;
    }
}
