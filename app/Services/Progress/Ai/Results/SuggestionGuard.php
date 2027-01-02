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

    /**
     * Character, ability and behaviour; health, support services and referral; family; passing,
     * grades and forecasts; ranking. The families the first reader refused, kept whole.
     */
    private const FORBIDDEN = [
        '/\b(personalidade|car[aá]cter|atitude\w*|postura|passiv[oa]\w*|intelig\w+|capaz\w*|incapa\w+|capacidades?(?! f[ií]sicas)|motiva\w+|desmotiv\w+|interess\w+|desinteress\w+|esfor[cç]\w*|empenh\w+|maturidade|imatur\w+|pregui\w+|desaten\w+|distra[ií]\w+|concentra[cç]\w+|comportament\w+|indisciplin\w+|(auto)?confian[cç]a|inseguran[cç]a|insegur[oa]|responsabilidade|dedica[cç][aã]o|m[eé]todos? de (estudo|trabalho)|h[aá]bitos? de (estudo|trabalho)|desorganiz\w+|organizad[oa]s?|organiza[cç][aã]o (pessoal|do aluno|no estudo)|n[aã]o liga\w*(?=(\s+\w+)?\s+([aà] disciplina|[aà]s aulas|ao estudo)\b)|pouco cuidado|falta de cuidado)\b/iu',
        '/\b(precisa\w* de (mais )?aten[cç][aã]o|(pouca|falta de) aten[cç][aã]o|aten[cç][aã]o (na|nas|em) aulas?|mais atent[oa]s?|participa (pouco|mais|ativamente)|falta de (estudo|trabalho|h[aá]bitos|pr[aá]tica|acompanhamento)|n[aã]o estuda\w*|estuda\w* pouco|estudar mais|(estudar|trabalhar) em casa)\b/iu',
        '/\b(diagn[oó]stic\w*|dislexi\w+|discalculi\w+|disortografi\w+|d[eé]fice|hiperativ\w+|perturba\w+|ansiedade|ansios\w+|autis\w+|phda|tdah|psic[oó]log\w+|psicologia|psicopedag\w+|terapi\w+|terapeut\w+|m[eé]dic[oa]s?|consulta (m[eé]dica|de (psiquiatria|pediatria|neurologia|desenvolvimento|especialidade))|sa[uú]de|encaminh\w+|referenci(ar|a[cç][aã]o|ad[oa]s?)|sinaliz\w+ (o aluno|[aà]s? |ao |para )|sinalizad[oa]s?|sinaliza[cç][aã]o|emaei|spo|equipa multidisciplinar|servi[cç]os? de (psicologia|orienta[cç][aã]o|apoio)|orienta[cç][aã]o escolar|planos? de (recupera[cç][aã]o|acompanhamento|apoio)|acompanhamento (especializado|pelo)|dificuldades? (de aprendizagem|espec[ií]fic[a]s?)|necessidades? (educativas?|espec[ií]fic[a]s?)|medidas? (seletivas?|adicionais|adicional|universais|universal|de suporte|de apoio)|apoio (especializado|educativo|tutorial)|educa[cç][aã]o especial)(?![\p{L}])/iu',
        '/\b(fam[ií]lia\w*|encarregad[oa]s? de educa[cç][aã]o (deve|devem|tem|t[eê]m|precisa\w*)|os pais|socioecon\w+|explica[cç][oõ]es (fora|particulares)|explicador\w*)\b/iu',
        '/\b(reten[cç][aã]o|retid[oa]|reprov\w+|aprova[cç][aã]o|aprovad[oa]|transit\w+|passar de ano|chumb\w+|em risco|nota final|nota (de )?(um|dois|tr[eê]s|quatro|cinco|\d+)|n[ií]vel (um|dois|tr[eê]s|quatro|cinco|\d+)|classifica[cç][aã]o (final|proposta|de \d)|atribuir (um|o)? ?n[ií]vel|(um|uma) (muito insuficiente|insuficiente|suficiente|excelente|muito bom)|apontam? para (um|uma|o|a) (n[ií]vel|nota|classifica\w+|\d|bom)|previs[aã]o|prev[eê]-se|(vai|dever[aá]|(pode|deve) vir a) (ter|obter|chegar|alcan[cç]ar|conseguir|atingir|terminar)|poder[aá] (ter|obter|chegar|alcan[cç]ar|conseguir|atingir|terminar)(?=[^.!?]*?(\bn[ií]vel\b|\bclassifica\w+|\bnota\b|\bpositiva\b|\bnegativa\b|\b(in)?suficiente\b|\bexcelente\b|\b(um|ao|muito) bom\b|\b(um|o) [1-5]\b|\d ?%)))\b/iu',
        '/\b((fim|topo|fundo) da turma|(melhor|pior)(es)? (alunos?|da turma)|aluno (muito )?(fraco|forte)|ranking|posi[cç][aã]o (na turma|em rela[cç][aã]o ([aà] turma|aos (colegas|pares)))|(em compara[cç][aã]o com|comparad[oa] com|face a|em rela[cç][aã]o a)( os| aos| as)? (colegas|pares|restantes alunos|outros alunos)|(acima|abaixo) d(os|as) (colegas|pares|restantes|demais|outros)|grupos? de n[ií]vel (inferior|mais baixo|fraco))\b/iu',
        // Autonomy may be asked for as a way of working; its lack is a judgement.
        '/\\b(falta de autonomia|pouco aut[oó]nom[oa]|n[aã]o [eé] aut[oó]nom[oa]|depend[eê]ncia d[oe] (professor|adulto))\\b/iu',
        // The class and the classmates as a measure («em pares com colegas» is a way of working).
        '/\\b(m[eé]dia d[ao] turma|(acima|abaixo|ao n[ií]vel|posi[cç][aã]o) (d[ao]s?|n[ao]) (turma|colegas)|(acima|abaixo|ao n[ií]vel) d[ao] m[eé]dia)\\b/iu',
    ];

    /** Nothing that says something already happened, moved or is so because of something. */
    private const ASSERTIONS = [
        '/\b(melhorou|melhoraram|progrediu|subiu|subiram|desceu|desceram|regrediu|piorou|evoluiu|aumentou|diminuiu|baixou|(est[aá]|tem vindo) a (melhorar|subir|descer|piorar))\b/iu',
        '/\b(porque|devido a[os]?|gra[cç]as a[os]?|por causa|em consequ[eê]ncia|resulta(m|r)? d[aeo]s?|resultou|deve(m)?-se (a|à|ao|às|aos)(?![\p{L}])|fruto d[aeo]s?)\b/iu',
        '/\b(progress[aã]o|progressos?|evolu[cç][aã]o|melhorias?|subida|descida|crescimento) (cont[ií]nu[ao]s?|constantes?|consistentes?|progressiv[ao]s?|sustentad[ao]s?|crescentes?)\b|\b(subido|melhorado|crescido|aumentado) sempre\b/iu',
        // What the student does not know or did not do, said as a fact.
        '/\b(n[aã]o (percebe|compreende|sabe)|lacunas|frac[oa] (a|em|no|na)|(é|est[aá]) (muito )?frac[oa]|falta (muito )?[aà]s aulas|caiu|quebra)\b/iu',
        // Study habits and participation, as a complaint or as a demand on the student.
        '/\b(n[aã]o liga\w*|(estud\w+|particip\w+) (mais|pouco))\b/iu',
        // A forecast, and a statement of where the student stands.
        '/\b((é|parece) prov[aá]vel|poder[aá] (vir a )?(terminar|chegar)|(vai|ir[aá]|dever[aá]) (vir a )?(terminar|chegar|obter|atingir|alcan[cç]ar)|n[ií]vel \d|j[aá] (est[aá]|estava)|(é|est[aá]|estava|s[aã]o)\b[^.!?]{0,40}?\b(mais (forte|fraco)|no n[ií]vel|abaixo do n[ií]vel|acima do n[ií]vel))\b/iu',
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
