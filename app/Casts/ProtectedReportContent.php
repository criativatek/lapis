<?php

namespace App\Casts;

use App\Support\Reporting\SealedReportContent;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * O conteúdo de um relatório que, numa síntese de avaliação, se guarda cifrado (E13;
 * SealedReportContent). Dois modos:
 *
 *  - `text` — uma coluna de texto (`report_sections.body`, `.generated_body`);
 *  - `json` — uma coluna JSON com um array (`report_sections.data`, `reports.document`),
 *    lida e escrita como o cast `array` de sempre quando não é protegida.
 *
 * E o discriminador: `type` (a linha de `reports`) ou `key` (a secção). Ler devolve sempre
 * o valor em claro, seja qual for a forma guardada. Escrever cifra quando a linha é de uma
 * síntese — e, se o discriminador ainda não estava preenchido no momento da escrita, o
 * `saving` do modelo volta a escrever (Report::booted, ReportSection::booted).
 *
 * @implements CastsAttributes<mixed, mixed>
 */
final class ProtectedReportContent implements CastsAttributes
{
    public function __construct(
        private readonly string $mode = 'text',
        private readonly string $discriminator = 'type',
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($this->mode === 'json') {
            return SealedReportContent::openJson($value);
        }

        return is_string($value) ? SealedReportContent::openText($value) : $value;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $protected = self::protects($this->discriminator, $attributes[$this->discriminator] ?? null);

        if ($this->mode === 'json') {
            $array = (array) $value;

            return $protected ? SealedReportContent::sealJson($array) : (string) json_encode($array);
        }

        $text = (string) $value;

        return $protected && $text !== '' ? SealedReportContent::sealText($text) : $text;
    }

    public static function protects(string $discriminator, mixed $value): bool
    {
        return $discriminator === 'key'
            ? SealedReportContent::protectsSectionKey($value)
            : SealedReportContent::protectsType($value);
    }
}
