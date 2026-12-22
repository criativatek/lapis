<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Avaliação contínua do ano (registada no encerramento)» — de um aluno.
 *
 * O valor, a proposta e a decisão são os que o encerramento guardou. Uma decisão por
 * confirmar nunca se apresenta como classificação final; um aluno que não está na
 * síntese não ganha leitura reconstruída — diz-se que não a tem.
 */
class StudentYearEndComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::StudentYearEnd;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $yearEnd = $context->fact('year_end');

        if (! is_array($yearEnd)) {
            return ComposedSection::empty();
        }

        if (! ($yearEnd['available'] ?? false)) {
            $sentence = YearEndWriting::unavailable($yearEnd['reason'] ?? null);

            return $sentence === null ? ComposedSection::empty() : ComposedSection::of($sentence, [ContentSource::Classification]);
        }

        $enrollmentId = (int) $context->report->enrollment_id;
        $student = collect((array) $yearEnd['students'])->first(fn (array $row): bool => (int) $row['enrollment_id'] === $enrollmentId);

        if (! is_array($student)) {
            return ComposedSection::of(
                'Este aluno não tem avaliação contínua registada no encerramento do ano; nada foi reconstruído a partir dos dados de hoje.',
                [ContentSource::Classification],
            );
        }

        $provenance = (array) $yearEnd['provenance'];
        $original = is_array($yearEnd['original'] ?? null) ? $yearEnd['original'] : null;

        $paragraphs = [
            'Informação lida do momento '.W::quote((string) $provenance['label']).', versão '.(int) $provenance['version']
                .', de '.W::date($provenance['reference_date']).'. Não foi recalculada.',
            ($student['value'] ?? null) === null
                ? 'No encerramento, a avaliação contínua deste aluno não tinha resultado.'
                : 'No encerramento, a avaliação contínua deste aluno era de '.YearEndWriting::percentage($student['value']).'.',
            ...$this->decisionSentences($student),
        ];

        if ($original !== null) {
            array_push($paragraphs, ...YearEndWriting::rectificationParagraphs($original));
        }

        $changes = [];
        foreach ((array) ($original['differences'] ?? []) as $difference) {
            if ((int) $difference['enrollment_id'] !== $enrollmentId) {
                continue;
            }

            foreach ((array) $difference['changes'] as $change) {
                $changes[] = [
                    YearEndWriting::fieldLabel((string) $change['field']),
                    YearEndWriting::changeValue((string) $change['field'], $change['original']),
                    YearEndWriting::changeValue((string) $change['field'], $change['current']),
                ];
            }
        }

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            W::table('Contribuição de cada unidade', ['Unidade', 'Peso', 'Resultado', 'Contou'], array_map(
                fn (array $unit): array => [
                    W::cell((string) $unit['label']),
                    YearEndWriting::weight($unit['weight_percent'] ?? null, (bool) $provenance['weights_declared']),
                    YearEndWriting::percentage($unit['value'] ?? null),
                    ($unit['counted'] ?? false) ? 'sim' : 'não',
                ],
                (array) ($student['units'] ?? []),
            )),
            W::table('Por domínio', ['Domínio', 'Avaliação contínua', 'Proposta', 'Decisão'], array_map(
                fn (array $domain): array => [
                    W::cell((string) $domain['name']),
                    YearEndWriting::percentage($domain['value'] ?? null),
                    YearEndWriting::proposal($domain),
                    YearEndWriting::decision($domain),
                ],
                (array) ($student['domains'] ?? []),
            )),
            W::table('Alterações face à versão original', ['Campo', 'Versão original', 'Esta versão'], $changes),
        ]));
    }

    /**
     * @param  array<string, mixed>  $student
     * @return list<string>
     */
    protected function decisionSentences(array $student): array
    {
        $proposal = YearEndWriting::proposal($student);
        $decision = $student['decision'] ?? null;

        if (is_array($decision) && YearEndWriting::isConfirmed($decision)) {
            return [
                ...($proposal === '—' ? [] : ['A proposta registada era '.$proposal.'.']),
                'A decisão do professor, confirmada no encerramento, foi '.YearEndWriting::decision($student).'.',
            ];
        }

        return ['A classificação final não estava confirmada no encerramento'
            .($proposal === '—' ? '.' : '; a proposta era '.$proposal.'.')];
    }
}
