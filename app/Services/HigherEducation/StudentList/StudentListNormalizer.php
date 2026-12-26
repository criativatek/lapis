<?php

namespace App\Services\HigherEducation\StudentList;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Chaves de comparação. O valor guardado é sempre o que o docente escreveu;
 * estas chaves servem apenas para comparar.
 */
final class StudentListNormalizer
{
    /**
     * Apara espaços e caracteres invisíveis nas pontas (NBSP, BOM, U+200B…): a mesma regra com que o
     * pedido já chega aparado (`TrimStrings`), para o guardado e o enviado se compararem por igual.
     */
    public function trim(string $value): string
    {
        return Str::trim($value);
    }

    /**
     * Número: aparado e sem distinção de maiúsculas. Os zeros à esquerda e os
     * espaços interiores contam, por isso «012» e «12» nunca são iguais.
     */
    public function numberKey(?string $number): string
    {
        return mb_strtolower($this->trim($number ?? ''));
    }

    /** Parte do número sem zeros à esquerda: serve só para assinalar «012» ≈ «12». */
    public function numberCore(string $numberKey): string
    {
        return (string) preg_replace('/^0+(?=.)/', '', $numberKey);
    }

    /** Nome: sem acentos, sem maiúsculas, espaços colapsados. */
    public function nameKey(?string $name): string
    {
        $value = $this->trim($name ?? '');
        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($value, Normalizer::FORM_D);
            $value = (string) preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $value : $decomposed);
        } else {
            $value = Str::ascii($value);
        }

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', mb_strtolower($value)));
    }

    public function isEmail(string $value): bool
    {
        return str_contains($value, '@');
    }

    /** Aspeto de identificador: 0–3 letras, um dígito e até 18 letras/dígitos/-/. */
    public function looksLikeIdentifier(string $value): bool
    {
        return preg_match('/^[A-Za-z]{0,3}\d[\dA-Za-z\-\/]{1,18}$/', $value) === 1;
    }

    public function looksLikeName(string $value): bool
    {
        return preg_match('/[A-Za-z\x{00C0}-\x{00FF}]{2,}/u', $value) === 1
            && ! $this->isEmail($value)
            && ! $this->looksLikeIdentifier($value);
    }

    /** Papel sugerido por uma célula de cabeçalho; null se não for reconhecida. */
    public function headerRole(string $header): ?ColumnRole
    {
        $key = $this->nameKey($header);
        if ($key === '') {
            return null;
        }
        if (str_contains($key, 'mail')) {
            return ColumnRole::Ignore;
        }
        // «Código» NÃO é número: pode ser o código da unidade curricular.
        if (preg_match('/^(numero|n\.?\s*[º°o]\.?|n\.? de estudante|id|identificador|matricula)(?![a-z])/u', $key) === 1) {
            return ColumnRole::Number;
        }
        if (preg_match('/^(nome(?![a-z])|estudante$)/u', $key) === 1) {
            return ColumnRole::Name;
        }

        return null;
    }
}
