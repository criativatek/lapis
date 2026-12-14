<?php

namespace App\Support\Collaboration;

/**
 * Contactos dentro de um texto curto que outras pessoas vão ler: ligações, endereços de email e
 * números de telefone. Serve a apresentação de um convite (só as ligações) e o que a pesquisa pelo
 * nome mostra (nenhum dos três).
 */
final class ContactDetails
{
    public static function hasLink(string $text): bool
    {
        return preg_match('~(https?:|www\.|://|[a-z0-9-]+\.(com|pt|net|org|io|ly|me|eu)\b)~iu', $text) === 1;
    }

    public static function in(string $text): bool
    {
        // Um número de telefone português tem nove algarismos; um ano letivo («2026-2027») tem oito.
        return self::hasLink($text)
            || preg_match('/[@＠]/u', $text) === 1
            || preg_match('/(?:\d[\s.\-()]*){9,}/u', $text) === 1;
    }
}
