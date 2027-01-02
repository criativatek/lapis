<?php

namespace App\Services\Progress\Ai\Results;

/**
 * The only free text the engine writes is inside a suggestion; this is what it
 * may not contain. A suggestion proposes work to do: it states nothing about
 * what happened, who the student is or why.
 *
 * A WORD LIST IS A FLOOR, NOT A PROOF. The structure does the rest: a suggestion
 * is bound to facts about its subject, is labelled as a suggestion, and the
 * teacher reads it.
 */
final class SuggestionGuard
{
    public const MAX_LENGTH = 300;

    /** Character, ability, health, support services, family, grades and ranking. */
    private const FORBIDDEN = [
        '/\b(personalidade|car[aá]cter|atitude\w*|postura|passiv[oa]\w*|intelig\w+|capaz\w*|incapa\w+|motiva\w+|desmotiv\w+|interess\w+|desinteress\w+|esfor[cç]\w*|empenh\w+|maturidade|imatur\w+|pregui\w+|desaten\w+|distra[ií]\w+|concentra[cç]\w+|comportament\w+|indisciplin\w+|inseguran[cç]a|insegur[oa]|desorganiz\w+|pouco cuidado|falta de cuidado)\b/iu',
        '/\b(falta de (aten[cç][aã]o|estudo|trabalho|h[aá]bitos|pr[aá]tica|acompanhamento|bases)|n[aã]o (estuda|liga)\w*|estuda\w* pouco|(estudar|trabalhar) em casa)\b/iu',
        '/\b(diagn[oó]stico (cl[ií]nico|m[eé]dico)|dislexi\w+|discalculi\w+|disortografi\w+|d[eé]fice|hiperativ\w+|perturba\w+|ansiedade|ansios\w+|autis\w+|phda|tdah|psic[oó]log\w+|psicologia|psicopedag\w+|terapi\w+|terapeut\w+|m[eé]dic[oa]s?|sa[uú]de|encaminh\w+|sinaliz\w+|emaei|equipa multidisciplinar|planos? de (recupera[cç][aã]o|acompanhamento|apoio)|dificuldades? (de aprendizagem|espec[ií]fic[a]s?)|necessidades? (educativas?|espec[ií]fic[a]s?)|medidas? (seletivas?|adicionais|adicional|universais|universal|de suporte|de apoio)|apoio (especializado|educativo|tutorial)|educa[cç][aã]o especial)(?![\p{L}])/iu',
        '/\b(fam[ií]lia\w*|encarregad[oa]s? de educa[cç][aã]o|os pais|socioecon\w+|explica[cç][oõ]es (fora|particulares)|explicador\w*)\b/iu',
        '/\b(reten[cç][aã]o|retid[oa]|reprov\w+|aprova[cç][aã]o|aprovad[oa]|transit\w+|passar de ano|chumb\w+|em risco|nota|classifica[cç]\w+|n[ií]vel (um|dois|tr[eê]s|quatro|cinco)|previs[aã]o|prev[eê]-se)\b/iu',
        '/\b((fim|topo|fundo) da turma|(melhor|pior)(es)? (alunos?|da turma)|(aluno|aluna) (muito )?(fraco|forte)|ranking|(acima|abaixo) d(os|as) (colegas|pares|restantes|demais|outros)|m[eé]dia d[ao] turma|grupos? de n[ií]vel (inferior|mais baixo|fraco))\b/iu',
    ];

    /** Nothing that says something already happened, moved or is so because of something. */
    private const ASSERTIONS = [
        '/\b(melhorou|melhoraram|progrediu|subiu|subiram|desceu|desceram|regrediu|piorou|evoluiu|aumentou|diminuiu|baixou|(est[aá]|tem vindo) a (melhorar|subir|descer|piorar))\b/iu',
        '/\b(porque|devido a[os]?|gra[cç]as a[os]?|por causa|em consequ[eê]ncia|resulta(m|r)? d[aeo]s?|resultou|deve(m)?-se|fruto d[aeo]s?)\b/iu',
        '/\b(progress[aã]o|progressos?|evolu[cç][aã]o|melhorias?|subida|descida|crescimento) (cont[ií]nu[ao]s?|constantes?|consistentes?|progressiv[ao]s?|sustentad[ao]s?|crescentes?)\b|\b(subido|melhorado|crescido|aumentado) sempre\b/iu',
        // A forecast, and a statement of where the student stands.
        '/\b((é|parece) prov[aá]vel|(poder[aá]|vai|ir[aá]|dever[aá]) (vir a )?(terminar|chegar|obter|atingir|alcan[cç]ar)|n[ií]vel \d|j[aá] (est[aá]|estava)|(é|est[aá]|estava|s[aã]o)\b[^.!?]{0,40}?\b(mais (forte|fraco)|no n[ií]vel|abaixo do n[ií]vel|acima do n[ií]vel))\b/iu',
    ];

    public static function allows(string $text): bool
    {
        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            return false;
        }

        foreach ([...self::FORBIDDEN, ...self::ASSERTIONS] as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return false;
            }
        }

        // A suggestion may count small things («2 problemas»); it may not give a figure.
        if (preg_match('/\d\s*(%|por cento|em cem|pontos|valores)|\d+[.,]\d+/iu', $text) === 1) {
            return false;
        }

        preg_match_all('/\d+/', $text, $numbers);

        return array_filter($numbers[0], fn (string $number): bool => (int) $number > 10) === [];
    }
}
