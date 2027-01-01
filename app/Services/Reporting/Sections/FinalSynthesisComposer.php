<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Models\ReportType;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\YearEnd\YearEndWriting;

/**
 * «Síntese final».
 *
 * A RECAP IS NOT A CONCLUSION. On the Base plan this section restates, in one
 * paragraph, the three things the reader most needs to leave with — the scope,
 * the headline figure and the success rate — and adds nothing that was not
 * already established above. It does not decide whether the period «correu
 * bem»; that is a judgement, and the plan that allows judgements is a different
 * one (§4, §6).
 *
 * THE PERSPECTIVE FOR THE PERIOD AHEAD IS THE TEACHER'S SENTENCE, not the
 * system's. Where they wrote one it is carried through verbatim and attributed
 * to `teacher_input`; where they did not, the paragraph simply ends.
 *
 * Shared by every report type: what it recaps differs, the rule does not.
 */
class FinalSynthesisComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::FinalSynthesis;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $note = $this->clean($context->input('final_note'));
        $recap = $this->recap($context);

        if ($recap === null && $note === null) {
            return ComposedSection::empty();
        }

        $sources = [$context->isYearEnd() ? ContentSource::Classification : ContentSource::Statistics];

        if ($note !== null) {
            $sources[] = ContentSource::TeacherInput;
        }

        return ComposedSection::of(
            Phrase::body([$recap, $note === null ? null : Phrase::terminate($note)]),
            $sources,
        );
    }

    protected function recap(ReportContext $context): ?string
    {
        // NUM RELATÓRIO DO FIM DO ANO, o resultado anual é a avaliação contínua que o encerramento
        // guardou — nunca uma média estatística de um período. Sem ela, a síntese não tem resultados.
        if ($context->isYearEnd()) {
            return $context->report->type === ReportType::Student
                ? $this->studentYearEndRecap($context)
                : $this->classYearEndRecap($context);
        }

        return $context->report->type === ReportType::Student
            ? $this->studentRecap($context)
            : $this->classRecap($context);
    }

    /**
     * A turma, no fim do ano: só contagens do que o encerramento guardou — quantos alunos têm
     * avaliação contínua anual, quantas classificações finais estão confirmadas e como se
     * distribuem pela designação da escala. Nenhuma média da turma, nenhuma fórmula nova.
     */
    protected function classYearEndRecap(ReportContext $context): ?string
    {
        $yearEnd = $context->fact('year_end');

        if (! is_array($yearEnd) || ! ($yearEnd['available'] ?? false)) {
            return null;
        }

        $students = array_values((array) ($yearEnd['students'] ?? []));

        if ($students === []) {
            return null;
        }

        $scaleKind = $yearEnd['provenance']['scale_kind'] ?? null;
        $distribution = YearEndWriting::confirmedDistribution($students, $scaleKind);
        $confirmed = array_sum($distribution);

        // O indicador anual da turma, com a cobertura: nunca a média das classificações finais.
        $provenance = (array) ($yearEnd['provenance'] ?? []);
        $indicators = (array) ($yearEnd['indicators'] ?? []);
        $withoutResult = (int) ($indicators['without_value'] ?? 0) + (int) ($indicators['without_reading'] ?? 0);
        $mean = ($indicators['mean'] ?? null) === null ? null : 'A média da avaliação contínua anual da turma, que não é a média das classificações finais, '
            .YearEndWriting::tense($provenance, 'era', 'é').' de '.YearEndWriting::percentage($indicators['mean'])
            .' ('.W::count((int) $indicators['considered'], 'aluno considerado', 'alunos considerados')
            .($withoutResult > 0 ? '; '.W::count($withoutResult, 'aluno sem resultado', 'alunos sem resultado') : '')
            .((int) ($indicators['partial'] ?? 0) > 0 ? '; resultados parciais: '.W::count((int) $indicators['partial'], 'aluno', 'alunos') : '').').';

        $parts = [];
        foreach ($distribution as $label => $count) {
            $parts[] = $label.' ('.W::count($count, 'aluno', 'alunos').')';
        }

        return Phrase::paragraph([
            Phrase::sentence(
                'Em síntese, '.lcfirst(YearEndWriting::stage($provenance, withDate: false)).',',
                W::count(count($students), 'aluno '.YearEndWriting::tense($provenance, 'tinha', 'tem'), 'alunos '.YearEndWriting::tense($provenance, 'tinham', 'têm')),
                'avaliação contínua anual registada',
            ),
            $confirmed === 0
                ? 'Nenhuma classificação final '.YearEndWriting::tense($provenance, 'estava', 'está').' confirmada pelo professor.'
                : Phrase::sentence(
                    Phrase::count($confirmed, 'classificação final '.YearEndWriting::tense($provenance, 'estava', 'está').' confirmada', 'classificações finais '.YearEndWriting::tense($provenance, 'estavam', 'estão').' confirmadas', 'nenhuma', feminine: true),
                    'pelo professor:',
                    Phrase::items($parts),
                ),
            $mean,
        ]);
    }

    /**
     * O aluno, no fim do ano: a avaliação contínua anual e a classificação final confirmada — ou,
     * se não o estava, a proposta, dita como proposta.
     */
    protected function studentYearEndRecap(ReportContext $context): ?string
    {
        $yearEnd = $context->fact('year_end');

        if (! is_array($yearEnd) || ! ($yearEnd['available'] ?? false)) {
            return null;
        }

        $enrollmentId = (int) $context->report->enrollment_id;
        $student = collect((array) ($yearEnd['students'] ?? []))->first(fn (array $row): bool => (int) $row['enrollment_id'] === $enrollmentId);

        if (! is_array($student)) {
            return null;
        }

        $scaleKind = $yearEnd['provenance']['scale_kind'] ?? null;
        $value = $student['value'] ?? null;
        $decision = $student['decision'] ?? null;
        $final = is_array($decision) && YearEndWriting::isConfirmed($decision) ? YearEndWriting::decisionValue($decision, $scaleKind) : null;
        $proposal = YearEndWriting::proposal($student, $scaleKind);

        if ($value === null && $final === null) {
            return null;
        }

        // UMA SÓ FRASE: a secção anual já detalha; aqui fica o que o leitor leva consigo. Na versão em que se
        // está: o encerramento original no passado, uma versão retificada no presente.
        $provenance = (array) ($yearEnd['provenance'] ?? []);
        $continuous = $value === null ? null : 'a avaliação contínua anual '.YearEndWriting::tense($provenance, 'foi', 'é').' de '.YearEndWriting::percentage($value);
        $notYet = YearEndWriting::tense($provenance, 'ainda não estava', 'não está');
        $grade = match (true) {
            $final !== null => 'a classificação final atribuída pelo professor foi '.$final,
            $proposal !== YearEndWriting::UNAVAILABLE => 'a classificação proposta, '.$proposal.', '.$notYet.' confirmada pelo professor',
            default => 'a classificação final '.$notYet.' confirmada pelo professor',
        };

        return 'Em síntese, '.lcfirst(YearEndWriting::stage($provenance, withDate: false)).', '.($continuous === null ? $grade : $continuous.($final !== null ? ' e ' : '; ').$grade).'.';
    }

    /**
     * The individual recap: their figure and their grade, in that order — the
     * two things a reader has to leave with, and the two the sections above
     * were careful to keep apart.
     */
    protected function studentRecap(ReportContext $context): ?string
    {
        $student = $context->fact('student');

        if (! is_array($student)) {
            return null;
        }

        $average = Phrase::percentage($student['primary_average'] ?? null);
        $assigned = $student['assigned'] ?? null;
        $grade = is_array($assigned) ? ($assigned['label'] ?? $assigned['code'] ?? null) : null;

        // Só a falta da leitura PRINCIPAL: faltar neste período não é ter faltado no acumulado.
        $absent = ($student['primary_full_absence'] ?? null) !== null;

        if ($absent) {
            return Phrase::sentence(
                'Em síntese,',
                $context->whenClause(),
                'o aluno faltou aos elementos de avaliação',
                $average === null ? null : ', com um resultado de '.$average.' por aplicação da regra das faltas',
                $grade === null ? null : '; a classificação atribuída é '.$grade,
            );
        }

        if ($average === null && $grade === null) {
            return null;
        }

        return Phrase::sentence(
            'Em síntese,',
            $context->whenClause(),
            'o aluno alcançou',
            $average === null ? null : 'um resultado de '.$average,
            $average !== null && $grade !== null ? 'e' : null,
            $grade === null ? null : 'a classificação de '.$grade,
        );
    }

    protected function classRecap(ReportContext $context): ?string
    {
        $summary = $context->fact('summary');

        if (! is_array($summary)) {
            return null;
        }

        $average = Phrase::percentage($summary['primary_average'] ?? null);
        $success = is_array($summary['success'] ?? null) ? $summary['success'] : [];
        $placed = (int) ($success['placed'] ?? 0);
        $without = (int) ($success['without_classification'] ?? 0);
        $rate = Phrase::percentage($success['rate'] ?? null);

        // A TAXA LEVA A COBERTURA CONSIGO. «Uma taxa de sucesso de 100%» com dois de
        // nove alunos classificados é verdadeira e engana quem só lê a última página:
        // a «Síntese da avaliação global» já fazia a ressalva, a síntese final não
        // (ensaio transversal de 31/12/2026). O valor não muda; muda o que o rodeia.
        $coverage = $without > 0
            ? ', calculada apenas sobre '
                .Phrase::count($placed, 'aluno com classificação atribuída', 'alunos com classificação atribuída')
                .' ('.Phrase::count($without, 'aluno ainda sem classificação', 'alunos ainda sem classificação').')'
            : '';

        // Nothing to recap is not a paragraph saying there is nothing to
        // recap — the sections above already said so, once (§41).
        if ($average === null && $placed === 0) {
            return null;
        }

        $headline = Phrase::sentence(
            'Em síntese,',
            $context->whenClause(),
            $average === null
                ? null
                : 'a turma alcançou um resultado médio de '.$average,
            $average !== null && $placed > 0 ? 'e' : null,
            $placed === 0 || $rate === null
                ? null
                : 'uma taxa de sucesso de '.$rate.$coverage,
        );

        // THREE SENTENCES AT MOST, AND EACH ONE OMISSIBLE ON ITS OWN. Nothing
        // here is computed: every figure was established by a section above,
        // and what this adds is that they finally stand together — which is
        // what a reader who turns to the last page is looking for. A class with
        // one domain, none, or no previous period gets a shorter synthesis, not
        // a broken sentence (§9).
        return Phrase::paragraph([
            $headline,
            $this->domainsSentence($context),
            $this->progressionSentence($context),
        ]);
    }

    /**
     * The domain that came out highest and the one that came out lowest.
     *
     * ONLY WHERE THERE ARE TWO OF THEM AND THEY DIFFER. Naming a single domain
     * as both extremes is true and absurd; naming two domains that tied is a
     * distinction the numbers do not make. Domains with no figure are not
     * extremes of anything and are left out (§41).
     *
     * NO READING OF WHAT THE GAP MEANS. Which domain went best is a fact; why,
     * and what to do about it, are not in this application's gift (§16).
     */
    protected function domainsSentence(ReportContext $context): ?string
    {
        $facts = $context->fact('domains');
        $accumulated = $context->fact('primary.kind') === 'accumulated';

        $rows = [];

        foreach (is_array($facts) ? $facts : [] as $domain) {
            if (! is_array($domain)) {
                continue;
            }

            $value = $accumulated
                ? ($domain['accumulated_average'] ?? $domain['period_average'] ?? null)
                : ($domain['period_average'] ?? null);

            $label = trim((string) ($domain['label'] ?? ''));

            if ($label === '' || $value === null || ! is_numeric((string) $value)) {
                continue;
            }

            $rows[] = ['label' => $label, 'value' => (float) $value];
        }

        if (count($rows) < 2) {
            return null;
        }

        usort($rows, fn (array $a, array $b) => $b['value'] <=> $a['value']);

        $highest = $rows[0];
        $lowest = $rows[count($rows) - 1];

        // A tie is not an extreme.
        if ($highest['value'] === $lowest['value']) {
            return null;
        }

        return Phrase::sentence(
            $highest['label'],
            'é o domínio com melhor resultado médio',
            '('.Phrase::percentage((string) $highest['value']).')',
            ', enquanto',
            $lowest['label'],
            'apresenta o valor mais baixo',
            '('.Phrase::percentage((string) $lowest['value']).')',
        );
    }

    /**
     * How many of the students who could be compared moved forward.
     *
     * THE DENOMINATOR IS THE COMPARABLE ONES, never the class. A student with
     * no previous result did not fail to progress — they have nothing to
     * progress from, and folding them in would understate the movement (§41).
     * Where nobody is comparable there is no sentence at all: silence is the
     * honest answer, not «nenhum aluno progrediu».
     */
    protected function progressionSentence(ReportContext $context): ?string
    {
        $evolution = $context->fact('evolution');

        if (! is_array($evolution)) {
            return null;
        }

        $comparable = (int) ($evolution['comparable'] ?? 0);

        if ($comparable === 0) {
            return null;
        }

        $progressed = (int) ($evolution['progressed'] ?? 0);

        // Spelled, because a ratio inside a sentence is prose and not a figure
        // (§19). And «todos» where it is all of them: «seis dos seis» is a
        // hedge, and a class where everybody moved forward should say so.
        $who = match (true) {
            $progressed === 0 => 'nenhum dos '.Phrase::spelled($comparable).' alunos',
            $progressed === $comparable => 'os '.Phrase::spelled($comparable).' alunos',
            default => Phrase::spelled($progressed).' dos '.Phrase::spelled($comparable).' alunos',
        };

        return Phrase::sentence(
            'Face ao momento anterior,',
            $who,
            'com resultados comparáveis',
            $progressed === 1 || $progressed === 0 ? 'progrediu' : 'progrediram',
        );
    }

    protected function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : $text;
    }
}
