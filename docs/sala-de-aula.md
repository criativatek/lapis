# Sala de Aula (experimental, desligada)

O ecrã que o professor projeta na aula: temporizador, leitura individual, ambientes, frases, sinal sonoro e cortina. **Está desligado por omissão** (`CLASSROOM_ENABLED`, `config('lapis.classroom.enabled')`). Ligá-lo num ambiente exige aprovação expressa, não é só um passo técnico.

## Ensaio individual

Com a flag desligada, `LAPIS_CLASSROOM_PILOT_USER_IDS` (ids de utilizador separados por vírgulas, só no `.env` do servidor) dá a Sala de Aula apenas a essas contas: entrada «Sala de Aula» no menu, botão na página da aula e rotas. A pergunta é uma só (`App\Support\Classroom\ClassroomAccess::allows()`).

- Não se estende a colegas da mesma organização nem muda permissões: uma aula alheia continua a dar 404.
- Numa sessão de suporte técnico não abre.
- Não cria nem altera classificações ou registos; grava só as preferências e os textos do próprio professor.
- Desliga-se tirando o id da lista (e repondo a cache de configuração: `php artisan config:cache`).

## Projetor em ecrã duplicado

Com o ecrã duplicado, a turma vê tudo o que o professor vê. A Sala de Aula não traz dados de alunos, mas **as páginas anteriores trazem-nos** (a página da aula mostra a assiduidade; o Painel pode mostrar nomes). Por isso: abrir a Sala de Aula **antes** de ligar ou destapar o projetor (ou com o Windows em «Apenas ecrã do PC», Win+P), e só depois duplicar. À saída, o ecrã neutro pede essa confirmação. Ligar o «Não incomodar» do Windows evita notificações do email e de outras aplicações.

## Desligada quer dizer inexistente

- Todas as rotas (`sala-de-aula`, `sala-de-aula/preferencias`, `sala-de-aula/itens/*`) respondem **404** a quem não tem a Sala de Aula (flag desligada e fora da lista do ensaio). O middleware `classroom` (`EnsureClassroomEnabled`) corre antes da resolução dos parâmetros e da validação: um item que existe não se distingue de um que não existe.
- A página da aula só mostra o botão «Sala de Aula» a quem a tem: flag ligada ou conta do ensaio individual (para os outros, `classroom_url` é `null`).
- A entrada «Sala de Aula» do menu lateral (abaixo de «Aulas e Sumários») só existe para quem a tem; no Painel não há atalho.
- `.env.example` nunca a liga.

## O que se projeta

Só o que o professor escolhe em **«Mostrar no ecrã»** (sumário, TPC, mensagem, relógio, cortina) ou ao iniciar uma atividade. Nada volta ao ecrã sozinho:

- o botão «Sumário» diz, antes de se carregar, o que vai ao ecrã: com TPC, o TPC vai junto; sem sumário escrito, projeta-se o planeado (sem notas privadas);
- depois de recarregar ou de voltar à Sala, a atividade em curso fica à espera de «Retomar» (com a cortina posta, volta tapado);
- quando o tempo acaba, o ecrã mantém a mensagem de fim ou passa a ecrã neutro; **o sumário nunca se mostra sozinho** (a antiga preferência «mostrar o sumário» passa a ecrã neutro);
- a lista das atividades guardadas (texto escrito pelo professor) fica fechada no ecrã de escolha até se pedir; com ela fechada, «A minha atividade inicial» diz só «Uma atividade minha»;
- no palco, «Outra atividade» não mostra o nome da leitura nem os das atividades guardadas até se abrir «As minhas atividades».

### Saída segura

Sair da Sala para as páginas do professor com o projetor ainda ligado seria projetar o que o professor não escolheu. Por isso «Voltar à aula», «Sair da Sala de Aula», qualquer outra ligação para fora da Sala e o **Retroceder do navegador** passam primeiro por um ecrã neutro, só com a marca e a pergunta «Confirme que o projetor já não mostra este ecrã.» (`classroom/safeExit.ts`, desenhado no `ClassroomLayout`):

- «Continuar» segue para onde ia; «Ficar na Sala de Aula» fecha o ecrã neutro, e o palco continua como estava;
- as visitas Inertia param no evento `before`;
- o Retroceder: ao montar, a Sala empurra uma entrada-guarda no histórico; o `popstate` é tratado pela porta do «Voltar» (`lib/popstateGate.ts`) antes do Inertia, que nem chega a desenhar a página anterior;
- o foco vai para a pergunta, para um Enter ou Espaço premidos sem querer não saírem; os atalhos do palco não atuam por baixo; os diálogos abertos (Preferências, Mensagem, «Antes de mostrar no ecrã») fecham-se;
- com o ecrã neutro à vista, tudo o resto da página fica `inert` (rato e teclado só chegam à pergunta e aos dois botões);
- «Continuar» vai num só passo para a última página **fora da Sala**, também depois de recarregar uma ou mais vezes (com a Navigation API, o histórico vê-se e a travessia vai direta). Sem nada antes no separador, segue para o Painel. Sem Navigation API (navegadores antigos), recuam-se as duas entradas da Sala; se o recuo parar noutra entrada da Sala, a saída segura volta a armar-se.

O servidor não envia dados de alunos para a Sala de Aula (nomes, números, contagens, assiduidade). O layout não mostra o nome nem o email do docente. O **modo de projeção** liga-se com o palco: enquanto o palco está à vista, os avisos da aplicação esperam pela saída; no ecrã de escolha e nas preferências aparecem normalmente. Com uma gravação por fazer há mais de um segundo, ou depois de uma falhar, o ecrã de escolha mostra uma linha neutra («Há uma alteração por guardar.» / «Uma alteração à Sala de Aula não ficou guardada.»). Depois de uma gravação com êxito aparece, durante uns segundos, um «Guardado» discreto no ecrã de escolha e nas Preferências — nunca no palco.

**«Começar com»** (antes «A minha atividade inicial»): a atividade em destaque no ecrã de escolha; muda-se nas Preferências (ligação «Mudar nas Preferências» no próprio cartão). Com o Temporizador, não há um segundo cartão: o bloco «Temporizador» aparece uma só vez, em destaque.

**Ecrã inteiro:** se o navegador não o permitir (por exemplo, o Safari no iPhone), a preferência fica desativada com uma explicação curta; a Sala funciona na mesma. Por confirmar num aparelho real no ensaio.

## Onde fica cada coisa (persistência híbrida)

| Camada | O quê | Onde | Duração |
|---|---|---|---|
| Recursos reutilizáveis | frases próprias, favoritas e ocultas; mensagem final própria; leitura; «As minhas atividades»; ambiente, som e as restantes preferências do ecrã | **Conta**: `classroom_settings` e `classroom_items` | Até o professor apagar ou a conta fechar |
| Configuração do equipamento | volume, ecrã inteiro, contraste, esconder os controlos | `localStorage`, chave `lapispro.classroom.device.v2`, sem pessoa e **sem texto** | Permanente; não é sensível |
| Atividade em curso | tipo, atividade guardada (ulid), aula, instantes, cortina | memória + referência **sem texto** em `sessionStorage` (`lapispro.classroom.run.v2:<storage_scope>`) | Até fechar o separador; apaga-se ao terminar a sessão |
| Conteúdo do momento | sumário e TPC (vêm da aula), mensagem escrita no momento | só memória | Só enquanto está no ecrã |

Ao retomar, o texto reconstrói-se: a leitura, o temporizador e o relógio não têm texto; uma atividade guardada traz o texto da conta; o sumário e o TPC trazem o da aula (`?aula=`). Uma mensagem escrita no momento, ou uma atividade «só desta vez», **não se retoma com texto**: aparece «Escrever de novo» (mensagem) ou «Retomar sem o texto» (atividade com tempo).

Limpezas no navegador:

- ao abrir a página, a chave antiga `lapispro.classroom.v1:*` (que guardava tudo, com textos) apaga-se;
- ao terminar a sessão (menu do utilizador), apaga-se a referência da atividade em curso de todas as pessoas desse separador;
- «Esquecer este aparelho», nas preferências, apaga também a configuração do equipamento.

`storage_scope` é um HMAC (`app.key`) do utilizador e da organização: sem a chave da aplicação não se reconstrói a partir do id e do ulid.

### Dados no servidor

- `classroom_settings`: `user_id` (único), `preferences` (JSON validado por uma lista fixa de chaves e valores, com enums para ambiente, som, atividade inicial e fecho do Marcador), `revision`.
- `classroom_items`: `ulid`, `user_id`, `kind` (`phrase` | `activity` | `reading` | `closing`), `title` (≤ 120; numa frase guarda a categoria), `body` (≤ 4000), `duration_minutes`, `ambient`, `position`, `revision`.
- **Por pessoa, não por organização**: não usam `BelongsToOrganization`; seguem o professor em todas as organizações. A política é «só o próprio» (`ClassroomItemPolicy`, 404 para qualquer outra pessoa).
- Revisões: gravar com uma revisão antiga responde **409** com o estado atual (outra janela ou outro computador gravou primeiro); a página fica com o do servidor e avisa.
- `reading` e `closing` são únicos por pessoa; no máximo 200 frases e 50 atividades (a 201.ª frase e a 51.ª atividade são recusadas logo na página, sem tirar nada da lista).
- Cada criação leva uma chave aleatória (`client_key`): se a resposta se perder e o pedido se repetir, o servidor atualiza o item já criado em vez de o duplicar. «Eliminar» um item cuja criação ficou sem resposta apaga-o também no servidor.
- «Retomar» um sumário ou TPC volta a fazer a verificação de dados pessoais (o texto pode ter mudado na aula), também quando a página volta com a cortina posta.
- Pedidos JSON no grupo `web` (CSRF). Uma sessão de suporte não lê nem grava estes textos: com a flag ligada, a página recebe a conta vazia e as gravações dão 403; no ensaio individual (flag desligada), todas as rotas dão 404.
- As gravações levam `X-Classroom-Scope`, um HMAC **só da pessoa**: se outra pessoa entrou entretanto no mesmo navegador, o servidor recusa (409). Mudar de organização noutro separador não o invalida.
- As posições das frases e atividades ficam fixas (uma nova recebe a seguinte); apagar ou acrescentar não regrava as outras. As frases mostram-se por ordem crescente, as atividades a mais recente primeiro.
- Respostas perdidas: repetir uma criação com a mesma `client_key` aplica o conteúdo mais recente se ninguém lhe mexeu (revisão 1); se outro dispositivo já o alterou, 409. Um 409 que devolve o que a própria página enviou (a resposta perdeu-se) não é conflito: aprende-se a revisão e grava-se o mais recente.
- **Nada se sobrescreve em silêncio entre aparelhos.** «Eliminar» leva sempre a revisão vista (`DELETE …?revision=`): se outro aparelho alterou o item entretanto, o servidor recusa (409), a página repõe a versão mais recente e avisa; apagar outra vez é uma decisão do professor. A **leitura** e a **mensagem final** (uma de cada por pessoa) alteradas nos dois sítios ficam **em conflito**: nada se envia (nem gravação nem apagar) até o professor escolher. O ecrã de escolha (e as Preferências) mostram só uma linha neutra, «Há uma diferença por resolver», com «Resolver a diferença»; os dois textos (incluindo o ambiente) aparecem só depois desse gesto. A diferença por resolver conta no aviso ao recarregar e no ecrã neutro de saída («Ao sair, fica a versão do outro aparelho»). «Neste aparelho» mostra sempre o texto atual desta página — é esse que a escolha grava; uma mensagem final esvaziada aparece como «Sem mensagem neste aparelho» e o botão diz «Apagar a mensagem nos dois aparelhos». **Por confirmar no ensaio:** o Safari no iPhone/iPad pode não disparar o aviso ao recarregar (`beforeunload`).
- **Apagar com «Anular».** Apagar uma frase própria ou uma atividade é um toque; durante 8 s há «Anular», junto à lista (dentro das Preferências, no caso das frases), ao alcance do teclado e com o foco — como o «Desfazer» dos registos. Só depois o pedido vai ao servidor. «Anular» devolve o item ao mesmo lugar e, se tinha uma gravação por fazer (por exemplo, sem ligação), volta a pô-lo na fila. Se a página **fechar** antes dos 8 s, nada se apaga; se o professor **sair da Sala dentro da aplicação** antes dos 8 s, o apagar segue na mesma ao fim do tempo (a página já não está lá para o anular). No limite (50 atividades, 200 frases), acrescentar enquanto um apagar espera manda primeiro esse apagar, para o servidor não recusar.
- **Encerramento de conta**: `AnonymiseClosedAccount` apaga as duas tabelas da pessoa ([account-closure.md](account-closure.md)).
- **Cópias da organização**: não entram (como os restantes dados de `users`); `schema_version` não muda.

### Sem ligação

Abrir a página precisa de Internet, como o resto da aplicação. Depois de aberta, a aula corre sem pedidos: o temporizador e a projeção não falam com o servidor. Cada alteração às preferências ou aos textos é um pedido, numa fila em memória, um de cada vez. Sem ligação, o pedido fica na fila e volta a tentar-se quando a ligação volta; uma sessão expirada não se repete e o professor é avisado de que tem de repetir a alteração. Nada fica guardado no navegador à espera.

## Telemóvel e tablet

Verificado com emulação de dispositivo (toque) a 390 px, 768 px (retrato) e 1024 px (paisagem): ecrã de escolha sem deslocamento horizontal e alvos de toque com 44 px; preferências com campos e listas de 44 px; no palco, um toque mostra os controlos escondidos; a cortina põe-se pelo menu «…» e só sai com «Mostrar o ecrã»; o ecrã neutro de saída responde ao toque. Num ecrã estreito ou tátil, com os controlos à vista, a marca e a turma do rodapé dão lugar à barra (que as tapava); num ecrã largo (projetor) o rodapé fica como estava. Num ecrã estreito o menu abre acima da barra de duas linhas; com toque, os atalhos de teclado não aparecem nos menus.

## Verificação manual (ambiente de ensaio, dados fictícios)

1. `CLASSROOM_ENABLED=true` só no `.env` desse ambiente; `php artisan migrate`.
2. Abrir uma aula e «Sala de Aula». Confirmar que o ecrã de escolha não mostra o nome nem o email do docente.
3. Guardar uma atividade; recarregar: a lista vem fechada e, ao abrir, a atividade está lá (veio da conta).
4. Nas ferramentas do navegador (Application → Storage): só `lapispro.classroom.device.v2` no `localStorage` (sem texto) e, durante uma atividade, `lapispro.classroom.run.v2:*` no `sessionStorage` (sem texto).
5. Mostrar uma mensagem e recarregar: aparece «Por privacidade, o texto não ficou guardado».
6. Iniciar a leitura, pôr a cortina (B) e recarregar: volta tapado.
7. Terminar a sessão: o `sessionStorage` fica sem chaves da Sala de Aula. Entrar com outra conta: não vê nada da primeira.
8. «Voltar à aula», «Sair da Sala de Aula» e o Retroceder do navegador (também com o palco aberto): aparece o ecrã neutro; «Ficar» volta à Sala, «Continuar» segue.
9. Repetir 2–8 a 390 px de largura.
10. Desligar a flag: `GET sala-de-aula` dá 404, as gravações (`PUT sala-de-aula/preferencias`, `POST`/`PUT`/`DELETE sala-de-aula/itens…`) dão 404 e o botão desaparece da aula. (Um `GET sala-de-aula/itens` dá 405 com a flag ligada ou desligada: essa rota só existe para gravar.)
