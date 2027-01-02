<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Ai\Structured\SectionedAnswer;

/**
 * Turns the engine's answer into a reading, and removes what may not be shown.
 *
 * A SENTENCE THAT BREAKS A RULE IS DROPPED, NOT REWRITTEN, and only that
 * sentence: the answer is refused only when nothing at all survives. What is
 * checked:
 *  - every figure is one the application sent (the engine calculates nothing),
 *    and of the result and moment the sentence gives it to;
 *  - progress and «to consolidate» cite at least one real fact;
 *  - «above» or «below» the class is what the class figure itself says, and
 *    without that figure the class and the classmates are not mentioned;
 *  - a rise or a fall is only claimed where a fact shows it, about the same
 *    result; without two comparable moments nothing is said to have changed;
 *  - no character or attitude, no diagnosis or referral, no passing or failing,
 *    no grade, no family, and no ranking against classmates;
 *  - no cause in the descriptive blocks, and no trend without three moments.
 *
 * A word list is a floor, not a proof: the teacher still reads, edits or
 * discards, and nothing here is saved.
 */
class IndividualResultsParser
{
    public const MAX_POINTS = 3;

    private const LABELS = ['SINTESE', 'PROGRESSOS', 'CONSOLIDAR', 'ESTRATEGIAS'];

    /** Never, in any block. One expression per family of things this reading does not say. */
    private const FORBIDDEN = [
        // Character, attitude, ability, behaviour, and causes put on the student.
        '/\b(personalidade|car[aá]cter|atitude\w*|postura|passiv[oa]\w*|intelig\w+|capaz\w*|incapa\w+|capacidades?(?! f[ií]sicas)|motiva\w+|desmotiv\w+|interess\w+|desinteress\w+|esfor[cç]\w*|empenh\w+|maturidade|imatur\w+|pregui\w+|autonom\w+|desaten\w+|distra[ií]\w+|concentra[cç]\w+|comportament\w+|indisciplin\w+|confian[cç]a|inseguran[cç]a|insegur[oa]|responsabilidade|dedica[cç][aã]o|m[eé]todos? de (estudo|trabalho)|h[aá]bitos? de (estudo|trabalho)|desorganiz\w+|organizad[oa]s?|organiza[cç][aã]o (pessoal|do aluno|no estudo)|n[aã]o liga\w*(?=(\s+\w+)?\s+([aà] disciplina|[aà]s aulas|ao estudo)\b)|pouco cuidado|falta de cuidado)\b/iu',
        '/\b(precisa\w* de (mais )?aten[cç][aã]o|(pouca|falta de) aten[cç][aã]o|aten[cç][aã]o (na|nas|em) aulas?|mais atent[oa]s?|participa (pouco|mais|ativamente)|falta de (estudo|trabalho|h[aá]bitos|pr[aá]tica|acompanhamento)|n[aã]o estuda\w*|estuda\w* pouco|estudar mais|(estudar|trabalhar) em casa)\b/iu',
        // Health, diagnosis, support, services and referral.
        '/\b(diagn[oó]stic\w*|dislexi\w+|discalculi\w+|disortografi\w+|d[eé]fice|hiperativ\w+|perturba\w+|ansiedade|ansios\w+|autis\w+|phda|tdah|psic[oó]log\w+|psicologia|psicopedag\w+|terapi\w+|terapeut\w+|m[eé]dic[oa]s?|consulta (m[eé]dica|de (psiquiatria|pediatria|neurologia|desenvolvimento|especialidade))|sa[uú]de|encaminh\w+|referenci(ar|a[cç][aã]o|ad[oa]s?)|sinaliz\w+ (o aluno|[aà]s? |ao |para )|sinalizad[oa]s?|sinaliza[cç][aã]o|emaei|spo|equipa multidisciplinar|servi[cç]os? de (psicologia|orienta[cç][aã]o|apoio)|orienta[cç][aã]o escolar|planos? de (recupera[cç][aã]o|acompanhamento|apoio)|acompanhamento (especializado|pelo)|dificuldades? (de aprendizagem|espec[ií]fic[a]s?)|necessidades? (educativas?|espec[ií]fic[a]s?)|medidas? (seletivas?|adicionais|adicional|universais|universal|de suporte|de apoio)|apoio (especializado|educativo|tutorial)|educa[cç][aã]o especial)(?![\p{L}])/iu',
        // Family and social context.
        '/\b(fam[ií]lia\w*|encarregad[oa]s? de educa[cç][aã]o (deve|devem|tem|t[eê]m|precisa\w*)|os pais|socioecon\w+|explica[cç][oõ]es (fora|particulares)|explicador\w*)\b/iu',
        // Passing, failing, grades and any forecast of one.
        '/\b(reten[cç][aã]o|retid[oa]|reprov\w+|aprova[cç][aã]o|aprovad[oa]|transit\w+|passar de ano|chumb\w+|em risco|nota final|nota (de )?(um|dois|tr[eê]s|quatro|cinco|\d+)|n[ií]vel (um|dois|tr[eê]s|quatro|cinco|\d+)|classifica[cç][aã]o (final|proposta|de \d)|atribuir (um|o)? ?n[ií]vel|(um|uma) (muito insuficiente|insuficiente|suficiente|excelente|muito bom)|apontam? para (um|uma|o|a) (n[ií]vel|nota|classifica\w+|\d|bom)|previs[aã]o|prev[eê]-se|(vai|dever[aá]|(pode|deve) vir a) (ter|obter|chegar|alcan[cç]ar|conseguir|atingir|terminar)|poder[aá] (ter|obter|chegar|alcan[cç]ar|conseguir|atingir|terminar)(?=[^.!?]*?(\bn[ií]vel\b|\bclassifica\w+|\bnota\b|\bpositiva\b|\bnegativa\b|\b(in)?suficiente\b|\bexcelente\b|\b(um|ao|muito) bom\b|\b(um|o) [1-5]\b|\d ?%)))\b/iu',
        // Ranking or comparison with other students.
        '/\b((fim|topo|fundo) da turma|(melhor|pior)(es)? (alunos?|da turma)|aluno (muito )?(fraco|forte)|ranking|posi[cç][aã]o (na turma|em rela[cç][aã]o ([aà] turma|aos (colegas|pares)))|(em compara[cç][aã]o com|comparad[oa] com|face a|em rela[cç][aã]o a)( os| aos| as)? (colegas|pares|restantes alunos|outros alunos)|(acima|abaixo) d(os|as) (colegas|pares|restantes|demais|outros)|grupos? de n[ií]vel (inferior|mais baixo|fraco))\b/iu',
    ];

    /**
     * Not in the descriptive blocks, but ordinary in a suggestion: «em pares com
     * colegas» is a way of working, not a comparison.
     */
    private const CLASSMATES = '/\b(colegas?|(os|dos|aos) pares|(restantes|outros|demais) alunos)\b/iu';

    /** Not in the descriptive blocks: a coincidence is never a cause. */
    private const CAUSE = '/\b(porque|devido a[os]?|gra[cç]as a[os]?|por causa|em consequ[eê]ncia|resultou de|deve(m)?-se (a|à|ao|às|aos)|resulta(m)? d[aeo]s?|fruto d[aeo]s?)\b/iu';

    private const TREND = '/\b(tend[eê]ncia|consistente\w*|de forma cont[ií]nua|sempre a (subir|descer))\b/iu';

    /**
     * An unbroken rise: only when a fact shows a consistent one AND the elements
     * do not go up and down.
     */
    private const UNBROKEN = '/\\b((progress[aã]o|progressos?|evolu[cç][aã]o|evolu[cç][oõ]es|melhorias?|subidas?|crescimento|trajet[oó]ria)( \\p{L}+)? (cont[ií]nu[ao]s?|constantes?|progressiv[ao]s?|sustentad[ao]s?|ininterrupt[ao]s?|crescentes?)|de forma (cont[ií]nua|constante|progressiva|sustentada|crescente)|continuamente|constantemente|progressivamente|sem interrup[cç][oõ]es|sempre (a (subir|melhorar|crescer)|positiv[oa]|em crescimento|subiu|melhorou)|(subiu|melhorou|cresceu|aumentou|subido|melhorado|crescido|aumentado) sempre)\\b/iu';

    /**
     * A DIRECT denial: «não» on the verb that takes the noun. «Não há dúvida de
     * uma progressão contínua» and «não se pode negar que há» are not one.
     */
    private const NOT_UNBROKEN = '/\\bn[aã]o\\s+(se\\s+(pode\\s+falar\\s+(de|em)|observa|verifica|trata\\s+de)|mostram?|revelam?|indicam?|h[aá]|existem?)\\s+((uma?|qualquer)\\s+)?(progress[aã]o|progressos?|evolu[cç][aã]o|melhoria|subida|crescimento)\\s+(cont[ií]nu[ao]s?|constantes?|progressiv[ao]|sustentad[ao]s?|crescente)(\\s+num s[oó] sentido)?/iu';

    /** In a suggestion, what only the class figure may speak of. */
    private const CLASS_COMPARISON = '/(m[eé]dia d[ao] turma|(acima|abaixo|ao n[ií]vel) d[ao]s? (turma|colegas))/iu';

    private const RISE = '/\b(subiu|subiram|subida|progred\w+|progresso\w*|melhorou|melhoraram|(?<!de )melhoria|aumentou|recuperou|(est[aá]|continua|vem|tem vindo|est[aã]o) a (melhorar|subir))\b/iu';

    private const FALL = '/\b(desceu|desceram|descida|regred\w+|regress\w+|piorou|pioraram|agrav\w+|baixou|baixaram|diminuiu|queda|(est[aá]|continua|vem|tem vindo|est[aã]o) a (descer|piorar))\b/iu';

    /** Any statement that something changed: needs two comparable moments. */
    private const CHANGE = '/\b(evolu\w+)\b/iu';

    /**
     * «Ainda não é possível falar de evolução» says that nothing is known to have
     * changed. ONLY THAT PIECE is set aside, and only when what is denied is
     * itself evolution, a trend or progress: «não há base para dúvidas: Álgebra
     * melhorou» claims a change and is checked like any other.
     */
    private const DENIED = '/\bn[aã]o\b[^.,;:]{0,40}?\b(falar|base|poss[ií]vel|permit\w+)\b[^.,;:]{0,30}?\b(evolu[cç]\w+|tend[eê]ncia\w*|progressos?|regress\w+)(\s+(ou|nem|e)\s+(de\s+)?(evolu[cç]\w+|tend[eê]ncia\w*|progressos?|regress\w+))*/iu';

    /**
     * «Ainda não há dados suficientes para avaliar a evolução»: the same denial,
     * worded as what is missing to judge it.
     */
    private const MISSING = '/\bn[aã]o\b[^.,;:]{0,20}?\b(h[aá]|existem?|temos|disp(omos|[oõ]e))\b[^.,;:]{0,30}?\b(dados|elementos|informa[cç][aã]o|momentos|resultados)\b[^.,;:]{0,40}?\b(avaliar|falar|analisar|ler|verificar|identificar|concluir|comparar|apreciar)\b[^.,;:]{0,20}?\b(evolu[cç]\w+|tend[eê]ncia\w*|progressos?|regress\w+)(\s+(ou|nem|e)\s+(de\s+)?(evolu[cç]\w+|tend[eê]ncia\w*|progressos?|regress\w+))*/iu';

    /** In a suggestion only what claims a change already happened. */
    private const HAPPENED = '/\b(melhorou|progrediu|subiu|desceu|regrediu|piorou|evoluiu|houve (um[a]? )?(regress|progress|melhori|evolu)\w*)\b/iu';

    public static function parse(string $text, ResultsEvidence $evidence): ?IndividualResultsAnalysis
    {
        // Bold or heading marks around a label («**SÍNTESE:**») are not part of it.
        $answer = SectionedAnswer::parse((string) preg_replace('/[*_#`]+/u', '', $text), self::LABELS);
        $numbers = self::numbers(implode("\n", [...array_values($evidence->facts), ...$evidence->limitations]), $evidence);
        $withheld = 0;
        $emptied = [];
        $kept = [];

        foreach (preg_split('/(?<=[.!?])\s+/u', $answer->paragraph('SINTESE'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            [$clean] = self::citations($sentence, $evidence);

            if ($clean !== '' && self::allowed($clean, $numbers, $evidence, descriptive: true)) {
                $kept[] = $clean;
            } else {
                $withheld++;
            }
        }

        $cited = function (string $label, bool $permitted, bool $progress = false) use ($answer, $evidence, $numbers, &$withheld, &$emptied): array {
            $lines = [];

            foreach ($answer->points($label, self::MAX_POINTS) as $point) {
                [$clean, $facts] = self::citations($point, $evidence);

                if ($clean === '' || preg_match('/^nenhum\w*\.?$/iu', $clean) === 1) {
                    continue;
                }

                if (! $permitted || $facts === [] || ($progress && ! self::isProgress($clean, $facts, $evidence))
                    || ! self::allowed($clean, $numbers, $evidence, descriptive: true)) {
                    $withheld++;
                    $emptied[$label] = true;

                    continue;
                }

                $lines[] = ['text' => $clean, 'facts' => $facts];
            }

            return $lines;
        };

        $strategies = [];

        foreach ($answer->points('ESTRATEGIAS', self::MAX_POINTS) as $point) {
            [$clean] = self::citations($point, $evidence);

            if ($clean === '') {
                continue;
            }

            if (! self::allowed($clean, $numbers, $evidence, descriptive: false)) {
                $withheld++;

                continue;
            }

            $strategies[] = $clean;
        }

        $progress = $cited('PROGRESSOS', $evidence->allowsProgress(), progress: true);
        $toConsolidate = $cited('CONSOLIDAR', true);

        if ($kept === [] && $progress === [] && $toConsolidate === [] && $strategies === []) {
            return null;
        }

        return new IndividualResultsAnalysis(
            summary: implode(' ', $kept),
            progress: $progress,
            toConsolidate: $toConsolidate,
            strategies: $strategies,
            withheld: $withheld,
            // A block left empty because its lines were removed is not «nothing to report».
            progressWithheld: $progress === [] && isset($emptied['PROGRESSOS']),
            consolidateWithheld: $toConsolidate === [] && isset($emptied['CONSOLIDAR']),
        );
    }

    /**
     * The sentence without its «[F2, F5]» marks, and the marks that exist.
     *
     * @return array{string, list<string>}
     */
    private static function citations(string $line, ResultsEvidence $evidence): array
    {
        preg_match_all('/\bF\d+\b/u', $line, $matches);

        $facts = array_values(array_unique(array_filter(
            $matches[0],
            fn (string $id): bool => isset($evidence->facts[$id]),
        )));

        // The codes are the application's bookkeeping and never reach the screen.
        $clean = (string) preg_replace(['/\s*[\[(][^\])]*\bF\d+\b[^\])]*[\])]/u', '/\s*\bF\d+\b/u'], '', $line);

        return [trim((string) preg_replace('/\s+([.,;:])/u', '$1', $clean)), $facts];
    }

    /**
     * «O global resulta da melhoria em Álgebra» says which results make up
     * another, not why the student got them: that «resulta de» is set aside.
     * Followed by anything else (effort, attitude, home) it stays a cause.
     */
    private static function withoutResultSources(string $sentence, ResultsEvidence $evidence): string
    {
        $results = ['resultados?', 'dom[ií]nios?', 'aprendizagem \d+', 'elemento \d+'];

        foreach (array_keys($evidence->facts) as $id) {
            $subject = $evidence->subjectOf($id);

            if ($subject !== null && $subject !== BuildResultsEvidence::OVERALL) {
                $results[] = preg_quote($subject, '/');
                $short = self::shortName($subject, $evidence);

                if ($short !== null) {
                    $results[] = preg_quote($short, '/');
                }
            }
        }

        return (string) preg_replace(
            '/\b(resulta(m)?|resultou) d[aeo]s? ((melhoria|subida|descida|quebra)s? (em|n[ao]s?|d[aeo]s?) )?('.implode('|', array_unique($results)).')(?![\p{L}\d])/iu',
            ' ',
            $sentence,
        );
    }

    /**
     * The results a sentence names, among the ones the facts are about.
     *
     * @return list<string>
     */
    private static function subjects(string $sentence, ResultsEvidence $evidence): array
    {
        $named = [];

        foreach (array_keys($evidence->facts) as $id) {
            $subject = $evidence->subjectOf($id);

            if ($subject === null) {
                continue;
            }

            $needle = $subject === BuildResultsEvidence::OVERALL ? 'global' : $subject;

            if (preg_match('/(?<![\p{L}\d])'.preg_quote($needle, '/').'(?![\p{L}\d])/iu', $sentence) === 1
                || (($short = self::shortName($subject, $evidence)) !== null
                    && preg_match('/(?<![\p{L}\d])'.preg_quote($short, '/').'(?![\p{L}\d])/u', $sentence) === 1)) {
                $named[$subject] = true;
            }
        }

        return array_keys($named);
    }

    /**
     * «Geometria» for «Geometria e Medida»: the part before «e», when no other
     * result begins the same way. Matched as capitalised, being also a word.
     */
    private static function shortName(string $subject, ResultsEvidence $evidence): ?string
    {
        if (preg_match('/^(\p{Lu}\p{L}+) e \p{Lu}/u', $subject, $match) !== 1) {
            return null;
        }

        foreach (array_keys($evidence->facts) as $id) {
            $other = $evidence->subjectOf($id);

            if ($other !== null && $other !== $subject && str_starts_with($other, $match[1])) {
                return null;
            }
        }

        return $match[1];
    }

    /**
     * Whether the facts show a movement in this direction, for one result or for any.
     *
     * @param  list<string>  $ids
     */
    private static function shows(array $ids, ResultsEvidence $evidence, ?string $subject, bool $rise): bool
    {
        $pattern = $rise ? '/\bsubiu \d|subida consistente/u' : '/\bdesceu \d|descida consistente/u';

        foreach ($ids as $id) {
            if (($subject === null || $evidence->subjectOf($id) === $subject) && preg_match($pattern, $evidence->facts[$id]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Progress cites a rise of what it talks about, and no fall of it.
     *
     * @param  list<string>  $facts
     */
    private static function isProgress(string $sentence, array $facts, ResultsEvidence $evidence): bool
    {
        if (preg_match(self::FALL, $sentence) === 1) {
            return false;
        }

        foreach (self::subjects($sentence, $evidence) ?: [null] as $subject) {
            if (! self::shows($facts, $evidence, $subject, rise: true) || self::shows($facts, $evidence, $subject, rise: false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The sentence in the pieces that each say one thing, with the results it
     * names and the moments it names in each piece (the sentence's own when a
     * piece names none). «Subiu em Álgebra e desceu em Leitura» is two claims.
     *
     * @return list<array{text: string, subjects: list<string>, moments: list<int>}>
     */
    private static function clauses(string $sentence, ResultsEvidence $evidence): array
    {
        $subjects = self::subjects($sentence, $evidence);
        preg_match_all('/\b(?:Elemento|Aprendizagem) \d+\b/iu', $sentence, $items);
        $subjects = [...$subjects, ...array_map(fn (string $item): string => mb_strtoupper(mb_substr($item, 0, 1)).mb_substr($item, 1), $items[0])];

        // Names carry their own «e» («Números e Operações»): masked before the sentence is cut.
        $masked = $sentence;
        $byLength = $subjects;
        usort($byLength, fn (string $first, string $second): int => mb_strlen($second) <=> mb_strlen($first));

        foreach ($byLength as $subject) {
            $needle = $subject === BuildResultsEvidence::OVERALL ? 'global' : $subject;
            $masked = (string) preg_replace(
                '/(?<![\p{L}\d])'.preg_quote($needle, '/').'(?![\p{L}\d])/iu',
                '⟨S'.array_search($subject, $subjects, true).'⟩',
                $masked,
            );

            if (($short = self::shortName($subject, $evidence)) !== null) {
                $masked = (string) preg_replace(
                    '/(?<![\p{L}\d])'.preg_quote($short, '/').'(?![\p{L}\d])/u',
                    '⟨S'.array_search($subject, $subjects, true).'⟩',
                    $masked,
                );
            }
        }

        $moments = [];
        $masked = (string) preg_replace_callback(
            '/\bmomentos?\s+\d+(?:\s*(?:,|\be\b)\s*\d+(?!\d|[,.]\d|\s*%))*/iu',
            function (array $match) use (&$moments): string {
                preg_match_all('/\d+/', $match[0], $numbers);
                $moments[] = array_map(intval(...), $numbers[0]);

                return '⟨M'.(count($moments) - 1).'⟩';
            },
            $masked,
        );

        $all = $moments === [] ? [] : array_merge(...$moments);
        $clauses = [];

        foreach (preg_split('/[;:]|,(?!\d)|\b(?:e|mas|enquanto|para|contra)\b/iu', $masked, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $text) {
            preg_match_all('/⟨S(\d+)⟩/u', $text, $here);
            preg_match_all('/⟨M(\d+)⟩/u', $text, $when);
            $named = array_map(fn (string $index): string => $subjects[(int) $index], $here[1]);
            $at = array_merge([], ...array_map(fn (string $index): array => $moments[(int) $index], $when[1]));

            $clauses[] = [
                'text' => (string) preg_replace('/⟨[SM]\d+⟩/u', ' ', $text),
                'subjects' => $named === [] ? $subjects : $named,
                'moments' => $at === [] ? $all : $at,
            ];
        }

        return $clauses;
    }

    private static function coherent(string $sentence, ResultsEvidence $evidence): bool
    {
        $all = array_keys($evidence->facts);

        foreach (self::clauses($sentence, $evidence) as $clause) {
            foreach ([[self::RISE, true], [self::FALL, false]] as [$pattern, $rise]) {
                if (preg_match($pattern, $clause['text']) !== 1) {
                    continue;
                }

                foreach ($clause['subjects'] ?: [null] as $subject) {
                    if (! self::shows($all, $evidence, $subject, $rise)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * A figure belongs to a result and a moment. «No Momento 2 obteve 50 %» is
     * false when 50 % was the first moment's, even though the number is real.
     */
    private static function attributed(string $sentence, ResultsEvidence $evidence): bool
    {
        [$values, $movements] = self::figuresOf($evidence);

        // «passou de 43 % para 60,6 % entre o Momento 1 e o Momento 3»: the first figure is the first
        // moment's and the second the second's, which cutting at «para» and «e» would lose.
        $sentence = (string) preg_replace(
            '/\bde\s+([\d,]+\s*(?:%|por cento))\s+(para|a)\s+([\d,]+\s*(?:%|por cento))\s+(?:entre|do)\s+(?:o\s+|os\s+)?momentos?\s+(\d+)\s+(?:e|para|ao?)\s+(?:o\s+)?(?:momento\s+)?(\d+)/iu',
            'de $1 no Momento $4 para $3 no Momento $5',
            $sentence,
        );

        $paired = self::pairedInOrder($sentence, $evidence);

        if ($paired !== null) {
            return $paired;
        }

        foreach (self::clauses($sentence, $evidence) as $clause) {
            preg_match_all('/(\d+(?:[.,]\d+)?)\s*(%|por cento|em cem|pontos)|(?<![\d,.])(\d+,\d+)/iu', $clause['text'], $found, PREG_SET_ORDER);

            foreach ($found as $figure) {
                $number = self::plain(($figure[1] ?? '') !== '' ? $figure[1] : ($figure[3] ?? ''));
                $points = mb_strtolower($figure[2] ?? '') === 'pontos';

                if ($clause['subjects'] === [] && $clause['moments'] === []) {
                    continue;
                }

                $backed = array_filter($points ? $movements : $values, fn (array $known): bool => $known['value'] === $number
                    && ($clause['subjects'] === [] || in_array($known['subject'], $clause['subjects'], true))
                    && ($clause['moments'] === [] || $known['moments'] === [] || array_intersect($known['moments'], $clause['moments']) !== []));

                if ($backed === []) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * «Above», «below» or «level with» the class has to be what the comparison
     * says for that result, at the moment named or, when none is, at the latest
     * one with a class figure. The direction was decided on the figures as shown.
     */
    private static function besideClassAsShown(string $sentence, ResultsEvidence $evidence): bool
    {
        if (preg_match('/\bturma\b/iu', $sentence) !== 1) {
            return true;
        }

        $known = [];

        foreach ($evidence->facts as $fact) {
            if (preg_match('/^Média da turma(?: em (.+?))? no Momento (\d+): .*?está (acima|abaixo|ao nível) dessa média/u', $fact, $match) === 1) {
                $subject = $match[1] === '' ? BuildResultsEvidence::OVERALL : $match[1];
                $known[$subject][(int) $match[2]] = $match[3];
            }
        }

        $domains = array_values(array_diff(array_keys($known), [BuildResultsEvidence::OVERALL]));

        foreach (self::clauses($sentence, $evidence) as $clause) {
            // Neither the positive level nor how demanding a task is speaks of the class.
            $text = (string) preg_replace([
                '/\b(acima|abaixo|ao n[ií]vel)( do)? (do )?n[ií]vel (positivo|negativo)|\bn[ií]vel positivo\b/iu',
                '/\b(n[ií]vel|grau) (superior|inferior) de (exig[eê]ncia|complexidade|dificuldade|desafio)\b/iu',
                '/\b(exig[eê]ncia|complexidade|dificuldade) (superior|inferior)\b/iu',
            ], ' ', $clause['text']);
            $claimed = match (true) {
                preg_match('/\b(acima|superior\w*|ultrapass\w+|supera\w*)\b/iu', $text) === 1 => 'acima',
                preg_match('/\b(abaixo|inferior\w*|aqu[eé]m)\b/iu', $text) === 1 => 'abaixo',
                preg_match('/\b(ao n[ií]vel|igual|em linha com)\b/iu', $text) === 1 => 'ao nível',
                default => null,
            };

            if ($claimed === null) {
                continue;
            }

            $subjects = $clause['subjects'] ?: [BuildResultsEvidence::OVERALL];

            // «…e abaixo nas restantes»: the domains the sentence has not named.
            if (preg_match('/\b(n[ao]s|em) (restantes|outros|outras|demais)\b/iu', $text) === 1) {
                $subjects = array_values(array_diff($domains, self::subjects($sentence, $evidence)));

                if ($subjects === []) {
                    return false;
                }
            }

            foreach ($subjects as $subject) {
                $moments = $known[$subject] ?? [];

                if ($moments === []) {
                    return false;
                }

                ksort($moments);
                $asked = $clause['moments'] === [] ? [array_key_last($moments)] : $clause['moments'];

                foreach ($asked as $moment) {
                    if (($moments[$moment] ?? null) !== $claimed) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * «Nos Momentos 1 e 3 … 43 % e 60,6 %»: as many figures as moments, listed
     * apart from them, are read in order. Null when the sentence is not such a list.
     */
    private static function pairedInOrder(string $sentence, ResultsEvidence $evidence): ?bool
    {
        preg_match_all('/\bmomentos?\s+\d+(?:\s*(?:,|\be\b)\s*\d+(?!\d|[,.]\d|\s*%))*/iu', $sentence, $references, PREG_OFFSET_CAPTURE);
        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(?:%|por cento)/iu', $sentence, $figures, PREG_OFFSET_CAPTURE);
        $moments = [];

        foreach ($references[0] as [$reference]) {
            preg_match_all('/\d+/', $reference, $numbers);
            $moments = [...$moments, ...array_map(intval(...), $numbers[0])];
        }

        if (count($moments) < 2 || count($moments) !== count($figures[1])) {
            return null;
        }

        // Interleaved («50 % no Momento 1 para 55 % no Momento 2») is read piece by piece instead.
        $firstFigure = $figures[0][0][1];
        $lastFigure = $figures[0][count($figures[0]) - 1][1];

        foreach ($references[0] as [, $at]) {
            if ($at > $firstFigure && $at < $lastFigure) {
                return null;
            }
        }

        // «Comparando o Momento 3 com o Momento 1, passou de 43 % para 60,6 %»: a movement
        // runs from the earlier moment to the later one, in whatever order they were named.
        if (count($moments) === 2
            && preg_match('/\bde\s+[\d,]+\s*(?:%|por cento)\s+(?:para|a)\s+[\d,]+\s*(?:%|por cento)/iu', $sentence) === 1) {
            sort($moments);
        }

        $subjects = self::subjects($sentence, $evidence);

        if (count($subjects) > 1) {
            return null;
        }

        [$values] = self::figuresOf($evidence);

        foreach ($figures[1] as $index => [$figure]) {
            $backed = array_filter($values, fn (array $known): bool => $known['value'] === self::plain($figure)
                && ($subjects === [] || $known['subject'] === $subjects[0])
                && ($known['moments'] === [] || in_array($moments[$index], $known['moments'], true)));

            if ($backed === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * What each fact says a figure is of, read from the sentences the
     * application itself wrote (`BuildResultsEvidence`, `BuildClassReference`).
     *
     * @return array{list<array{subject: string, moments: list<int>, value: string}>, list<array{subject: string, moments: list<int>, value: string}>}
     */
    private static function figuresOf(ResultsEvidence $evidence): array
    {
        $values = [];
        $movements = [];
        $add = function (array &$list, string $subject, array $moments, string $value): void {
            $list[] = ['subject' => $subject, 'moments' => array_map(intval(...), $moments), 'value' => self::plain($value)];
        };

        foreach ($evidence->facts as $id => $fact) {
            if (preg_match('/^Média da turma(?: em (.+?))? no Momento (\d+): ([\d,]+) %/u', $fact, $m) === 1) {
                $subject = $m[1] === '' ? BuildResultsEvidence::OVERALL : $m[1];
                $add($values, $subject, [$m[2]], $m[3]);
            } elseif (preg_match('/^No Momento (\d+), o domínio .*? é (.+?) \(([\d,]+) %\) e o mais baixo é (.+?) \(([\d,]+) %\)/u', $fact, $m) === 1) {
                $add($values, $m[2], [$m[1]], $m[3]);
                $add($values, $m[4], [$m[1]], $m[5]);
            } elseif (preg_match('/^(Elemento \d+) \(.*?Momento (\d+).*\): ([\d,]+) %/u', $fact, $m) === 1) {
                $add($values, $m[1], [$m[2]], $m[3]);
            } elseif (preg_match('/^(Aprendizagem \d+).*?: ([\d,]+) %/u', $fact, $m) === 1) {
                $add($values, $m[1], [], $m[2]);
            } elseif (($subject = $evidence->subjectOf($id)) !== null) {
                if (preg_match('/ no Momento (\d+): ([\d,]+) %/u', $fact, $m) === 1) {
                    $add($values, $subject, [$m[1]], $m[2]);
                } elseif (preg_match('/do Momento (\d+) para o Momento (\d+) (?:subiu|desceu) ([\d,]+) pontos/u', $fact, $m) === 1) {
                    $add($movements, $subject, [$m[1], $m[2]], $m[3]);
                }
            }
        }

        return [$values, $movements];
    }

    /** One spelling for a figure: «61,0» and «61» are the same. */
    private static function plain(string $number): string
    {
        $number = str_replace(',', '.', $number);

        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /**
     * @param  array<string, true>  $numbers
     */
    private static function mayBeUnbroken(ResultsEvidence $evidence): bool
    {
        return ! $evidence->oscillates
            && array_filter($evidence->facts, fn (string $fact): bool => str_contains($fact, 'subida consistente')) !== [];
    }

    /**
     * A learning is read inside one element: it has no «before» to have changed
     * from. Read clause by clause, so that «o global subiu; na Aprendizagem 2
     * ficou abaixo» is not taken for a movement of the learning.
     */
    private static function movesALearning(string $claims): bool
    {
        foreach (preg_split('/[;:]|\b(?:mas|enquanto)\b/iu', $claims, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $clause) {
            if (preg_match('/\bAprendizage(m|ns)\s+\d+/iu', $clause) === 1
                && (preg_match(self::CHANGE, $clause) === 1 || preg_match(self::RISE, $clause) === 1 || preg_match(self::FALL, $clause) === 1)) {
                return true;
            }
        }

        return false;
    }

    private static function allowed(string $sentence, array $numbers, ResultsEvidence $evidence, bool $descriptive): bool
    {
        foreach (self::FORBIDDEN as $pattern) {
            if (preg_match($pattern, $sentence) === 1) {
                return false;
            }
        }

        // «Domínio 2» of a screen that shows no such reference is a number nobody gave, even when
        // the figure «2» is known from something else.
        if ($evidence->namesAnUnknownReference($sentence)) {
            return false;
        }

        // What is left once the pieces that deny a change are set aside: everything else is a claim.
        $claims = (string) preg_replace([self::DENIED, self::MISSING, self::NOT_UNBROKEN], ' ', $sentence);

        if ($descriptive) {
            if (preg_match(self::CLASSMATES, $sentence) === 1
                || preg_match(self::CAUSE, self::withoutResultSources($sentence, $evidence)) === 1
                || (! $evidence->allowsTrend() && preg_match(self::TREND, $claims) === 1)
                || (! self::mayBeUnbroken($evidence) && preg_match(self::UNBROKEN, $claims) === 1)
                // A learning is read inside one element: it has no «before» to have changed from.
                || self::movesALearning($claims)
                || (! $evidence->mentionsClass() && preg_match('/\bturma\b/iu', $sentence) === 1)
                || ! self::coherent($claims, $evidence)
                || ! self::attributed($sentence, $evidence)) {
                return false;
            }
        }

        if (! $evidence->mentionsClass()) {
            if (preg_match(self::CLASS_COMPARISON, $sentence) === 1) {
                return false;
            }
        } elseif (! self::besideClassAsShown($sentence, $evidence)) {
            return false;
        }

        if (! $evidence->allowsProgress()) {
            foreach ($descriptive ? [self::RISE, self::FALL, self::CHANGE] : [self::HAPPENED] as $pattern) {
                if (preg_match($pattern, $claims) === 1) {
                    return false;
                }
            }
        }

        foreach (array_keys(self::numbers($sentence, $evidence)) as $number) {
            if (isset($numbers[$number])) {
                continue;
            }

            // A suggestion may count small things («2 problemas por quinzena»); it may not invent a figure.
            $small = ! $descriptive
                && ctype_digit((string) $number) && (int) $number <= 10
                && preg_match('/\b'.$number.'\s*(%|pontos|por cento|em cem|valores)/iu', $sentence) !== 1;

            if (! $small) {
                return false;
            }
        }

        return true;
    }

    /**
     * The figures written in a text, in one spelling («61,0» and «61» are the
     * same). A number that only names a moment, a domain, a learning, an element,
     * a fact or a school year is not a figure.
     *
     * @return array<string, true>
     */
    private static function numbers(string $text, ResultsEvidence $evidence): array
    {
        $text = (string) preg_replace('/\bF\d+\b|\b\d{1,2}\.º/u', ' ', $evidence->withoutReferences($text));

        preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $matches);

        $numbers = [];

        foreach ($matches[0] as $number) {
            $numbers[self::plain($number)] = true;
        }

        return $numbers;
    }
}
