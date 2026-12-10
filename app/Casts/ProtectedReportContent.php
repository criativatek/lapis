<?php

namespace App\Casts;

use App\Support\Reporting\SealedReportContent;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * O conteúdo de um relatório, guardado cifrado (SealedReportContent; docs/domain-model.md
 * §10.21). Dois modos:
 *
 *  - `text` — uma coluna de texto (`report_sections.body`, `.generated_body`);
 *  - `json` — uma coluna JSON com um array (`report_sections.data`, `reports.document`,
 *    `reports.teacher_input`), lida e escrita como o cast `array` de sempre.
 *
 * LER devolve sempre o valor em claro, seja qual for a forma guardada (a antiga, em claro,
 * ou a cifrada). ESCREVER cifra sempre, seja qual for o tipo de relatório — e, quando o
 * valor é o mesmo que a linha já guarda cifrado, devolve a forma guardada: reescrever o
 * mesmo texto não gera uma cifra nova (a cifra tem um vetor aleatório), e o atributo não
 * fica «alterado» só por isso.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
final class ProtectedReportContent implements CastsAttributes
{
    public function __construct(
        private readonly string $mode = 'text',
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

        $current = $attributes[$key] ?? null;

        if ($this->mode === 'json') {
            $json = (string) json_encode((array) $value);

            return SealedReportContent::openJsonText($current) === $json
                ? (string) $current
                : SealedReportContent::sealJsonText($json);
        }

        $text = (string) $value;

        if ($text === '') {
            return $text;
        }

        return SealedReportContent::isSealedText($current) && SealedReportContent::openText($current) === $text
            ? (string) $current
            : SealedReportContent::sealText($text);
    }
}
