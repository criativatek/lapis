<?php

// resources/help/articles/account.present-to-school.php
//
// «Apresentar o Lapispro à minha escola». Um recurso
// FACULTATIVO: o artigo diz onde está e como funciona, e nunca o apresenta como uma tarefa, uma
// obrigação ou um passo da configuração.
//
// Cada afirmação corresponde ao código: a mensagem é montada, alterada e copiada no navegador
// (resources/js/components/present-to-school/), em memória e sem pedido ao servidor; o PDF é um
// ficheiro estático (SchoolPresentationPdf, public/documentos/); as duas rotas só mostram e não
// têm `usage:` nem escrevem nada.

return [
    'title' => 'Apresentar o Lapispro à minha escola',
    'summary' => 'Uma sugestão de mensagem para a Direção, que pode adaptar e copiar, e uma apresentação institucional em PDF. De utilização facultativa.',
    'category' => 'Conta e dados',
    'order' => 50,
    'content' => [
        'Se pretender dar a conhecer o Lapispro à Direção da sua escola, há dois materiais de apoio: uma sugestão de mensagem, que pode adaptar livremente, e uma apresentação institucional de uma página sobre as funcionalidades, a segurança e a proteção de dados da plataforma.',
        'ONDE ESTÁ. Em Configurações › Apresentar à minha escola e, no site público, em Recursos e na página «Segurança e proteção de dados». A página pública pode ser aberta sem conta; por isso, pode partilhá-la com quem quiser. Está disponível em todos os planos.',
        'A MENSAGEM. «Ver mensagem» mostra o assunto e o texto, que pode alterar livremente. Nas Configurações, o seu nome já aparece na assinatura, no próprio texto; na página pública, escreve-se no campo «Nome a incluir na assinatura». Se a mensagem for copiada ainda com «[Nome do docente]», a confirmação avisa que falta o nome. «Copiar mensagem» copia o texto completo, com os parágrafos, os acentos e as ligações, pronto a colar no seu email; «Copiar assunto» copia só o assunto. «Repor o texto original» desfaz as alterações.',
        'AS ALTERAÇÕES NÃO SÃO GUARDADAS. O texto é montado e alterado apenas no seu navegador: não é enviado para o Lapispro, não fica guardado na sua conta nem no dispositivo e desaparece ao recarregar ou ao sair da página. As ligações para os documentos legais abrem num novo separador, para não perder o texto.',
        'A APRESENTAÇÃO INSTITUCIONAL. «Pré-visualizar» abre o PDF num novo separador; «Descarregar PDF» guarda-o no dispositivo, para juntar à mensagem ou imprimir. Tem uma página A4 e um código QR que leva à página «Segurança e proteção de dados».',
        'A UTILIZAÇÃO É FACULTATIVA. Usar ou não estes materiais não muda nada na sua conta: a aplicação não associa à sua conta nenhum registo de quem os abriu, copiou ou descarregou, não há lembretes e nada depende deles. Qualquer comunicação com a Direção é realizada diretamente pelo professor, pelo canal que escolher, sem intervenção do Lapispro.',
    ],
    // Sem «escola», «rgpd» nem «proteção de dados»: o artigo passaria à frente dos que respondem a essas pesquisas.
    'keywords' => ['direção', 'diretor', 'agrupamento', 'apresentar', 'apresentação', 'mensagem', 'autorização', 'anuência', 'pdf'],
    'related' => ['ai.privacy', 'account.plans'],
    'contexts' => [],
    'action' => ['label' => 'Abrir «Apresentar à minha escola»', 'href' => '/settings/apresentar-a-minha-escola'],
];
