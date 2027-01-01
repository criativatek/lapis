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
use RuntimeException;

/**
 * Escreve o que `BuildReplacementPlan` calculou, DENTRO da transação do restauro
 * (`ExecuteDataImport`). É isso que dá a recuperação em caso de falha: se uma substituição ou
 * qualquer escrita depois dela falhar, a transação desfaz tudo — o que foi substituído e o que
 * foi acrescentado — e a conta fica exatamente como estava antes de confirmar. Não há ficheiros
 * nem serviços externos envolvidos, por isso não é preciso uma cópia prévia para repor.
 *
 * As pontuações passam por `RecordScores`, o mesmo serviço da grelha (estado do elemento,
 * cotação máxima, alunos que já não frequentavam; o elemento é trancado). Os comentários e os
 * registos sobem a versão e ficam com a autoria da alteração, como na edição à mão.
 */
class ApplyReplacements
{
    public function __construct(
        private readonly RecordScores $recordScores,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $changes  `BuildReplacementPlan::build()['changes']`
     * @return array<string, int> substituídos por domínio
     */
    public function apply(array $changes, DataImport $import, User $actor): array
    {
        $counts = array_fill_keys(BuildReplacementPlan::DOMAINS, 0);

        $scoresByInstrument = [];

        foreach ($changes as $change) {
            if ($change['domain'] === 'student_item_scores') {
                $scoresByInstrument[(int) $change['instrument_id']][] = $change['values'];
            }
        }

        foreach ($scoresByInstrument as $instrumentId => $cells) {
            $instrument = Instrument::query()->whereKey($instrumentId)->firstOrFail();
            /** @var list<array{enrollment_id: int, instrument_item_id: int, result_state: string, points_earned?: float|null, scale_level_id?: int|null, state_reason?: string|null}> $cells */
            $this->recordScores->save($instrument, $cells, $actor);
            $counts['student_item_scores'] += count($cells);
        }

        foreach ($changes as $change) {
            match ($change['domain']) {
                'instrument_student_comments' => $this->comment((int) $change['id'], (string) $change['values']['body'], $actor),
                'evidence_records' => $this->record((int) $change['id'], (string) $change['values']['description']),
                default => null,
            };

            if ($change['domain'] !== 'student_item_scores') {
                $counts[$change['domain']]++;
            }
        }

        if (array_sum($counts) > 0) {
            $this->audit->record(
                'data_import.replaced',
                $import,
                causer: $actor,
                summary: __('Substituiu registos pelos valores de um backup.'),
                properties: ['replaced' => $counts],
            );
        }

        return $counts;
    }

    protected function comment(int $id, string $body, User $actor): void
    {
        $comment = InstrumentStudentComment::query()->whereKey($id)->lockForUpdate()->first()
            ?? throw new RuntimeException('Um comentário a substituir deixou de existir.');

        $comment->forceFill([
            'body' => $body,
            'lock_version' => $comment->lock_version + 1,
            'updated_by' => $actor->getKey(),
        ])->save();
    }

    protected function record(int $id, string $description): void
    {
        $record = EvidenceRecord::query()->whereKey($id)->lockForUpdate()->first()
            ?? throw new RuntimeException('Um registo a substituir deixou de existir.');

        $record->update(['description' => $description]);
    }
}
