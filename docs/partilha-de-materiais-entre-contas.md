# Partilha de materiais pedagógicos entre contas

Estado: **implementado e desligado** (`LAPIS_MATERIAL_SHARING_ENABLED`, `config('lapis.material_sharing_enabled')`,
falsa por omissão). Liga-se no ambiente, no mesmo dia em que vigora a versão dos textos legais que a descreve
(`lapis.legal.material_sharing_effective_from`): **sem essa data em vigor, o servidor recusa o envio** mesmo com a
chave ligada. Exige também a colaboração entre contas pessoais ligada, porque reutiliza os bloqueios, as
preferências e os avisos por email dela ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)).

Um professor partilha um **elemento de avaliação** com **outro utilizador do Lapispro, de qualquer escola ou
conta**, indicando o email dessa pessoa. A pessoa recebe uma **fotografia da estrutura** tirada no momento do envio,
aceita-a ou recusa-a, e copia-a para uma turma sua quando quiser. A cópia é dela.

Na mesma escola continua a existir a partilha com colegas nomeados ([domain-model.md §10.27](domain-model.md)),
que mostra a **versão atual** do elemento enquanto a partilha vale. O diálogo «Partilhar» do elemento tem os dois
modos e cada um diz o que o outro vê.

## 1. O envelope e a fotografia

| Tabela | O que guarda |
|---|---|
| `cross_account_shares` | O envelope, **sem `organization_id` nem âmbito global** (como os convites da colaboração entre contas). `material_type` (`instrument`), `channel` (`email`), `sender_id`, `source_organization_id` e `source_material_id` (ponteiros do lado de quem envia, sem FK, que **nunca** saem para o destinatário), `email_hash` (índice cego próprio, `material-share:<email>`) e `email` cifrado (só enquanto é preciso), `recipient_id` (só ao aceitar: distingue para sempre uma partilha que chegou a ser aceite), `message` cifrada (até 500 carateres, sem ligações), `snapshot` (`encrypted:array`), `snapshot_version`, `snapshot_hash`, `status` (`pending`, `accepted`, `declined`, `revoked`, `expired`, com `CHECK` em MySQL), `token_hash` (reservado), `expires_at`, `responded_at`, `revoked_at`, `dismissed_at`. |
| `instrument_origins` | Na organização de **quem copiou** (âmbito global): o elemento copiado, `origin_type` (`material_share` ou `cross_account_share`), `origin_id`, a versão e o hash da fotografia copiada. Nunca o elemento original. |

As duas migrações são aditivas, sem backfill, e a reversão recusa-se com linhas gravadas.

**A fotografia** (`InstrumentShareSnapshot::take`) tira-se no envio, **dentro da organização de quem envia**, e é
tudo o que o destinatário alguma vez lê. Lista explícita de campos: título, disciplina em texto, cotação total,
bónus e, por questão, um índice cego da questão (`key`), o código, o enunciado, a cotação, o bónus, o critério de
correção e os domínios **por código e nome**. Ficam de fora, e um teste prova-o: ids, ulids, a organização e o nome
da escola, a turma, o período, a data, o estado, o peso, as notas internas e qualquer aluno, pontuação,
comentário, observação, adaptação ou medida.

**Nenhuma leitura entre organizações.** O destinatário lê o envelope; nenhum caminho lê a organização de quem
enviou e nenhum usa `withoutGlobalScope` ou entra noutro tenant (há um teste de arquitetura sobre os ficheiros da
funcionalidade).

## 2. Gestos

| Gesto | Quem | Notas |
|---|---|---|
| Pré-visualizar e enviar | Quem leciona a turma do elemento como titular ou coprofessor (`shareStructure`), com `collaboration_initiate` na organização atual (Pro e Institucional), o email confirmado, a chave ligada e a data legal em vigor | A pré-visualização mostra a fotografia tal como a outra pessoa a lê e **avisos que não bloqueiam** (o texto — também a mensagem — parece referir um aluno da turma, um nome próprio, um contacto, um termo de categoria especial, o nome da turma ou o da escola de origem). Cada aviso começa pelo que pode ter sido encontrado e diz onde olhar (por exemplo «Possível contacto (e-mail, telefone ou ligação) na mensagem.»); «Reveja o conteúdo antes de o partilhar.» aparece uma só vez, no fim da caixa. O título da pré-visualização recebe o foco e descreve-se pela caixa (`aria-describedby`), que é trazida à vista. O aviso de aluno diz a palavra — ou o nome, se for mais de uma — que o disparou, tal como está no texto de quem envia, nunca o nome tirado da turma: «Possível referência a um aluno: a palavra «Bruno», no enunciado da questão Q2, pode identificar um aluno da sua turma.». Uma palavra do nome com menos de quatro letras («Rui») só conta se também for reconhecida como nome de pessoa nesse texto (o aviso genérico de nome já dispararia): não acrescenta falsos positivos. Os avisos não chegam ao destinatário nem entram na fotografia, na auditoria ou nos registos. A pré-visualização já recusa, como o envio, o próprio endereço, o limite diário, as pendentes e a regra de repetição. Junto ao botão: «Confirme que o título, os conteúdos e os critérios não referem alunos.» e a responsabilidade de quem partilha. A pré-visualização é um **POST** (a mensagem não vai no URL nem nos registos), passa pela fila de gravações da grelha e devolve o **hash da fotografia**: o envio tem de o trazer, e se o elemento mudou entretanto o servidor recusa («O elemento mudou desde a pré-visualização. Pré-visualize de novo.»). Envia-se só o que foi visto. |
| Ver, aceitar, recusar, bloquear, denunciar | O destinatário, com o email confirmado, em qualquer plano (`collaboration`). **Recusar e bloquear** continuam possíveis sem plano, numa conta só de consulta e com a chave desligada, para quem tem partilhas à espera; aceitar não | Visível só se o endereço confirmado corresponder, dentro da validade, de quem não bloqueou e tem a conta ativa, e se aceita convites. Recusar pode bloquear quem enviou (o bloqueio da colaboração entre contas). A denúncia abre um pedido de suporte com a referência `material-partilha:<ULID>` e nada do conteúdo; ao lado fica «Recusar e bloquear esta pessoa». Recusar pede confirmação, que diz a partir de quando quem enviou pode voltar a enviar o mesmo elemento (e, ao bloquear, onde se desbloqueia: Colaboração › Colegas › Pessoas bloqueadas). |
| Copiar para uma turma | O destinatário, depois de aceitar | Na caixa «Importar de outro elemento» da página de criar, ou a partir da página da partilha («Copiar para uma turma» abre a página de criar com a partilha escolhida). Os domínios correspondem-se aos da turma por **código** exato e, sem ele, por **nome** normalizado. Uma questão com algum domínio sem correspondência fica **toda** sem domínio, e o aviso diz quais faltam; quando o código coincide mas o nome é outro, o aviso diz «X passou a Y». Nunca há correspondências por semelhança. |
| Tirar da lista | O destinatário | Sai de «Partilhados comigo» e da página de criar. Para quem enviou nada muda; o conteúdo apaga-se quando já ninguém o pode ler (ao retirar, no encerramento). As cópias ficam. |
| Retirar | Quem enviou, em qualquer plano e estado da conta — também só de consulta e com a chave desligada, para o que já partilhou | À espera de resposta: deixa de estar visível. Aceite: sai de «Partilhados comigo» e a leitura das notas fecha. A fotografia, o endereço e a mensagem apagam-se. **As cópias nunca se tocam.** Pede confirmação com a consequência: à espera de resposta, a data a partir da qual se pode voltar a partilhar com o mesmo endereço (docs/usabilidade.md §7). |

**Sem enumeração.** A resposta a «enviar» é sempre a mesma («Enviado. Se o endereço for de uma conta do Lapispro
com o e-mail confirmado e a pessoa receber convites, vê a partilha em «Colaboração › Materiais», no separador «Convites».»), exista ou
não a conta, esteja ou não confirmada, receba ou não convites, tenha ou não bloqueado quem envia
(`the_sent_message_is_the_same_whatever_the_address`). A procura da conta e o aviso correm depois da resposta. Sem a
data legal dos convites, **nada é enviado a um endereço sem conta**; com ela, sai **um convite** por partilha (§7), e a
frase acrescenta, igual para todos, «Se ainda não tiver conta, pode receber um convite por e-mail para a criar.».

**A recusa nunca é comunicada:** para quem enviou, a partilha fica «À espera de resposta» até expirar. Só a
aceitação se vê, com o nome da conta que aceitou. Quem enviou não sabe se a outra pessoa copiou, nem quantas vezes.

**Aviso por email** só a uma conta existente, confirmada, com os avisos ligados: «Tem um material partilhado consigo
no Lapispro», com o botão «Ver o material». Sem título, sem mensagem, sem nome, sem conteúdo. Um segundo envio ao
mesmo endereço, sem resposta ao anterior e dentro do intervalo de repetição, não volta a mandar email.

**Notificação na aplicação:** só a contagem `materialSharesAwaiting` nas props partilhadas (a entrada «Colaboração»
e o separador «Materiais»), e só com a funcionalidade ligada.

## 3. Limites

Ficam em `config('lapis.material_sharing')`; a validade e a eliminação são **as mesmas** da colaboração entre
contas (`lapis.personal_collaboration.invitation_days` e `purge_after_days`), que os textos legais citam.

| Regra | Valor |
|---|---|
| Validade de uma partilha à espera de resposta | 14 dias (`invitation_days`) |
| Eliminação de uma partilha que terminou sem aceitação | 30 dias depois do fim da validade (`purge_after_days`) |
| Partilhas enviadas por conta e por dia | 30 |
| Partilhas à espera de resposta, em simultâneo | 50 |
| O mesmo elemento para o mesmo endereço | Recusado enquanto houver uma à espera ou aceite; depois de uma que terminou sem aceitação (expirada, recusada ou retirada antes de aceite), só 30 dias depois do fim da validade (a data nunca revela uma recusa) |
| Pré-visualização | `throttle:60,1,material-share-preview` (contador próprio) |
| Envio | `throttle:20,1,material-share-send` (contador próprio: esgotar as pré-visualizações não bloqueia o envio) |
| Denúncia | `throttle:6,1,material-share-report` (contador próprio); o suporte vê as contas envolvidas com `collaboration:report-lookup material-partilha:<ULID>`, nunca o conteúdo |

## 4. Fim de vida

- **Expiração** (`collaboration:sweep-invitations`, diária): ao fim de 14 dias uma partilha sem resposta expira e
  perde a fotografia, o endereço e a mensagem; uma recusada perde-os no fim da validade. As que **nunca foram
  aceites** (expiradas, recusadas, retiradas antes de aceites) eliminam-se 30 dias depois. O registo de uma partilha
  aceite — mesmo retirada depois — **conserva-se** enquanto existirem as contas, já sem conteúdo.
- **Conta criada depois do envio:** uma partilha dirigida a um endereço ainda sem conta fica visível a quem criar e
  confirmar a conta com esse endereço dentro da validade (pelo índice cego). Sem a data dos convites, nada é enviado a
  esse endereço; com ela, sai o convite do §7.
- **Encerramento de conta** (`AnonymiseClosedAccount`): as partilhas **enviadas** terminam e perdem a fotografia,
  o endereço, o índice cego e a mensagem; nas **recebidas e aceites** sai o mesmo (o registo fica anonimizado). As que
  ainda esperam a resposta da conta encerrada **não se tocam** — a rotina trata-as —, para não revelar a quem enviou
  que o endereço tinha conta. As cópias são elementos da organização de quem copiou e seguem as regras dessa
  organização.
- **Encerramento em curso:** recusar, bloquear e retirar continuam possíveis (`EnsureAccountIsOperational`);
  aceitar, não. As partilhas que a conta enviou deixam logo de aparecer a quem as recebeu (`fromActiveSenders`
  exclui quem tem `closure_requested_at`) e voltam se o encerramento for cancelado, exceto as que entretanto expiraram
  (o `sweep` continua a correr) ou foram retiradas.
- **Saída ou remoção de uma instituição:** as partilhas **à espera de resposta** de elementos dessa instituição
  terminam; as aceites ficam (as cópias são independentes). O envio volta a confirmar, dentro da transação e com a
  linha da organização bloqueada, que quem envia ainda é membro: um envio simultâneo à saída nunca fica pendente.
- **Exportação e backup:** `cross_account_shares` e `instrument_origins` não viajam; a cópia é um elemento como os
  outros e viaja como tal. Não muda a versão do esquema.

## 5. Auditoria

Só ids e códigos: `cross_account_share.created` (na organização de origem e na plataforma), `.accepted`,
`.declined`, `.revoked`, `.dismissed`, `.copied`, `.revoked_on_departure`, `.swept`, e `instrument.created` com
`source_cross_account_share_id`. Nunca o endereço, o título, a mensagem ou o texto. Os avisos da pré-visualização
não entram na auditoria.

## 6. Rotas

Todas atrás de `material-sharing` (404 com a chave desligada e numa sessão de suporte). Exceções: «Retirar» não passa
por essa porta nem por `module:`; e a lista, a página de uma partilha e a resposta (só recusar) continuam
disponíveis a quem já tem partilhas enviadas ou à espera da sua resposta.

**Data legal.** Esta PR lê `lapis.legal.material_sharing_effective_from` com a mesma regra de `PrivacyVersion`
(`MaterialSharing::legalInForce`). A chave de configuração e `PrivacyVersion::describesMaterialSharing()` chegam com
a PR dos textos legais; depois de integradas as duas, esta leitura passa a delegar nessa.

- `GET colaboracao/materiais` (`?separador=convites|comigo|por-mim`), `GET colaboracao/materiais/{share}`
- `POST colaboracao/materiais/{share}/resposta`, `/retirar`, `/remover`, `/denunciar`
- `POST instruments/{instrument}/partilhas-externas/pre-visualizacao` (JSON), `POST instruments/{instrument}/partilhas-externas`
  (`module:collaboration_initiate`)
- `GET classes/{class}/instruments/create/partilhas-externas/{share}/notes`
- `GET partilhas/convite/{token}`, `POST partilhas/convite/{token}/recusar` — públicas, só com convites (§7)

## 7. Convites a quem não tem conta

Atrás da **segunda data legal**, `lapis.legal.material_sharing_invitations_effective_from`
(`LAPIS_LEGAL_MATERIAL_SHARING_INVITATIONS_DATE`), que só vale com a da partilha também em vigor
(`PrivacyVersion::describesMaterialSharingInvitations`). Não há outra chave: a data é o interruptor
(`MaterialSharing::invitationsEnabled`). **Sem ela nada muda**: nada sai para um endereço sem conta, as rotas públicas
respondem 404, a resposta ao envio, o diálogo «Partilhar» e as props da página do elemento ficam byte a byte como eram
(`MaterialShareInvitationTest::without_the_invitations_date_nothing_is_sent_and_the_public_routes_do_not_exist`).

**O envio é o mesmo** (§2). Depois da resposta (`defer`), se o endereço **não for de nenhuma conta** (confirmada ou
não), `MaterialShareInvitations::deliver` envia **um único** email transacional por partilha
(`MaterialShareInvitationMail`, síncrono, sem `ShouldQueue`). Um endereço que já é de uma conta não recebe convite:
recebe o aviso do §2 se estiver confirmado, e nada se não estiver. Um segundo envio de quem já partilhou com o mesmo
endereço, sem resposta e dentro do intervalo de repetição, não manda outro convite.

| O quê | Como |
|---|---|
| O endereço | O mesmo da partilha: cifrado, com o índice cego `material-share:<email>`, só enquanto é preciso. Apagado ao aceitar e ao retirar e, nos restantes casos (recusa, expiração), no fim da validade (`sweep`) — a recusa não se comunica, e o endereço é o que quem enviou lê na sua lista |
| O token | 40 carateres aleatórios; só o `sha256` fica em `cross_account_shares.token_hash`. Vale com a partilha à espera de resposta, dentro da validade e com a conta de quem enviou ativa. De uso único: aceitar, recusar (na aplicação ou pelo convite), retirar, expirar, a saída da instituição e o encerramento de quem enviou apagam-no |
| `invited_at` | Quando o convite saiu. Só para os limites; nunca sai para quem enviou (`$hidden`), que não pode saber se o endereço tinha conta |
| O email | Texto fixo: o nome da conta de quem partilha (um nome com contactos ou ligações passa a «Um utilizador do Lapispro»), que partilhou um material, porque recebe a mensagem e de onde veio o endereço, que é a única sobre essa partilha, a validade, «Ver o convite», como recusar, num parágrafo próprio a oposição («não quero receber mais convites») e o contacto de privacidade, o responsável pelo tratamento e a ligação à Política. **Nunca** a mensagem, o título, o conteúdo, a escola ou conteúdo comercial. As ligações vêm de `config('app.url')`, nunca do `Host` do pedido |
| A página do convite | `GET partilhas/convite/{token}` (`throttle:60,1,material-share-invitation`), pública, sem cache (`no-store`) e com `Referrer-Policy: no-referrer`. Mostra quem convida e a validade — nunca o título, a mensagem ou o endereço —, «Criar conta» (no plano Base, gratuito, sem período experimental) e «Entrar», e a secção «Recusar o convite» (`#recusar`, que recebe o foco quando se chega pela ligação do email). Sem sessão, deixa o endereço escrito no registo (`invitation_email`, que se pode mudar — então não se vê o convite) e o destino em «Colaboração › Materiais», separador «Convites» (`url.intended`, que o registo e a confirmação do email seguem). Com sessão na conta do endereço, já confirmado, vai diretamente à partilha. Com sessão noutra conta, explica que o material só aparece na conta desse endereço, depois de confirmado. Um token desconhecido, usado, recusado, retirado ou expirado dá **uma só página**, «Este convite já não está disponível» |
| Recusar | `POST partilhas/convite/{token}/recusar` (`throttle:6,1,material-share-invitation-decline`), sem conta: a partilha passa a recusada (para quem enviou, continua «À espera de resposta» até ao fim da validade). Com «Não quero receber mais convites», o índice cego entra em `material_share_opt_outs` (só ele, sem prazo automático, como a Política diz) e nenhum convite de partilha volta a sair para esse endereço, de ninguém. Também com sessão iniciada e com a conta em encerramento (`EnsureAccountIsOperational`) |
| Aceitar | **O token não aceita nada.** A partilha só aparece na conta criada **e confirmada** com o mesmo endereço (o índice cego do email verificado), em «Convites», e aceita-se aí como qualquer outra (§2). Não há verificação automática do email. Quem se regista com outro endereço não a vê |
| A conta | O registo normal: plano Base (`CreatePersonalOrganization`), sem ensaio do Pro (que só se pede de propósito) e sem nenhum email além da confirmação do endereço |
| Sessão de suporte | As duas rotas recusam (403, a recusa comum das sessões de suporte; `SupportSessionWriteRouteMatrixTest` cobre a recusa) |
| Encerramento e saída da instituição | Como as partilhas do §4: as pendentes terminam, e o token vai com elas. Durante o período de recuperação de quem enviou, o convite deixa de servir (e volta se o encerramento for cancelado) |

**Limites** (`config('lapis.material_sharing.invitations')`). **Nenhum muda a resposta a quem envia**: quando um
trava, o convite não sai, e fica só `cross_account_share.invitation_withheld` com o código na auditoria da plataforma.

| Regra | Valor |
|---|---|
| Convites enviados por conta e por dia (meia-noite de Lisboa) | 10 |
| Convites à espera de resposta, em simultâneo | 20 |
| Convites que um mesmo endereço recebe, de todas as contas, em 30 dias | 3 |
| Suspensão: com 5 convites recusados (também com pedido para não receber) ou sem resposta até ao fim da validade nos últimos 30 dias, a conta deixa de convidar quem não tem conta enquanto lá estiverem. Continua a partilhar com contas existentes | 5 em 30 dias |
| Endereço que pediu para não receber | Nunca |

**Auditoria** (só ids e códigos, nunca o endereço nem o token): `cross_account_share.invited`,
`cross_account_share.invitation_withheld` (`opted_out`, `per_day`, `pending`, `per_address`, `suspended`) e
`cross_account_share.declined` com `via: invitation` e `opted_out`.

**Migrações** (aditivas; a reversão recusa-se com dados): `create_material_share_opt_outs_table` (`email_hash`
único, `created_at`) e `add_invited_at_to_cross_account_shares` (`invited_at` nulo e dois índices).

**Ligar:** com a partilha já ligada e a sua data em vigor, definir `LAPIS_LEGAL_MATERIAL_SHARING_INVITATIONS_DATE`
(AAAA-MM-DD) e `config:cache`. Vale no próprio dia, sem anúncio prévio, e muda as versões dos documentos (quem usa o
Ensino Superior volta a aceitar as condições, `docs/legal.md`). Antes, confirmar o `MAIL_MAILER` de produção e o
endereço de envio (`MAIL_FROM_ADDRESS`), que este convite usa como os outros emails transacionais.
