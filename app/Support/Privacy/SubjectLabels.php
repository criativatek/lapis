<?php

namespace App\Support\Privacy;

use Illuminate\Support\Str;

/**
 * THE ONE RULE FOR A SUBJECT'S NAME IN ANY AI CONTEXT — the rule `DomainLabels`
 * applies to domains, applied to the discipline.
 *
 * A subject is named by the organization (`SubjectController`), with no catalogue
 * behind it. Most names are the ordinary curricular ones; some are not, and a
 * name like «Apoio tutorial específico» or «Educação Especial» says, about every
 * student in the class, that a support measure or a condition exists — exactly
 * what no AI context may say (#373, «nem a existência da medida»). No filter over
 * free text can promise otherwise, so the decision is not taken over the text: a
 * name travels only when it IS one of the designations below (compared without
 * case, accents or extra spaces); ANY OTHER NAME IS LEFT OUT, and the context
 * simply has no «Disciplina» line.
 *
 * NOTHING SAYS THAT SOMETHING WAS LEFT OUT. An unusual name and a sensitive one
 * produce the same request, so two requests that differ only in what an excluded
 * name says are the same request. The teacher sees the real name everywhere in
 * the application and in every document.
 *
 * THE LIST IS A POLICY LIST, not a heuristic: the disciplines of the Portuguese
 * basic and secondary curricula. Deliberately NOT on it: names that describe a
 * support or a condition (Apoio…, Português Língua Não Materna, Educação
 * Especial, tutorias) and religious education (a special category of data). A
 * discipline that belongs and is missing costs only a less specific reading; a
 * name that should not be there is a change to this file, reviewed as one.
 */
final class SubjectLabels
{
    /** @var list<string> */
    public const STANDARD = [
        // 1.º ciclo
        'Português', 'Matemática', 'Estudo do Meio', 'Educação Artística', 'Expressões Artísticas',
        'Educação Física', 'Inglês', 'Cidadania e Desenvolvimento',
        // 2.º e 3.º ciclos
        'História e Geografia de Portugal', 'Ciências Naturais', 'Físico-Química', 'Ciências Físico-Químicas',
        'História', 'Geografia', 'Francês', 'Espanhol', 'Alemão', 'Educação Visual', 'Educação Tecnológica',
        'Educação Musical', 'Tecnologias da Informação e Comunicação', 'TIC',
        // Secundário (científico-humanísticos)
        'Português A', 'Filosofia', 'Matemática A', 'Matemática B', 'Matemática Aplicada às Ciências Sociais',
        'Física e Química A', 'Biologia e Geologia', 'Biologia', 'Geologia', 'Física', 'Química',
        'História A', 'História B', 'História da Cultura e das Artes', 'Geometria Descritiva A', 'Desenho A',
        'Economia A', 'Economia C', 'Geografia A', 'Geografia C', 'Literatura Portuguesa', 'Latim A', 'Latim B',
        'Grego', 'Sociologia', 'Psicologia B', 'Ciência Política', 'Direito', 'Antropologia',
        'Aplicações Informáticas B', 'Oficina de Artes', 'Oficina de Multimédia B', 'Materiais e Tecnologias',
        'Clássicos da Literatura', 'Inglês Continuação', 'Francês Continuação', 'Espanhol Continuação',
        'Alemão Continuação', 'Francês Iniciação', 'Espanhol Iniciação', 'Alemão Iniciação',
    ];

    /** @var array<string, string> normalised designation → designation */
    private static array $standard = [];

    /**
     * What may be said about this subject: the standard designation when the
     * name is one, null otherwise (and `AiContext::add()` then adds nothing).
     */
    public static function forAi(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        return self::standard()[self::normalise($name)] ?? null;
    }

    public static function isStandard(string $name): bool
    {
        return self::forAi($name) !== null;
    }

    /** @return array<string, string> */
    private static function standard(): array
    {
        if (self::$standard === []) {
            foreach (self::STANDARD as $designation) {
                self::$standard[self::normalise($designation)] = $designation;
            }
        }

        return self::$standard;
    }

    private static function normalise(string $name): string
    {
        $ascii = Str::lower(Str::ascii($name));

        return trim(preg_replace('/\s+/u', ' ', $ascii) ?? $ascii);
    }
}
