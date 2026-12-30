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
(`the_sent_message_is_the_same_whatever_the_address`). A procura da conta e o aviso correm depois da resposta. Nesta versão,
**nada é enviado a um endereço sem conta** (os convites a quem não tem conta são uma fase seguinte, com data legal
própria).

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
  confirmar a conta com esse endereço dentro da validade (pelo índice cego). Nada é enviado a esse endereço.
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
