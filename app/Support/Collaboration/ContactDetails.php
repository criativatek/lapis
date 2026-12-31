<?php

namespace App\Support\Collaboration;

/**
 * Contactos dentro de um texto curto que outras pessoas vão ler: ligações, endereços de email e
 * números de telefone. Serve a apresentação de um convite (só as ligações), o que a pesquisa pelo
 * nome mostra (clearContactIn), a mensagem de uma partilha de materiais (só as ligações), os avisos
 * da pré-visualização e o nome de quem partilha nos emails (plainName).
 *
 * UMA LIGAÇÃO É QUALQUER PADRÃO DE ENDEREÇO, não só uma lista de terminações: um esquema (`https:`,
 * `ftp://`), `www.`, um endereço IP, ou um nome de domínio — etiqueta, ponto, terminação de duas ou
 * três letras (`premio.xyz`, `escola.app`, `dgae.gov`, `bit.co/abc`) ou uma terminação longa conhecida
 * (`.info`, `.online`…) —, também disfarçado com `[.]`, `(.)` colado, `[dot]`, `(dot)` ou ` dot `. A
 * expressão antiga (as terminações `com|pt|net|org|io|ly|me|eu` depois de qualquer letra, também
 * acentuada, algarismo, `_` ou `-`: `informação.pt`, `ana_escola.pt`, `premio.com-`) continua a valer.
 *
 * O PORTUGUÊS CORRENTE NÃO É UMA LIGAÇÃO: as abreviaturas coladas («Ex.mo», «S.to», «Av.da», «art.º»,
 * «Prof.ª», «Sec.Dr.», «Esc.Sec.», «cap.IV», «Prof.Ana»), «p.ex.», «n.os», um fim de frase sem espaço
 * seguido de uma palavra longa («Obrigada.Segue»), o `(.)` isolado («ponto final (.) no fim»), uma barra
 * solta («e/ou», «1/2») e os nomes de ficheiros («ficha.pdf», «index.html», «Node.js»). A etiqueta de um
 * domínio tem duas ou mais letras ou algarismos; com uma só, conta apenas antes de uma terminação
 * conhecida (`x.com`, `t.co`).
 */
final class ContactDetails
{
    /** As terminações curtas mais usadas: antes delas, uma etiqueta de uma letra ou uma abreviatura ainda é um endereço. */
    private const KNOWN_TLDS = 'com|co|pt|net|org|io|me|eu|ly|app|info|xyz|gov|edu|biz|be|gl|gg|to|tv|ai|so|fm|link|site|online|top|club|pro|br|es|fr|uk|de|us';

    /** Terminações de quatro ou mais letras que contam (as outras palavras longas depois de um ponto não). */
    private const LONG_TLDS = 'info|link|site|online|store|shop|tech|live|life|world|email|click|today|space|website|cloud|digital|news|blog|zone|page|media|club|work|mobi|name|rest|asia|travel|jobs|support|services|solutions|network|systems|global|group|team|tools|agency|academy|school|money|bank|finance|help|guru|social|chat|download|stream|video|photo|photos|pics|gift|wiki|host|press|bond|cyou|quest|buzz|fun';

    /** Extensões de ficheiros que não são terminações de domínio. */
    private const FILE_EXTENSIONS = 'pdf|docx?|xlsx?|pptx?|odt|ods|odp|txt|rtf|csv|jpe?g|png|gif|svg|webp|heic|js|html?|css|php|json|xml';

    /** Abreviaturas portuguesas que se escrevem coladas à palavra seguinte («Prof.Ana», «Sec.Dr.»). */
    private const ABBREVIATIONS = 'sr|sra|srs|sras|dr|dra|drs|dras|prof|profs|eng|enga|arq|ex|exmo|exma|exmos|exmas|av|art|arts|cap|caps|sec|séc|esc|sto|sta|pág|pag|pp|vol|fig|tel|obs|ref|etc|ed|est|lic|mest|doc|dto|dta';

    public static function hasLink(string $text): bool
    {
        $text = self::prepared($text);

        $boundary = '(?<![\p{L}\p{N}_-])';
        $label = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])';
        $end = '(?![\p{L}\p{N}_-])';
        $notFile = '(?!(?:'.self::FILE_EXTENSIONS.')'.$end.')';

        return preg_match('~(?:https?:|[a-z][a-z0-9+.\-]*://)~iu', $text) === 1
            || preg_match('~'.$boundary.'www\.~iu', $text) === 1
            || preg_match('~'.$boundary.'\d{1,3}(?:\.\d{1,3}){3}(?!\d)~u', $text) === 1
            || preg_match('~'.$boundary.$label.'(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.'.$notFile.'(?:[a-z]{2,3}|'.self::LONG_TLDS.')'.$end.'~iu', $text) === 1
            || preg_match('~'.$boundary.'[a-z0-9]\.(?:'.self::KNOWN_TLDS.')'.$end.'~iu', $text) === 1
            // A expressão de sempre, com letras acentuadas e `_` na etiqueta.
            || preg_match('~[\p{L}\p{N}_-]+\.(?:com|pt|net|org|io|ly|me|eu)\b~iu', $text) === 1;
    }

    public static function in(string $text): bool
    {
        // Um número de telefone português tem nove algarismos; um ano letivo («2026-2027») tem oito.
        return self::hasLink($text)
            || preg_match('/[@＠]/u', $text) === 1
            || preg_match('/(?:\d[\s.\-()]*){9,}/u', $text) === 1;
    }

    /**
     * Só os contactos CLAROS, para nomes que outras pessoas procuram: `@`, um telefone, um esquema, `www.`,
     * um IP ou um domínio com uma terminação conhecida. «Prof.Ana Costa» e «Ana.Luz» são nomes.
     */
    public static function clearContactIn(string $text): bool
    {
        $prepared = self::prepared($text);

        return preg_match('/[@＠]/u', $text) === 1
            || preg_match('/(?:\d[\s.\-()]*){9,}/u', $text) === 1
            || preg_match('~(?:https?:|[a-z][a-z0-9+.\-]*://)~iu', $prepared) === 1
            || preg_match('~(?<![\p{L}\p{N}_-])www\.~iu', $prepared) === 1
            || preg_match('~(?<![\p{L}\p{N}_-])\d{1,3}(?:\.\d{1,3}){3}(?!\d)~u', $prepared) === 1
            || preg_match('~[\p{L}\p{N}_-]\.(?:'.self::KNOWN_TLDS.')(?![\p{L}\p{N}_-])~iu', $prepared) === 1
            || preg_match('~[\p{L}\p{N}_-]+\.(?:com|pt|net|org|io|ly|me|eu)\b~iu', $prepared) === 1;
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
     * O texto pronto a procurar: os disfarces do ponto passam a ponto (o `(.)` só quando está colado a
     * uma palavra; isolado, é pontuação) e o ponto das abreviaturas coladas passa a espaço — exceto
     * antes de uma terminação conhecida (`art.com` continua a ser um endereço).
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

        // As formas compostas, inteiras: Ex.mo/Ex.ma(s), S.to/S.ta, Av.da, art.º/art.do, Prof.ª, Dr.ª, n.º.
        $text = (string) preg_replace(
            '~'.$boundary.'(ex|s|av|art|arts|prof|dr|eng|n)\.(m[oa]s?|t[oa]s?|d[ao]s?|[ºª°]s?|[oa]s?)'.$end.'~iu',
            '$1 $2',
            $text,
        );

        // As abreviaturas coladas à palavra seguinte, salvo antes de uma terminação conhecida.
        return (string) preg_replace(
            '~'.$boundary.'('.self::ABBREVIATIONS.')\.(?!(?:'.self::KNOWN_TLDS.')(?![\p{L}\p{N}_-]))~iu',
            '$1 ',
            $text,
        );
    }
}
