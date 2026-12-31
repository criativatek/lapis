<?php

namespace App\Services\Assessment\Descriptors;

/**
 * As palavras de um descritor que coincidem com o nome (ou parte do nome) de um aluno.
 *
 * `strong`: um nome — escrito com maiúscula inicial (fora da primeira palavra do texto), ou um
 * nome e um apelido do mesmo aluno seguidos —, e recusa-se sempre. Sem isso é provavelmente uma
 * palavra comum («clara», «dias», ou «Clara» no início da frase): o professor pode confirmar que
 * não se refere a um aluno (nunca ao partilhar).
 *
 * `words`: todas as palavras em causa, tal como escritas, pela ordem do texto.
 */
final readonly class DescriptorNameMatch
{
    /**
     * @param  list<string>  $words
     */
    public function __construct(public array $words, public bool $strong) {}

    public function word(): string
    {
        return $this->words[0];
    }

    /** As palavras em causa, para uma mensagem: «clara», «dias». */
    public function quoted(): string
    {
        return implode(', ', array_map(fn (string $word): string => '«'.$word.'»', $this->words));
    }

    /** O texto com as palavras em causa trocadas por «[nome]», para identificar o descritor sem nomear o aluno. */
    public function masked(string $text): string
    {
        $visible = str_replace(["\u{00AD}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}"], '', $text);
        $normalized = \Normalizer::normalize($visible, \Normalizer::FORM_C);
        $masked = is_string($normalized) ? $normalized : $visible;

        foreach ($this->words as $word) {
            $masked = (string) preg_replace('/(?<![\p{L}\p{M}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{M}\p{N}])/u', '[nome]', $masked);
        }

        return $masked;
    }
}
