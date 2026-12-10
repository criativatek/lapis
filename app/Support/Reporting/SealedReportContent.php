<?php

namespace App\Support\Reporting;

use App\Casts\ProtectedSessionSummary;
use App\Domain\Reporting\SectionKey;
use App\Models\ReportType;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * O CONTEÚDO DE UMA SÍNTESE DE AVALIAÇÃO GUARDA-SE CIFRADO (E13; docs/domain-model.md
 * §10.17). Uma síntese copia textos que no acompanhamento só existem cifrados — objetivos,
 * observações, próximos passos —; guardá-los em claro num relatório desfazia essa garantia.
 *
 * Cifra-se o que tem texto derivado: `report_sections.body`, `.generated_body` e `.data`
 * (as tabelas de factos), e `reports.document` (o documento congelado). O resto da linha —
 * tipo, estado, datas, título sem nome, rótulo do intervalo — é o envelope e fica legível.
 *
 * O MESMO PREFIXO do sumário protegido (`lapis-enc:v1:`): uma coluna pode ter as duas
 * formas sem migração de dados. Os relatórios de turma continuam exatamente como estavam
 * (texto e JSON em claro, o mesmo formato de sempre); só o tipo síntese se escreve cifrado.
 *
 * NAS COLUNAS JSON, a forma cifrada é UMA STRING JSON (`"lapis-enc:v1:…"`): o MySQL
 * continua a receber JSON válido, e a CHECK `document IS NOT NULL` continua a valer.
 *
 * O HASH do documento finalizado calcula-se sobre o documento EM CLARO (Report::hashFor
 * recebe o array decifrado): a cifra tem um vetor aleatório, e o hash tem de continuar a
 * provar o conteúdo, não os bytes de uma cifra.
 */
final class SealedReportContent
{
    public const string PREFIX = ProtectedSessionSummary::PREFIX;

    /** Se uma linha de `reports` deste tipo guarda o conteúdo cifrado. */
    public static function protectsType(mixed $type): bool
    {
        $value = $type instanceof ReportType ? $type->value : $type;

        return $value === ReportType::AccompanimentSynthesis->value;
    }

    /**
     * Se uma secção com esta chave guarda o conteúdo cifrado. As chaves `synthesis_*`
     * só existem nas sínteses (SectionKey) — a secção não precisa de ler o relatório.
     */
    public static function protectsSectionKey(mixed $key): bool
    {
        $value = $key instanceof SectionKey ? $key->value : $key;

        return is_string($value) && str_starts_with($value, 'synthesis_');
    }

    public static function isSealedText(mixed $raw): bool
    {
        return is_string($raw) && str_starts_with($raw, self::PREFIX);
    }

    /** Uma coluna JSON cuja forma guardada é a string cifrada. */
    public static function isSealedJson(mixed $raw): bool
    {
        if (! is_string($raw)) {
            return false;
        }

        $decoded = json_decode($raw, true);

        return self::isSealedText($decoded);
    }

    public static function sealText(string $text): string
    {
        return self::PREFIX.Crypt::encryptString($text);
    }

    public static function openText(?string $raw): ?string
    {
        if (! self::isSealedText($raw)) {
            return $raw;
        }

        try {
            return Crypt::decryptString(substr((string) $raw, strlen(self::PREFIX)));
        } catch (DecryptException) {
            return $raw;
        }
    }

    /**
     * O valor a escrever numa coluna JSON: a string cifrada, ela própria em JSON.
     *
     * @param  array<array-key, mixed>  $value
     */
    public static function sealJson(array $value): string
    {
        return (string) json_encode(self::sealText((string) json_encode($value)));
    }

    /**
     * Lê uma coluna JSON numa das duas formas: o JSON de sempre, ou a string cifrada.
     *
     * @return array<array-key, mixed>|null
     */
    public static function openJson(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $decoded = json_decode((string) $raw, true);

        if (self::isSealedText($decoded)) {
            $opened = self::openText($decoded);
            $decoded = $opened === $decoded ? null : json_decode((string) $opened, true);
        }

        return is_array($decoded) ? $decoded : null;
    }
}
