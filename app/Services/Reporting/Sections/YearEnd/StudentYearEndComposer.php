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
 *
 * SÓ O QUE DIZ RESPEITO A ESTE ALUNO. De uma retificação do encerramento, o aluno só vê
 * uma frase se foi ele o afetado — e então só as suas próprias alterações. Quem não foi
 * afetado lê apenas a proveniência, sem qualquer sugestão de que o seu resultado mudou.
 * O motivo da retificação nunca entra (é do histórico interno e pode citar outros alunos).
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
                'Este aluno não tem avaliação contínua registada no encerramento do ano letivo.',
                [ContentSource::Classification],
            );
        }

        $provenance = (array) $yearEnd['provenance'];
        $scaleKind = $provenance['scale_kind'] ?? null;
        $original = is_array($yearEnd['original'] ?? null) ? $yearEnd['original'] : null;

        // ANTES de qualquer frase sobre a retificação: o que é deste aluno, e só isso.
        $ownDifferences = array_values(array_filter(
            (array) ($original['differences'] ?? []),
            fn (array $difference): bool => (int) $difference['enrollment_id'] === $enrollmentId,
        ));
        $ownLaterChange = collect((array) ($yearEnd['later_changes'] ?? []))
            ->first(fn (array $change): bool => (int) $change['enrollment_id'] === $enrollmentId);

        $rectifiedForThisStudent = $original !== null && $ownDifferences !== [];

        // PRIMEIRO O RESULTADO, NA VERSÃO EM QUE SE ESTÁ E COM A DATA: «No encerramento do ano letivo (16/06/2027),
        // … era de» ou «Na versão retificada do encerramento do ano letivo (22/06/2027), … é de». A data da frase
        // diz a origem; a proveniência não se repete noutra frase.
        $stage = YearEndWriting::stage($provenance);
        $paragraphs = [
            implode(' ', [
                ($student['value'] ?? null) === null
                    ? $stage.', a avaliação contínua do aluno '.YearEndWriting::tense($provenance, 'não tinha', 'não tem').' resultado.'
                    : $stage.', a avaliação contínua do aluno '.YearEndWriting::tense($provenance, 'era', 'é').' de '.YearEndWriting::percentage($student['value']).'.',
                ...$this->decisionSentences($student, $scaleKind, $provenance),
            ]),
        ];

        // Só quando a retificação tocou ESTE aluno: que o foi, quando, e onde está o que mudou.
        if ($rectifiedForThisStudent) {
            $paragraphs[] = YearEndWriting::studentRectification($original);
        }

        // OS DOMÍNIOS SEM RESULTADO numa frase, e não em linhas de travessões: a ausência de avaliação
        // diz-se como ausência, nunca como um desempenho.
        $domainsWithout = array_values(array_map(
            fn (array $domain): string => (string) $domain['name'],
            array_filter((array) ($student['domains'] ?? []), fn (array $domain): bool => ($domain['value'] ?? null) === null),
        ));
        if ($domainsWithout !== []) {
            $last = array_pop($domainsWithout);
            $paragraphs[] = 'Sem resultado em '.($domainsWithout === [] ? $last : implode(', ', $domainsWithout).' e '.$last).'.';
        }

        if (is_array($ownLaterChange)) {
            $paragraphs[] = YearEndWriting::studentLaterChange($ownLaterChange, $scaleKind, $context->generatedOn);
        }

        $changes = [];
        foreach ($ownDifferences as $difference) {
            foreach ((array) $difference['changes'] as $change) {
                $changes[] = [
                    YearEndWriting::fieldLabel((string) $change['field']),
                    YearEndWriting::changeValue((string) $change['field'], $change['original'], $scaleKind),
                    YearEndWriting::changeValue((string) $change['field'], $change['current'], $scaleKind),
                ];
            }
        }

        // SÓ AS COLUNAS QUE DIZEM ALGO: sem pesos declarados a coluna do peso seria «Não definido» em todas
        // as linhas, e se todas as unidades contaram a coluna «Contou» seria «sim» em todas.
        $weightsDeclared = (bool) $provenance['weights_declared'];
        // Uma unidade «Sem resultado» já diz que não contou: a coluna só aparece quando uma unidade COM
        // resultado não contou.
        $allCounted = collect((array) ($student['units'] ?? []))->every(fn (array $unit): bool => (bool) ($unit['counted'] ?? false) || ($unit['value'] ?? null) === null);

        $domainDecisions = collect((array) ($student['domains'] ?? []))->contains(fn (array $domain): bool => is_array($domain['decision'] ?? null) && YearEndWriting::isConfirmed($domain['decision']));

        $unitHeaders = [YearEndWriting::unitNoun($provenance, capital: true), ...($weightsDeclared ? ['Peso'] : []), 'Resultado', ...($allCounted ? [] : ['Contou'])];
        $unitRows = array_map(
            fn (array $unit): array => [
                W::cell((string) $unit['label']),
                ...($weightsDeclared ? [YearEndWriting::weight($unit['weight_percent'] ?? null, true, (bool) ($unit['counted'] ?? false))] : []),
                YearEndWriting::percentage($unit['value'] ?? null),
                ...($allCounted ? [] : [($unit['counted'] ?? false) ? 'sim' : 'não']),
            ],
            (array) ($student['units'] ?? []),
        );

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            W::table('Contribuição de cada '.YearEndWriting::unitNoun($provenance), $unitHeaders, $unitRows),
            // Sem nenhuma decisão por domínio confirmada, a coluna seria «Por confirmar» em todas as linhas.
            W::table('Por domínio', ['Domínio', 'Avaliação contínua', 'Proposta', ...($domainDecisions ? ['Classificação no encerramento'] : [])], array_map(
                fn (array $domain): array => [
                    W::cell((string) $domain['name']),
                    YearEndWriting::percentage($domain['value'] ?? null),
                    ($domain['value'] ?? null) === null && ($domain['proposal'] ?? null) === null ? '—' : YearEndWriting::proposal($domain, $scaleKind),
                    ...($domainDecisions ? [YearEndWriting::decision($domain, $scaleKind)] : []),
                ],
                array_values(array_filter((array) ($student['domains'] ?? []), fn (array $domain): bool => ($domain['value'] ?? null) !== null)),
            )),
            W::table('Alterações face à versão original', ['Campo', 'Versão original', 'Esta versão'], $changes),
        ]));
    }

    /**
     * @param  array<string, mixed>  $student
     * @param  array<string, mixed>  $provenance
     * @return list<string>
     */
    protected function decisionSentences(array $student, ?string $scaleKind, array $provenance = []): array
    {
        $proposal = YearEndWriting::proposal($student, $scaleKind);
        $hasProposal = $proposal !== YearEndWriting::UNAVAILABLE;
        $decision = $student['decision'] ?? null;
        $was = YearEndWriting::tense($provenance, 'era', 'é');

        if (is_array($decision) && YearEndWriting::isConfirmed($decision)) {
            $final = YearEndWriting::decisionValue($decision, $scaleKind);

            if ($final === null) {
                return ['A classificação final '.YearEndWriting::tense($provenance, 'estava', 'está').' confirmada pelo professor, mas o seu valor não ficou registado.'];
            }

            // UMA DECISÃO DIFERENTE DA PROPOSTA mostra as duas: a proposta do sistema e a decisão do professor.
            return [$hasProposal && $proposal !== $final
                ? 'A classificação proposta '.$was.' '.$proposal.'; a classificação final atribuída pelo professor foi '.$final.'.'
                : 'A classificação final atribuída pelo professor foi '.$final.'.'];
        }

        return [
            YearEndWriting::tense($provenance, 'À data do encerramento, a classificação final ainda não estava confirmada pelo professor.', 'Nesta versão, a classificação final não está confirmada pelo professor.')
                .($hasProposal ? ' A classificação proposta '.$was.' '.$proposal.'.' : ''),
        ];
    }
}
