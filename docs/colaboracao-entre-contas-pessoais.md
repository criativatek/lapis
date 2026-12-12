# Colaboração direta entre contas pessoais — desenho e condições de ativação

Estado: **desenho, por implementar.** A decisão de 2026-12-12 passou a prever esta modalidade
([product-direction.md](product-direction.md), 1.3, ponto 6;
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md), E14-1): dois
profissionais, cada um com a sua conta pessoal, trocam pedidos, respostas e compromissos
diretamente, sem adesão da escola. Este documento descreve como se constrói sobre o que existe e o
que tem de estar reunido antes de se ligar. Nada do que aqui está existe na aplicação.

O que existe hoje (0.242.0): a entrada «Colaboração», os pedidos entre membros de uma instituição e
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
- pesquisa de profissionais (diretório) e sugestão de contactos.

## 2. A relação de colaboração

Antes de qualquer pedido existe uma **relação de colaboração** entre duas pessoas, criada por
convite e aceitação.

- **Convite.** Quem convida indica o endereço de email da outra pessoa e, opcionalmente, uma linha
  de apresentação de tamanho fixo e curto. O convite é dirigido a um endereço, não a uma conta: a
  aplicação nunca confirma a quem convida se o endereço tem conta.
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

- **Viaja:** o tipo do pedido; a finalidade, as observações relevantes e as estratégias já
  tentadas, escritas por quem pede e por ele revistas antes de enviar; o prazo; e uma
  **identificação mínima do aluno**, escolhida por quem pede no momento do envio — por omissão as
  **iniciais** (ou o pseudónimo que a conta já usa), com o ano e a turma em texto, nunca o nome
  completo por omissão, nunca o número de processo, a data de nascimento, contactos ou fotografia.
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

Só contagens, como hoje: o número de pedidos e de convites à espera de uma ação, na entrada
«Colaboração». Um email de aviso, a existir, é uma decisão própria e nunca leva conteúdo, nome de
aluno nem nome de quem pede (secção 9).

## 6. Planos

Segue a orientação comercial decidida (product-direction, 1.3), com as capacidades que já existem:

| Plano | Colaboração direta entre contas pessoais |
|---|---|
| Base (`collaboration`) | Aceitar e terminar relações de colaboração; receber e responder a pedidos; acompanhar compromissos. |
| Pro (`collaboration_initiate`) | O anterior, e convidar e iniciar pedidos diretos. |
| Institucional | Não se aplica à organização: a modalidade é entre contas pessoais. Um membro de uma instituição participa a partir da sua conta pessoal. |

Um pedido iniciado por uma conta Pro pode ser respondido por uma conta Base. Uma conta que desce de
plano mantém as relações e os pedidos em curso e deixa de poder iniciar pedidos novos.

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
- **Conservação.** Os envelopes seguem a conservação dos pedidos; um convite sem resposta expira e
  é eliminado ao fim de um prazo curto e fixo.

## 8. Abuso e convites não solicitados

- **Limites.** Um teto diário e um teto de convites pendentes por conta; um convite ao mesmo
  endereço não se repete antes de um intervalo mínimo.
- **Sem enumeração.** A resposta a «convidar» é sempre a mesma, exista ou não conta com o endereço.
- **Sem texto livre no convite** para além de uma linha curta; sem ligações.
- **Bloqueio e denúncia.** Bloquear é imediato e silencioso; denunciar um convite ou um pedido
  entrega ao suporte os metadados (nunca o texto, salvo se quem denuncia o anexar por ato seu).
- **Verificação.** Só contas com o endereço de email verificado convidam ou aceitam.
- **Desligar por conta.** Cada pessoa pode desligar a receção de convites.

## 9. Condições de ativação

A modalidade só se liga quando estiver reunido o seguinte:

1. **Textos legais atualizados e publicados** antes da ativação, descrevendo: que um utilizador pode
   trocar pedidos de colaboração com outro utilizador da plataforma, por iniciativa de ambos; que
   dados sobre um aluno podem constar de um pedido e quem os escolhe; quem é responsável por esse
   conteúdo; como termina a relação, e o que acontece aos pedidos no encerramento de uma conta; e,
   se existir, o aviso por email sem conteúdo.
2. **Definição dos papéis** de cada parte quanto aos dados de alunos trocados, refletida nesses
   textos e na informação mostrada no momento do envio.
3. **Regras de minimização impostas pela interface** (secção 4) verificadas por testes: nenhuma
   leitura cruzada de fichas, turmas ou processos; identificação mínima por omissão.
4. **Mecanismos de abuso** (secção 8) em funcionamento: limites, bloqueio, denúncia, sem
   enumeração.
5. **Fim de vida completo** (secção 7): encerramento de conta, exportação e conservação
   implementados e ensaiados.
6. **Ativação faseada**, atrás de uma capacidade própria que se concede a um conjunto pequeno de
   contas antes de entrar nos planos.

## 10. Decisões funcionais em aberto

1. **Identificação do aluno por omissão:** iniciais com ano e turma, ou um pseudónimo combinado
   entre os dois profissionais.
2. **Aviso por email** de convite ou de pedido recebido: existir (sem conteúdo) ou não.
3. **Quem recebe, numa conta Base, pode propor alternativa** — que é, em rigor, iniciar um
   compromisso diferente — ou só aceitar, responder e indicar indisponibilidade.
4. **Um membro de uma instituição** pode colaborar diretamente, a partir da sua conta pessoal, com
   um colega da mesma instituição, ou a aplicação encaminha-o para o pedido interno.
5. **Duração do convite** sem resposta e do intervalo mínimo antes de repetir.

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
6. **Ativação.** Textos legais publicados, concessão a um grupo pequeno, e só depois a entrada nos
   planos (Base recebe; Pro inicia).
