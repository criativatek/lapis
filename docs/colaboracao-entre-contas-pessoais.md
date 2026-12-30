# Colaboração direta entre contas pessoais — desenho e condições de ativação

Estado: **Implementado; condições de ativação cumpridas** (0.259.0). A funcionalidade existe no código atrás da
chave `LAPIS_PERSONAL_COLLABORATION_ENABLED` (`config('lapis.personal_collaboration_enabled')`), **falsa por omissão**
(instalações novas e testes). A **ativação global** foi decidida a 2026-12-13 e faz-se no ambiente, com a data dos
textos legais (secção 13). As condições estão na secção 9; a implementação, nas secções 12 e 14.

Desenho aprovado a 2026-12-12. O responsável do produto aprovou este
desenho com ajustamentos, já incorporados no texto: a identificação do aluno é mínima e editável, e o
pedido não tem de estar associado a um aluno (secção 4); os avisos por email não levam conteúdo
pedagógico nem dados de alunos (secção 5); uma conta Base pode propor alternativas (secção 6); num
contexto institucional prefere-se o mecanismo institucional, sem impedir a colaboração pessoal
legítima (secção 2); e os limites e a validade dos convites ficam definidos na especificação (secção
8). **As condições de ativação (secção 9) mantêm-se**: a modalidade não se liga sem elas.

A decisão de 2026-12-12 passou a prever esta modalidade
([product-direction.md](product-direction.md), 1.3, ponto 6;
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md), E14-1): dois
profissionais, cada um com a sua conta pessoal, trocam pedidos, respostas e compromissos
diretamente, sem adesão da escola. Este documento descreve como se constrói sobre o que existe e o
que tem de estar reunido antes de se ligar. Desde a 0.254.0 está implementado e desligado (secção 12).

O que já existia antes (0.242.0): a entrada «Colaboração», os pedidos entre membros de uma instituição e
a modalidade individual — numa conta pessoal, o pedido é preparado para alguém de fora e seguido à
mão ([domain-model.md](domain-model.md) §10.23).

## 1. O problema a resolver, e o que não se resolve

Uma professora de Português e a professora de Educação Especial do mesmo aluno usam as duas o
Lapispro, cada uma na sua conta. Hoje a primeira prepara um texto, envia-o por fora e marca à mão
«enviado» e «respondido». Com a colaboração direta, o pedido chega à outra conta, a resposta volta, e
o compromisso fica visível para as duas.

Fica **fora**, por princípio e não por adiamento:

- acesso a turmas, fichas, processos, medidas, resultados ou registos da outra conta;
- um aluno «partilhado» entre contas, ou qualquer ligação entre as fichas que cada uma tem;
- conversa livre, anexos, grupos e listas de distribuição;
- diretório público, lista de utilizadores e sugestão de contactos. (A pesquisa de profissionais, que aqui ficava de
  fora por inteiro, passou a existir **pelo nome e só entre quem o autoriza**: decisão de 2026-12-14, secção 16.)

## 2. A relação de colaboração

Antes de qualquer pedido existe uma **relação de colaboração** entre duas pessoas, criada por
convite e aceitação.

- **Convite.** Quem convida indica o endereço de email da outra pessoa e, opcionalmente, uma linha
  de apresentação de tamanho fixo e curto. O convite é dirigido a um endereço, não a uma conta: a
  aplicação nunca confirma a quem convida se o endereço tem conta. Desde a 0.271.0 pode também
  partir da **pesquisa pelo nome** (secção 16), e aí dirige-se à pessoa encontrada, sem mostrar o
  seu endereço.
- **Aceitação.** A pessoa convidada vê o convite na sua entrada «Colaboração» (se tiver conta com
  esse endereço verificado) e aceita, recusa ou ignora. Só a aceitação cria a relação. Uma recusa
  não é comunicada como tal: para quem convidou, o convite fica «sem resposta» e expira.
- **Entre pessoas, não entre organizações.** A relação liga dois utilizadores. Cada um participa
  nela a partir da sua organização pessoal; uma instituição nunca é parte.
- **Simétrica nos direitos, não nos planos.** A relação dá a cada um o direito de receber pedidos do
  outro; iniciar um pedido depende do plano de quem inicia (secção 6).
- **Termo.** Qualquer dos dois termina a relação a qualquer momento, sem motivo. Terminar impede
  pedidos novos; os pedidos existentes ficam como história para as duas partes, sem gestos novos
  (só «retirar» e «cancelar o compromisso», para que nada fique preso).
- **Bloqueio.** Além de terminar, uma pessoa pode bloquear outra: convites futuros desse utilizador
  deixam de lhe aparecer, sem aviso a quem convida.
- **Num contexto institucional, primeiro o mecanismo institucional.** Quando quem pede está a
  trabalhar na organização de uma instituição e o destinatário é membro dela, a aplicação propõe o
  pedido interno, que tem equipas, responsabilidades e o enquadramento da escola. Não é uma
  proibição: a colaboração pessoal legítima — a partir da conta pessoal de cada um, sobre o trabalho
  que cada um tem nela — continua possível entre as mesmas duas pessoas.

## 3. Onde vive o pedido — titularidade e isolamento

O isolamento por organização ([ADR-0002](adr/0002-container-resolved-tenancy.md)) é a regra que
tudo o resto respeita: cada linha pedagógica pertence a uma organização e só se lê dentro dela.
Um pedido entre duas contas pessoais é, por natureza, lido por duas organizações. Há duas formas de
o fazer; o desenho escolhe a segunda.

- **Rejeitada — uma linha partilhada.** Uma só linha de pedido, com duas organizações, lida fora do
  âmbito da organização. Obriga a abrir uma exceção ao isolamento no modelo que mais texto sensível
  guarda, e deixa a meio a pergunta «de quem é isto quando uma conta fecha?».
- **Adotada — um envelope fora da organização e duas cópias dentro.** O pedido direto tem:
  1. um **envelope de troca**, numa tabela própria que **não pertence a nenhuma organização**
     (como os pedidos de suporte, que vivem fora do isolamento): a relação, o tipo, o estado, as
     datas e os eventos (quem, quando, que gesto) — e o texto do pedido e das notas, cifrado em
     repouso, que é exatamente o que as duas partes leem;
  2. em cada conta, uma **referência local** opcional, dentro da organização de cada um, que liga o
     envelope ao aluno e ao contexto **dessa** conta (a turma ou o acompanhamento de quem pede; a
     ficha que quem recebe decidir associar, ou nenhuma). A referência de uma conta nunca é lida
     pela outra.

  Assim o isolamento não ganha exceções: o que é pedagógico e local continua dentro de cada
  organização, e o que é partilhado é só o que foi escrito para ser lido pelos dois.

- **Titularidade.** O conteúdo de cada gesto é de quem o escreveu. O envelope pertence às duas
  partes enquanto história comum; nenhuma o edita nem o apaga para a outra.
- **Leitura.** Só as duas partes, por serem partes (a regra de sempre: 404 a todos os outros). O
  responsável de uma instituição, o suporte da plataforma em sessão de acompanhamento e qualquer
  terceiro não leem.
- **Estados e gestos.** Os mesmos dos pedidos internos a um membro nomeado: enviado, aceite,
  indisponível, alternativa proposta, respondido, concluído, retirado, com nota de seguimento,
  alteração do prazo e cancelamento do compromisso. Não há «responsabilidade competente»: o
  destinatário é sempre uma pessoa.

## 4. Minimização — o que viaja sobre um aluno

O ponto mais sensível do desenho: as duas contas têm, cada uma, a sua ficha do mesmo aluno, e
nenhuma pode ver a da outra.

- **O pedido não tem de ser sobre um aluno.** Associá-lo a um aluno é uma escolha de quem pede:
  um pedido de consultoria ou de colaboração sobre uma turma, uma estratégia ou um material não
  leva identificação nenhuma.
- **Viaja:** o tipo do pedido; a finalidade, as observações relevantes e as estratégias já
  tentadas, escritas por quem pede e por ele revistas antes de enviar; o prazo; e, quando o pedido
  é sobre um aluno, uma **identificação mínima e editável** — proposta pela aplicação e sempre
  alterável por quem pede antes de enviar: por omissão as **iniciais** (ou o pseudónimo que a conta
  já usa), com o ano e a turma em texto; quem pede pode reduzi-la, trocá-la por outra referência
  combinada entre os dois profissionais ou retirá-la. Nunca o nome completo por omissão, nunca o
  número de processo, a data de nascimento, contactos ou fotografia.
- **Não viaja, em caso nenhum:** a ficha do aluno, a turma, o processo de acompanhamento, medidas,
  adaptações (a não ser as designações que quem pede escrever na finalidade), resultados,
  classificações, registos, relatórios, ficheiros. Nenhum identificador interno.
- **Quem recebe associa, ou não.** Quem recebe pode ligar o pedido a um aluno seu — um ato dele, na
  sua conta, invisível para quem pediu. A aplicação não sugere correspondências entre alunos das
  duas contas.
- **Aviso no momento certo.** O formulário mostra, antes de enviar, exatamente o que a outra pessoa
  vai ler, e a frase de sempre sobre texto sensível.
- **Nada disto** entra em IA, pesquisa global, emails com conteúdo, títulos de página ou registos de
  auditoria com texto.

## 5. Notificações

Na aplicação, só contagens, como hoje: o número de pedidos e de convites à espera de uma ação, na
entrada «Colaboração».

**Aviso por email — decidido (2026-12-12).** Um convite ou um pedido recebido pode ser avisado por
email, **sem conteúdo pedagógico nem dados de alunos**: a mensagem diz apenas que há um convite ou
um pedido à espera e leva à entrada «Colaboração». Não leva o texto do pedido, o tipo, o prazo, a
identificação do aluno nem qualquer nota. Cada pessoa pode desligar estes avisos. O aviso consta dos
textos legais antes da ativação (secção 9).

## 6. Planos

Segue a orientação comercial decidida (product-direction, 1.3), com as capacidades que já existem:

| Plano | Colaboração direta entre contas pessoais |
|---|---|
| Base (`collaboration`) | Aceitar e terminar relações de colaboração; receber e responder a pedidos — aceitar, indicar indisponibilidade, **propor uma alternativa**, responder e concluir; acompanhar compromissos. |
| Pro (`collaboration_initiate`) | O anterior, e convidar e iniciar pedidos diretos. |
| Institucional | Não se aplica à organização: a modalidade é entre contas pessoais. Um membro de uma instituição participa a partir da sua conta pessoal. |

Um pedido iniciado por uma conta Pro pode ser respondido por uma conta Base. Propor uma alternativa
é responder a um pedido recebido, não iniciar um: está ao alcance de uma conta Base (decisão de
2026-12-12). Uma conta que desce de plano mantém as relações e os pedidos em curso e deixa de poder
iniciar pedidos novos.

## 7. Fim de vida, exportação e auditoria

- **Encerramento de uma conta.** As relações terminam. Nos envelopes, o texto que essa pessoa
  escreveu é eliminado e o esqueleto fica (tipo, datas, estados, sequência de eventos), como já
  acontece nos pedidos externos; a outra parte fica com o que ela própria escreveu e com a
  indicação «conta encerrada». As referências locais da conta encerrada seguem as regras do
  encerramento da organização pessoal.
- **Exportação pessoal.** Cada parte exporta o que escreveu e a história dos eventos dos pedidos em
  que participou; o texto escrito pela outra parte faz parte da exportação enquanto conteúdo que
  lhe foi dirigido. O restauro noutra conta não recria relações nem envelopes: recria, quando muito,
  um registo local só de leitura. Exige uma versão nova do esquema de exportação.
- **Auditoria.** Só identificadores e códigos: convite criado, aceite, expirado; relação terminada;
  bloqueio; pedido criado; cada transição. Nunca texto, nunca o endereço convidado em claro para
  além do necessário à entrega.
- **Conservação.** Os envelopes seguem a conservação dos pedidos; um convite sem resposta expira
  ao fim de 14 dias e é eliminado 30 dias depois (secção 8).

**Ensaio de fim de vida — 2026-12-13.** Feito com **dados sintéticos** (não há cópias de produção na estação de
trabalho), em MySQL 8.0.46 — a versão de produção — numa base de dados descartável, apagada no fim, e transformado em
teste permanente (`PersonalCollaborationEndOfLifeTest`, ao lado de `PersonalCollaborationLifecycleTest`). Cenário:
quatro contas pessoais (duas Pro, duas Base), duas relações, convites em todos os estados (aceites, recusado com
bloqueio, sem resposta para um endereço sem conta, pendente para um endereço de outra pessoa), um bloqueio, três
pedidos diretos com eventos e notas das duas partes. Verificou-se:

| Passo | Resultado |
|---|---|
| Exportação de cada parte (esquema v48) | Cada uma leva **só** os pedidos em que é parte (quem não é parte de um pedido não o vê no ficheiro), com o papel (`requester`/`recipient`), o nome da outra parte, o texto escrito por cada um e os eventos marcados `self`/`counterpart`. Sem `id`, sem chaves de utilizadores, relações ou atores, sem endereços de email. |
| Restauro noutra conta | Termina sem erro e **não recria** relações nem pedidos (o número de envelopes e de relações não muda). |
| `collaboration:sweep-invitations`, relógio + 14 dias | Os dois convites sem resposta passam a expirados e o endereço cifrado é apagado; o recusado fica recusado. Nada é eliminado. |
| A mesma rotina, + 30 dias | Os três convites terminados sem relação (dois expirados, um recusado) são eliminados; os dois aceites ficam, ligados à relação. |
| Encerramento e anonimização de uma conta | As duas relações dessa conta terminam; os seus convites (os dois aceites) e o bloqueio de que foi alvo saem; nos três pedidos que pediu sai a identificação do aluno, a finalidade, as observações e as estratégias, e a nota que escreveu num evento. A outra parte lê «Conta encerrada», mantém a sua nota e só pode cancelar o compromisso; a sua exportação passa a mostrar «Conta encerrada», o esqueleto e o seu próprio texto. Quem ficou com um pedido enviado a uma conta encerrada só o pode retirar, e já não a encontra para pedidos novos. |
| O que fica, e até quando | O esqueleto dos pedidos (tipo, datas, estados, sequência de eventos), as relações terminadas e o texto da parte que continua, enquanto a conta desta existir; a rotina dos convites, dias depois, não lhe toca. Um convite por endereço ainda sem resposta dirigido a uma conta que entretanto foi encerrada fica pendente, invisível para todos (o endereço da conta mudou com a anonimização), até expirar — o endereço cifrado sai ao expirar e a linha 30 dias depois, como em qualquer convite sem resposta. Não se apaga no encerramento de propósito: fazê-lo desapareceria da lista de quem convidou e revelaria que o endereço tinha conta. |

Não se encontrou nenhum defeito. Os testes da colaboração (incluindo a denúncia e a versão dos textos legais)
passaram em MySQL 8.0.46.

## 8. Abuso e convites não solicitados

- **Limites e validade — decisão de especificação.** Os valores com que a primeira fatia se
  constrói, revisíveis com o uso:

  | Regra | Valor |
  |---|---|
  | Validade de um convite sem resposta | 14 dias; depois expira |
  | Convites enviados por conta, por dia | 10 |
  | Convites pendentes por conta, em simultâneo | 20 |
  | Repetir um convite ao mesmo endereço | Só 30 dias depois de o anterior expirar ou ser recusado |
  | Linha de apresentação do convite | Até 140 carateres, sem ligações |
  | Eliminação de um convite expirado | 30 dias depois de expirar (o tempo de fazer cumprir o intervalo de repetição) |
  | Pesquisas pelo nome, por conta (secção 16) | 10 por minuto e 60 por dia |
  | Resultados de uma pesquisa | Até 10, sem total nem páginas; mínimo de 3 letras |

  Atingido um limite, a resposta a quem convida é a mesma de sempre, com a indicação de que tem de
  esperar — nunca informação sobre o destinatário.
- **Sem enumeração.** A resposta a «convidar» é sempre a mesma, exista ou não conta com o endereço. Na
  pesquisa pelo nome, quem não autorizou, quem bloqueou e quem não existe dão a mesma resposta (secção 16).
- **Sem texto livre no convite** para além de uma linha curta; sem ligações.
- **Bloqueio e denúncia.** Bloquear é imediato e silencioso; denunciar um convite ou um pedido
  entrega ao suporte os metadados (nunca o texto, salvo se quem denuncia o anexar por ato seu).
  Implementado na 0.259.0 — ver «Como o suporte trata uma denúncia», a seguir.
- **Verificação.** Só contas com o endereço de email verificado convidam ou aceitam.
- **Desligar por conta.** Cada pessoa pode desligar a receção de convites.

**Como o suporte trata uma denúncia (0.259.0).** Na página de um convite recebido (em «Colegas») e na de um pedido
direto, «Denunciar utilização abusiva» abre um formulário curto com um comentário opcional e envia
(`ReportCollaborationAbuse`). Reutiliza a Central de Suporte, sem categoria nova:

1. Nasce um **pedido de suporte comum**, em nome de quem denuncia, com a categoria «Outro assunto», o assunto fixo
   «Denúncia de utilização abusiva — colaboração entre contas», uma descrição fixa e o comentário de quem denuncia
   (se o escreveu). A **referência técnica** é `colaboracao-convite:<ULID>` ou `colaboracao-pedido:<ULID>`; a rota
   entra mascarada. **Nunca** a apresentação do convite, o texto do pedido, a identificação do aluno, notas ou o
   endereço da outra parte. Quem denuncia segue para o pedido de suporte e acompanha-o aí.
2. Só quem recebeu o convite (dirigido ao seu endereço, ou aceite por si) ou é parte do pedido pode denunciar: 404
   a todos os outros, e 404 com a chave desligada. Durante uma sessão de suporte numa conta, a denúncia não se faz.
   Limite: 6 por minuto, com contador próprio (`throttle:6,1,collaboration-report`, comum às duas denúncias), para
   não partilhar o do utilizador com o suporte e as pesquisas.
3. A auditoria regista `collaboration.reported` com o tipo, o id do convite ou do pedido e se há comentário — sem a
   referência do pedido de suporte, que a retenção do suporte anonimiza aos 24 meses (ADR-0011 §10).
4. **O suporte não ganha leitura do pedido.** Para saber que contas estão envolvidas, o operador corre
   `php artisan collaboration:report-lookup <referência>`: mostra o tipo, o estado, as datas e, de cada conta, o
   nome e a organização pessoal (a chave da ficha da conta no backoffice) — nunca o conteúdo.
5. **A decisão é do operador**, com as ferramentas que já existem: responder a quem denunciou pela Central de
   Suporte; e, se a utilização for abusiva, limitar a conta denunciada pelo backoffice (desativar a conta, na ficha da
   conta). Quem denunciou pode, ele próprio, bloquear a outra pessoa ou terminar a relação a qualquer momento; a
   denúncia não bloqueia nem termina nada por si.

## 9. Condições de ativação — cumpridas

As condições definidas no desenho, e o seu estado na **0.259.0**:

1. **Textos legais atualizados e publicados** antes da ativação, descrevendo: que um utilizador pode
   trocar pedidos de colaboração com outro utilizador da plataforma, por iniciativa de ambos; que
   dados sobre um aluno podem constar de um pedido e quem os escolhe; quem é responsável por esse
   conteúdo; como termina a relação, e o que acontece aos pedidos no encerramento de uma conta; e
   o aviso por email, sem conteúdo pedagógico nem dados de alunos.
2. **Definição dos papéis** de cada parte quanto aos dados de alunos trocados, refletida nesses
   textos e na informação mostrada no momento do envio.
3. **Regras de minimização impostas pela interface** (secção 4) verificadas por testes.
4. **Mecanismos de abuso** (secção 8) em funcionamento: limites, bloqueio, denúncia, sem
   enumeração.
5. **Fim de vida completo** (secção 7): encerramento de conta, exportação e conservação
   implementados e ensaiados.
6. ~~**Ativação faseada**, atrás de uma capacidade própria que se concede a um conjunto pequeno de
   contas antes de entrar nos planos.~~ **Revogada a 2026-12-13** (ver abaixo).

| Condição | Estado |
|---|---|
| 1. Textos legais | **Feito (0.259.0).** Os Termos, a Política e o Acordo descrevem a colaboração entre contas, numa versão com data própria (`LAPIS_LEGAL_PERSONAL_COLLABORATION_DATE`; [legal.md](legal.md), «Colaboração entre contas»), publicada no dia da ativação, com faixa de aviso própria. |
| 2. Papéis quanto aos dados de alunos | **Feito (0.259.0).** Cada profissional é responsável pelos dados que comunica e pela legitimidade da comunicação, nos termos das regras e instruções da organização escolar, responsável pelo tratamento dos dados dos alunos; a plataforma guarda e transmite o pedido por conta de quem o usa. Escrito nos três documentos e resumido, no momento do envio, na frase «Comunique apenas os dados necessários, a profissionais autorizados a intervir no percurso do aluno, e de acordo com as regras e instruções da sua escola.» (convite, formulário e página do pedido direto, «Colegas»). |
| 3. Minimização imposta pela interface | **Feito e testado (0.254.0):** pedido sem aluno por omissão; identificação mínima proposta (iniciais e turma), editável e retirável antes e depois de enviar; nenhuma chave para alunos, turmas ou organizações no envelope; nenhuma leitura cruzada. |
| 4. Mecanismos de abuso | **Feito e testado.** Limites, validade, intervalo de repetição, bloqueio silencioso, desligar a receção de convites, convite só com endereço verificado e resposta igual exista ou não a conta (0.254.0); **denúncia** pela Central de Suporte, só com metadados opacos (0.259.0, secção 8). |
| 5. Fim de vida | **Feito, testado e ensaiado.** Encerramento de conta, exportação pessoal, expiração e eliminação dos convites (`collaboration:sweep-invitations`, diário); ensaio de 2026-12-13 em MySQL 8.0.46 com dados sintéticos (secção 7). |
| 6. Ativação faseada | **Revogada.** Não se criou capacidade nova no catálogo. |

**Decisão de 2026-12-13 — ativação global.** O responsável do produto aprovou a ativação **global** da colaboração
direta entre contas pessoais e **revogou** a condição de ativação faseada por concessões. A modalidade destina-se à
articulação entre profissionais legitimados a intervir no percurso educativo dos alunos, **sem exigir conta
institucional da escola**, e abre com as capacidades dos planos já aprovadas: Base (`collaboration`) aceita convites,
recebe, responde e propõe alternativas; Pro (`collaboration_initiate`) convida e inicia. Sem capacidades
experimentais nem mecanismos paralelos.

## 10. Decisões funcionais — fechadas a 2026-12-12

As cinco perguntas que este documento deixava em aberto foram respondidas com a aprovação do desenho.

| Pergunta | Decisão |
|---|---|
| 1. Identificação do aluno por omissão | **Mínima e editável:** a aplicação propõe as iniciais (ou o pseudónimo da conta) com o ano e a turma, e quem pede altera, reduz ou retira antes de enviar. **Associar o pedido a um aluno não é obrigatório** (secção 4). |
| 2. Aviso por email | **Existe, sem conteúdo pedagógico nem dados de alunos**, e cada pessoa pode desligá-lo (secção 5). |
| 3. Uma conta Base pode propor alternativa | **Sim** (secção 6). |
| 4. Um membro de uma instituição e um colega da mesma instituição | **Prefere-se o mecanismo institucional** quando se trabalha nesse contexto: a aplicação propõe o pedido interno. A colaboração pessoal legítima, a partir das contas pessoais, não é impedida (secção 2). |
| 5. Duração do convite e intervalo antes de repetir | **Definidos na especificação:** 14 dias de validade e 30 dias antes de repetir, com os restantes limites da secção 8. |

Ficam para a implementação de cada fatia os pormenores que não alteram o desenho: a redação do
aviso por email, o ecrã de pré-visualização do que a outra parte lê e a afinação dos limites com o
uso.

## 11. Plano de implementação por fatias

1. **Relações.** Convite, aceitação, termo, bloqueio, limites e auditoria; entrada «Colaboração»
   com a lista de relações. Sem pedidos. Atrás de uma capacidade de ensaio.
2. **Envelope e pedido direto.** Tabela fora da organização, cifra, estados e eventos; criar a
   partir de uma relação, com a pré-visualização do que a outra parte lê; receber e responder.
   Reutiliza as regras e as páginas dos pedidos existentes.
3. **Referência local.** Ligar o envelope ao contexto de cada conta (turma, aluno, elemento de
   avaliação, acompanhamento), só dentro de cada organização; pontos de entrada contextualizados.
4. **Fim de vida.** Encerramento de conta, exportação (versão nova do esquema) e conservação.
5. **Abuso.** Denúncia, desligar a receção, afinação dos limites.
6. **Ativação.** Textos legais publicados e entrada nos planos (Base recebe; Pro inicia). A concessão
   prévia a um grupo pequeno foi revogada a 2026-12-13 (secção 9).

## 12. Implementação (0.254.0)

**Onde vive o pedido entre contas — o envelope, como desenhado na secção 3.** Seis tabelas novas, **nenhuma com
`organization_id`** (como os pedidos de suporte, ADR-0011), criadas pela migração aditiva
`2027_01_20_000100_create_personal_collaboration_tables` — que não escreve uma linha em dados existentes e cuja
reversão se recusa com dados:

| Tabela | O que guarda |
|---|---|
| `personal_collaboration_settings` | Avisos por email e receção de convites, por pessoa (só existe linha para quem mudou alguma coisa). |
| `collaboration_invitations` | Convite por endereço (índice cego + endereço cifrado, apagado quando deixa de ser preciso) ou por código (só o hash); linha de apresentação cifrada; estado, validade. |
| `collaboration_relationships` | O par de pessoas, ordenado, com `active_key` única enquanto vigora; quem terminou e quando. |
| `collaboration_blocks` | Quem bloqueou quem. |
| `direct_collaboration_requests` | O envelope: tipo, estado, prazo, data da concretização e, cifrados, a identificação mínima do aluno (opcional), a finalidade, as observações e as estratégias. |
| `direct_collaboration_request_events` | Um por gesto, com o autor e a nota cifrada. |

**Porque não um tipo de destinatário novo em `collaboration_requests`.** Seria a «linha partilhada» que a secção 3
rejeita: `collaboration_requests` pertence a uma organização (âmbito global), exige um aluno dessa organização e um
contexto (turma ou acompanhamento) — tornar tudo isso opcional para um destinatário enfraquecia as regras dos
pedidos internos e obrigava a ler uma linha de uma organização a partir de outra. O envelope **reutiliza tudo o
resto**: os tipos, os estados e os eventos (`CollaborationRequestKind`, `CollaborationRequestStatus`,
`CollaborationRequestEventType`, com um valor novo, `student_changed`, que o restauro dos pedidos internos recusa),
os gestos e as suas regras (as constantes e a tabela de transições de um pedido a um membro nomeado, as notas
obrigatórias, a frase determinística do prazo), e as páginas — a lista «Colaboração» e a página do pedido servem os
dois. Não há um segundo mecanismo: há o mesmo, com uma pessoa noutra conta como destinatário.

**Como cada parte lê só o que lhe cabe.** Só as duas partes do envelope o leem (`DirectCollaborationAccess`); 404 a
qualquer outra pessoa, ao responsável de uma instituição e ao suporte em sessão de acompanhamento. O envelope não
tem nenhuma chave para alunos, turmas, acompanhamentos ou organizações, por isso nenhuma leitura de um pedido
direto abre dados de uma organização à outra. A **referência local** (secção 3, ponto 2) **não foi implementada**:
nesta versão nada liga o envelope ao aluno de nenhuma das contas (do lado de quem pede, chegou na 0.260.0, secção 15).

**Planos.** As capacidades leem-se da **conta pessoal** de cada pessoa, seja qual for a organização em que está a
trabalhar: `collaboration` (Base) — aceitar convites e códigos, terminar e bloquear, receber, aceitar, indicar
indisponibilidade, **propor alternativas**, responder, concluir, cancelar o compromisso; `collaboration_initiate`
(Pro) — convidar e iniciar pedidos diretos. Planos, versões de plano e a regra 1b não mudaram, e não há capacidade
nova. Quem desce de plano continua os pedidos em curso e deixa de iniciar.

**Rotas** (todas atrás de `personal-collaboration`: 404 com a chave desligada): `/colaboracao/colegas` (convites,
relações, bloqueios, preferências) e os seus gestos; `/colaboracao/diretos/novo`, `/colaboracao/diretos`,
`/colaboracao/diretos/{pedido}` e `/colaboracao/diretos/{pedido}/eventos`. Numa conta pessoal, com a chave ligada, a
entrada «Colaboração» ganha os separadores «Pedidos» e «Colegas», e a lista passa a ter «Recebidos» e «Enviados».
Não há entrada nova no menu.

**Avisos por email — o texto.** Só a contas existentes, com o endereço verificado e os avisos ligados; enviados
depois da resposta, para que o tempo de resposta a quem convida não revele se a conta existe. Três avisos, todos
com a saudação «Olá,», a frase «Para o ver, entre no Lapispro e abra «Colaboração».», um botão e o rodapé «Por
proteção dos dados, esta mensagem não inclui o conteúdo. Pode desligar estes avisos em «Colaboração», no separador
«Colegas».»:

| Quando | Assunto | Frase | Botão |
|---|---|---|---|
| Convite recebido | Tem um convite de colaboração no Lapispro | Tem um convite de colaboração à espera na sua conta Lapispro. | Ver o convite |
| Pedido recebido | Tem um pedido de colaboração no Lapispro | Tem um pedido de colaboração à espera na sua conta Lapispro. | Ver o pedido |
| Gesto de quem recebeu (aceitar, indisponível, alternativa, responder, concluir, cancelar) | Tem uma resposta a um pedido de colaboração no Lapispro | Tem uma resposta a um pedido de colaboração na sua conta Lapispro. | Ver a resposta |

**Decisões de especificação** (tomadas ao implementar; não alteram o desenho):

- **Aviso só a contas existentes.** A aplicação não escreve a endereços sem conta: o convite a quem ainda não tem
  conta entrega-o quem convida (ou usa um código). Evita que o convite sirva de canal de envio a terceiros.
- **Convite por código.** Além do endereço, quem convida pode criar um código (doze carateres, mostrado uma vez, só
  o hash guardado) e entregá-lo por outra via; escrevê-lo é aceitar. Conta para os mesmos limites; o resgate tem
  no máximo 10 tentativas por hora e uma resposta única para qualquer código que não sirva.
- **O intervalo de repetição** conta-se do fim da validade do convite anterior, também se tiver sido recusado: a
  data dita a quem convida nunca revela uma recusa.
- **«Hoje»** de um pedido direto (prazo não anterior a hoje, data da concretização não futura, etiqueta do prazo) é
  o dia de Lisboa: o envelope não pertence a nenhuma organização.
- **A identificação do aluno edita-se depois de enviar**, por quem pede e enquanto o pedido não fecha (evento
  `student_changed`, com uma frase fixa e sem o texto); a proposta das iniciais só aparece a quem está a trabalhar
  na conta pessoal e só com os alunos das suas turmas.
- **O momento** (E14-3) e o aviso de horário não existem nos pedidos diretos: ver o horário da outra pessoa seria
  uma leitura nova entre contas. (Chegaram na 0.260.0, secção 15, sem essa leitura: cada um só vê o seu horário.)
- **Termo da relação ou encerramento de uma conta:** quem pede só pode retirar; quem assumiu só pode cancelar o
  compromisso; quem recebeu e ainda não assumiu não faz nada.
- **A preferência institucional** propõe, no formulário e nas relações, o pedido da instituição quando as duas
  pessoas são membros da mesma, com um botão que muda de organização e abre o pedido interno; na lista de uma
  instituição os pedidos diretos não aparecem. Não impede o envio.
- **Auditoria** fora de qualquer organização, só com ids e códigos: `collaboration_invitation.created`
  (canal, se tem apresentação), `.accepted`, `.declined` (se bloqueou), `.revoked`, `.swept` (contagens);
  `collaboration_relationship.started`, `.ended`; `collaboration.blocked`, `.unblocked`;
  `direct_collaboration_request.created` (tipo, se tem aluno, se tem prazo) e `.transitioned` (gesto, de/para, se
  tem nota). Nunca endereços nem texto.

**Não implementado nesta versão:** a denúncia (secção 8, feita na 0.259.0), a referência local (secção 3, ponto 2) e
a capacidade de ensaio para a ativação faseada (secção 9, ponto 6, revogada a 2026-12-13).

## 13. Ativação

Procedimento, no ambiente da instalação (produção incluída), **as duas chaves no mesmo momento**:

1. `LAPIS_LEGAL_PERSONAL_COLLABORATION_DATE=AAAA-MM-DD` — a data a partir da qual os Termos, a Política e o Acordo
   descrevem a colaboração entre contas. Deve ser a do próprio dia da ativação (nunca posterior: a funcionalidade não
   se liga antes de os textos estarem em vigor). Vale nesse dia, sem anúncio prévio ([legal.md](legal.md),
   «Colaboração entre contas»), e a faixa de aviso aparece a partir daí. **Limite:** a versão conta desde as 00:00 desse dia; quem tiver
   fechado outra faixa no próprio dia, antes da ativação, não vê esta. Os textos, esses, valem para todos.
2. `LAPIS_PERSONAL_COLLABORATION_ENABLED=true`.
3. `php artisan config:cache`.

As outras datas dos textos legais ficam como estão. **Desligar** de novo (`false` e `config:cache`) não apaga
nada: as rotas voltam a 404 e os dados ficam, sujeitos às regras de encerramento e conservação (o agendador
continua a expirar e a eliminar convites). A data dos textos não se retira: os textos descrevem também o que
acontece aos dados que já existam.

## 14. O que a 0.259.0 acrescentou

- A versão dos textos legais e a faixa de aviso (secção 13; [legal.md](legal.md)).
- A frase de minimização, num só sítio (`PersonalCollaboration::DATA_NOTICE`), mostrada no convite, no formulário e
  na página do pedido direto e em «Colegas». Sem caixas de confirmação novas.
- A denúncia e o comando do suporte (secção 8).
- O ensaio de fim de vida, como teste (secção 7).

Sem migrações; planos, versões de plano e capacidades não mudaram; o esquema de exportação não mudou.

## 15. Integração nos contextos (0.260.0)

Decisão de 2026-12-13: ao pedir colaboração a partir da ficha de um aluno, «Para quem» só aceitava texto livre (o
pedido externo preparado). A colaboração direta passa a estar **nos pontos de entrada contextuais que já existiam**,
sem um circuito paralelo: o formulário de pedido sobre um aluno, o seu controlador e as suas permissões são os de
sempre; o pedido a um colega é o pedido direto de sempre (o envelope, os gestos, a página, os avisos).

**O destinatário, no mesmo formulário.** Só aparecem as opções aplicáveis:

| Opção | Quando aparece | O que acontece | Botão |
|---|---|---|---|
| **Colega no Lapispro** | A trabalhar na **conta pessoal**, com a chave ligada e `collaboration_initiate` na conta pessoal (Pro) | Pedido direto a um dos colegas com quem tem uma relação em vigor; sem nenhuma, a opção diz como convidar (ligação para «Colegas») e não envia | «Enviar pedido» |
| **Destinatário externo** | Na conta pessoal (como antes) | Texto livre; a aplicação prepara o texto e não envia nada | «Preparar pedido» |
| **Destinatário institucional** | Numa instituição (como antes) | Quem acompanha o aluno (por responsabilidade) ou um membro | «Enviar pedido» |

Com a chave desligada — ou numa conta Base, que recebe e responde mas não inicia — a opção «Colega» não existe e o
formulário fica exatamente como era. **Numa instituição não há a opção «Colega»**: a preferência institucional
(secção 2) aplica-se no próprio formulário; a colaboração direta faz-se a partir da conta pessoal, sobre o trabalho
que lá se tem. Na lista «Colaboração» de uma conta pessoal Pro, o botão que abre este formulário passa a chamar-se
«Pedido sobre um aluno» (o pedido sem aluno continua em «Pedido a um colega»).

**Pontos de entrada** (todos já abriam o formulário com o contexto; todos recebem agora a opção «Colega» quando
se aplica): a «Evolução do aluno» (a ficha do aluno da turma), a ficha do aluno acompanhado (EE/Inclusão), as
medidas (Estratégias e Medidas: as do acompanhamento e, desde a 0.262.0, as da turma), o aviso de adaptações de um elemento de avaliação e a área
«Colaboração» («Pedido sobre um aluno» → escolher o aluno). As permissões de cada um não mudaram.

**O que o colega lê — composto do contexto e revisto antes de enviar.** A identificação mínima do aluno é
**proposta** (as iniciais — ou o pseudónimo — e a turma), editável e retirável; a finalidade, o tipo, o prazo e o
momento vêm do contexto como já vinham (a partir de um elemento de avaliação: o título, a data e as designações das
adaptações com a sua referência legal; o dia do elemento e as horas da aula). A pré-visualização «O que … vai ler» é
a do formulário direto, reutilizada. Nada mais do aluno viaja.

**A referência local (secção 3, ponto 2), do lado de quem pede.** `direct_collaboration_request_links` liga o pedido
direto ao aluno, à medida e ao elemento de avaliação de onde partiu — **dentro da organização de quem pede**
(`organization_id`, âmbito por organização), uma linha por pedido. O envelope continua sem `organization_id` e sem
chaves para dados de organizações. Só quem pediu a lê, e só nessa organização: noutra organização (por exemplo, a
trabalhar numa instituição) a página do pedido não mostra a origem. Quem recebe nunca a lê. A medida e o elemento
são `nullOnDelete` (apagá-los não é bloqueado por um pedido); o aluno é obrigatório. O encerramento da conta de quem
pediu elimina as suas ligações. A associação do lado de quem recebe (secção 4, «quem recebe associa, ou não»)
continua por fazer.

**Acompanhamento nos contextos de origem.** Para quem pediu: no aviso de adaptações do elemento (ao lado dos
pedidos internos, com o nome do colega; com um pedido aberto, «Pedir colaboração» dá lugar a «Ver pedido»), na
«Evolução do aluno», na ficha do aluno acompanhado e em cada medida do acompanhamento — só o tipo, o estado, a fase,
o colega e a ligação. Na página do pedido, «Ligado na sua conta a» (o aluno, a medida, o elemento). Notificações
como antes: a contagem na entrada «Colaboração» e os avisos por email sem conteúdo, segundo as preferências.

**Sessões de suporte.** Nada disto se lê numa sessão de acompanhamento do suporte: nem a opção «Colega», nem os
estados nos contextos, nem o calendário, nem os pedidos diretos na lista «Colaboração» (que até à 0.260.0 lá
apareciam, sem o texto). A regra está num só sítio, `PersonalCollaboration::participates`.

**As medidas da turma (0.262.0).** Em «Estratégias e Medidas», uma medida aberta de um aluno tem «Pedir colaboração»,
com a turma como contexto e a medida ligada; numa de grupo escolhe-se o aluno entre os participantes com inscrição
ativa; uma medida para toda a turma não tem pedido (E14-8). Valem as regras de `CollaborationRequestAccess` e as três
modalidades de destinatário. Cada medida mostra a quem pediu o estado dos seus pedidos — internos, externos e
diretos —, com o aluno de cada um (`MeasureCollaboration`).

**O momento e o aviso de horário.** O envelope ganhou o momento (o dia e, se indicado, o intervalo de horas;
CHECK em MySQL), escrito por quem pede e lido pelas duas partes. Quem **recebe** vê, só para si, se tem aula ou
apoio nesse momento — calculado do **seu** horário, na organização em que está a trabalhar; quem pede nunca o vê,
e nenhum horário passa de uma conta para a outra. O compromisso de quem assumiu (aceite ou respondido) e os pedidos
abertos de quem pede entram no calendário e no Painel como informação derivada, com as etiquetas de sempre
(«Colaboração: compromisso», «Momento de pedido», «Prazo de pedido») e sem aluno nem texto — só a trabalhar na
conta pessoal, como a lista. Desde a 0.262.0, quem pede altera-o ou retira-o enquanto o pedido está aberto
(`change_moment`), com o evento `moment_changed` e a frase fixa dos pedidos internos; o pedido a um colega sem aluno
também o aceita ao criar.

**Migração** `2027_01_30_000100_link_direct_collaboration_requests_to_contexts`: aditiva — três colunas nulas no
envelope e uma tabela nova; **não escreve em dados existentes**; idempotente; a reversão recusa-se com momentos ou
ligações gravados. **Exportação v49:** o momento viaja na coleção `direct_collaboration_requests`; a ligação local
não (como as ligações dos pedidos internos a uma medida ou a um elemento).

**Por decidir** (propostas, não implementadas):

- A opção «Colega» a partir de uma instituição, para colegas que não são membros dela (hoje: só na conta pessoal).
- A associação, por quem recebe, do pedido a um aluno seu (a referência local do lado de quem recebe).

## 16. Procurar colegas pelo nome (0.271.0)

**Decisão de 2026-12-14.** O responsável do produto aprovou a pesquisa de professores **pelo nome**, para criar
relações de colaboração. **Altera expressamente a opção anterior** (secção 1) de não haver pesquisa de profissionais:
até aqui só se convidava quem desse o seu email ou trocasse um código. Não é uma rede social, nem um diretório
público, nem um módulo novo: é mais uma maneira de chegar ao mesmo convite, em «Colaboração — Colegas».

**Só aparece quem o autoriza.** «Permitir que outros professores me encontrem pelo nome» está **desligada por
omissão**. Ao ligá-la, a página diz o que os outros veem e mostra-o tal como aparece: o nome da conta e, se a pessoa a
escrever, uma **informação profissional** (até 80 carateres, uma linha, sem emails, ligações nem telefones), para
distinguir homónimos. Nunca o email, contactos, turmas, alunos ou qualquer dado pedagógico. Desligar tem efeito
imediato.

**Quem aparece** (`ColleagueSearch::candidates`): quem autorizou, aceita convites, tem o endereço verificado e uma
conta ativa, sem encerramento pedido, e pode aceitar um convite pelo plano da conta pessoal. Ficam de fora as contas
de teste, as de quem opera a plataforma, o próprio, e quem bloqueou ou foi bloqueado por quem pesquisa. **Todos esses
casos são indistinguíveis de um nome que não existe.**

**Quem pesquisa** é quem pode convidar (`collaboration_initiate` na conta pessoal, endereço verificado). Nunca numa
sessão de suporte.

**Contra a enumeração.**

| Medida | Como |
|---|---|
| Mínimo e correspondência | Uma palavra com pelo menos 3 letras; início das palavras do nome, sem distinguir maiúsculas nem acentos. Os dois lados reduzem-se a letras e algarismos, por isso `%` e `_` não chegam à consulta, e o resultado é o mesmo em qualquer base de dados (`search_name`, guardado só enquanto a autorização está ligada). |
| Resultados | Até 10, sem total nem páginas: «Há mais resultados. Escreva o nome mais completo.» |
| Limites | 10 pesquisas por minuto e 60 por dia, por conta (`lapis.personal_collaboration.name_search`). |
| O que se regista | Nada do que se procura nem de quem se encontra. O pedido é POST, para o nome não ficar nos endereços. A auditoria guarda só que o limite diário foi atingido (`collaboration_search.daily_limit_reached`, uma vez por dia) e que a preferência foi ligada ou desligada (`collaboration_search.discovery_changed`). |
| O que chega ao browser | Nome, informação e uma **referência cifrada**, ligada a quem pesquisou e válida 15 minutos. Nunca um identificador nem o endereço. |

**O convite é o de sempre.** A referência volta a ser verificada por inteiro no servidor e o convite passa pela ação
dos convites por endereço: limites, intervalo de repetição, apresentação, aviso por email, aceitação, denúncia. Em
«Convites enviados» mostra o **nome**; o endereço não entra no convite. O índice que serve o intervalo de repetição é
da pessoa e não do endereço, e os dois nunca se comparam: um convite por email não faz a pesquisa dizer «convite
enviado», porque isso revelaria de quem é o endereço. Quem for convidado pela mesma pessoa pelos dois meios vê um só
convite, e recusá-lo recusa os dois.

**Uma recusa continua a não se comunicar.** O endereço de um convite recusado passou a conservar-se até ao fim da
validade, como o dos que esperam resposta: antes desaparecia da lista de quem convidou no momento da recusa.

**Fim de vida.** O encerramento da conta apaga a preferência, a informação e os convites feitos pelo nome, incluindo
os que esperam resposta. As preferências não fazem parte da exportação; o esquema não mudou.

**Ativação.** `LAPIS_LEGAL_COLLEAGUE_SEARCH_DATE=AAAA-MM-DD` e `php artisan config:cache`. É a data a partir da qual os
Termos e a Política descrevem a pesquisa ([legal.md](legal.md)), e é também o que a liga: sem ela, ou sem a
colaboração entre contas ligada, as rotas respondem 404, a página fica como era e os textos não mudam. Retirar a data
desliga a pesquisa sem apagar as preferências.

**Migração** `2027_02_20_000100_add_name_search_to_personal_collaboration`: só colunas novas
(`findable_by_name`, `professional_info` e `search_name` nas preferências; `by_name` nos convites). Não escreve em
dados existentes, é idempotente, e a reversão recusa-se com dados. O código anterior lê estes convites como convites
por endereço.

## Tipos de pedido (0.303.0)

Os pedidos (internos e diretos) escolhem entre **seis categorias** (`CollaborationRequestKind::current()`), pela
ordem de apresentação: **Observação e monitorização** (`observation_monitoring`), **Reflexão e aconselhamento**
(`reflection_advice`), **Intervenção direta** (`direct_intervention`), **Adaptações à avaliação**
(`assessment_adaptations`, o valor que já existia, com o mesmo significado), **Comunicação e documentação**
(`communication_documentation`) e **Outros** (`other`). Cada uma tem uma nota explicativa (`note()`), mostrada no
formulário por um ícone de informação e, em baixo, só a da categoria escolhida.

**Tipos históricos, sem correspondência.** `observation`, `consultation`, `support`, `collaboration` e
`needs_appraisal` ficam no enum com as designações que tinham. Nenhuma migração de dados os converte: os pedidos
existentes continuam a mostrar-se, a filtrar-se, a exportar-se e a restaurar-se com o tipo original. Já não se
oferecem nem se aceitam num pedido **novo** (`Rule::in(currentValues())`); o restauro de um backup aceita todos.

**«Outros».** Exige a especificação do tipo (`kind_other`, texto cifrado, até 120 caracteres; «Especifique o tipo de
pedido.»). Nos restantes tipos fica `null`. A designação apresentada (`kindLabel()` / `displayLabel()`) é «Outros —
{especificação}» em todo o lado. A finalidade continua obrigatória e a especificação não a substitui.

**Esquema.** Migração `2027_03_02_000100_add_kind_other_and_widen_kind_of_collaboration_requests`: acrescenta
`kind_other` às duas tabelas e alarga as restrições `*_kind_check` aos onze valores (em MySQL; o SQLite dos testes
não as aplica). A reversão repõe a lista antiga e falha se já existirem pedidos com um tipo novo. Backup **v54**:
`kind_other` viaja em claro nas duas coleções; um ficheiro ≤53 não o traz (`null`). A coleção dos pedidos diretos
continua a ser só de leitura.
