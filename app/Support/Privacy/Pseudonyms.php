<?php

namespace App\Support\Privacy;

/**
 * Names out before text leaves the building, names back after it returns.
 *
 * PSEUDONYMISATION, AND THE WORD IS CHOSEN CAREFULLY (§5 of the AI Core brief).
 * This is not anonymisation and must never be called that. «Aluno A» is
 * reversible — this very class reverses it, further down — and the mapping
 * that reverses it exists in memory on this machine for the duration of one
 * request. Under Article 4(5) GDPR that is pseudonymised personal data: the
 * remote system holds a letter, the responsibility stays here, and calling it
 * «anonymous» in a privacy notice would be a false statement to a data subject.
 *
 * WHY IT LIVES IN Support\Privacy AND NOT IN THE FEATURE THAT FIRST NEEDED IT.
 * The algorithm below was written for `App\Services\Reporting\Writing\PseudonymMap`,
 * which still exists and still owns the Reporting-specific question of WHICH
 * names a report is about (its roster, plus the student an individual report
 * concerns). What it no longer owns is HOW a name becomes a pseudonym, because
 * the AI core needs the same rules for material that has nothing to do with a
 * report. One implementation, two entry points — `PseudonymMap` delegates here
 * and its public behaviour is unchanged.
 *
 * ONLY A FULL NAME IS EVER PUT BACK. READ THIS BEFORE TOUCHING ANYTHING BELOW.
 * A teacher writes «a Ana», «o Rui», «Luz natural». A bare part of a name does
 * not identify a person: two pupils can be «Ana», a surname can be an ordinary
 * word, «Maria» can be the middle name of «Zé Maria Pinto». Sending a part as a
 * letter is safe, but PUTTING A NAME BACK for it is not — it would write the
 * wrong pupil's full name into a disciplinary record. So there are two kinds of
 * match, treated differently:
 *
 *   Full names     «Maria Silva Costa» as registered. Replaced by «Aluno A» and
 *                  put back as the full name. This is the only direction in
 *                  which a pseudonym is ever turned into a name.
 *
 *   Bare parts     «Maria», «Silva», «Ana-Rita», «Almeida» (of «D'Almeida»).
 *                  `apply()` still replaces them, for STRUCTURED contexts where
 *                  every value is a full name or text the application wrote. For
 *                  text a TEACHER wrote, the flows use `applyFullNames()` plus
 *                  either `partsIn()` (a rewrite: the part is carried as a
 *                  protected marker and comes back exactly as written) or
 *                  `replaceParts()` (nothing comes back: the part becomes
 *                  «[nome removido]»). A bare part is never attributed to
 *                  anybody.
 *
 * WHAT COUNTS AS A PART, AND WHY EACH RULE IS A COMPROMISE:
 *
 *   Longest first          «Maria Silva Costa» is substituted before «Maria», so
 *                          a full name is never half-replaced.
 *
 *   First names included   A teacher writes «a Maria», not «a Maria Silva
 *                          Costa». A map that only knew full names would cover
 *                          almost nothing of what people actually type.
 *
 *   Short parts included   «a Ana», «o Rui», «o Zé»: every part with two or more
 *                          letters is known, except the particles in
 *                          `PARTICLES` («de», «da», «dos», «e», «van», …).
 *
 *   Hyphens, apostrophes   «Ana-Rita» is known whole AND as «Ana» and «Rita»;
 *                          «D'Almeida» whole and as «Almeida» (the «D» alone is
 *                          not a part). `'` and `’` are one character: a name
 *                          stored with one matches text typed with the other.
 *
 *   Parts are exact        Case-sensitive and whole-word, as the name is
 *                          registered: «Ana» matches «Ana», not «ana» and not
 *                          «Anabela». An ordinary word that equals a surname and
 *                          is written with a capital («Luz» opening a sentence)
 *                          IS a match, and is merely protected — it is never
 *                          swapped for somebody's name.
 *
 *   Whole words only       A name that is a substring of an ordinary word is not
 *                          a name in that word.
 *
 * WHAT IT CANNOT DO, WRITTEN DOWN RATHER THAN HOPED AWAY. It only knows the
 * names it was given. A sibling, a colleague, a student from another class typed
 * into a free-text field is a name this map has never seen. That is why
 * `AiPayloadSanitizer` runs pattern-based identifier removal AFTER this, why it
 * verifies rather than assumes, and why the screens that can carry names say so
 * out loud.
 */
final readonly class Pseudonyms
{
    /** A name part with fewer letters than this is not mapped on its own. See the class docblock. */
    private const MINIMUM_PART_LETTERS = 2;

    /**
     * Connecting words inside a Portuguese name. Never substituted on their
     * own: «Rui de Sá» maps «Rui» and «Sá», and the «de» between them is
     * language, not a name.
     *
     * @var list<string>
     */
    public const PARTICLES = ['de', 'da', 'do', 'dos', 'das', 'e', "d'", 'del', 'van', 'von', 'di', 'du', 'la', 'le'];

    /**
     * AS PALAVRAS QUE SEGURAM O GÉNERO, e o que fica no lugar delas (§42).
     *
     * Vazio significa «desaparece»: «o aluno A melhorou» é «Álvaro Simões
     * melhorou». As contrações voltam à preposição sozinha, que é neutra — e
     * nenhuma delas exige saber o género de quem quer que seja, que é
     * precisamente o ponto.
     *
     * @var array<string, string>
     */
    private const CONNECTORS = [
        'o' => '', 'a' => '', 'os' => '', 'as' => '',
        'um' => '', 'uma' => '', 'uns' => '', 'umas' => '',
        'do' => 'de', 'da' => 'de', 'dos' => 'de', 'das' => 'de',
        'ao' => 'a', 'à' => 'a', 'aos' => 'a', 'às' => 'a',
        'no' => 'em', 'na' => 'em', 'nos' => 'em', 'nas' => 'em',
        'pelo' => 'por', 'pela' => 'por', 'pelos' => 'por', 'pelas' => 'por',
    ];

    /**
     * PRIVATE, LIKE `SanitisedPayload`'s, AND FOR THE SAME REASON. A map handed
     * in from outside is a map nobody built by the rules above — it could be
     * empty when it should not be, or map a name to itself. `of()` and `none()`
     * are the two ways in, and `none()` says «no people are involved here» out
     * loud rather than by passing an empty array that might be an oversight.
     *
     * @param  array<string, string>  $byName  the real name => «Aluno A»
     * @param  string  $prefix  the word the pseudonyms are built on — «Aluno»
     * @param  array<string, string>  $restoreAs  «Aluno A» => the name to put back
     * @param  array<string, string>  $fullNames  the names exactly as registered => «Aluno A» (a subset of `$byName`)
     */
    private function __construct(
        public array $byName,
        private string $prefix = 'Aluno',
        private array $restoreAs = [],
        private array $fullNames = [],
    ) {}

    /** Nothing to substitute. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Build a map from a list of real names.
     *
     * The pseudonym is positional and ephemeral: the first name given becomes
     * «Aluno A», the second «Aluno B». It carries no information about the
     * person and is not stable between requests — two calls about the same class
     * in a different order produce different letters, which is the intended
     * property. A stable pseudonym is a pseudonymous identifier, and a
     * pseudonymous identifier accumulated across requests is a profile.
     *
     * @param  list<string>  $names
     */
    public static function of(array $names, string $prefix = 'Aluno'): self
    {
        $map = [];
        $full = [];
        $seen = [];
        $next = 'A';

        foreach (array_values(array_unique(array_map('trim', $names))) as $name) {
            if ($name === '') {
                continue;
            }

            $pseudonym = $prefix.' '.$next;
            $next++;

            $map[$name] = $pseudonym;
            $full[$name] = $pseudonym;
            $seen[self::normalise($name)] = true;
        }

        // Parts only after EVERY full name is registered, so a part never takes
        // the place of another student's full name.
        foreach ($full as $name => $pseudonym) {
            foreach (self::partsOf((string) $name) as $part) {
                if (! isset($seen[self::normalise($part)])) {
                    $seen[self::normalise($part)] = true;
                    $map[$part] = $pseudonym;
                }
            }
        }

        // Longest first, so «Maria Silva Costa» is never half-replaced by the
        // entry for «Maria».
        $byLength = fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left);
        uksort($map, $byLength);
        uksort($full, $byLength);

        return new self($map, $prefix, array_flip($full), $full);
    }

    /**
     * Every bare part of a registered name: each whitespace-separated token
     * and, for a token with a hyphen or an apostrophe, each fragment of it.
     *
     * @return list<string>
     */
    private static function partsOf(string $name): array
    {
        $parts = [];

        foreach (preg_split('/\s+/u', $name) ?: [] as $token) {
            if (self::isMappablePart($token)) {
                $parts[] = $token;
            }

            foreach (preg_split('/[-\'’]+/u', $token) ?: [] as $fragment) {
                if ($fragment !== $token && self::isMappablePart($fragment)) {
                    $parts[] = $fragment;
                }
            }
        }

        return $parts;
    }

    /** `’` and `'` are one character for matching. */
    private static function normalise(string $text): string
    {
        return strtr($text, ['’' => "'"]);
    }

    /**
     * Whether a part of a name may stand for the person on its own: at least
     * two letters («J.» is an initial, not a name) and not a particle.
     */
    private static function isMappablePart(string $part): bool
    {
        if (preg_match_all('/\p{L}/u', $part) < self::MINIMUM_PART_LETTERS) {
            return false;
        }

        return ! in_array(mb_strtolower($part), self::PARTICLES, true);
    }

    /**
     * A MESMA SUBSTITUIÇÃO, MAS A DEVOLVER «Álvaro Simões» EM VEZ DE «Álvaro
     * Simões Ribeiro da Costa» (§40).
     *
     * QUEM PEDE ISTO É QUEM ESCREVE PARA SER LIDO. Uma análise de turma que
     * enumere seis alunos pelo nome completo é ilegível; primeiro e último nome
     * é como uma pessoa chama outra numa reunião de conselho de turma, e é a
     * forma que o professor reconhece.
     *
     * QUEM NÃO PEDE ISTO É QUEM REESCREVE O QUE O PROFESSOR JÁ TINHA ESCRITO.
     * Numa ocorrência disciplinar ou num relatório, o texto de partida é dele;
     * encurtar-lhe os nomes seria editar-lhe a prosa a pretexto de a devolver.
     *
     * A CORRESPONDÊNCIA NÃO MUDA — o que muda é só o que se põe de volta. O mapa
     * continua a conhecer o nome completo e todos os seus elementos, e por isso
     * continua a apanhá-los todos à saída.
     */
    public function restoringShortNames(): self
    {
        $short = [];

        foreach ($this->restoreAs as $pseudonym => $name) {
            $short[$pseudonym] = self::shorten($name);
        }

        return new self($this->byName, $this->prefix, $short, $this->fullNames);
    }

    /**
     * «Álvaro Simões Ribeiro da Costa» → «Álvaro Simões».
     *
     * O PRIMEIRO E O ÚLTIMO, e não o primeiro e o segundo: é o apelido que
     * distingue dois «Álvaro» na mesma turma, e é ele que uma pauta escreve.
     * Um nome de um só elemento fica como está — não há o que encurtar.
     */
    protected static function shorten(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: []));

        if (count($parts) <= 1) {
            return trim($name);
        }

        return $parts[0].' '.$parts[count($parts) - 1];
    }

    public function isEmpty(): bool
    {
        return $this->byName === [];
    }

    /**
     * Replace every name this map knows — full names AND bare parts — with its
     * pseudonym. For STRUCTURED contexts; see the class docblock. Text a
     * teacher wrote goes through `applyFullNames()` instead.
     */
    public function apply(string $text): string
    {
        foreach ($this->byName as $name => $pseudonym) {
            $text = (string) preg_replace($this->pattern((string) $name), $pseudonym, $text);
        }

        return $text;
    }

    /** Replace only the full names, as registered: the one substitution `rehydrate()` can undo. */
    public function applyFullNames(string $text): string
    {
        foreach ($this->fullNames as $name => $pseudonym) {
            $text = (string) preg_replace($this->pattern((string) $name), $pseudonym, $text);
        }

        return $text;
    }

    /**
     * The bare parts of known names that still appear in the text, as they are
     * written there, longest first. Meant for text already run through
     * `applyFullNames()`.
     *
     * @return list<string>
     */
    public function partsIn(string $text): array
    {
        $found = [];

        foreach ($this->partKeys() as $part) {
            if (preg_match_all($this->pattern($part), $text, $matches) > 0) {
                foreach ($matches[0] as $written) {
                    $found[$written] = true;
                }
            }
        }

        $found = array_map('strval', array_keys($found));
        usort($found, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return $found;
    }

    /** Replace every bare part with a fixed text, for flows where nothing comes back. */
    public function replaceParts(string $text, string $with): string
    {
        $literal = addcslashes($with, '\\$');

        foreach ($this->partKeys() as $part) {
            $text = (string) preg_replace($this->pattern($part), $literal, $text);
        }

        return $text;
    }

    /** @return list<string> bare parts, longest first */
    private function partKeys(): array
    {
        return array_map('strval', array_keys(array_diff_key($this->byName, $this->fullNames)));
    }

    /**
     * PÔR OS NOMES DE VOLTA — e não deixar nenhum pseudónimo chegar ao professor.
     *
     * O QUE ESTAVA ERRADO, E PORQUE ERA GRAVE. A substituição era um
     * `str_replace('Aluno E', …)`, e um modelo não escreve «Aluno E e Aluno F»:
     * escreve «com exceção dos alunos E e F». O prefixo aparece uma vez, no
     * plural, e as letras ficam soltas — nenhuma das duas formas casava com a
     * procura, e o professor via na análise da sua turma uma frase sobre
     * «alunos E e F» que não identifica ninguém e não serve para nada (§39).
     *
     * O QUE ESTA VERSÃO RECONHECE, e cada caso tem o seu teste:
     *
     *   Aluno A          →  Álvaro Simões
     *   aluno A          →  Álvaro Simões
     *   alunos A e B     →  Álvaro Simões e Marta Tomás
     *   Alunos A, B e C  →  Álvaro Simões, Marta Tomás e João Dias
     *
     * E A PARTE QUE NÃO É ÓBVIA: O ARTIGO SAI COM O PSEUDÓNIMO (§42). «o aluno
     * E» é masculino porque «aluno» é masculino, não porque a pessoa o seja;
     * trocar só o pseudónimo produziria «o Marta Tomás», que é exatamente a
     * frase que o produto não pode escrever. Não se infere género nenhum — o
     * artigo simplesmente desaparece, e as contrações que o levam dentro voltam
     * à preposição que são: «dos alunos E e F» → «de Álvaro Simões e Marta
     * Tomás», «ao aluno A» → «a Álvaro Simões».
     *
     * UMA LETRA SOLTA NUNCA É TOCADA. A procura exige o prefixo à frente, e por
     * isso um «E» no meio de uma frase — ou a conjunção «e» — continua a ser o
     * que era (§41). E uma lista com uma letra que este mapa não conhece fica
     * inteira como estava: substituir metade seria pior do que não substituir.
     */
    public function rehydrate(string $text): string
    {
        $text = (string) preg_replace_callback(
            $this->listPattern(),
            fn (array $matches): string => $this->restoreList($matches),
            $text,
        );

        // A REDE DE SEGURANÇA, para tudo o que a procura acima não previu: um
        // pseudónimo escrito de uma forma que ninguém antecipou continua a ser
        // trocado pelo nome, porque o que não pode acontecer de maneira nenhuma
        // é chegar «Aluno E» ao ecrã.
        foreach ($this->restoreAs as $pseudonym => $name) {
            $text = str_replace($pseudonym, $name, $text);
        }

        return $text;
    }

    /**
     * «[o|dos|ao|…] Aluno[s] A[, B][ e C]», com o prefixo insensível a
     * maiúsculas e as letras NÃO.
     *
     * AS LETRAS TÊM DE SER MAIÚSCULAS, e isso não é uma preferência. Um
     * pseudónimo é sempre «Aluno E» com E maiúsculo; aceitar minúsculas faria
     * «o aluno e o professor» ser lido como o pseudónimo «Aluno E» seguido de
     * «o professor», e a frase ficaria destruída.
     */
    protected function listPattern(): string
    {
        $connectors = implode('|', array_map(
            fn (string $connector): string => preg_quote($connector, '/'),
            // Mais longos primeiro: «dos» tem de ser tentado antes de «do».
            $this->connectorsByLength(),
        ));

        return '/(?:(?<![\p{L}\p{N}])(?<connector>(?i:'.$connectors.'))\s+)?'
            .'(?<![\p{L}\p{N}])(?i:'.preg_quote($this->prefix, '/').')s?\s+'
            .'(?<letters>[A-Z](?:(?:\s*,\s*|\s+e\s+)[A-Z])*)'
            .'(?![\p{L}\p{N}])/u';
    }

    /**
     * @return list<string>
     */
    protected function connectorsByLength(): array
    {
        $connectors = array_keys(self::CONNECTORS);

        usort($connectors, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return $connectors;
    }

    /**
     * Uma correspondência inteira, trocada pelos nomes que ela nomeia.
     *
     * @param  array<int|string, string>  $matches
     */
    protected function restoreList(array $matches): string
    {
        $letters = preg_split('/\s*,\s*|\s+e\s+/u', $matches['letters']) ?: [];
        $names = [];

        foreach ($letters as $letter) {
            $name = $this->restoreAs[$this->prefix.' '.$letter] ?? null;

            // UMA LETRA DESCONHECIDA DEIXA A FRASE INTEIRA COMO ESTAVA. Trocar
            // metade de uma enumeração produziria uma frase que mistura nomes e
            // pseudónimos, que é pior do que a frase original.
            if ($name === null) {
                return $matches[0];
            }

            $names[] = $name;
        }

        return $this->connectorFor($matches['connector'] ?? '').$this->enumerate($names);
    }

    /**
     * O que fica no lugar do artigo — nada, ou a preposição que a contração
     * escondia. A maiúscula do original é preservada quando sobra palavra para a
     * levar: «Dos alunos A e B» abre uma frase, e «de» com minúscula no início
     * de uma frase seria um erro novo em vez do que se veio corrigir.
     */
    protected function connectorFor(string $connector): string
    {
        if ($connector === '') {
            return '';
        }

        $replacement = self::CONNECTORS[mb_strtolower($connector)] ?? '';

        if ($replacement === '') {
            return '';
        }

        if (mb_strtoupper(mb_substr($connector, 0, 1)) === mb_substr($connector, 0, 1)) {
            $replacement = mb_strtoupper(mb_substr($replacement, 0, 1)).mb_substr($replacement, 1);
        }

        return $replacement.' ';
    }

    /**
     * «A», «A e B», «A, B e C» — a enumeração como se escreve em português, e
     * não uma lista separada por vírgulas até ao fim.
     *
     * @param  list<string>  $names
     */
    protected function enumerate(array $names): string
    {
        if (count($names) === 1) {
            return $names[0];
        }

        $last = array_pop($names);

        return implode(', ', $names).' e '.$last;
    }

    /**
     * Whether any name this map knows about survived the substitution.
     *
     * ASSERTED RATHER THAN ASSUMED. The substitution is a regex over text this
     * code did not write, and «it cannot happen» is not something to find out
     * from a support ticket.
     */
    public function coversEverythingIn(string $text): bool
    {
        foreach (array_keys($this->byName) as $name) {
            if (preg_match($this->pattern((string) $name), $text) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whole-word, Unicode-aware, and not fooled by accents or by punctuation.
     * `'` and `’` match each other.
     */
    protected function pattern(string $name): string
    {
        $body = implode("['’]", array_map(
            fn (string $piece): string => preg_quote($piece, '/'),
            preg_split("/['’]/u", $name) ?: [$name],
        ));

        return '/(?<![\p{L}\p{N}])'.$body.'(?![\p{L}\p{N}])/u';
    }
}
