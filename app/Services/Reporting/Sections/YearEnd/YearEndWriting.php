<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;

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
     * A frase de proveniência: de onde vêm os resultados, em linguagem de quem os lê. A data é a
     * do encerramento; numa versão retificada, a da retificação.
     *
     * @param  array<string, mixed>  $provenance
     */
    public static function provenance(array $provenance): string
    {
        return (int) ($provenance['version'] ?? 1) > 1
            ? 'Os resultados apresentados correspondem à avaliação registada no encerramento do ano letivo, na versão retificada de '.W::date($provenance['confirmed_on'] ?? null).'.'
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
     * A frase de um aluno cujos resultados foram retificados.
     *
     * @param  array<string, mixed>  $original
     */
    public static function studentRectification(array $original): string
    {
        return 'Os resultados apresentados correspondem à avaliação registada no encerramento do ano letivo; os resultados deste aluno foram retificados depois do encerramento, a '
            .W::date($original['rectified_on'] ?? null).' (versão '.(int) $original['version'].').';
    }

    /**
     * As classificações alteradas depois do encerramento sem retificação do registo, numa turma
     * sem nomes: só a contagem e o dia da consulta.
     *
     * @param  list<array<string, mixed>>  $laterChanges
     */
    public static function classLaterChanges(array $laterChanges, \DateTimeInterface $consultedOn): ?string
    {
        if ($laterChanges === []) {
            return null;
        }

        $rectified = count(array_filter($laterChanges, fn (array $change): bool => ($change['kind'] ?? null) === 'rectified_after_closing'));
        $confirmed = count($laterChanges) - $rectified;
        $parts = array_values(array_filter([
            $confirmed > 0 ? Phrase::count($confirmed, 'classificação foi confirmada', 'classificações foram confirmadas', 'nenhuma', feminine: true) : null,
            $rectified > 0 ? Phrase::count($rectified, 'classificação foi retificada', 'classificações foram retificadas', 'nenhuma', feminine: true) : null,
        ]));

        return 'Depois do encerramento, '.implode(' e ', $parts)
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

        // CONFIRMAR NÃO É ALTERAR: uma decisão tomada depois do encerramento diz-se confirmada; só uma
        // retificação é uma alteração.
        $rectified = ($change['kind'] ?? null) === 'rectified_after_closing';

        return 'Depois do encerramento, a classificação final deste aluno foi '.($rectified ? 'retificada' : 'confirmada pelo professor')
            .' a '.W::date($change['date'] ?? null).($current === null ? '' : ': '.$current).'. '
            .'O registo do encerramento não foi retificado, pelo que os resultados apresentados se mantêm os registados no encerramento (consulta de '.$consultedOn->format('d/m/Y').').';
    }

    /** Como se diz uma alteração posterior ao encerramento. */
    public static function laterChangeLabel(?string $kind): string
    {
        return $kind === 'rectified_after_closing' ? 'Classificação retificada' : 'Classificação confirmada';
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
