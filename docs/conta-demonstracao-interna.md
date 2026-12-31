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

O que **não** muda: plano, módulos, acesso e IA. A conta segue o caminho de um professor, e é para isso que existe. Não está na lista das contas excecionadas da IA (`lapis.ai.budget.exempt_user_ids`). A turma é uma turma escolar comum: não é de apoio nem do Superior.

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

Completar a conta mais tarde (correr `--apply` de novo) acrescenta só o que falta:
- noutro período, um elemento nesse período, para a análise dos resultados ter sempre dados onde o professor os vê;
- se o relatório tiver sido finalizado num ensaio, um rascunho novo (até lá, o `verify` dá `NAO_CONFORME`);
- noutro ano letivo, o ano, o perfil, a turma e os alunos desse ano.

## Acesso

**Não há credenciais.**

- A palavra-passe é aleatória, nunca impressa nem guardada em claro. Ninguém a conhece.
- O Backoffice recusa repor ou gerar palavra-passe para esta conta, e esconde os dois botões.
- Um link de reposição iria para um domínio que não entrega, e o ouvinte de email cancela-o antes disso.

Há duas formas de entrar:

- **No browser:** Backoffice › a conta › **acesso técnico**. Fica auditado, como qualquer acesso técnico. Serve para **ver** os ecrãs, por exemplo os avisos antes dos botões da IA. Tem dois limites, que vêm das salvaguardas do acesso técnico e não desta conta:
  - **a IA não responde em acesso técnico** (`AiGateway::refuseSupportSession`), em nenhuma conta;
  - nada se aceita em nome da conta: se houver uma versão das condições por aceitar, navega-se em modo de consulta.
- **Sem browser:** os comandos e o `tinker`, por exemplo os guiões de ensaio da IA, que correm o caminho do professor sem sessão. **É por aqui que se ensaia a IA.**

Ensaiar a IA no browser, como um professor, pediria uma de duas coisas, e nenhuma está feita: uma exceção ao acesso técnico só para esta organização, ou outra forma de entrar sem credenciais. Ambas mexem numa salvaguarda e ficam para decisão.

## Remover

Não há comando de remoção. Apagar uma organização com turmas, alunos e relatórios é irreversível, e a eliminação do Backoffice recusa-o, de propósito. Se um dia for preciso, decide-se à parte.
