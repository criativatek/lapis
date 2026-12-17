<?php

// resources/help/articles/accompaniment.class-guidance.php
//
// «O que fazer na aula com este aluno» (0.289.0). Confirmado em
// App\Http\Controllers\AccompanimentController, App\Policies\AccompanimentPolicy::updateContent,
// App\Services\Accompaniment\AccompanimentNotice e em
// resources/js/components/accompaniment/ClassGuidanceField.vue e AccompanimentBlock.vue.

return [
    'title' => 'O que fazer na aula com este aluno',
    'summary' => 'Como quem acompanha um aluno deixa indicações pedagógicas aos professores das turmas, e onde estes as leem.',
    'category' => 'Acompanhamento',
    'order' => 30,
    'plan_note' => 'Faz parte de «Educação Especial e Inclusão», que só está disponível nas contas com esse módulo.',
    'content' => [
        'Em «Educação Especial e Inclusão», cada acompanhamento tem o campo «O que fazer na aula com este aluno». Serve para dizer aos professores das turmas do aluno, em linguagem simples, o que fazer na aula. É opcional.',
        'Quem o escreve é quem acompanha o aluno, enquanto o acompanhamento está em vigor: na lista de alunos acompanhados escolha «Finalidade e o que fazer na aula», ou abra a ficha do aluno e escolha «Editar» em «O meu acompanhamento». Numa instituição, quem atribui o acompanhamento não escreve este texto.',
        'Os professores das turmas do aluno, incluindo os observadores, leem-no na «Evolução do aluno», no bloco «Acompanhamento», com o nome de quem acompanha. Quem acompanha hoje o mesmo aluno também o lê na ficha. Quando o acompanhamento termina, o texto fica em «Acompanhamentos anteriores».',
        'O CAMPO É SÓ PEDAGÓGICO. Não escreva diagnósticos nem informação clínica.',
        'NÃO REPITA O QUE JÁ ESTÁ REGISTADO. Os interesses e as potencialidades ficam no perfil pedagógico; as medidas e o que se faz em aula por causa de cada uma ficam nas medidas; os objetivos podem ser partilhados um a um. Use este campo para o que o professor precisa de fazer na aula e não está já escrito nesses sítios.',
        'O texto é guardado cifrado, não é enviado à IA e vai na exportação pessoal de dados de quem o escreveu.',
    ],
    'keywords' => ['educação especial', 'inclusão', 'acompanhamento', 'aula', 'professores', 'informação partilhada', 'indicações', 'o que fazer'],
    'contexts' => [],
];
