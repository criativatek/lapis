# Conta de demonstração interna

Uma conta de professor criada pela plataforma, **só com dados fictícios**, para ensaiar funcionalidades em produção (por exemplo a IA pedagógica) sem tocar nos dados de ninguém.

Não é a «turma de demonstração» (`/demonstracao`, `lapis.demo_class_enabled`). Essa é um cenário em memória, lido de um ficheiro gerado (`lapis:demo:build`) e mostrado a cada professor dentro da sua própria conta. Também não é o `DemoDataSeeder`, que recusa produção e serve os ambientes locais. A conta de demonstração interna é uma organização verdadeira, com dados verdadeiros da aplicação (ano letivo, perfil, turma, alunos, elementos de avaliação, relatório), todos inventados.

## A marca

`organizations.is_internal_demo` (booleano, `false` por omissão):

- fora do `#[Fillable]`, porque um registo público nunca se declara demonstração;
- escrita só por `ProvisionInternalDemoAccount`, chamada pelo comando `lapis:demo-account:create`;
- nunca deduzida do nome, do email, do domínio nem do plano. Um nome com «Demonstração» não marca nada.

As regras que dela decorrem estão em `App\Support\InternalDemo\InternalDemo`.

Ao criar a conta, o comando escreve também, pelos escritores próprios e com rasto, as duas marcas que já existiam:

- `is_test_account` (`SetTestAccount`);
- a classificação de utilização «Teste e demonstração» (`SetUsageClassification`).

Enquanto a marca de demonstração existir, nenhuma das duas se retira: as duas ações recusam-no. As exclusões abaixo não dependem delas, só de `is_internal_demo`.

## O que fica de fora

Os testes de regressão estão em `tests/Feature/InternalDemo/`, quase sempre com uma conta real ao lado que prova que o ponto continua a contar o que deve. `InsightsChrome` e o `send`/`accept` de `CrossAccountShares` não têm teste próprio: estão cobertos pela leitura do código e pelos testes das outras portas do mesmo caminho (`assertMaySend`, a pesquisa, os convites).

| Área | Onde | Efeito |
|---|---|---|
| Indicadores comerciais | `CommercialMetrics` | não conta nas contas, nos planos, nos períodos experimentais, nas contas pagantes nem na receita |
| | `CommercialListing` | fora da listagem e, por ser a mesma consulta, do CSV |
| | `FounderSeats::insertNextSeat` | nunca ocupa um lugar de Membro Fundador |
| | `OrganizationPolicy::subscribe` | não faz pedidos de pagamento, não resgata códigos, não inicia períodos experimentais |
| | `PendingTransferRequests` | não gera alertas de transferências por confirmar |
| | `TrialBackoffice` | fora das métricas dos períodos experimentais |
| Métricas de utilização | `UsageRecorder` | nenhum evento é gravado, nem no pedido nem na escrita (`INSERT … SELECT`) |
| | `AggregateUsage` | nem agregados diários nem «primeiros passos», mesmo que haja eventos de antes da marca |
| | `InsightsScope` | fora de todos os segmentos dos painéis |
| | `InsightsChrome`, `OnlineNow` | fora do filtro de contas, das notas e de «Ligados agora» |
| Comunicações automáticas | `TrialNotices::isTestOrInternal` | nenhum aviso do período experimental, na aplicação ou por email |
| | `SuppressInternalDemoMail` (ouvinte de `MessageSending`) | **nenhum email sai** para um endereço da conta, venha de onde vier: lembretes, encerramentos, suporte, reposição de palavra-passe, qualquer mailable ou notificação, agendado ou não. Uma mensagem com um destinatário destes não sai para nenhum. O registo diz `demo_account.mail_suppressed`, sem o endereço |
| Isolamento | `ColleagueSearch` | nunca é encontrada e nunca encontra ninguém |
| | `CollaborationInvitations` | não convida nem é convidada, por endereço, pelo nome ou por código; nenhuma relação nasce com ela |
| | `PersonalCollaboration::participates`, `MaterialSharing::participates` | não participa na colaboração nem na partilha de materiais |
| | `CrossAccountShares` | não envia, não recebe e não aceita partilhas |
| | `CreateOrRenewOrganizationInvitation`, `AddOrganizationMember`, `CreateInstitutionalOrganization` | nenhuma organização a convida, acolhe ou a tem como responsável, e a sua não acolhe mais ninguém |
| | `SupportNotifier` | um aviso do suporte para ela não é enviado, nem fica registado como entregue ou por entregar |
| Backoffice | `AdminAccountController` | sem repor nem gerar palavra-passe, sem alterar nome ou endereço, sem a tornar administradora |

O que **não** muda: plano, módulos, acesso e IA. A conta segue o caminho de um professor, e é para isso que existe. Não está na lista das contas excecionadas da IA (`lapis.ai.budget.exempt_user_ids`). A turma usada pelos guiões da IA («7.º A») é uma turma escolar comum: não é de apoio nem do Superior.

O consumo de IA desta conta entra no livro do orçamento (`ai_budget_*`) e aparece no painel de consumo de IA por utilizador, porque é dinheiro gasto de facto. No Backoffice › Inteligência Artificial, o orçamento mostra-o também à parte, na linha «dos quais, conta de demonstração interna» e na tabela «Conta de demonstração interna, por funcionalidade» (`AiBudgetReport`, chave `internal_demo`). É só uma vista das operações regulares da conta (incluindo as reservas ainda abertas de meses anteriores): continuam nos utilizadores regulares, no saldo e no total da plataforma. Uma operação feita como conta excecionada (`exempt_calls`) não entra nesta linha, conta nas contas de administração e o painel avisa — não devia acontecer, porque a conta de demonstração não é excecionada.

## O comando

```bash
php artisan lapis:demo-account:create                                # só descreve: o que existe e o que seria criado
php artisan lapis:demo-account:create --apply --operator-id=<admin>  # cria o que falta, numa transação, com rasto
php artisan lapis:demo-account:verify                                # só lê: a conta e as exclusões, nos dados
```

- **Idempotente.** Correr de novo não cria nada em duplicado. Se faltar uma peça (por exemplo o relatório), cria só essa.
- **Recusa:**
  - um operador que não seja administrador da plataforma;
  - um endereço da demonstração que já pertença a outra conta, porque nunca se apropria de uma conta existente;
  - mais do que uma organização marcada;
  - uma organização marcada com mais do que um membro;
  - uma conta da demonstração que pertença a outra organização;
  - uma conta da equipa.
- **Saída:** linhas `chave=valor` com os passos (`existe`, `criar`, `criado`), os identificadores técnicos (`organizacao_id`, `organizacao_ulid`, `conta_id`, `turma_ulid`, `aluno_ulid`, `relatorio_ulid`) e `RESULTADO=…`. **Nunca imprime nomes, emails nem palavra-passe.**
- **Auditoria:**
  - `admin.internal_demo_account_provisioned`, evento de plataforma em nome do operador, com o que foi criado;
  - os eventos próprios da marca de teste e da classificação de utilização.

### O que cria

- Uma conta «Docente de demonstração», com o endereço `conta-demonstracao-interna@lapispro.invalid`. O domínio é reservado e nunca entrega (RFC 2606).
- A sua organização pessoal, «Demonstração interna (dados fictícios)», no plano Pro, sem condição comercial porque não foi vendido.
- O ano letivo em curso, com dois semestres. Começa a 14 de setembro: até essa data conta ainda o ano que termina, para nenhuma data ficar no futuro.
- Um perfil de Português do 7.º ano, ativo, desse ano letivo.
- A turma «7.º A», com seis alunos «Fictícia N»/«Fictício N».
- Dois elementos de avaliação, com datas nunca posteriores a hoje: o primeiro no 1.º semestre, o segundo no período em curso (o que Resultados abre sem escolha). Incluem uma ausência e uma pergunta por corrigir, porque «vazio não é zero» também se vê aqui.
- Um relatório de turma em rascunho.

E, para experimentar a sério (`InternalDemoScenario`), sempre com alunos «Fictícia N»/«Fictício N» e pelos serviços da própria aplicação:

| Turma | Nível e disciplina | Perfil | Alunos | O que tem |
|---|---|---|---|---|
| 5.º B | 2.º ciclo, Matemática | escala 1–5, quatro domínios com ponderações diferentes | 8 | questão-aula formativa (não conta), teste com um item em dois domínios, uma falta e um item por avaliar, trabalho de grupo com um «não aplicável», grelha de observação no período em curso com os descritores dos níveis na nota de cada critério, uma entrada tardia, desempenhos de excelente a com dificuldades |
| 10.º A | secundário, Biologia e Geologia | escala 0–20, três domínios | 7 | diagnóstico (nunca conta), teste de 200 pontos com uma falta justificada e meio ponto, relatório laboratorial, uma entrada tardia |
| 7.º B | 3.º ciclo, Português (o perfil da 7.º A) | — | 4 | turma pequena (3 alunos com resultado: a análise agregada, com o mínimo de 5, recusa e diz porquê) e um aluno em PLNM (disciplina alternativa) |
| 8.º A | 3.º ciclo, Matemática | escala 1–5, três domínios | 6 | três momentos (duas intercalares guardadas e o período em curso): evolução positiva, negativa, domínios muito diferentes, entrada tardia com um só elemento, elementos incompletos |
| 8.º B | 3.º ciclo, Matemática | o perfil da 8.º A | 1 | um único aluno com resultados |
| 7.º C (ano letivo anterior, arquivada) | 3.º ciclo, Matemática | escala 1–5, três domínios | 5 | os dois semestres avaliados e uma intercalar: evolução positiva, negativa, domínios muito diferentes, uma falta |
| Apoio a Matemática – 5.º | turma de apoio | — | 3 (do 5.º B) | a IA trata-a como Educação Especial e recusa |

Também: caracterizações de turma e de aluno (textos genéricos), medidas de suporte (DL 54/2018), descritores, um relatório em rascunho por turma escolar e um relatório de aluno.

**Não cria**, e porquê:
- **Educação Especial:** a área só abre com uma concessão à organização e a aceitação das condições pela titular, e ninguém aceita em nome desta conta;
- **Ensino Superior:** exige uma concessão administrativa e a aceitação das condições do Superior;
- **rubricas por níveis:** o modo de cotação por níveis existe no esquema, mas o cenário e o motor usam pontos.

Além disso, a IA exclui a Educação Especial e o Superior.

Completar a conta mais tarde (correr `--apply` de novo) acrescenta só o que falta:
- noutro período, um elemento nesse período, para a análise dos resultados ter sempre dados onde o professor os vê;
- se o relatório tiver sido finalizado num ensaio, um rascunho novo (até lá, o `verify` dá `NAO_CONFORME`);
- noutro ano letivo, o ano, o perfil, a turma e os alunos desse ano.

## Acesso

**Não há credenciais.**

- A palavra-passe é aleatória, nunca impressa nem guardada em claro. Ninguém a conhece.
- O Backoffice recusa repor ou gerar palavra-passe para esta conta, e esconde os dois botões.
- Um link de reposição iria para um domínio que não entrega, e o ouvinte de email cancela-o antes disso.

Há três formas de entrar:

- **Sessão de demonstração** (Backoffice › a conta › «Entrar na conta de demonstração»). É **a forma de experimentar no browser como um professor, IA incluída**. Não é um acesso técnico:
  - só a abre um administrador da plataforma, e só nesta organização, com as invariantes cumpridas (`InternalDemoInvariants`): a marca única, um só membro (o dono), que não é da equipa nem pertence a outra organização, todos os alunos fictícios e o isolamento ativo;
  - entra-se como a conta de demonstração, numa sessão nova, marcada (`demo_session_by`) e sem `impersonator_id`;
  - dura no máximo `lapis.internal_demo.session_minutes` (60 minutos por omissão), e nunca mais do que a própria sessão do Laravel;
  - mostra sempre a faixa «Sessão de demonstração — dados fictícios», com a hora do fim, um aviso nos últimos 5 minutos e «Sair da demonstração»;
  - **só «Sair da demonstração» volta ao administrador**, na ficha da conta. «Terminar sessão», o fim do tempo e qualquer falha fecham a sessão sem deixar ninguém autenticado. Numa gravação, a resposta é um 303, para o navegador não repetir o pedido; num pedido JSON, um 401. Uma sessão terminada que um pedido paralelo volte a gravar é fechada à chegada (`terminada`);
  - em **cada pedido** (`EnforceInternalDemoSession`) confere-se que não expirou, que quem a abriu continua a ser administrador, que a conta autenticada é a da demonstração e que as invariantes se mantêm. Se alguma coisa falhar, fecha sozinha, com o motivo no rasto, e vai para o ecrã de entrada **sem ninguém autenticado**. É uma falha fechada: um erro a verificar fecha a sessão;
  - nunca chega a outra conta: a conta de demonstração só pertence à sua organização, e o Backoffice e o acesso técnico ficam fora;
  - recusa tudo o que o acesso técnico recusa na conta de um professor (`EnforceSupportSessionAccountBoundaries::refuses()`): palavra-passe, dois fatores, chaves de acesso, perfil, encerramento, apagar a conta e aceitar condições;
  - a exportação e o restauro ficam permitidos, porque só há dados fictícios e é para os experimentar;
  - recusa também ativar o Superior ou as áreas experimentais, comprar, resgatar códigos, contactar o suporte, ligar uma conta pessoal de IA e o Backoffice. Um teste confere que tudo o que o acesso técnico recusa também é recusado aqui; uma rota nova de compra ou de aceitação tem de ser acrescentada à mão (`EnforceInternalDemoSession::REFUSED_ROUTE_NAMES`);
  - o Backoffice limpa o histórico cifrado do Inertia à entrada e à saída, para «Atrás» não voltar a mostrar o que estava antes;
  - fica auditada:
    - à entrada (`admin.demo_session_started`);
    - à saída (`admin.demo_session_ended`, com o motivo: `saida`, `terminar_sessao`, `expirada`, `invariantes`, `terminada`, …);
    - em cada pedido de IA (`admin.demo_session_ai_request`: a funcionalidade, quem e quando, nunca o conteúdo). Se o rasto não se escrever, o pedido de IA não segue;
    - em cada ação feita durante a sessão: o evento leva `demo_session_id`.
  - Limite: se o navegador for simplesmente fechado, a saída só fica registada no pedido seguinte, ou não fica, se ele nunca chegar. O tempo máximo continua a valer.
- **Alunos sempre fictícios, na escrita.** Na organização de demonstração, gravar um aluno com outro nome, com fotografia, com data de nascimento ou com número de processo é recusado com uma mensagem no próprio campo, venha de onde vier: criar, importar, restaurar ou fotografar (`StudentIdentity` → `InternalDemo::assertFictitiousStudent`). Nenhuma identidade real de aluno fica na base. Fica de fora o texto livre que o professor escreva, e os ficheiros carregados antes de confirmar uma importação ficam no disco privado até à limpeza habitual. A sessão também confere os alunos depois.
- Entrar na sessão faz esquecer o «lembrar-me» do administrador nesse navegador: caducada a sessão, ninguém volta a entrar sem palavra-passe.
- **Acesso técnico** (Backoffice › a conta › acesso técnico). Fica exatamente como em qualquer outra conta: auditado, e **sem IA** (`AiGateway::refuseSupportSession`). Nenhuma regra das sessões de suporte mudou.
- **Sem browser:** os comandos e o `tinker`, por exemplo os guiões de ensaio da IA, que correm o caminho do professor sem sessão.

### As condições de utilização

A conta de demonstração não é de ninguém: não há titular que aceite as condições, e **ninguém aceita por ela**.
- Nada é registado em `legal_acceptances`, e a conta continua «por aceitar».
- Na sessão de demonstração, o portão da aceitação transversal (`RequireCurrentLegalAcceptance`) não se aplica: a sessão já foi conferida nesse pedido e só tem dados fictícios.
- A faixa da sessão diz o que é. A faixa «Tem as condições por aceitar» não aparece, porque não há a quem a dirigir.
- Num acesso técnico, nesta conta ou noutra, o portão funciona como sempre.

## Remover

Não há comando de remoção. Apagar uma organização com turmas, alunos e relatórios é irreversível, e a eliminação do Backoffice recusa-o, de propósito. Se um dia for preciso, decide-se à parte.
