<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * O sumário de uma sessão de uma «outra atividade» (E13, D9).
 *
 * Uma sessão SEM participantes guarda o texto como sempre guardou (em claro): é
 * uma nota de trabalho do professor sobre uma reunião ou um clube, e nada
 * muda. Uma sessão COM participantes (`has_participants`) é história do
 * acompanhamento de crianças: o texto escreve-se CIFRADO, com um prefixo que o
 * distingue de uma linha antiga em claro. Ler devolve sempre o texto claro,
 * seja qual for a forma como está guardado — as sessões existentes continuam a
 * ler-se, e nenhuma é convertida em massa.
 *
 * O prefixo existe para que uma coluna possa ter as duas formas sem uma
 * migração de dados: um sumário em claro que por acaso o comece lê-se tal como
 * está (a decifra falha e devolve-se o valor).
 */
/**
 * @implements CastsAttributes<string|null, string|null>
 */
final class ProtectedSessionSummary implements CastsAttributes
{
    public const string PREFIX = 'lapis-enc:v1:';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if (! is_string($value) || $value === '') {
            return $value === '' ? '' : null;
        }

        if (! str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        try {
            return Crypt::decryptString(substr($value, strlen(self::PREFIX)));
        } catch (DecryptException) {
            return $value;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = (string) $value;

        if ($text === '' || ! (bool) ($attributes['has_participants'] ?? false)) {
            return $text;
        }

        return self::PREFIX.Crypt::encryptString($text);
    }
}
