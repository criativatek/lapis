<?php

namespace App\Support\Collaboration;

/**
 * Contactos dentro de um texto curto que outras pessoas vão ler: ligações, endereços de email e
 * números de telefone. Serve a apresentação de um convite (só as ligações), o que a pesquisa pelo
 * nome mostra (clearContactIn), a mensagem de uma partilha de materiais (só as ligações), os avisos
 * da pré-visualização e o nome de quem partilha nos emails (plainName).
 *
 * O QUE CONTA COMO LIGAÇÃO: um esquema (`https:`, `ftp://`), `www.`, um endereço IP, um endereço com
 * caminho (`premio.gratis/x`, `bit.co/abc`), ou um nome de domínio com uma terminação conhecida
 * (`premio.xyz`, `escola.app`, `dgae.gov`, `lapispro-seguro.info`), também com letras acentuadas
 * (`prémio.app`) e disfarçado com `[.]`, `(.)` colado, `[dot]`, `(dot)` ou ` dot `. A expressão antiga
 * (`com|pt|net|org|io|ly|me|eu` depois de qualquer letra, algarismo, `_` ou `-`: `informação.pt`,
 * `premio.com-`) continua a valer, sobre o texto tal como foi escrito: nada do que ela recusava passa.
 *
 * O PORTUGUÊS CORRENTE NÃO É UMA LIGAÇÃO: as abreviaturas coladas («Ex.mo», «S.to», «M.to», «Av.da»,
 * «art.º», «Prof.ª», «Sec.Dr.», «Esc.Sec.de», «cap.IV», «Prof.Ana»), os pontos sem espaço antes de uma
 * palavra que não é uma terminação conhecida («Agrup.de Escolas», «Obrigada.Bom dia», «Muito.bem»,
 * «Grupo 500.No 3.º ciclo»), o `(.)` isolado, uma barra solta («e/ou», «1/2») e os nomes de ficheiros («ficha.pdf»,
 * «index.html», «Node.js»). A etiqueta de um domínio tem duas ou mais letras ou algarismos; com uma
 * só, conta apenas antes de uma terminação de encurtadores (`x.com`, `t.co`).
 */
final class ContactDetails
{
    /** A lista da expressão antiga. */
    private const OLD_TLDS = 'com|pt|net|org|io|ly|me|eu';

    /** Terminações conhecidas, curtas e longas. Uma palavra que não está aqui, depois de um ponto, não faz um domínio. */
    private const KNOWN_TLDS = 'com|co|pt|net|org|io|me|eu|ly|app|info|xyz|gov|edu|biz|be|gl|gg|tv|ai|fm|top|club|pro|br|fr|uk|cc|ws|tk|ml|ga|cf|gq|icu|vip|win|bid|sbs|cfd|lol|ru|cn|nl|ch|link|site|online|store|shop|tech|live|life|world|email|click|today|space|website|cloud|digital|news|blog|zone|page|media|work|mobi|name|rest|asia|travel|jobs|support|services|solutions|network|systems|global|group|team|tools|agency|academy|school|money|bank|finance|help|guru|social|chat|download|stream|video|photo|photos|pics|gift|wiki|host|press|bond|cyou|quest|buzz|fun|gratis|google';

    /** As terminações dos encurtadores: antes delas, uma etiqueta de uma só letra ainda é um endereço. */
    private const SHORT_LABEL_TLDS = 'com|co|io|ly|me|gl|gg|tv|fm|app|xyz|link';

    /** Terminações que também são palavras escolares: com maiúscula, depois de uma palavra com maiúscula, são texto. */
    private const SCHOOL_WORD_TLDS = ['Global', 'Social', 'Digital', 'Online', 'Info', 'Site', 'App'];

    /** Extensões de ficheiros que não são terminações de domínio. */
    private const FILE_EXTENSIONS = 'pdf|docx?|xlsx?|pptx?|odt|ods|odp|txt|rtf|csv|jpe?g|png|gif|svg|webp|heic|js|html?|css|php|json|xml';

    /** Abreviaturas portuguesas que se escrevem coladas à palavra seguinte («Prof.Ana», «Sec.Dr.»). */
    private const ABBREVIATIONS = 'sr|sra|srs|sras|dr|dra|drs|dras|prof|profs|eng|enga|arq|ex|exmo|exma|exmos|exmas|av|art|arts|cap|caps|sec|séc|esc|sto|sta|pág|pag|pp|vol|fig|tel|obs|ref|etc|ed|est|lic|mest|doc|dto|dta|agrup|coord|dep|depto|eb|es|ee|ens|prov|min|reg|resp';

    public static function hasLink(string $text): bool
    {
        return self::detectLink($text) !== null;
    }

    public static function in(string $text): bool
    {
        return self::detectContact($text) !== null;
    }

    /**
     * O trecho que faz do texto uma ligação, para a mensagem de recusa o citar, ou nulo. Só quem constrói a
     * mensagem o pede: `hasLink` e `in` não calculam o trecho.
     */
    public static function linkFragment(string $text): ?string
    {
        $found = self::detectLink($text);

        return $found === null ? null : self::quoted($text, $found);
    }

    /**
     * O trecho que é um contacto — uma ligação, um endereço de email ou um telefone —, ou nulo.
     */
    public static function contactFragment(string $text): ?string
    {
        $found = self::detectContact($text);

        return $found === null ? null : self::quoted($text, $found);
    }

    /**
     * @return array{string, bool}|null o trecho e se veio do texto preparado (então tem de se procurar no escrito)
     */
    private static function detectContact(string $text): ?array
    {
        // Um `@` em qualquer sítio, ou um número de telefone (nove algarismos; um ano letivo, «2026-2027»,
        // tem oito).
        if (preg_match('/[@＠]/u', $text, $at, PREG_OFFSET_CAPTURE) === 1) {
            return [self::tokenAround($text, $at[0][1]), false];
        }

        if (preg_match('/\d(?:[\s.\-()]*\d){8,}/u', $text, $phone) === 1) {
            return [$phone[0], false];
        }

        return self::detectLink($text);
    }

    /**
     * @return array{string, bool}|null
     */
    private static function detectLink(string $text): ?array
    {
        // A expressão antiga inteira, sobre o texto tal como foi escrito: um esquema, `www.`, `://` em
        // qualquer sítio, e as terminações de sempre. Nada do que ela recusava passa.
        if (preg_match('~https?:|www\.|://~iu', $text, $scheme, PREG_OFFSET_CAPTURE) === 1) {
            return [self::tokenAround($text, $scheme[0][1]), false];
        }

        if (preg_match('~[\p{L}\p{N}_-]+\.(?:'.self::OLD_TLDS.')\b~iu', $text, $old) === 1) {
            return [$old[0], false];
        }

        $prepared = self::prepared($text);
        $boundary = '(?<![\p{L}\p{N}_-])';

        // `www.` disfarçado (`www[.]exemplo`), que só aparece depois de preparar o texto.
        if (preg_match('~'.$boundary.'www\.~iu', $prepared, $www, PREG_OFFSET_CAPTURE) === 1) {
            return [self::tokenAround($prepared, $www[0][1]), true];
        }

        foreach ([
            '~'.$boundary.'\d{1,3}(?:\.\d{1,3}){3}(?!\d)~u',
            '~[\p{L}\p{N}_-]+\.(?:'.self::OLD_TLDS.')\b~iu',
        ] as $pattern) {
            if (preg_match($pattern, $prepared, $match) === 1) {
                return [$match[0], true];
            }
        }

        $domain = self::domainIn($prepared);

        return $domain === null ? null : [$domain, true];
    }

    /** A palavra (sem espaços) do texto que contém a posição `$offset` (em bytes). */
    private static function tokenAround(string $text, int $offset): string
    {
        $before = (string) preg_replace('/^.*\s/su', '', substr($text, 0, $offset));
        $after = (string) preg_replace('/\s.*$/su', '', substr($text, $offset));

        return $before.$after;
    }

    /**
     * A citação para a mensagem: no máximo 60 carateres e, se o trecho veio do texto preparado, tal como
     * está no texto escrito. Nunca falha: sem correspondência, ou com um erro da expressão, cita o trecho
     * preparado.
     *
     * @param  array{string, bool}  $found
     */
    private static function quoted(string $text, array $found): string
    {
        [$fragment, $prepared] = $found;
        $fragment = mb_substr($fragment, 0, 60);

        if (! $prepared) {
            return $fragment;
        }

        try {
            return mb_substr(self::inOriginal($text, $fragment), 0, 60);
        } catch (\Throwable) {
            return $fragment;
        }
    }

    /**
     * O trecho tal como está no texto escrito: um disfarce (`exemplo [.] com`) ou o ponto de uma abreviatura
     * foram mudados para procurar, e a mensagem cita o que a pessoa escreveu.
     */
    private static function inOriginal(string $text, string $fragment): string
    {
        if (str_contains($text, $fragment)) {
            return $fragment;
        }

        $dot = '(?:\s*(?:\[\s*\.\s*\]|\(\s*\.\s*\)|\{\s*\.\s*\}|\[\s*dot\s*\]|\(\s*dot\s*\)|\s+dot\s+)\s*|\.)';
        $pattern = '';

        foreach (mb_str_split($fragment) as $character) {
            $pattern .= match ($character) {
                '.' => $dot,
                ' ' => '[\s.]',
                default => preg_quote($character, '~'),
            };
        }

        $result = @preg_match('~'.$pattern.'~iu', $text, $match);

        return $result === 1 ? $match[0] : $fragment;
    }

    /**
     * Só os contactos CLAROS, para nomes que outras pessoas procuram: `@`, um telefone, um esquema, `www.`,
     * um IP ou um domínio com uma terminação conhecida. «Prof.Ana Costa», «Ana.Luz», «Maria M.de Lurdes» e
     * «Ana Sr.de Almeida» são nomes: uma inicial antes de um ponto nunca é um domínio.
     */
    public static function clearContactIn(string $text): bool
    {
        return self::contactFragment($text) !== null;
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

    /**
     * Um nome de domínio no texto já preparado: com caminho (terminação em minúsculas), com uma terminação
     * conhecida, ou de uma só letra antes de um encurtador.
     */
    private static function domainIn(string $prepared): ?string
    {
        $boundary = '(?<![\p{L}\p{N}_-])';
        $end = '(?![\p{L}\p{N}_-])';
        $label = '[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])';
        $subdomains = '(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?)*';
        $notFile = '(?!(?:'.self::FILE_EXTENSIONS.')'.$end.')';

        // Com caminho, a terminação em minúsculas («Aluno/a», «Pai/Mãe», «Inf/Com» são texto).
        if (preg_match('~'.$boundary.$label.$subdomains.'\.'.$notFile.'\p{Ll}{2,}/\S*~u', $prepared, $withPath) === 1) {
            return $withPath[0];
        }

        // Duas palavras com maiúscula separadas por um ponto, a segunda escolar («Agrupamento.Digital»,
        // «Projeto.Global»), são texto: só com exatamente duas etiquetas, a primeira só de letras, e sem
        // `/`, `?`, `:` logo a seguir. «Premio.Xyz», «Premio.App/ganhar» e «Aceda.lapispro-seguro.Info» são
        // endereços.
        if (preg_match_all('~'.$boundary.'('.$label.')('.$subdomains.')\.('.self::KNOWN_TLDS.')'.$end.'~iu', $prepared, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $match) {
                $after = substr($prepared, $match[0][1] + strlen($match[0][0]), 1);
                $words = $match[2][0] === ''
                    && preg_match('/^\p{Lu}\p{L}*$/u', $match[1][0]) === 1
                    && in_array($match[3][0], self::SCHOOL_WORD_TLDS, true)
                    && ! in_array($after, ['/', '?', ':'], true);

                if (! $words) {
                    return $match[0][0];
                }
            }
        }

        if (preg_match('~'.$boundary.'[a-z0-9]\.(?:'.self::SHORT_LABEL_TLDS.')'.$end.'(?:/\S*)?~iu', $prepared, $short) === 1) {
            return $short[0];
        }

        return null;
    }

    /**
     * O texto pronto a procurar: os disfarces do ponto passam a ponto (o `(.)` só quando está colado a
     * uma palavra; isolado, é pontuação) e o ponto das abreviaturas coladas passa a espaço — exceto
     * antes de uma terminação conhecida (`art.com`, `ed.com-premio` e `prof.pt-pt` continuam a ser
     * endereços).
     */
    private static function prepared(string $text): string
    {
        $text = (string) preg_replace(
            '~\s*(?:\[\s*\.\s*\]|\{\s*\.\s*\}|\[\s*dot\s*\]|\(\s*dot\s*\)|\s+dot\s+)\s*|(?<=[\p{L}\p{N}])\(\s*\.\s*\)\s*|\s*\(\s*\.\s*\)(?=[\p{L}\p{N}])~iu',
            '.',
            $text,
        );

        $boundary = '(?<![\p{L}\p{N}_-])';
        $end = '(?![\p{L}\p{N}])';

        // As formas compostas, inteiras: Ex.mo/Ex.ma(s), S.to/S.ta, M.to, Av.da, art.º/art.do, Prof.ª, Dr.ª, n.º.
        $text = (string) preg_replace(
            '~'.$boundary.'(ex|s|m|av|art|arts|prof|dr|eng|n)\.(m[oa]s?|t[oa]s?|d[ao]s?|[ºª°]s?|[oa]s?)'.$end.'~iu',
            '$1 $2',
            $text,
        );

        // As abreviaturas coladas à palavra seguinte, salvo antes de uma terminação conhecida.
        return (string) preg_replace(
            '~'.$boundary.'('.self::ABBREVIATIONS.')\.(?!(?:'.self::KNOWN_TLDS.')(?![\p{L}\p{N}]))~iu',
            '$1 ',
            $text,
        );
    }
}
