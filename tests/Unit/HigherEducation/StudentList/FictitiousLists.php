<?php

namespace Tests\Unit\HigherEducation\StudentList;

/** Listas fictícias do protótipo v2.2 (nenhum nome é real). */
final class FictitiousLists
{
    public static function listOne(): string
    {
        return implode("\n", [
            "Número\tNome\tEmail",
            "2026101\tAna Fictícia Lopes\tana@exemplo.test",
            "2026102\tBruno Exemplo Dias\tbruno@exemplo.test",
            "2026103\tCarla Teste Mendes\tcarla@exemplo.test",
            "2026102\tBruno Exemplo Dias\tbruno@exemplo.test",
            "\tEva Modelo Rocha\t",
            "2026105\t\t",
        ]);
    }

    public static function listTwo(): string
    {
        return implode("\n", [
            "Nome\tN.º de estudante\tEmail",
            "Ana Fictícia Lopes\t2026101\tana@exemplo.test",
            "Ana Outra Pessoa\t2026101\t",
            "Helena Teste Prado\tA123\t",
            "Ivo Zero Inicial\t00456\t",
            "Joana Par Um\tB456\t",
            "Joana Par Um\t2026111\t",
            "Eva Modelo Rocha\t\t",
            "karla@exemplo.test\t2026112\t",
        ]);
    }

    public static function listThree(): string
    {
        return implode("\n", [
            "Rui Sem Titulo\tC789",
            "Sofia Sem Titulo\t000321",
            "Tiago Sem Titulo\t2026120",
        ]);
    }
}
