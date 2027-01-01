<?php

namespace App\Actions\DataImports;

use App\Models\DataImport;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\User;
use App\Services\Assessment\RecordScores;
use App\Services\Audit\AuditLog;
use App\Services\Import\Backup\BuildReplacementPlan;
use App\Support\Assessment\CorrectionWorkflowException;
use App\Support\Assessment\EnrollmentNotAcceptingAssessmentsException;
use App\Support\Assessment\ScoreExceedsMaximumException;
use App\Support\Import\Backup\RestoreBlockedException;

/**
 * Escreve o que `BuildReplacementPlan` calculou, DENTRO da transação do restauro
 * (`ExecuteDataImport`). É isso que dá a recuperação em caso de falha: se uma substituição ou
 * qualquer escrita depois dela falhar, a transação desfaz tudo — o que foi substituído e o que
 * foi acrescentado — e a conta fica exatamente como estava antes de confirmar. Não há ficheiros
 * nem serviços externos envolvidos, por isso não é preciso uma cópia prévia para repor.
 *
 * CADA LINHA É RELIDA TRANCADA E COMPARADA com o que a pré-visualização viu (`expected`). Se
 * alguém a alterou entretanto (outro separador, um coprofessor), nada é escrito e a confirmação
 * é recusada como uma pré-visualização desatualizada — a importação continua confirmável.
 *
 * As pontuações passam por `RecordScores`, o mesmo serviço da grelha (estado do elemento,
 * cotação máxima, alunos que já não frequentavam, versão da célula; o elemento é trancado). Os
 * comentários sobem a versão e ficam com a autoria da alteração, como na edição à mão; os
 * registos mudam só o texto (a autoria do registo não muda, como na edição à mão).
 */
class ApplyReplacements
{
    public function __construct(
        private readonly RecordScores $recordScores,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $changes  `BuildReplacementPlan::build()['changes']`, já filtradas pelos domínios escolhidos
     * @return array<string, int> substituídos por domínio
     */
    public function apply(array $changes, DataImport $import, User $actor): array
    {
        $counts = array_fill_keys(BuildReplacementPlan::DOMAINS, 0);
        $ids = array_fill_keys(BuildReplacementPlan::DOMAINS, []);
        $scoresByInstrument = [];

        foreach ($changes as $change) {
            if ($change['domain'] === 'student_item_scores') {
                $scoresByInstrument[(int) $change['instrument_id']][] = $change['values'];
            }
        }

        foreach ($scoresByInstrument as $instrumentId => $cells) {
            $this->scores((int) $instrumentId, $cells, $actor);
            $counts['student_item_scores'] += count($cells);

            foreach ($cells as $cell) {
                $ids['student_item_scores'][] = ['instrument_item_id' => $cell['instrument_item_id'], 'enrollment_id' => $cell['enrollment_id']];
            }
        }

        foreach ($changes as $change) {
            if ($change['domain'] === 'student_item_scores') {
                continue;
            }

            match ($change['domain']) {
                'instrument_student_comments' => $this->comment((int) $change['id'], (string) $change['values']['body'], $change['expected'], $actor),
                default => $this->record((int) $change['id'], (string) $change['values']['description'], $change['expected']),
            };

            $counts[$change['domain']]++;
            $ids[$change['domain']][] = (int) $change['id'];
        }

        if (array_sum($counts) > 0) {
            // Ids only — which rows took the backup's values —, never the values or the texts.
            $this->audit->record(
                'data_import.replaced',
                $import,
                causer: $actor,
                summary: __('Substituiu registos pelos valores de um backup.'),
                properties: ['replaced' => $counts, 'rows' => array_filter($ids)],
            );
        }

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $cells
     */
    protected function scores(int $instrumentId, array $cells, User $actor): void
    {
        $instrument = Instrument::query()->whereKey($instrumentId)->first() ?? throw RestoreBlockedException::staleAnalysis();

        try {
            /** @var list<array{enrollment_id: int, instrument_item_id: int, result_state: string, lock_version: int, points_earned?: float|null, scale_level_id?: int|null, state_reason?: string|null}> $cells */
            $result = $this->recordScores->save($instrument, $cells, $actor);
        } catch (CorrectionWorkflowException|EnrollmentNotAcceptingAssessmentsException|ScoreExceedsMaximumException) {
            // The element or the student changed since the preview (a correction closed, a
            // cotação lowered, a student left): a stale preview, not a failed restore.
            throw RestoreBlockedException::staleAnalysis();
        }

        if ($result->stale !== []) {
            throw RestoreBlockedException::staleAnalysis();
        }
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    protected function comment(int $id, string $body, array $expected, User $actor): void
    {
        $comment = InstrumentStudentComment::query()->whereKey($id)->lockForUpdate()->first();

        if ($comment === null || $comment->lock_version !== $expected['lock_version'] || hash('sha256', (string) $comment->body) !== $expected['body']) {
            throw RestoreBlockedException::staleAnalysis();
        }

        $comment->forceFill([
            'body' => $body,
            'lock_version' => $comment->lock_version + 1,
            'updated_by' => $actor->getKey(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    protected function record(int $id, string $description, array $expected): void
    {
        $record = EvidenceRecord::query()->whereKey($id)->lockForUpdate()->first();

        if ($record === null
            || hash('sha256', (string) $record->description) !== $expected['description']
            || $record->enrollment_id !== $expected['enrollment_id']
            || $record->updated_at?->toIso8601String() !== $expected['updated_at']) {
            throw RestoreBlockedException::staleAnalysis();
        }

        $record->update(['description' => $description]);
    }
}
