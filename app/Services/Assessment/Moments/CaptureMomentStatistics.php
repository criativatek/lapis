<?php

namespace App\Services\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\SchoolClass;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildStatisticsSnapshot;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * A LEITURA ESTATÍSTICA DA TURMA, congelada no momento da consolidação (M5, D1).
 *
 * NENHUM CÁLCULO NOVO. Lê-se BuildClassStatistics — o mesmo motor que a Estatística
 * e a Pauta usam — com o MESMO corte com que a Pauta final é capturada (nenhum: lê o
 * estado do dia da consolidação), e o resultado é guardado com a forma exata da
 * fotografia de uma avaliação intercalar (BuildStatisticsSnapshot). Um relatório
 * sobre o momento lê depois este documento e nunca volta ao motor.
 *
 * NUNCA INVENTA. Se a leitura não puder ser feita (turma sem perfil, sem unidade
 * legível, erro inesperado), devolve null e o momento cria-se na mesma, sem ela,
 * como a síntese do final do ano: a interface diz que não ficou guardada.
 *
 * Não se usa em momentos de intervalo próprio (a leitura de um intervalo não é a
 * de uma unidade) nem em intercalares (a fotografia da intercalar já é a leitura).
 */
class CaptureMomentStatistics
{
    public function __construct(
        protected BuildClassStatistics $statistics,
        protected BuildStatisticsSnapshot $snapshots,
    ) {}

    /**
     * @return array{statistics: array<string, mixed>, hash: string}|null
     */
    public function capture(SchoolClass $class, AcademicPeriod $period, Carbon $referenceDate): ?array
    {
        try {
            $read = $this->statistics->for($class, $period);

            if (($read['selected_period'] ?? null) === null) {
                return null;
            }

            $document = $this->snapshots->for($class, $period, $referenceDate, $read);
        } catch (Throwable) {
            return null;
        }

        return ['statistics' => $document, 'hash' => CanonicalPayload::hash($document)];
    }
}
