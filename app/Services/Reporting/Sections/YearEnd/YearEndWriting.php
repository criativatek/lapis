<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;

/**
 * As peças de texto das secções do final do ano: só dizem o que o encerramento guardou.
 *
 * NENHUM VALOR É CALCULADO. Formata-se (vírgula decimal, uma casa) e nunca se arredonda
 * para outra coisa que não a apresentação. Ausência é «sem resultado» ou «—», nunca «0»
 * (§12.5). Uma decisão que não estava confirmada nunca se apresenta como final.
 */
final class YearEndWriting
{
    public const NO_RESULT = 'sem resultado';

    /** «66,4%», ou «sem resultado». */
    public static function percentage(mixed $value): string
    {
        return Phrase::percentage(is_scalar($value) ? (string) $value : null) ?? self::NO_RESULT;
    }

    /**
     * O peso de uma unidade. Sem pesos declarados no perfil, o valor guardado não é uma
     * percentagem escolhida por ninguém: não se apresenta como tal.
     */
    public static function weight(mixed $weight, bool $declared): string
    {
        return $declared && $weight !== null ? self::percentage($weight) : 'não declarado';
    }

    /**
     * A proposta: o nível quando existe, senão o valor guardado.
     *
     * @param  array<string, mixed>  $reading
     */
    public static function proposal(array $reading): string
    {
        $label = $reading['level']['label'] ?? null;

        if (is_string($label) && $label !== '') {
            return $label;
        }

        return self::scalar($reading['proposal'] ?? null) ?? '—';
    }

    /**
     * A decisão do professor, tal como estava registada no encerramento.
     *
     * @param  array<string, mixed>  $reading
     */
    public static function decision(array $reading): string
    {
        $decision = $reading['decision'] ?? null;

        if (! is_array($decision)) {
            return 'Sem decisão';
        }

        if (! self::isConfirmed($decision)) {
            return 'Por confirmar';
        }

        $label = $decision['level']['label'] ?? null;

        return is_string($label) && $label !== ''
            ? $label
            : (self::scalar($decision['value'] ?? null) ?? 'Confirmada, sem nível indicado');
    }

    /**
     * @param  array<string, mixed>|null  $decision
     */
    public static function isConfirmed(?array $decision): bool
    {
        return in_array($decision['status'] ?? null, ['confirmed', 'published'], true);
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
            null => 'sem decisão',
            default => 'por confirmar',
        };
    }

    /** O nome legível de um campo comparado entre versões. */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'value' => 'Avaliação contínua',
            'proposal' => 'Proposta',
            'level' => 'Nível da proposta',
            'decision_status' => 'Estado da decisão',
            'decision_level' => 'Nível da decisão',
            'decision_value' => 'Valor da decisão',
            'presence' => 'Leitura registada',
            default => $field,
        };
    }

    /** Um lado de uma diferença, escrito como a tabela da versão o escreve. */
    public static function changeValue(string $field, ?string $value): string
    {
        return match ($field) {
            'value' => self::percentage($value),
            'decision_status' => self::status($value),
            'presence' => $value === 'present' ? 'com leitura' : 'sem leitura',
            default => self::scalar($value) ?? '—',
        };
    }

    /**
     * @param  array<string, mixed>  $original  O bloco `year_end.original`.
     * @return list<string>
     */
    public static function rectificationParagraphs(array $original): array
    {
        $version = (int) $original['version'];
        $reason = trim((string) ($original['reason'] ?? ''));
        $note = 'Esta é a versão '.$version.'; a versão original foi retificada a '.W::date($original['rectified_on'] ?? null).'.'
            .($reason === '' ? '' : ' Motivo: '.W::quote($reason).'.');

        if (! ($original['available'] ?? false)) {
            return [$note, 'A versão original '.(($original['reason_unavailable'] ?? null) === 'not_intact'
                ? 'tem a avaliação contínua com registo que não pôde ser verificado'
                : 'não tem avaliação contínua registada').', pelo que não se comparam as duas versões.'];
        }

        return [$note];
    }

    /** A frase de quando a avaliação contínua não está disponível, ou null se a secção deve ficar vazia. */
    public static function unavailable(mixed $reason): ?string
    {
        return match ($reason) {
            'no_synthesis' => 'A avaliação contínua do ano não ficou registada neste momento; nada foi reconstruído a partir dos dados de hoje.',
            'not_intact' => 'A avaliação contínua registada neste momento não pôde ser verificada (o registo não confere com a sua selagem); não é apresentada e nada foi reconstruído.',
            default => null,
        };
    }
}
