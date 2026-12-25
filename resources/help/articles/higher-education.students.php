<?php

// resources/help/articles/higher-education.students.php
//
// Confirmado em App\Services\HigherEducation\StudentList (normalização, classificação, limite de
// 500 linhas, e-mails descartados) e components/higher-education/StudentListImport.vue.

return [
    'title' => 'Juntar estudantes a uma unidade curricular',
    'summary' => 'Inscrever um estudante de cada vez ou colar uma lista, e o que se confirma antes de gravar.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 30,
    'content' => [
        'No separador «Estudantes», use «Adicionar estudante» para um só (o nome basta; o número é opcional) ou «Colar lista» para colar as colunas copiadas de uma folha de cálculo, com até 500 linhas.',
        'Antes de inscrever, «Pré-visualizar» mostra a situação de cada linha: estudante novo, já inscrito, ficha que já existe noutra unidade da mesma instituição, ou linha com um problema. Nada é gravado até carregar no botão de inscrever.',
        'Os números mantêm os zeros à esquerda e as letras. Os e-mails não são guardados.',
        'Quando o mesmo estudante já tem ficha noutra unidade, confirme que é a mesma pessoa. As linhas com o mesmo número e o mesmo nome de uma única ficha podem confirmar-se de uma só vez; os restantes casos decidem-se linha a linha.',
        'Se os dados mudarem entre a pré-visualização e a confirmação, nada é inscrito: reveja a lista atualizada e confirme outra vez.',
    ],
    'keywords' => ['estudantes', 'lista', 'colar', 'importar', 'inscrever', 'número de estudante', 'ensino superior'],
    'related' => ['higher-education.getting-started', 'higher-education.grades'],
    'contexts' => [],
];
