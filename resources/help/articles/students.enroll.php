<?php

// resources/help/articles/students.enroll.php
//
// Confirmado em App\Http\Controllers\EnrollmentController::store() — route
// 'classes.students.store', a partir da própria página da turma
// (resources/js/pages/classes/Show.vue).

return [
    'title' => 'Inscrever um aluno numa turma',
    'summary' => 'Como adicionar um aluno individualmente, a partir da página da turma.',
    'category' => 'Turmas e alunos',
    'order' => 20,
    'content' => [
        'A partir da página de uma turma pode inscrever alunos um a um — o nome é o único campo obrigatório. Numa turma que ainda não tem alunos, a secção abre com «Importar lista» e «Adicionar um a um»: escolha a segunda para ver o formulário.',
        'Pode indicar também o número de turma, a data de inscrição e o número de processo da escola, se os tiver à mão; qualquer um destes pode ser preenchido mais tarde.',
        'Se tiver uma lista inteira de alunos para inscrever de uma vez, em vez de os adicionar um a um veja o artigo sobre importar uma pauta.',
        'Se o aluno já está no Lapispro, use «Adicionar aluno existente» em vez de o criar de novo (a pesquisa só aparece a quem já tem alunos a que recorrer). Escreva parte do nome ou o n.º de processo: a pesquisa mostra os alunos das turmas que leciona neste ano letivo e os que acompanha em EE/Inclusão, cada um com a sua turma e número, para distinguir alunos com o mesmo nome. É o mesmo aluno, com o mesmo nome, fotografia e acompanhamento, e continua nas outras turmas onde já estava.',
        'Se escrever um nome semelhante ao de um aluno que já está registado, aparece um aviso antes de criar: escolha «Usar este aluno» se for a mesma pessoa, ou «É outro aluno: criar novo» se forem pessoas diferentes.',
        'Se um aluno já ficou registado duas vezes, abra «Possíveis alunos duplicados», na página «Alunos» ou em «Alunos acompanhados». Compare os dois registos: escolhe-se a identidade que permanece e, onde os dois têm n.º de processo, data de nascimento ou fotografia diferentes, escolhe-se qual fica (o outro valor continua guardado, cifrado, no registo da união). Veja o que passa de um para o outro e confirme em «Unir os dois registos»: toda a informação pedagógica dos dois registos — turmas, acompanhamentos, medidas, objetivos, registos, avaliações e relatórios — fica reunida no aluno que permanece. Só se unem com a sua confirmação. Numa instituição, só o responsável pode unir alunos.',
        'Na página «Alunos» pode ver os alunos em «Lista» ou «Por turma»: cada turma é um grupo que abre e fecha, e a sua escolha fica guardada neste navegador. O nome de cada aluno leva a «Editar identificação», se for professor de uma turma dele (não como observador, e numa turma não arquivada) ou se for a conta pessoal que o acompanha em EE/Inclusão e ele ainda não tem turmas; a correção vale em toda a aplicação e volta à mesma página. Com muitos alunos, «Por turma» mostra só as turmas que cabem inteiras e avisa que a lista está incompleta: escolha uma turma ou um ano nos filtros.',
        'Em EE/Inclusão, na ficha de um aluno acompanhado, «Adicionar a uma turma» inscreve esse mesmo aluno numa das turmas onde escreve, e «Medidas registadas nas turmas» mostra, só para leitura e à parte das medidas do acompanhamento, as medidas das turmas que leciona.',
        'Se o aluno ainda não está no Lapispro, adicione-o como aluno novo pelo formulário habitual. Um aluno que já pertence à turma não pode ser adicionado duas vezes. Remover um aluno da turma de apoio não o apaga nem o tira da turma de origem.',
        'Na lista de alunos de uma turma de apoio, por baixo do nome, aparece a turma de origem e o n.º do aluno nessa turma (por exemplo, «8.º F, n.º 12»). Se o aluno estiver em mais do que uma das suas turmas, aparecem todas. É só informação: o n.º na turma de apoio não é alterado.',
        'Quando terminar de adicionar alunos, importar a lista ou corrigir fotos, use «Concluir» — aparece quando a turma já tem alunos, no topo da secção e repetido no fim da lista de alunos, para não ter de subir numa turma grande. É só uma saída, que o leva de volta à lista de turmas: os alunos já ficaram inscritos antes. Numa turma arquivada a secção não aparece — restaure a turma primeiro.',
        'Um aluno inscrito só entra nas classificações e resultados calculados a partir da data em que foi inscrito — resultados de elementos de avaliação anteriores a essa data não contam para ele.',
    ],
    'keywords' => ['aluno', 'inscrever', 'inscrição', 'novo aluno', 'adicionar aluno', 'turma de apoio', 'apoio', 'aluno duplicado', 'unir alunos', 'aluno repetido'],
    'related' => ['classes.create', 'students.import'],
    'contexts' => ['classes.show'],
];
