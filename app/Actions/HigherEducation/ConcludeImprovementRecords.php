<?php

namespace App\Actions\HigherEducation;

use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\HigherEducation\HigherEducationResults;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Concluir o registo de melhorias»: depois de o docente ter registado os acréscimos
 * individualmente, regista «sem acréscimo» (0) para os estudantes ELEGÍVEIS que ainda não
 * têm decisão — e só para esses. Nunca toca num acréscimo já atribuído, num zero já
 * decidido, num estudante a quem a melhoria não se aplica ou que ainda tem provas por
 * lançar.
 *
 * Só por ação expressa do docente, sobre a lista que ele viu: se entretanto a situação
 * mudou, o pedido é recusado e a pré-visualização volta a ser mostrada. Cada zero fica no
 * histórico com autor, data, hora e o identificador da operação coletiva; repetir a mesma
 * operação (falha de ligação, duplo clique) não duplica nada.
 */
class ConcludeImprovementRecords
{
    public const JUSTIFICATION = 'Sem acréscimo — registo de melhorias concluído pelo docente (operação coletiva).';

    public function __construct(
        private readonly ScoreHistory $history,
        private readonly HigherEducationResults $results,
    ) {}

    /**
     * @param  list<string>  $expectedPending  Os ulids das inscrições que o docente viu como «sem decisão».
     * @param  string  $expectedFingerprint  A impressão do estado que o docente viu na pré-visualização (calculada pelo servidor).
     * @return int Quantos zeros foram registados.
     */
    public function execute(SchoolClass $class, array $expectedPending, string $expectedFingerprint, string $operation, User $recorder): int
    {
        return DB::transaction(function () use ($class, $expectedPending, $expectedFingerprint, $operation, $recorder): int {
            HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->firstOrFail();

            if ($this->history->operationAlreadyApplied($class, $operation)) {
                return 0;
            }

            $pending = $this->results->pendingImprovementDecisions($class);
            $pendingUlids = array_keys($pending);
            sort($pendingUlids);
            $expected = array_values(array_unique($expectedPending));
            sort($expected);

            // Não basta a lista de pendentes ser a mesma: uma nota corrigida noutra janela pode mudar a
            // consequência do zero (aprovado → segue para exame). Qualquer mudança no estado recusa.
            if ($pendingUlids !== $expected || ! hash_equals($this->results->improvementClosingFingerprint($class), $expectedFingerprint)) {
                throw ValidationException::withMessages([
                    'conclude' => __('A situação das melhorias mudou desde que abriu a pré-visualização. Reveja os números e confirme outra vez.'),
                ]);
            }

            foreach ($pending as $enrollment) {
                HigherEducationImprovement::create([
                    'class_id' => $class->id,
                    'enrollment_id' => $enrollment->id,
                    'value' => '0.00',
                    'justification' => __(self::JUSTIFICATION),
                    'recorded_by' => $recorder->id,
                ]);

                $this->history->record($class, $recorder, $operation, [
                    'subject' => HigherEducationScoreEvent::SUBJECT_IMPROVEMENT,
                    'enrollment_id' => $enrollment->id,
                    'action' => HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO,
                    'new_value' => '0.00',
                    'justification' => __(self::JUSTIFICATION),
                ]);
            }

            return count($pending);
        });
    }
}
