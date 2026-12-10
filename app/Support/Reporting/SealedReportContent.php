<?php

namespace App\Support\Reporting;

use App\Casts\ProtectedSessionSummary;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * O CONTEÚDO DE UM RELATÓRIO GUARDA-SE CIFRADO (docs/domain-model.md §10.21). Começou nas
 * sínteses de avaliação (E13, §10.17), que copiam textos que no acompanhamento só existem
 * cifrados; desde a cifra dos relatórios vale para TODOS os tipos — um relatório de turma,
 * individual ou de registos também leva o que o professor escreveu sobre alunos (a
 * caracterização, os alunos que requerem atenção, as dificuldades).
 *
 * Cifra-se o que tem texto: `report_sections.body`, `.generated_body` e `.data` (as tabelas
 * de factos), `reports.document` (o documento congelado) e `reports.teacher_input` (a
 * caracterização do professor, com observações e notas por aluno). O resto da linha — tipo,
 * estado, datas, título, rótulo do âmbito, opções, modelo — é o envelope e fica legível.
 *
 * O MESMO PREFIXO do sumário protegido (`lapis-enc:v1:`): uma coluna pode ter as duas
 * formas sem migração de dados. LER É SEMPRE TOLERANTE: uma linha antiga em claro lê-se
 * como sempre, e passa a cifrada na próxima escrita (ou com `lapis:reports-seal`). Para
 * voltar a uma versão que não lê a forma cifrada há `lapis:reports-unseal`.
 *
 * NAS COLUNAS JSON, a forma cifrada é UMA STRING JSON (`"lapis-enc:v1:…"`): o MySQL
 * continua a receber JSON válido, e a CHECK `document IS NOT NULL` continua a valer.
 *
 * O HASH do documento finalizado calcula-se sobre o documento EM CLARO (Report::hashFor
 * recebe o array decifrado): a cifra tem um vetor aleatório, e o hash tem de continuar a
 * provar o conteúdo, não os bytes de uma cifra — cifrar e decifrar nunca o mudam.
 */
final class SealedReportContent
{
    public const string PREFIX = ProtectedSessionSummary::PREFIX;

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
        return self::sealJsonText((string) json_encode($value));
    }

    /** Cifra um texto JSON tal como está (a forma em claro que a coluna guardava). */
    public static function sealJsonText(string $json): string
    {
        return (string) json_encode(self::sealText($json));
    }

    /**
     * O texto JSON em claro de uma coluna JSON cifrada; null se a coluna não está cifrada
     * ou se a cifra não abre com a chave desta instalação.
     */
    public static function openJsonText(mixed $raw): ?string
    {
        if (! self::isSealedJson($raw)) {
            return null;
        }

        $sealed = (string) json_decode((string) $raw, true);
        $opened = self::openText($sealed);

        return $opened === $sealed ? null : $opened;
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
