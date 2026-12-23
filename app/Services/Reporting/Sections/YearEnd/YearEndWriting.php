<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\YearEnd\YearEndIndicators;

/**
 * As peças de texto das secções do final do ano: só dizem o que o encerramento guardou.
 *
 * NENHUM VALOR É CALCULADO. Formata-se (vírgula decimal, uma casa) e nunca se arredonda
 * para outra coisa que não a apresentação. Ausência nunca é «0» (§12.5), e cada tipo de
 * ausência diz-se pelo seu nome — porque quem lê o documento (muitas vezes, um encarregado
 * de educação) não pode confundir uma coisa com outra:
 *
 *  - «Sem resultado»: a unidade ou o domínio não tem resultado guardado;
 *  - «Não definido»: o peso não foi declarado (nunca se infere), ao passo que «0%» é um zero escolhido;
 *  - «Não aplicável»: a unidade não contou para este aluno;
 *  - «Informação indisponível»: o dado que devia estar guardado não está.
 *
 * A ESCALA MANDA NA FORMA. Numa escala por níveis a proposta e a decisão dizem-se pelo nível;
 * numa escala numérica, pelo número; numa escala em percentagem, pela percentagem. Nunca se
 * dá uma menção qualitativa a uma escala numérica, e nada se infere quando não se sabe.
 *
 * O MOTIVO LIVRE DE UMA RETIFICAÇÃO NUNCA CHEGA AQUI: é do histórico interno e pode citar
 * outros alunos (ver YearEndReading).
 */
final class YearEndWriting
{
    public const NO_RESULT = 'Sem resultado';

    public const UNAVAILABLE = 'Informação indisponível';

    public const NOT_DEFINED = 'Não definido';

    public const NOT_APPLICABLE = 'Não aplicável';

    /** «66,4%», ou «Sem resultado». */
    public static function percentage(mixed $value): string
    {
        return Phrase::percentage(is_scalar($value) ? (string) $value : null) ?? self::NO_RESULT;
    }

    /**
     * O peso de uma unidade, para um aluno ou para a turma.
     *
     * Sem pesos declarados no perfil (ou sem peso nesta unidade), o valor guardado não é uma
     * percentagem escolhida por ninguém: «Não definido». Um zero declarado é «0%». Uma unidade
     * que não contou para o aluno não tem peso a aplicar-lhe: «Não aplicável».
     */
    public static function weight(mixed $weight, bool $declared, bool $counted = true): string
    {
        if (! $declared || $weight === null || $weight === '') {
            return self::NOT_DEFINED;
        }

        return $counted ? self::percentage($weight) : self::NOT_APPLICABLE;
    }

    /**
     * Um valor da escala do perfil, escrito como a escala o escreve; null se não está guardado.
     */
    public static function scaleValue(mixed $value, ?string $scaleKind): ?string
    {
        if (! is_scalar($value) || (string) $value === '') {
            return null;
        }

        return match ($scaleKind) {
            'numeric' => is_numeric((string) $value) ? Phrase::number((string) $value) : (string) $value,
            'percentage' => is_numeric((string) $value) ? Phrase::percentage((string) $value) : (string) $value,
            default => self::scalar($value),
        };
    }

    /**
     * A proposta: o nível numa escala por níveis, o número numa numérica, a percentagem numa
     * em percentagem. Sem o dado guardado, «Informação indisponível».
     *
     * @param  array<string, mixed>  $reading
     */
    public static function proposal(array $reading, ?string $scaleKind = null): string
    {
        if (self::isLevelScale($scaleKind)) {
            $label = $reading['level']['label'] ?? null;

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return self::scaleValue($reading['proposal'] ?? null, $scaleKind) ?? self::UNAVAILABLE;
    }

    /**
     * A decisão do professor, tal como estava registada no encerramento.
     *
     * @param  array<string, mixed>  $reading
     */
    public static function decision(array $reading, ?string $scaleKind = null, bool $alwaysToConfirm = false): string
    {
        $decision = $reading['decision'] ?? null;

        if (is_array($decision) && self::isConfirmed($decision)) {
            return self::decisionValue($decision, $scaleKind) ?? self::UNAVAILABLE;
        }

        // UMA SÓ PALAVRA para o que não está confirmado: «Por confirmar» (nunca também «Sem decisão»).
        // Sem proposta nem decisão não há nada a confirmar — e diz-se com um travessão, a menos que a
        // linha seja a de um aluno (`$alwaysToConfirm`), onde a coluna só tem «classificação» ou «por confirmar».
        return $alwaysToConfirm || is_array($decision) || self::proposal($reading, $scaleKind) !== self::UNAVAILABLE ? 'Por confirmar' : '—';
    }

    /**
     * O nome da unidade temporal tal como o ano a configurou: «semestre», «período», «trimestre»
     * (ou «unidade» quando o tipo é outro). Maiúscula inicial para cabeçalhos de tabela.
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function unitNoun(array $provenance, bool $plural = false, bool $capital = false): string
    {
        $noun = $provenance['period_noun'][$plural ? 'plural' : 'singular'] ?? ($plural ? 'unidades' : 'unidade');

        return $capital ? mb_strtoupper(mb_substr($noun, 0, 1)).mb_substr($noun, 1) : $noun;
    }

    /**
     * A classificação de uma decisão, pela forma da escala; null se não ficou guardada.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function decisionValue(array $decision, ?string $scaleKind): ?string
    {
        if (self::isLevelScale($scaleKind)) {
            $label = $decision['level']['label'] ?? null;

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return self::scaleValue($decision['value'] ?? null, $scaleKind);
    }

    /**
     * As classificações finais CONFIRMADAS, contadas pela designação da escala: só contagens, pela
     * ordem em que aparecem. Uma decisão por confirmar não entra.
     *
     * @param  list<array<string, mixed>>  $students
     * @return array<string, int>
     */
    public static function confirmedDistribution(array $students, ?string $scaleKind): array
    {
        $counts = [];

        foreach ($students as $student) {
            $decision = $student['decision'] ?? null;

            if (is_array($decision) && self::isConfirmed($decision)) {
                $label = self::decision($student, $scaleKind);
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>|null  $decision
     */
    public static function isConfirmed(?array $decision): bool
    {
        return in_array($decision['status'] ?? null, ['confirmed', 'published'], true);
    }

    /** Uma escala por níveis, ou de tipo desconhecido (onde se usa o nível se existir, sem inferir mais). */
    protected static function isLevelScale(?string $scaleKind): bool
    {
        return $scaleKind === null || $scaleKind === 'level';
    }

    /** Um valor guardado como cadeia: numérico em vírgula decimal, o resto tal e qual. */
    public static function scalar(mixed $value): ?string
    {
        if (! is_scalar($value) || (string) $value === '') {
            return null;
        }

        $text = (string) $value;

        return is_numeric($text) ? Phrase::number($text) : $text;
    }

    public static function status(?string $status): string
    {
        return match ($status) {
            'confirmed', 'published' => 'confirmada',
            'proposed' => 'por confirmar',
            null => 'por confirmar',
            default => 'por confirmar',
        };
    }

    /** O nome legível de um campo comparado entre versões. */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'value' => 'Avaliação contínua',
            'proposal' => 'Classificação proposta',
            'level' => 'Nível proposto',
            'decision_status' => 'Estado da classificação final',
            'decision_level' => 'Classificação final',
            'decision_value' => 'Classificação final (valor)',
            'presence' => 'Avaliação contínua registada',
            default => $field,
        };
    }

    /** Um lado de uma diferença, escrito como a tabela da versão o escreve. */
    public static function changeValue(string $field, ?string $value, ?string $scaleKind = null): string
    {
        return match ($field) {
            'value' => self::percentage($value),
            'decision_status' => self::status($value),
            'presence' => $value === 'present' ? 'registada' : 'não registada',
            'proposal', 'decision_value' => self::scaleValue($value, $scaleKind) ?? self::UNAVAILABLE,
            default => self::scalar($value) ?? self::UNAVAILABLE,
        };
    }

    /**
     * Uma versão retificada do registo do encerramento (a versão 1 é o encerramento original).
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function isRectifiedVersion(array $provenance): bool
    {
        return (int) ($provenance['version'] ?? 1) > 1;
    }

    /**
     * EM QUE VERSÃO SE ESTÁ, com a data: «No encerramento do ano letivo (16/06/2027)» ou «Na versão retificada
     * do encerramento do ano letivo (22/06/2027)». Numa versão retificada nunca se diz «no encerramento» de um
     * valor que só a retificação registou.
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function stage(array $provenance, bool $withDate = true): string
    {
        $rectified = self::isRectifiedVersion($provenance);
        $date = $withDate ? ' ('.W::date($rectified ? ($provenance['confirmed_on'] ?? null) : ($provenance['reference_date'] ?? null)).')' : '';

        return ($rectified ? 'Na versão retificada do encerramento do ano letivo' : 'No encerramento do ano letivo').$date;
    }

    /**
     * O tempo verbal que acompanha a versão: o encerramento original conta-se no passado («era»); uma versão
     * retificada é o registo em vigor e diz-se no presente («é»).
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function tense(array $provenance, string $past, string $present): string
    {
        return self::isRectifiedVersion($provenance) ? $present : $past;
    }

    /**
     * A frase de proveniência: de onde vêm os resultados, em linguagem de quem os lê. A data é a
     * do encerramento; numa versão retificada, a da retificação.
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function provenance(array $provenance): string
    {
        return self::isRectifiedVersion($provenance)
            ? 'Os resultados apresentados correspondem à versão retificada do registo do encerramento do ano letivo, de '.W::date($provenance['confirmed_on'] ?? null).'.'
            : 'Os resultados apresentados correspondem à avaliação registada no encerramento do ano letivo, a '.W::date($provenance['reference_date'] ?? null).'.';
    }

    /**
     * O que se diz, num relatório da turma, de um encerramento retificado: a versão, a data e
     * QUANTOS alunos foram afetados — nunca quais nem porquê (o motivo é do histórico interno).
     *
     * @param  array<string, mixed>  $original  O bloco `year_end.original`.
     */
    public static function classRectification(array $original): string
    {
        $note = 'O registo do encerramento do ano letivo foi retificado (versão '.(int) $original['version'].', de '.W::date($original['rectified_on'] ?? null).').';

        if (! ($original['available'] ?? false)) {
            return $note.' A versão original não está disponível para comparação.';
        }

        $affected = (int) ($original['affected_count'] ?? 0);

        return $note.($affected === 0
            ? ' A retificação não alterou os resultados de nenhum aluno.'
            : ' A retificação alterou os resultados de '.Phrase::students($affected).'.');
    }

    /**
     * A frase de um aluno cujos resultados foram retificados: só que o foram, quando e onde se vê o que
     * mudou. Nunca o motivo (é do histórico interno e pode citar outros alunos).
     *
     * @param  array<string, mixed>  $original
     */
    public static function studentRectification(array $original): string
    {
        return 'Os resultados deste aluno foram retificados depois do encerramento, a '.W::date($original['rectified_on'] ?? null)
            .' (versão '.(int) $original['version'].'); o quadro «Alterações face à versão original» mostra o que mudou.';
    }

    /** A marca, na coluna da classificação, de um aluno com decisão posterior ao encerramento. */
    public const LATER_MARK = '*';

    /** O nome do indicador anual da turma, dito de modo a nunca se confundir com a média das classificações finais. */
    public const CLASS_MEAN_LABEL = 'Média da avaliação contínua anual';

    /**
     * O indicador anual da turma, dito como resultado: o valor, na versão em que se está, e quantos alunos
     * conta. Sem valores, diz que não há média — nunca zero. O método fica para `indicatorMethod()`.
     *
     * @param  array<string, mixed>  $indicators  `year_end.indicators`
     * @param  array<string, mixed>  $provenance
     */
    public static function indicatorSentence(array $indicators, array $provenance = []): ?string
    {
        if ($indicators === []) {
            return null;
        }

        if (! ($indicators['comparable'] ?? true)) {
            return 'A média da avaliação contínua anual não é apresentada: os valores registados no encerramento não estão todos expressos na mesma escala.';
        }

        if (($indicators['mean'] ?? null) === null) {
            return 'Nenhum aluno tem resultado de avaliação contínua anual registado no encerramento; não há média a apresentar.';
        }

        return 'A média da avaliação contínua anual da turma '.self::tense($provenance, 'era', 'é').' de '.self::percentage($indicators['mean'])
            .' ('.W::count((int) $indicators['considered'], 'aluno considerado', 'alunos considerados').').';
    }

    /**
     * O significado do indicador, numa nota curta e em posição secundária: de onde vem e o que não é.
     *
     * @param  array<string, mixed>  $indicators
     */
    public static function indicatorMethod(array $indicators): ?string
    {
        if (($indicators['mean'] ?? null) === null || ! ($indicators['comparable'] ?? true)) {
            return null;
        }

        return 'Nota: a média da turma calcula-se a partir dos valores individuais registados no encerramento, contando cada aluno com resultado uma vez; '
            .'os alunos sem resultado não entram nem contam como zero. Não é a média das classificações finais.';
    }

    /**
     * As linhas do quadro «Indicador anual da turma». Vazio sem média: a frase já diz porquê.
     *
     * @param  array<string, mixed>  $indicators
     * @return list<list<string>>
     */
    public static function indicatorRows(array $indicators): array
    {
        if (($indicators['mean'] ?? null) === null || ! ($indicators['comparable'] ?? true)) {
            return [];
        }

        $rows = [
            [self::CLASS_MEAN_LABEL, self::percentage($indicators['mean'])],
            ['Alunos considerados', (string) (int) $indicators['considered']],
            ['Alunos sem resultado', (string) (int) ($indicators['without_value'] ?? 0)],
        ];

        // Os que nem têm leitura contínua no fecho ficam à parte: não são o mesmo caso.
        if ((int) ($indicators['without_reading'] ?? 0) > 0) {
            $rows[] = ['Alunos sem avaliação contínua registada no encerramento', (string) (int) $indicators['without_reading']];
        }

        if ((int) ($indicators['partial'] ?? 0) > 0) {
            $rows[] = ['Resultados parciais (alunos com alguma unidade sem resultado)', (string) (int) $indicators['partial']];
        }

        return $rows;
    }

    /**
     * A frase sobre a comparação entre domínios: só há conclusão categórica quando todos os domínios têm
     * resultado para exatamente os mesmos alunos; senão, diz-se que não se estabelece ordem. Sem limiares.
     * Um empate no extremo não é conclusão.
     *
     * @param  array<string, mixed>  $indicators
     */
    public static function domainSentence(array $indicators): ?string
    {
        $domains = array_values(array_filter((array) ($indicators['domains'] ?? []), fn (array $domain): bool => $domain['mean'] !== null));

        if (count((array) ($indicators['domains'] ?? [])) < 2 || $domains === []) {
            return null;
        }

        if (! ($indicators['domains_same_students'] ?? false)) {
            return 'Os domínios têm resultado para conjuntos diferentes de alunos; por isso não se estabelece uma ordem entre eles.';
        }

        $highest = self::unique($domains, 1);
        $lowest = self::unique($domains, -1);

        $parts = array_values(array_filter([
            $highest === null ? null : 'a média da avaliação contínua mais elevada é a de '.W::quote($highest['name']).', com '.self::percentage($highest['mean']),
            $lowest === null ? null : 'a mais baixa é a de '.W::quote($lowest['name']).', com '.self::percentage($lowest['mean']),
        ]));

        if ($parts === []) {
            return null;
        }

        $with = (int) $domains[0]['with'];

        return 'Nos domínios, todos com resultado para os mesmos '.$with.' alunos, '.implode('; ', $parts).'.';
    }

    /**
     * O domínio com a média mais alta (`$direction` 1) ou mais baixa (-1), se for único.
     *
     * @param  list<array<string, mixed>>  $domains
     * @return array<string, mixed>|null
     */
    protected static function unique(array $domains, int $direction): ?array
    {
        $best = null;
        $tied = false;

        foreach ($domains as $domain) {
            $order = $best === null ? 1 : YearEndIndicators::compare((string) $domain['mean'], (string) $best['mean']) * $direction;

            if ($order > 0) {
                $best = $domain;
                $tied = false;
            } elseif ($order === 0 && $best !== $domain) {
                $tied = true;
            }
        }

        return $tied ? null : $best;
    }

    /**
     * A natureza de uma alteração posterior: `confirmed` (por confirmar no encerramento, confirmada com o
     * valor da proposta), `confirmed_changed` (confirmada com valor diferente da proposta), `changed`
     * (já decidida no encerramento e decidida de novo) ou `rectified`. Sem `nature`, lê-se o `kind`.
     *
     * @param  array<string, mixed>  $change
     */
    public static function laterNature(array $change): string
    {
        return $change['nature'] ?? (($change['kind'] ?? null) === 'rectified_after_closing' ? 'rectified' : 'confirmed');
    }

    /**
     * As classificações alteradas depois do encerramento sem retificação do registo, numa turma
     * sem nomes: só a contagem por natureza e o dia da consulta.
     *
     * @param  list<array<string, mixed>>  $laterChanges
     */
    public static function classLaterChanges(array $laterChanges, \DateTimeInterface $consultedOn): ?string
    {
        if ($laterChanges === []) {
            return null;
        }

        $counts = array_count_values(array_map(fn (array $change): string => self::laterNature($change), $laterChanges));
        $wording = [
            'confirmed' => ['classificação foi confirmada', 'classificações foram confirmadas'],
            'confirmed_changed' => ['classificação foi confirmada com alteração da proposta', 'classificações foram confirmadas com alteração da proposta'],
            'changed' => ['classificação foi alterada', 'classificações foram alteradas'],
            'rectified' => ['classificação foi retificada', 'classificações foram retificadas'],
        ];

        $parts = [];
        foreach ($wording as $nature => [$singular, $plural]) {
            if (($counts[$nature] ?? 0) > 0) {
                $parts[] = Phrase::count($counts[$nature], $singular, $plural, 'nenhuma', feminine: true);
            }
        }

        return 'Depois do encerramento, '.Phrase::items($parts)
            .'; o registo do encerramento não foi retificado (consulta de '.$consultedOn->format('d/m/Y').').';
    }

    /**
     * O mesmo, para o aluno: só o que lhe diz respeito, sem substituir o que o encerramento guardou.
     *
     * @param  array<string, mixed>  $change
     */
    public static function studentLaterChange(array $change, ?string $scaleKind, \DateTimeInterface $consultedOn): string
    {
        $current = self::decisionValue((array) ($change['current'] ?? []), $scaleKind);
        $date = W::date($change['date'] ?? null);
        $movement = self::laterMovement($change, $scaleKind);

        // CONFIRMAR NÃO É ALTERAR: uma decisão tomada depois do encerramento, com o valor da proposta,
        // diz-se confirmada; só se diz alteração quando o valor mudou.
        $what = match (self::laterNature($change)) {
            'rectified' => 'retificada a '.$date.($movement === null ? '' : ' ('.$movement.')'),
            'changed' => 'alterada pelo professor a '.$date.($movement === null ? '' : ' ('.$movement.')'),
            'confirmed_changed' => 'confirmada pelo professor a '.$date.' com alteração da proposta'.($movement === null ? '' : ' ('.$movement.')'),
            default => 'confirmada pelo professor a '.$date.($current === null ? '' : ': '.$current),
        };

        return 'Depois do encerramento, a classificação final deste aluno foi '.$what.'. '
            .'Essa decisão é posterior e não altera os resultados acima, que são os do registo do encerramento (consulta de '.$consultedOn->format('d/m/Y').').';
    }

    /**
     * «Suficiente → Bom»: o que o encerramento guardou (a decisão, ou a proposta se ainda estava por
     * confirmar) e o que está agora; null quando nenhum dos lados se conhece.
     *
     * @param  array<string, mixed>  $change
     */
    public static function laterMovement(array $change, ?string $scaleKind): ?string
    {
        $before = self::laterBefore($change, $scaleKind);
        $after = self::decisionValue((array) ($change['current'] ?? []), $scaleKind);

        return $before === null || $after === null ? null : $before.' → '.$after;
    }

    /**
     * O que o encerramento tinha guardado: a classificação final se estava confirmada, senão a proposta.
     *
     * @param  array<string, mixed>  $change
     */
    public static function laterBefore(array $change, ?string $scaleKind): ?string
    {
        $closing = (array) ($change['at_closing'] ?? []);
        $decision = $closing['decision'] ?? null;

        if (is_array($decision) && self::isConfirmed($decision)) {
            return self::decisionValue($decision, $scaleKind);
        }

        $proposal = self::proposal($closing, $scaleKind);

        return $proposal === self::UNAVAILABLE ? null : $proposal;
    }

    /**
     * O que o encerramento tinha guardado, para a coluna «No encerramento» do quadro nominal.
     *
     * @param  array<string, mixed>  $change
     */
    public static function laterAtClosing(array $change, ?string $scaleKind): string
    {
        $closing = (array) ($change['at_closing'] ?? []);
        $decision = $closing['decision'] ?? null;

        if (is_array($decision) && self::isConfirmed($decision)) {
            return self::decisionValue($decision, $scaleKind) ?? self::UNAVAILABLE;
        }

        $proposal = self::proposal($closing, $scaleKind);

        return $proposal === self::UNAVAILABLE ? 'Por confirmar' : 'Por confirmar (proposta: '.$proposal.')';
    }

    /** Como se diz uma alteração posterior ao encerramento. */
    public static function laterChangeLabel(?string $nature): string
    {
        return match ($nature) {
            'rectified', 'rectified_after_closing' => 'Retificada',
            'changed' => 'Alterada',
            'confirmed_changed' => 'Confirmada com alteração da proposta',
            default => 'Confirmada',
        };
    }

    /** A frase de quando a avaliação contínua não está disponível, ou null se a secção deve ficar vazia. */
    public static function unavailable(mixed $reason): ?string
    {
        return match ($reason) {
            'no_synthesis' => 'A avaliação contínua anual não ficou registada no encerramento do ano letivo.',
            'not_intact' => 'Não foi possível verificar a integridade dos dados da avaliação anual. A informação não é apresentada.',
            default => null,
        };
    }
}
