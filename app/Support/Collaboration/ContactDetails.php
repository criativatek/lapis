<?php

namespace App\Support\Collaboration;

/**
 * Contactos dentro de um texto curto que outras pessoas vão ler: ligações, endereços de email e
 * números de telefone. Serve a apresentação de um convite (só as ligações), o que a pesquisa pelo
 * nome mostra (nenhum dos três), a mensagem de uma partilha de materiais (só as ligações), os avisos
 * da pré-visualização e o nome de quem partilha nos emails (plainName).
 *
 * UMA LIGAÇÃO É QUALQUER PADRÃO DE ENDEREÇO, não uma lista de terminações: um esquema (`https:`,
 * `ftp://`), `www.`, um endereço IP, ou um nome de domínio — etiqueta, ponto, terminação de duas ou
 * mais letras (`premio.xyz`, `escola.app`, `dgae.gov`, `bit.co/abc`) —, também disfarçado com `[.]`,
 * `(.)`, `[dot]`, `(dot)` ou ` dot `. Para não tomar por ligação o português corrente, a etiqueta tem
 * de ter duas ou mais letras ou algarismos («p.ex.», «n.os» não são domínios); com uma só, conta
 * apenas antes de uma terminação conhecida (`x.com`, `t.co`). Um ponto seguido de espaço (fim de
 * frase) nunca forma um domínio. Uma barra solta («e/ou», «1/2») também não: só a de um endereço. O
 * nome de um ficheiro de escritório («ficha.pdf», «grelha.xlsx») também não é uma ligação.
 */
final class ContactDetails
{
    /** As terminações com que uma etiqueta de uma só letra ainda é um endereço (`x.com`, `t.co`). */
    private const SHORT_LABEL_TLDS = 'com|co|pt|net|org|io|me|eu|ly|app|info|xyz|gov|edu|be|gl|gg|to|tv|ai|so|fm|link|site|online';

    /** Extensões de ficheiros que não são terminações de domínio: «ficha.pdf» não é uma ligação. */
    private const FILE_EXTENSIONS = 'pdf|docx?|xlsx?|pptx?|odt|ods|odp|txt|rtf|csv|jpe?g|png|gif|svg|webp|heic';

    public static function hasLink(string $text): bool
    {
        // Os disfarces do ponto passam a ponto, para os mesmos padrões os apanharem.
        $normalized = (string) preg_replace('~\s*(?:\[\s*\.\s*\]|\(\s*\.\s*\)|\{\s*\.\s*\}|\[\s*dot\s*\]|\(\s*dot\s*\)|\s+dot\s+)\s*~iu', '.', $text);

        $boundary = '(?<![\p{L}\p{N}_-])';
        $label = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])';
        $end = '(?![\p{L}\p{N}_-])';

        return preg_match('~(?:https?:|[a-z][a-z0-9+.\-]*://)~iu', $normalized) === 1
            || preg_match('~'.$boundary.'www\.~iu', $normalized) === 1
            || preg_match('~'.$boundary.'\d{1,3}(?:\.\d{1,3}){3}(?!\d)~u', $normalized) === 1
            || preg_match('~'.$boundary.$label.'(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.(?!(?:'.self::FILE_EXTENSIONS.')'.$end.')[a-z]{2,}'.$end.'~iu', $normalized) === 1
            || preg_match('~'.$boundary.'[a-z0-9]\.(?:'.self::SHORT_LABEL_TLDS.')'.$end.'~iu', $normalized) === 1;
    }

    public static function in(string $text): bool
    {
        // Um número de telefone português tem nove algarismos; um ano letivo («2026-2027») tem oito.
        return self::hasLink($text)
            || preg_match('/[@＠]/u', $text) === 1
            || preg_match('/(?:\d[\s.\-()]*){9,}/u', $text) === 1;
    }

    /**
     * Um NOME DE PESSOA tal como pode seguir num email em nosso nome: só letras (com acentos), espaços,
     * apóstrofo, hífen e o ponto de uma abreviatura ou inicial — seguido de espaço, do fim ou de uma só
     * letra («Ana M. Silva», «J.P. Costa», «Prof.ª Ana»). Até 80 carateres. Tudo o resto (algarismos,
     * `@`, `/`, `:`, parênteses, um ponto seguido de letras como em `lapis.info`) não é um nome: quem
     * usa isto escreve no seu lugar uma indicação genérica.
     */
    public static function plainName(string $name): bool
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > 80 || preg_match('/\p{L}/u', $name) !== 1) {
            return false;
        }

        return preg_match("/^(?:\\p{L}\\p{M}*|['’\\- ]|\\.(?=$| |\\p{L}\\p{M}*(?:$| |\\.)))+$/u", $name) === 1
            && ! self::in($name);
    }
}
