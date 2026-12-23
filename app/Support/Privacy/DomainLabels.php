<?php

namespace App\Support\Privacy;

use Illuminate\Support\Str;

/**
 * THE ONE RULE FOR A DOMAIN'S NAME IN ANY AI CONTEXT.
 *
 * A domain is named by the teacher: the application stores whatever was typed
 * when the assessment profile was built (`ProfileBuilder::resolveDomain`) and
 * keeps no marker that tells a standard curricular designation from a title the
 * teacher made up. A name may therefore carry a person («Dislexia – Rui»), a
 * support measure («Apoio psicopedagógico») or a situation, and no filter over
 * free text can promise that it does not. So the decision is not taken over the
 * text: a name travels only when it IS one of the standard designations below
 * (compared without case, accents or extra spaces); any other name travels as a
 * NEUTRAL REFERENCE, «Domínio 1», «Domínio 2»…, numbered in the order the
 * domains are listed in the request.
 *
 * NOTHING SAYS THAT SOMETHING WAS LEFT OUT. The neutral reference is the same
 * for every name that is not on the list, whether the name was merely unusual
 * or deeply sensitive, and it is numbered from 1 over the names that need it,
 * so two requests that differ only in what an excluded name says are the same
 * request. The same domain gets the same reference in every sentence of one
 * request, which is why callers hold ONE instance per request. The teacher sees
 * the real names everywhere in the application and in every document.
 *
 * THE LIST IS A POLICY LIST, not a heuristic: it holds the designations of the
 * domains of the Portuguese basic and secondary curricula and the usual
 * cross-curricular ones. A designation that belongs and is missing costs only
 * a less readable reference («Domínio 2» instead of «Geometria»); a name that
 * should not be there is a change to this file, reviewed as one.
 */
final class DomainLabels
{
    /** @var list<string> */
    public const STANDARD = [
        // Português
        'Oralidade', 'Leitura', 'Escrita', 'Educação Literária', 'Gramática', 'Compreensão do Oral', 'Expressão Oral',
        'Compreensão da Leitura', 'Expressão Escrita', 'Léxico', 'Funcionamento da Língua', 'Leitura e Escrita',
        // Matemática
        'Números e Operações', 'Álgebra', 'Geometria e Medida', 'Geometria', 'Medida', 'Organização e Tratamento de Dados',
        'Dados', 'Resolução de problemas', 'Cálculo mental', 'Cálculo', 'Raciocínio matemático', 'Comunicação matemática',
        'Números', 'Funções', 'Probabilidades e Estatística', 'Trigonometria', 'Análise Infinitesimal',
        // Línguas estrangeiras
        'Compreensão Oral', 'Compreensão Escrita', 'Interação Oral', 'Interação Escrita', 'Produção Oral', 'Produção Escrita',
        'Listening', 'Reading', 'Writing', 'Speaking', 'Língua e Cultura', 'Intercultural',
        // Ciências, História, Geografia, etc.
        'Conhecimento', 'Conhecimentos', 'Aplicação', 'Comunicação', 'Participação', 'Pesquisa', 'Investigação',
        'Trabalho prático', 'Trabalho laboratorial', 'Trabalho de projeto', 'Questão-aula', 'Testes', 'Fichas',
        'Domínio cognitivo', 'Domínio psicomotor',
        'Capacidades físicas', 'Jogos', 'Ginástica', 'Atletismo', 'Dança', 'Desportos coletivos', 'Aptidão física',
        'Música', 'Expressão Plástica', 'Expressão Dramática', 'Desenho', 'Interpretação e Comunicação', 'Experimentação e Criação',
        'Apropriação e Reflexão', 'Tecnologias da Informação', 'Literacia digital', 'Pensamento computacional',
        'Cidadania', 'Cidadania e Desenvolvimento',
    ];

    /** @var array<string, true> normalised standard designations */
    private static array $standard = [];

    /** @var array<string, string> normalised name → reference, for the names that need one */
    private array $references = [];

    /**
     * @param  iterable<mixed>  $names  the names of the request's domains, in the order they are listed
     */
    public static function forNames(iterable $names): self
    {
        $labels = new self;

        foreach ($names as $name) {
            if (is_string($name)) {
                $labels->label($name);
            }
        }

        return $labels;
    }

    /**
     * The rows of a list of domains in an order that does not depend on their
     * NAMES: the screen lists domains alphabetically, and the position of a
     * hidden name in that list would say something about it. They go by the
     * domain's own id (creation order); rows without one keep their place after.
     *
     * @template T
     *
     * @param  array<array-key, T>  $rows
     * @return list<T>
     */
    public static function inStableOrder(array $rows, string $idKey = 'domain_id'): array
    {
        $rows = array_values($rows);

        usort($rows, function (mixed $left, mixed $right) use ($idKey): int {
            $a = is_array($left) && is_int($left[$idKey] ?? null) ? $left[$idKey] : PHP_INT_MAX;
            $b = is_array($right) && is_int($right[$idKey] ?? null) ? $right[$idKey] : PHP_INT_MAX;

            return $a <=> $b;
        });

        return $rows;
    }

    /** What may be said about this domain: its own name when it is a standard designation, a neutral reference otherwise. */
    public function label(string $name): string
    {
        $key = self::normalise($name);

        if (self::isStandardKey($key)) {
            return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        }

        return $this->references[$key] ??= 'Domínio '.(count($this->references) + 1);
    }

    public static function isStandard(string $name): bool
    {
        return self::isStandardKey(self::normalise($name));
    }

    private static function isStandardKey(string $key): bool
    {
        if (self::$standard === []) {
            foreach (self::STANDARD as $designation) {
                self::$standard[self::normalise($designation)] = true;
            }
        }

        return isset(self::$standard[$key]);
    }

    private static function normalise(string $name): string
    {
        $ascii = Str::lower(Str::ascii($name));

        return trim(preg_replace('/\s+/u', ' ', $ascii) ?? $ascii);
    }
}
