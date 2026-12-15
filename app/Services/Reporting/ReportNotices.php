<?php

namespace App\Services\Reporting;

use App\Models\AssessmentMoment;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;

/**
 * O QUE UM RELATÓRIO DIZ SOBRE SI PRÓPRIO, por baixo do título: de que dia são os dados e, numa
 * síntese com escolha, que é parcial (docs/domain-model.md §10.8 e §10.17).
 *
 * A DATA DOS DADOS É A DA LEITURA, não a de hoje: um rascunho feito há duas semanas diz os
 * números de há duas semanas até alguém o atualizar. ComposeReport regista-a (`recordReading`)
 * nas opções do relatório, sem coluna nova, e à parte as secções geradas de novo noutro dia.
 *
 * AO FINALIZAR, as frases ficam CONGELADAS no documento (`notices`) e é de lá que o PDF e o Word as
 * leem. Um documento finalizado antes disto não as tem e não se reescreve: só o ecrã as diz.
 */
final class ReportNotices
{
    public const READ_ON = 'data_read_on';

    public const SECTIONS_READ_ON = 'sections_read_on';

    /** A escolha de medidas e objetivos de uma síntese: `['measures' => list|null, 'goals' => list|null]`. */
    public const SELECTION = 'selection';

    /**
     * As opções com a leitura de agora: de todas as secções, ou só de uma (`$sectionKey`).
     *
     * @return array<string, mixed>
     */
    public function recordReading(Report $report, ?string $sectionKey = null): array
    {
        $options = $report->options ?? [];
        $today = $this->today();

        if ($sectionKey === null) {
            unset($options[self::SECTIONS_READ_ON]);

            return [...$options, self::READ_ON => $today];
        }

        if (($options[self::READ_ON] ?? null) !== $today) {
            $options[self::SECTIONS_READ_ON] = [...(array) ($options[self::SECTIONS_READ_ON] ?? []), $sectionKey => $today];
        }

        return $options;
    }

    /**
     * As linhas para o PDF e o Word: as de agora num rascunho; as congeladas num finalizado.
     *
     * @return list<string>
     */
    public function forDocument(Report $report): array
    {
        return $report->isFinalized() ? $this->frozen($report) : $this->draft($report);
    }

    /**
     * As linhas para o ecrã: as do documento e, num finalizado que não as traz, a que se pode
     * afirmar sem o reescrever.
     *
     * @return list<string>
     */
    public function forScreen(Report $report): array
    {
        $lines = $this->forDocument($report);

        if ($lines !== [] || ! $report->isFinalized() || $report->finalized_at === null) {
            return $lines;
        }

        return ['Emitido a '.W::date($this->day($report->finalized_at)).', com os dados registados até essa data.'];
    }

    /**
     * O que fica no documento ao finalizar.
     *
     * @return list<string>
     */
    public function atFinalization(Report $report): array
    {
        $today = $this->today();
        $read = $report->option(self::READ_ON);
        $sections = $this->laterSections($report);
        $moment = $this->momentOf($report);

        if ($moment !== null) {
            // M5: os resultados vêm do momento; o resto lê-se no dia e fica limitado ao intervalo.
            return $this->lines($report, $this->aroundTheMoment($report, $moment, is_string($read) ? $read : $today, $sections), 'Emitido a '.W::date($today).', com base no momento consolidado «'.$moment->label.'» (versão '.$moment->version.').');
        }

        $data = match (true) {
            ! is_string($read) => 'com os dados registados até essa data.',
            $read === $today && $sections === null => 'com os dados dessa data.',
            default => 'com os dados de '.W::date($read).($sections ?? '').'.',
        };

        return $this->lines($report, 'Emitido a '.W::date($today).', '.$data);
    }

    /**
     * @return list<string>
     */
    private function draft(Report $report): array
    {
        $read = $report->option(self::READ_ON);
        $moment = $this->momentOf($report);

        if ($moment !== null) {
            return $this->lines(
                $report,
                $this->aroundTheMoment($report, $moment, is_string($read) ? $read : $this->day($report->created_at), $this->laterSections($report)),
                'Com base no momento consolidado «'.$moment->label.'», de '.W::date($moment->reference_date->toDateString()).' (versão '.$moment->version.').',
            );
        }

        return $this->lines($report, is_string($read)
            ? 'Calculado com os dados de '.W::date($read).$this->laterSections($report).'.'
            // Um rascunho anterior ao registo da data: só se sabe que não é mais antigo do que ele.
            : 'Calculado com dados de '.W::date($this->day($report->created_at)).' ou de data posterior.');
    }

    /**
     * @return list<string>
     */
    private function lines(Report $report, string $data, ?string $origin = null): array
    {
        $interim = $report->scope_kind === ReportScopeKind::Interim ? $report->interimAssessment : null;

        return array_values(array_filter([
            // A origem dos resultados de um relatório sobre um momento consolidado (M5).
            $origin,
            // Os resultados vêm da fotografia guardada; o resto (registos, medidas) lê-se no dia.
            $interim === null ? null : "Resultados da avaliação intercalar «{$interim->name}», de ".W::date($interim->reference_date->toDateString()).', tal como ficaram guardados.',
            $data,
            $report->option(self::SELECTION) === null ? null : 'Síntese parcial: inclui só as medidas e os objetivos escolhidos por quem a preparou.',
        ]));
    }

    private function momentOf(Report $report): ?AssessmentMoment
    {
        return $report->scope_kind === ReportScopeKind::Moment ? $report->assessmentMoment : null;
    }

    /**
     * O que se lê no dia, num relatório sobre um momento: registos, medidas, assiduidade e aulas,
     * limitados ao intervalo do momento (D3).
     */
    private function aroundTheMoment(Report $report, AssessmentMoment $moment, string $read, ?string $sections): string
    {
        $window = app(MomentReportBasis::class)->window($moment);

        return 'Registos, medidas, assiduidade e aulas lidos com os dados de '.W::date($read).($sections ?? '')
            .', no intervalo de '.W::date($window[0]).' a '.W::date($window[1]).'.';
    }

    private function laterSections(Report $report): ?string
    {
        $later = array_values(array_filter((array) $report->option(self::SECTIONS_READ_ON, []), 'is_string'));

        if ($later === []) {
            return null;
        }

        $count = count($later);

        return $count === 1
            ? ', e uma secção com os de '.W::date($later[0])
            : ", e {$count} secções com dados posteriores, até ".W::date(max($later));
    }

    /**
     * @return list<string>
     */
    private function frozen(Report $report): array
    {
        return array_values(array_filter((array) data_get($report->document, 'notices', []), 'is_string'));
    }

    private function today(): string
    {
        return app(CurrentOrganization::class)->get()->today()->toDateString();
    }

    private function day(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(app(CurrentOrganization::class)->get()->today()->getTimezone())->toDateString();
    }
}
