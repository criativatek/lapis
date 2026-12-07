# Documentos legais — Termos, Privacidade e Tratamento de Dados

> ⚠️ **TEXTO TÉCNICO/FACTUAL — REQUER REVISÃO JURÍDICA ANTES DA DIVULGAÇÃO A
> UTILIZADORES REAIS.**
>
> Este aviso vive aqui e no topo de
> [`app/Support/Legal/LegalDocuments.php`](../app/Support/Legal/LegalDocuments.php).
> **Não** é apresentado como banner ao utilizador final: um aviso desses na
> própria página convida a não confiar nela, e o problema que resolve é
> interno.

## O que existe

| | |
|---|---|
| `/termos` | `LegalController::terms` → `legal/Document` |
| `/privacidade` | `LegalController::privacy` → `legal/Document` |
| `/tratamento-de-dados` | `LegalController::processing` → `legal/Document` |
| Texto | [`App\Support\Legal\LegalDocuments`](../app/Support/Legal/LegalDocuments.php) |
| Identidade do responsável | `config('lapis.legal.*')` — confirmada, ver abaixo |
| Testes | [`tests/Feature/LegalPagesTest.php`](../tests/Feature/LegalPagesTest.php), [`tests/Feature/Legal/TermsAcceptanceTest.php`](../tests/Feature/Legal/TermsAcceptanceTest.php) |

As três são públicas, sem `auth` e sem `organization`: quem precisa de as ler
antes de criar conta tem de as conseguir abrir sem ter conta. Indexáveis, cada
uma canonical a si própria, e listadas no `sitemap.xml` e no `robots.txt`. As
três remetem umas para as outras através de `related`.

### Atualização de 2026-09-03 — acesso técnico

Os Termos, a Política de Privacidade e o Acordo de Tratamento de Dados passam a
descrever expressamente o acesso técnico às contas: pessoal especificamente
autorizado, finalidades limitadas de assistência, diagnóstico, manutenção,
segurança, investigação de incidentes e verificação do funcionamento, sem
depender de pedido prévio, e sempre identificado como acesso técnico no registo
de atividade.

O acesso já existia como impersonation; esta alteração acrescenta autorização
específica através da capability `is_support_technician`, motivo obrigatório e
preservação do ator real através de `AuditLog::record()` no registo de atividade.
Os três documentos recebem a versão `2026-09-03`. Não há nova aceitação forçada:
os Termos e o Acordo mantêm o fluxo existente, e a Política volta a apresentar o
aviso não bloqueante já implementado, porque `User::shouldSeePrivacyNotice()`
compara `privacy_notice_dismissed_at` com
`config('lapis.legal.privacy_effective_from')`. O desenho do mecanismo em si —
porquê reforçar a impersonação existente em vez de construir outra, e a
correção do ator real no registo de atividade — está em
[ADR-0014](adr/0014-technical-support-access.md).

**O texto está em PHP e não nos componentes Vue.** Com o SSR do Inertia
desligado, texto escrito dentro de um `.vue` não chega à resposta e nenhum
teste de servidor lhe pode tocar. Daqui viaja no payload do Inertia — que está
no HTML — e os testes conseguem afirmar que a secção de menores existe, que a
descrição da IA não promete o que o produto não faz, e que nenhum placeholder
é apresentado como facto.

### Métricas de utilização (0.163.0) — a Política muda na ativação

O painel interno `/admin/usage` pode registar, para os dados da **conta**, que
funcionalidades são abertas e que tipo de ações são concluídas, por dia — sem
conteúdo, sem alunos, sem IP nem navegador — com fundamento em **interesse
legítimo**. A ponderação, as definições e o que fica de fora estão em
[usage-insights.md](usage-insights.md); o que falta decidir, em
[usage-insights-decisions.md](usage-insights-decisions.md).

- **Em produção a recolha está ligada desde 2026-10-16, 22:39:52** (verificado a
  2026-12-03), ativada com a validação jurídica pendente — ver a pendência
  n.º 12 e [usage-insights-decisions.md](usage-insights-decisions.md#6-ativação--executada-a-2026-10-16).
- **Numa instalação nova a recolha nasce desligada** e só um `php artisan lapis:usage-collection
  start` explícito e auditado a liga. Enquanto nunca tiver estado ativa, a
  Política fica **exatamente** como estava (versão `2026-09-15`): descrever um
  tratamento que não acontece seria afirmar o que não é verdade.
- **Na ativação**, a secção «Métricas de utilização do serviço» e as menções em
  «Dados técnicos», «Para que usamos os dados», «Com que fundamento…», «Durante
  quanto tempo» e «Os seus direitos» aparecem, e **o instante da ativação passa a
  ser a versão em vigor** (`App\Support\Legal\PrivacyVersion`, que lê o mesmo
  registo que marca o início da cobertura). O aviso não bloqueante volta a
  aparecer a quem o tinha fechado antes desse instante — a comparação é de
  instantes, não de dias — e diz que passámos a registar métricas e como se opor.
  Não há nova aceitação. Desligar a recolha **não** retira a secção: as métricas
  já recolhidas continuam conservadas pelos prazos descritos. Na prática, esse
  aviso esteve ativo de 2026-10-16 a 2026-11-02, quando a versão do serviço
  letivo lhe substituiu o texto; a data «Em vigor desde» mostra a mais recente
  das alterações (hoje, 2 de novembro de 2026).
- **Oposição nas definições da conta** («Não registar a minha utilização»), com
  eliminação imediata e sem efeito no acesso; continua possível por escrito. O
  **pedido de encerramento** elimina as métricas logo, e o cancelamento não as
  recupera. O texto do aviso de oposição é uma **proposta de comunicação**, por
  validar juridicamente:
  «Pode opor-se à recolha de métricas de utilização nas definições da sua conta.
  Ao fazê-lo, a recolha é interrompida e as métricas associadas à sua conta são
  eliminadas, sem afetar o acesso às funcionalidades do Lapispro.»
- **O prazo publicado é o executado**: `retention.usage_events_days` (35) e
  `retention.usage_rollups_days` (180), lidos pelo texto e por `usage:prune`, que
  corre de hora a hora e apaga os eventos ao prazo mesmo que a agregação esteja
  parada. Um teste muda os valores e confirma o texto, e o dos eventos nunca é
  publicado maior do que o dos agregados.
- **Os sinais e a ordenação interna das contas** são descritos como indicadores
  internos, sem efeitos na conta e sem mensagens automáticas; não há decisões
  automatizadas. Quando a Política foi escrita, a «ordenação» era a página
  «Ranking» do painel. Essa página **saiu do código na 0.202.0** (decisão de
  2026-12-03) e de produção a 2026-12-03, com a publicação da 0.203.0; a
  frase da Política passa a referir-se apenas à ordenação da lista de contas
  por factos (por exemplo, dias ativos). O texto público não foi alterado e
  fica para a próxima revisão da Política.
- **O Acordo de Tratamento de Dados não muda**: a telemetria não leva dados de
  alunos, e um teste com uma sentinela escrita num sumário, numa entrada do
  caderno e numa intervenção confirma que nada disso chega às tabelas de
  utilização.
- **A secção de cookies continua verdadeira**: tudo vive no servidor.

## Porquê três documentos

Porque são três figuras jurídicas distintas, e juntá-las esconde a única que
importa perceber.

| Documento | Sobre o quê | A HORIZONLEVEL é |
|---|---|---|
| Termos de Utilização | A relação comercial e de utilização | contraparte |
| Política de Privacidade | Os dados da **conta do professor** | **responsável pelo tratamento** |
| Acordo de Tratamento de Dados | Os dados dos **alunos** | **subcontratante do responsável pelo tratamento** |

**A repartição é a decisão estrutural desta fatia — e não pode pressupor quem é
o responsável.** Um professor pode exercer a atividade a título próprio e
determinar ele mesmo as finalidades: é então o responsável. Outro atua sob a
autoridade de uma escola ou agrupamento, e nesse caso a responsável é a
instituição. **Os textos não escolhem por ele.** O princípio publicado é:

> «Quem introduz dados de alunos no Lapispro deve fazê-lo enquanto responsável
> pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento
> competente. Quando a HORIZONLEVEL trata esses dados apenas para prestar o
> serviço, atua como subcontratante.»

**Não há gate, declaração nem caixa de seleção** a exigir que alguém diga em que
qualidade age. A formulação comporta as duas situações e não obriga o professor
a fazer, no ecrã de registo, uma qualificação jurídica que pode não saber fazer.

O que é constante é o outro lado, e é isso que a Política declara em vez de uma
afirmação sobre quem é o responsável:

> «Relativamente aos dados pedagógicos dos alunos tratados por conta do
> responsável pelo tratamento, a HORIZONLEVEL não determina as respetivas
> finalidades pedagógicas nem define a base jurídica aplicável.»

Há um teste (`the_controller_processor_split_is_stated_in_both_directions`) que
falha se algum documento voltar a afirmar genericamente que o professor é o
responsável, ou se a HORIZONLEVEL passar a reclamar finalidades próprias.

**O Acordo é deliberadamente curto.** Não é um contrato negociado com um cliente
empresarial: é o enquadramento do acesso feito através de uma conta individual.
Vinte páginas com cláusulas de auditoria presencial não seriam mais protetoras —
seriam apenas menos lidas.

## Bases legais — só para a conta

| Base | Finalidades |
|---|---|
| Execução do contrato | Criar e manter a conta, disponibilizar o plano, suporte, encerramento |
| Obrigação jurídica | Conservação imposta por lei, pedidos de autoridades, obrigações fiscais |
| Interesse legítimo | Segurança das contas, prevenção de abuso, registo de atividade, cópias de segurança, métricas de utilização do serviço (0.163.0) |

O interesse legítimo vem **ponderado** no texto, não apenas invocado, e a
ponderação aponta para uma restrição concreta: o registo de atividade não guarda
IP nem navegador.

**Nenhuma destas bases é invocada para os dados dos alunos**, que são tratados
por conta do responsável pelo tratamento.

## Aceitação dos Termos

`users.terms_version` + `users.terms_accepted_at`, escritas por
`CreateNewUser` na mesma transação da conta.

- **A versão é a data de entrada em vigor**, e não um número à parte — ver
  `LegalDocuments::termsVersion()`. Dois valores que têm de concordar são duas
  oportunidades para deixarem de concordar.
- **A versão vem do servidor, nunca do pedido.** Um campo de formulário a dizer
  que versão foi aceite é um campo que o cliente altera.
- **Não se guarda IP nem navegador.** Seria recolher dados de tráfego, com base
  legal mais frágil, para uma finalidade que duas colunas já cumprem. Há um
  teste a garantir que a tabela não ganha onde os pôr.
- **Sem caixa de seleção.** Aceitar os Termos é condição do contrato, não uma
  escolha separada; uma checkbox obrigatória não acrescenta consentimento
  nenhum, só um passo. A página de registo diz o que se está a aceitar e liga
  para os três documentos.
- **Nulo é um estado legítimo**: contas anteriores à coluna, e contas
  provisionadas por um administrador no backoffice, ficam a `null`. Não se
  inventa uma aceitação que ninguém deu.

> **Por fechar:** as contas provisionadas em `/admin/accounts/create` nunca
> passam pelo formulário de registo e por isso nunca registam aceitação. São
> raras e criadas com acompanhamento; o mecanismo de recolha para esse caminho
> é uma fatia própria.

## A auditoria que sustenta o texto

Cada afirmação foi verificada no código antes de ser escrita:

| Afirmação | Onde foi verificada |
|---|---|
| Identidade do aluno cifrada, resto por pseudónimo | `student_identities` (`display_name`/`school_number` binários, cast `encrypted`), `students` só com `pseudonym_code` |
| Índice cego para pesquisa exata | `display_name_index` (HMAC), `App\Support\Privacy\BlindIndex` |
| Sessões guardam IP e navegador | migração `sessions`: `ip_address`, `user_agent` |
| Registo de atividade **não** guarda IP nem navegador | migração `audit_events` — só causer, evento, subject, summary, properties |
| **Sem campos de saúde, NEE ou categorias especiais** | `docs/domain-model.md` §11.3; `enrollments.import_note` documenta a exclusão deliberada |
| Medidas de suporte descrevem a ação, não o estatuto | `App\Models\SupportMeasureLevel` — docblock explícito |
| Só cookies necessários e funcionais | `config/session.php`, `HandleAppearance` (`appearance`), `HandleInertiaRequests` (`sidebar_state`) |
| Armazenamento local: tema e rascunhos de grelha | `useAppearance.ts`, `useGridDraft.ts` |
| Palavra-passe é hash irreversível, não cifra | `User`, cast `'password' => 'hashed'` |
| Sem analytics, marketing ou terceiros no browser | procura por gtag/GA/GTM/Hotjar/Meta/Segment/PostHog/Sentry/Matomo/Plausible: **zero ocorrências** |
| Tipos de letra alojados no próprio domínio | HTML de produção: `https://lapispro.com/build/assets/instrument-sans-*.woff2` |
| IA envia texto pseudonimizado e com números mascarados | `ReportWritingAssistant`, `PseudonymMap`, `ProtectedFacts`, `RewriteGuard` |
| IA pode estar desligada | `config('lapis.ai.driver')` a `null` — e está, em produção |
| Encerramento com janela e depois anonimização | `RequestPersonalAccountClosure`, `AnonymiseClosedAccount`, `retention:execute` |
| Exportação dos próprios dados em todos os planos | `DataExportController`, sem `module:` |
| Prazos publicados = prazos executados | `config/retention.php`, lido pelo texto e pelas rotinas |

## Prazos de conservação — o que se publica e o que não

**Regra: publica-se o prazo que uma rotina cumpre. Onde nenhuma rotina o cumpre,
a página diz que não há prazo em vez de inventar um.**

| Prazo | Valor | Quem o executa |
|---|---|---|
| Encerramento de conta pessoal | `retention.personal_account_closure_days` (60 dias) | `retention:execute`, diário às 03:40 |
| Disponibilidade de uma exportação | `retention.data_export_availability_hours` (24 h) | `data-exports:prune`, horário |
| Ficheiros temporários de importação/exportação | 6 h (pautas, INOVAR) / 24 h (grelhas) | quatro `*:prune` horários |
| Registos técnicos do servidor | 14 dias | `LOG_DAILY_DAYS`, rotação do Laravel |
| Cópias de segurança | 30 diárias + 12 mensais | `scripts/backup-database.sh` |
| Métricas de utilização — eventos detalhados (`usage_events`) | `retention.usage_events_days` (35 dias, proposta) | `usage:prune`, de hora a hora |
| Métricas de utilização — agregados por pessoa (`usage_daily_rollups`) | `retention.usage_rollups_days` (180 dias, proposta) | `usage:prune`, de hora a hora |

**Não publicados, por não existir rotina:**

- `retention.pedagogical_previous_years_retained` (3 anos letivos) — lido por
  `RetentionPolicy`, mas **nada apaga por antiguidade**. A diferenciação
  Base +2 / Pro +5 da Matriz continua por implementar.
- `retention.security_audit_years` (3 anos) — não há prune de `audit_events`.

Os dois primeiros valores são lidos pelo texto legal a partir do `config`, e não
escritos à mão. Um texto que diz «60 dias» enquanto o comando apaga aos 90 é
pior do que um texto que não diz prazo nenhum.

## Subcontratantes — a auditoria factual

**Publicam-se apenas os que se conseguem comprovar a partir do repositório.**

| Fornecedor | Papel | Prova | Constituição |
|---|---|---|---|
| Contabo GmbH | VPS onde correm aplicação, base de dados, ficheiros e cópias | `docs/deployment.md` §1 (`161.97.80.63`, CloudPanel) | Alemanha |
| Cloudflare, Inc. | DNS, entrega de rede, terminação TLS | `docs/deployment.md` §«Cloudflare / TLS» | EUA |

**Não publicados:**

- **Servidor de correio transacional.** O SMTP é configurado pelo operador em
  `/admin/settings` (`platform_settings`), não no `.env` nem no repositório — não
  é comprovável a partir do código. A página diz isso, em vez de nomear um
  fornecedor plausível. **Nomear assim que estiver verificado.**
- **Fornecedor de IA.** Até à 0.214.1 este ponto dizia que não havia nenhum
  configurado. Deixou de ser verdade em produção; a 0.215.0 identifica-o numa
  versão com data própria — ver «Versão que identifica o fornecedor de IA».

Há um teste (`only_verifiable_subprocessors_are_named`) que falha se aparecer na
página um nome plausível mas não verificado.

### Transferências

- A infraestrutura de dados está num único servidor, alojado por uma sociedade
  **alemã**. A localização física do datacentro **não foi confirmada** e por isso
  não é afirmada.
- O tráfego passa pela rede da **Cloudflare**, sociedade **norte-americana** com
  pontos de presença em vários países. A página diz que não pode afirmar que
  todo o tratamento por essa via ocorre no EEE.
- **Não se invocam cláusulas contratuais-tipo nem qualquer outro mecanismo de
  transferência**, porque nenhum foi verificado. A avaliação está declarada como
  em curso.

## Nota interna — Regulamento da IA

**Fica aqui e não na página.** A qualificação de um sistema ao abrigo do
Regulamento (UE) 2024/1689 é uma análise jurídica, e uma página que a afirme
está a decidir uma questão que ninguém decidiu. Há um teste
(`the_ai_section_makes_no_regulatory_risk_classification`) que falha se as
palavras «risco elevado», «alto risco», «AI Act» ou equivalentes entrarem no
texto público.

O que é factual e relevante para essa análise futura:

- A IA **não** atribui, altera nem decide qualquer classificação. Todos os
  motores de cálculo são determinísticos (`ScaleProposalResolver` e
  companhia); o modelo nunca lhes toca.
- São **seis** funcionalidades desde a 0.86.0, e a distinção entre elas é
  relevante para esta análise. Uma não vê dados pedagógicos de todo (o
  assistente do Centro de Ajuda). Três **interpretam** resultados que o motor
  determinístico já produziu e devolvem texto (estatística da turma, resultados
  do período, síntese de acompanhamento). Uma **propõe** estratégias que só o
  professor pode criar. Uma **reescreve** texto que o Lapispro já compôs, e aí
  o `RewriteGuard` recusa o retorno se um valor tiver sido alterado.
- Nenhuma delas escreve. `AiNonWriteTest` tira um checksum de todas as tabelas
  pedagógicas antes e depois de cada uma e falha se um byte mudar.
- Não há decisões automatizadas com efeitos jurídicos ou significativos: nada do
  que um modelo devolve produz por si só um efeito na avaliação de um aluno.
- O anexo III do Regulamento cobre sistemas usados para **avaliar resultados de
  aprendizagem** e para **determinar acesso ou admissão**. Que o produto caia ou
  não nessa alínea depende de uma leitura que não é nossa — mas os três factos
  acima são o que a análise vai precisar, e estão verificados no código.
- Antes de ativar um fornecedor real, esta análise tem de estar feita.
  **Não foi, e o fornecedor está em utilização**: ver a atualização em «Versão
  que identifica o fornecedor de IA».

### Corrigido na fatia AI-complete — descrição factual, **redação por validar**

A fatia `feat/ai-complete-suite` (0.86.0) alargou o módulo de IA de duas
funcionalidades para seis, e duas passagens do texto público ficaram incompletas
ou falsas por causa disso. **Foram corrigidas, por instrução expressa do
responsável do produto na revisão pré-commit**, e a correção limitou-se à
descrição factual do que a aplicação faz. Nenhuma cláusula, base legal,
repartição de responsabilidades, prazo de conservação ou direito foi tocado.

**A redação continua por validar por jurista** — ver a lista «Pontos que
continuam a exigir validação jurídica» — mas já não descreve um comportamento
diferente do real, que era o problema.

**1. Política de Privacidade → «Inteligência artificial» → 2.º parágrafo**

*Era:* «Quando disponível, é usada para ajudar a interpretar resultados que o
Lapispro já calculou, propor estratégias pedagógicas e aperfeiçoar a redação de
um relatório já composto.»

*Porque estava errado:* incompleto. Continuava verdadeiro, mas eram três
funcionalidades de seis.

*Agora:* enumera as seis, e diz explicitamente que o assistente do Centro de
Ajuda não recebe dados pedagógicos de espécie alguma.

**2. Política de Privacidade → «Inteligência artificial» → 3.º parágrafo**

*Era:* «Antes de qualquer texto sair da aplicação, os nomes que o Lapispro
conhece são substituídos por designações genéricas e **todos os números e datas
por marcadores**. Não são enviados o resto do relatório, a turma, a pauta, **os
resultados, as classificações, as autoavaliações**, os registos, a identidade da
escola nem o nome do professor.»

*Porque estava errado:* **era falso**, e não apenas incompleto. Descrevia com
rigor «Aperfeiçoar redação» — onde continua verdadeiro, e onde o `RewriteGuard`
o garante — mas enunciava-o como regra do módulo inteiro. A análise da
avaliação, a análise da estatística e a síntese de acompanhamento enviam
precisamente resultados, classificações e autoavaliações: é esse o seu objeto, e
sem eles não teriam nenhum. A formulação absoluta «todos os números… por
marcadores» era, para essas três, o contrário do que acontece.

*Agora:* está separado em camadas. Um parágrafo diz que informação pedagógica
**pode** ser enviada e enumera o quê; outro enumera o que nunca é enviado
(identificadores diretos, contactos, identidade da escola e do professor); outro
diz que o texto livre sobre um aluno não é enviado nesta versão, e porquê; outro
descreve o pipeline real — allowlist campo a campo, pseudonimização no momento
da entrada, sanitização sobre o texto montado; e a garantia mais restritiva dos
relatórios fica como o que sempre foi, uma propriedade **daquela** funcionalidade.

*Vocabulário:* «pseudonimização» e «minimização», nunca «anonimização». O texto
diz explicitamente que o professor, com a pauta à frente, reconhece cada linha.

**3. Acordo de Tratamento de Dados → «Objeto, duração e natureza do tratamento»**

*Porque estava errado:* a enumeração da natureza do tratamento — «recolher,
guardar, organizar, calcular, consultar e devolver» — não previa transmitir
nada a um subcontratante de IA. Não era falso enquanto não existe fornecedor
configurado, mas descrevia uma natureza de tratamento mais estreita do que a que
a aplicação passa a ter quando as funcionalidades forem ativadas.

*Agora:* acrescenta a transmissão de um subconjunto pseudonimizado e minimizado,
apenas no momento em que o professor faz o pedido, com remissão para a secção de
IA da Política — e diz que nesta data nenhum fornecedor está configurado.

**4. Acordo de Tratamento de Dados → «Outros subcontratantes»**

*Agora:* diz que um fornecedor de IA seria um subcontratante da mesma natureza e
sujeito às mesmas regras, que nenhum existe nesta data, e que a identificação na
lista precede qualquer tratamento real. Coerente com a Política, e não nomeia
fornecedor nenhum.

**O que foi verificado e continua verdadeiro** (nada a alterar):

- «A IA do Lapispro sugere. O professor decide.» — agora com um teste que faz um
  retrato completo da base de dados antes e depois de cada funcionalidade de IA
  e falha se um único byte pedagógico mudar (`AiNonWriteTest`).
- «Não existem decisões automatizadas com efeitos jurídicos ou significativos.»
- «Os dados não são usados para treinar modelos.»
- «As funcionalidades de IA podem estar desativadas.» — reforçado: cada ecrã
  funciona na íntegra sem IA, e há testes por funcionalidade que o afirmam.
- Termos → «Quando as funcionalidades de inteligência artificial estão
  disponíveis, sugerem — nunca decidem…»
- Subcontratantes → «Não está configurado qualquer fornecedor de inteligência
  artificial, pelo que nenhum dado é enviado para um.» — verdadeiro nesta data
  em produção. **Deixa de o ser no instante em que um fornecedor for
  configurado**, e essa é a mesma revisão que a análise do Regulamento da IA
  acima: nenhuma das duas pode ficar para depois da ativação.

## Versão que identifica o fornecedor de IA (0.215.0)

**O que mudou e porquê.** Desde a 0.86.0 a Política e o Acordo diziam que não
havia fornecedor de IA configurado. Um fornecedor passou a ser utilizado em
produção e o texto não acompanhou (a 0.112.0 registou-o em «Por fazer»). A
0.126.0 acrescentou uma sétima funcionalidade («Aperfeiçoar redação» na
ocorrência disciplinar) que a secção «Inteligência artificial» não descrevia, e
a sugestão de estratégias enviava o título e o objetivo de intervenções, que a
mesma secção dizia não serem incluídos.

A 0.215.0 corrige as três coisas: o código deixa de enviar títulos e objetivos
de intervenções e reforça a proteção do texto livre (ver
[ai-core-contract.md](ai-core-contract.md)); e os dois documentos ganham uma
versão nova, que descreve o que é enviado sem contar funcionalidades e remete a
identificação do fornecedor para uma lista própria.

### Redação tecnologicamente neutra — decisão do produto (2026-12-06)

A Política de Privacidade, o Acordo de Tratamento de Dados e a página de
Segurança **não nomeiam o fornecedor de IA nem o serviço**. Dizem que existe um
prestador externo, em que qualidade atua e que proteções se aplicam, e remetem
para a **lista de subcontratantes**, uma página pública própria
(`/subcontratantes`, `LegalDocuments::subprocessors()`), que é o único sítio onde
ele é identificado e onde ficam as condições que lhe dizem respeito.

Consequências:

- trocar de fornecedor muda a lista, e não três textos jurídicos;
- na versão nova, a secção «Subcontratantes» da Política deixa de enumerar
  prestadores e passa a remeter para a lista, que é «a lista em vigor» a que o
  Acordo se refere; os restantes prestadores (alojamento, rede, email,
  acompanhamento de problemas) constam dela com o texto que já tinham;
- a faixa de aviso também não nomeia o fornecedor: liga à lista;
- `AiProviderLegalVersionTest` falha se «Gemini» ou a entidade contratante
  aparecerem na Política, no Acordo ou nos Termos, e se não aparecerem na lista.

A menção a «Google» que existe na Política desde antes (ditado por voz feito pelo
navegador, em «Contactos e suporte») não tem relação com isto e mantém-se.

### Como se publica

A versão nova tem data própria: `lapis.legal.ai_provider_effective_from`
(`LAPIS_LEGAL_AI_PROVIDER_DATE`), **vazia por defeito**. Sem data, ou antes dela,
a Política e o Acordo mostram o texto anterior com a data anterior. A partir da
data, os dois documentos mostram o texto novo com essa data e a faixa de aviso
volta a aparecer a quem a tinha fechado, com um texto próprio
(`privacy_notice_topic = ai_provider`).

Não há anúncio com sete dias de antecedência, ao contrário da versão do serviço
letivo: esta versão não introduz um tratamento novo, corrige a descrição de um
que já existe.

**Definir a data é um ato deliberado, e tem três condições** (secção seguinte):
os elementos da conta do fornecedor confirmados, a validação jurídica da
redação, e a decisão sobre a comunicação aos utilizadores.

### O que se afirma sobre o fornecedor, e de onde vem

Fontes oficiais lidas a 2026-12-06. Estas afirmações constam da lista de
subcontratantes, e só dela; nenhuma depende de outra coisa.

| Afirmação na lista | Fonte | Texto de origem |
|---|---|---|
| O fornecedor é a Google, serviço Gemini API | Código (`GeminiProvider`) e registo de consumo | — |
| Entidade contratante para morada de faturação em Portugal: Google Cloud EMEA Limited (Irlanda) | Gemini API Additional Terms of Service (em vigor desde 2026-03-23), secção «Paid Services», que remete para a página «Google Contracting Entity»; lida a versão arquivada de 2026-06-30 | «EMEA except France, Italy and Poland» → «Google Cloud EMEA Limited»; a entidade é determinada «based on Customer's billing address» |
| Os pedidos e as respostas não são usados para melhorar os produtos da Google | Gemini API Additional Terms, «How Google Uses Your Data», Paid Services; e a regra para o EEE na secção Unpaid Services | «Google doesn't use your prompts […] or responses to improve our products»; «If you're in the European Economic Area, Switzerland, or the United Kingdom, the terms under "How Google uses Your Data" in "Paid Services" apply to all Services» |
| Conservação por 55 dias, só para detetar abuso | Política de utilização da Gemini API (Abuse monitoring) | «Google retains the following data for fifty-five (55) days»; «solely for detecting and preventing violations» |
| A Google atua como subcontratante | Gemini API Additional Terms, Paid Services; «Google Data Processing Addendum for Products Where Google is a Data Processor», secção 5.1.1 | «Google is a processor of Partner Personal Data» |
| O tratamento pode ocorrer fora do EEE | Mesmo acordo, secção 10.1 | «Google may process Partner Personal Data in any country in which Google or its Subprocessors maintain facilities» |

**O que deliberadamente NÃO se afirma**, por não ter sido lido numa fonte
oficial: que os dados não são usados para treinar modelos (as condições dizem
«improve our products»; a lista repete essa formulação e não outra); que
existe residência de dados na União Europeia; que mecanismo de transferência se
aplica (o apêndice do acordo que o regula não foi lido); que existe retenção
zero.

### Condições para definir a data

Dependem de quem gere a conta do fornecedor e não são verificáveis a partir do
repositório.

**Estado a 2026-12-07.** A data foi definida para 2026-12-07, com a instalação
da 0.215.0 e por autorização do responsável do produto. A lista
de subcontratantes foi redigida para ser verdadeira qualquer que seja a
modalidade da conta (descreve o que as condições do serviço determinam, não o
que a conta tem). As condições abaixo **continuam por confirmar** por quem gere a
conta, e a validação jurídica continua por fazer.

1. **Serviço pago.** A lista não afirma em que modalidade a conta está: descreve
   o que as condições dizem para quem está estabelecido no EEE, que vale nas duas
   modalidades. Mas as condições da Google exigem a modalidade paga: «You may use only Paid Services
   when making API Clients available to users in the European Economic Area».
   É «Paid» o acesso «through a Cloud Project associated with an active billing
   account». Verifica-se no Google AI Studio, em «API keys» (coluna «Plan») e em
   «Projects» (coluna «Billing Tier»). Sem isto, a utilização não cumpre as condições do serviço. É uma
   obrigação contratual perante o fornecedor, a regularizar por quem gere a
   conta; não condiciona a verdade do que a lista diz.
2. **Morada de faturação em Portugal**, que é o que determina a entidade
   contratante afirmada. Verifica-se na conta de faturação do Google Cloud.
3. **Acordo de tratamento de dados aceite.** As condições dizem que, nos
   serviços pagos, os pedidos são tratados nos termos do acordo; o acordo
   aplica-se pela aceitação ou por remissão do contrato. Confirmar na consola do
   Google Cloud que o projeto está abrangido.
4. **Registo de pedidos («Logs and datasets»).** Nos projetos criados a partir de
   2026-10-26 vem ligado por defeito para a API usada, com conservação máxima de
   55 dias, redutível. Confirmar o estado no projeto em uso e, se estiver
   ligado, decidir se se mantém. A partilha de registos com a Google é sempre
   opcional e não deve ser ativada.
5. **Restrições de utilização a ler antes de publicar:** a aplicação não pode
   ser «directed towards or […] likely to be accessed by individuals under the
   age of 18» (o Lapispro é para professores; os alunos só acedem à página
   pública de autoavaliação, que não usa IA — a leitura desta cláusula é para
   validação jurídica) e os serviços não podem ser usados «in clinical practice,
   to provide medical advice».

### Releitura das condições a 2026-12-07

As condições foram relidas nas páginas oficiais a 2026-12-07 (os endereços
`ai.google.dev/gemini-api/…` redirecionam para `aistudio.google.com/docs/…`).
Três factos acrescem ao quadro acima:

- **O acordo de tratamento de dados só abrange o serviço pago.** A lista de
  serviços a que o acordo se aplica nomeia «Gemini API Paid Services». A regra
  do EEE estende a todos os serviços as condições de utilização dos dados, mas
  não inclui a modalidade gratuita nessa lista. A condição 1, abaixo, é por isso
  a que decide se existe subcontratação formalizada com o fornecedor.
- **Há dois registos distintos.** O do fornecedor, para deteção de abusos, é
  obrigatório e dura 55 dias. O do projeto é facultativo, desliga-se na página
  «Logs» do Google AI Studio, e a sua conservação pode reduzir-se para 7, 14 ou
  28 dias. Partilhar registos com a Google sujeita-os às condições do serviço
  gratuito; as condições dizem para não o fazer com dados de clientes do EEE.
- **Titular da conta.** A HORIZONLEVEL é a entidade que gere os serviços de IA
  e os pagamentos do Lapispro (indicação do responsável do produto,
  2026-12-07). A conta e a faturação do fornecedor devem estar em seu nome para
  que a lista de subcontratantes seja exata; continua por confirmar na conta.

As páginas públicas deixaram de afirmar que «0 nomes chegam à IA» (0.215.1): a
aplicação substitui os nomes que conhece e não promete mais do que isso.

### Regulamento da IA — atualização da nota interna

A nota interna acima mantém-se, com duas atualizações de facto: existe um
fornecedor em utilização, e as funcionalidades são sete (a secção pública deixou
de as contar). **A análise que a nota exige «antes de ativar um fornecedor real»
continua por fazer** e é agora a pendência jurídica principal desta área.

Factos úteis para essa análise, verificados no código:

- **Papéis.** A HORIZONLEVEL integra um modelo de finalidade geral de terceiros
  num produto com o seu nome: é, à partida, fornecedora de um sistema de IA; o
  professor que o usa é o responsável pela implantação. Esta qualificação é
  jurídica e está por validar.
- **Anexo III, ponto 3 (educação).** Nenhuma funcionalidade determina acesso ou
  admissão, avalia resultados de aprendizagem, define o nível de ensino adequado
  ou vigia provas. A classificação é calculada por um motor determinístico e
  decidida pelo professor; a IA interpreta em texto resultados já calculados,
  sugere estratégias e reescreve prosa. É o tipo de utilização a que se dirige a
  derrogação do artigo 6.º, n.º 3 (tarefa preparatória; melhorar o resultado de
  uma atividade humana já concluída).
- **O ponto que essa derrogação não resolve sozinha.** O artigo 6.º, n.º 3, não
  se aplica quando o sistema faz definição de perfis de pessoas singulares. A
  síntese de acompanhamento descreve o percurso de um aluno identificável pelo
  professor. Se isso é «definição de perfis» é a pergunta a que a validação
  jurídica tem de responder primeiro; dela depende tudo o resto.
- **Se a derrogação se aplicar,** o fornecedor documenta a avaliação antes de
  colocar o sistema no mercado (artigo 6.º, n.º 4). Esse documento não existe.
- **Transparência (artigo 50.º).** A IA só atua a pedido do professor, num botão
  que o diz, e devolve uma sugestão que o professor aceita ou ignora. Os ecrãs
  de reescrita passam a dizer expressamente que o texto é enviado para um
  serviço de inteligência artificial (0.215.0).
- **Literacia (artigo 4.º).** O Centro de Ajuda tem artigos sobre o que a IA faz
  e não faz. Se bastam é para validar.
- **Datas de aplicação.** Devem ser confirmadas na versão consolidada em vigor:
  o calendário das obrigações para sistemas do anexo III foi objeto de propostas
  de alteração, e esta nota não as verificou.

O teste `the_ai_section_makes_no_regulatory_risk_classification` mantém-se: a
página pública continua a não afirmar nenhuma classificação.

### Avaliação de impacto sobre a proteção de dados

- **De quem é a obrigação.** Do responsável pelo tratamento: o professor ou a
  escola. A HORIZONLEVEL, subcontratante, presta assistência (artigo 28.º, n.º 3,
  alínea f), do RGPD; o Acordo já o prevê em «Apoio ao responsável pelo
  tratamento»).
- **Se é necessária.** Há três dos critérios que as orientações europeias usam
  para a exigir: titulares vulneráveis (menores), utilização de tecnologia nova,
  e avaliação de aspetos pessoais (desempenho escolar). A regra prática é que
  dois critérios bastam. A lista da CNPD de tratamentos sujeitos a avaliação
  (Regulamento n.º 1/2018) deve ser conferida no texto oficial; esta nota não o
  transcreve.
- **Posição prudente:** tratar a avaliação como necessária para as
  funcionalidades que enviam dados de alunos (análises, síntese, estratégias e
  reescritas), e preparar um documento-modelo que o responsável pelo tratamento
  possa adotar. O material técnico já existe: este ficheiro, a secção
  «Inteligência artificial» da Política, [ai-core-contract.md](ai-core-contract.md)
  e os testes de regressão `AiOutboundPrivacyRegressionTest`.
- O assistente do Centro de Ajuda não recebe dados de alunos e fica fora.

### Subcontratantes: procedimento

O Acordo dá autorização geral e promete atualizar a lista; desde esta versão
promete também informar. Para que não volte a existir um subcontratante em
utilização antes de constar da lista:

1. Antes de configurar em produção um prestador novo que trate dados pessoais,
   acrescenta-se à lista de subcontratantes e, se houver tratamento fora do EEE,
   descreve-se em «Transferências internacionais», sem o nomear.
2. A alteração entra com data própria, e a faixa de aviso informa os
   utilizadores. O Acordo dá-lhes a possibilidade de se oporem, cessando a
   utilização.
3. O teste `only_verifiable_subprocessors_are_named` e os de
   `AiProviderLegalVersionTest` atualizam-se no mesmo commit.
4. A ativação em produção só acontece depois da data.

**O período já decorrido** (utilização desde 2026-09-01 sem identificação na
lista) não se corrige com o texto. Que tratamento lhe dar — incluindo se é
devida comunicação específica aos responsáveis pelo tratamento — é para
validação jurídica.

### Lei n.º 58/2019

Não acrescenta requisitos próprios a esta alteração. O artigo 16.º (consentimento
de menores em serviços da sociedade da informação) não se aplica: os alunos não
têm conta nem usam o serviço. A autoridade de controlo é a CNPD, já nomeada na
Política.

## Portão institucional

**O módulo Institucional não está disponível para adesão, e o lançamento é para
professores individuais.** A landing di-lo (`PLAN_COPY.institutional.priceNote`
e a FAQ), os Termos dizem-no, e o Acordo diz que o documento institucional
**ainda não existe**.

**O portão já é estrutural, não uma promessa:** não há caminho self-service para
uma organização institucional. `CreateInstitutionalOrganization` só é alcançável
por um administrador da plataforma, através de `AdminAccountController`. O
docblock dessa ação remete para esta secção.

Antes de criar a primeira organização institucional real, tem de estar fechado:

- [ ] **Contrato institucional** — a relação comercial com a escola ou
      agrupamento, distinta dos Termos individuais.
- [ ] **Acordo de subcontratação institucional** — celebrado com a instituição,
      para a utilização com vários professores sob administração comum.
      Documento próprio; o de `/tratamento-de-dados` enquadra o acesso por conta
      individual e diz-lo expressamente.
- [ ] **Papéis internos** — administrador, coordenador, professor: quem vê o quê
      dentro da instituição, e com que fundamento.
- [ ] **Prazos de conservação acordados** com a instituição, incluindo o que
      acontece aos dados quando um professor sai.
- [ ] **Quem responde pelos dados de um aluno** quando dois professores da mesma
      instituição o registam.
- [ ] Revisão dos textos legais para o caso institucional, que hoje aparecem
      apenas como «ainda não disponível».

## Identidade do responsável — **confirmada (2026-08-27)**

| | |
|---|---|
| Entidade | HORIZONLEVEL, LDA |
| NIF | 513354166 |
| Morada | Rua do Verde Pinho, n.º 133, 2415-609 Leiria, Portugal |
| Privacidade / RGPD | `privacidade@lapispro.com` |

**São defaults em `config/lapis.php`, não apenas variáveis de ambiente.** São um
facto sobre o produto, idêntico em todas as instalações; deixá-los só no `.env`
significaria que produção mostraria «Por definir» até alguém definir quatro
variáveis. As variáveis `LAPIS_LEGAL_*` continuam a existir para quem precise de
as sobrepor.

O mecanismo de «Por definir» **mantém-se** para o caso de uma instalação as
limpar, e continua testado.

## Contactos oficiais, e onde cada um é usado

| Endereço | Usado em |
|---|---|
| `privacidade@lapispro.com` | Privacidade: «Quem responde pelo quê» e «Os seus direitos»; Acordo: «Informação e verificação» |
| `suporte@lapispro.com` | Privacidade: finalidade «Suporte» |
| `contas@lapispro.com` | Termos: «A sua conta» — uma única vez |

**A Criativatek não é a entidade jurídica e não aparece em nenhum dos
documentos** — há teste a garanti-lo.

> **Nota técnica, fora do âmbito desta fatia:** o remetente do email
> transacional em produção continua a ser `lapis@criativatek.com`. O
> alinhamento com `contas@lapispro.com` é uma fatia própria — e é a mesma que
> permitirá nomear o fornecedor de correio nos subcontratantes.

## Lei aplicável e foro

- **Lei portuguesa**, declarada.
- **Foro prudente:** «os tribunais territorialmente competentes nos termos da
  lei». **Nunca um foro exclusivo** — uma cláusula de foro exclusivo é do género
  que um tribunal desconsidera quando contraposta a normas imperativas, e não há
  vantagem em arriscá-la. Há um teste que falha se «foro exclusivo» ou «comarca
  de Leiria» entrarem no texto.
- **Consumidor: nunca assumido.** Um professor pode contratar no exercício de
  uma atividade profissional e não ser consumidor. Os Termos não o qualificam:
  usam uma ressalva condicional — «quando lhe seja aplicável a legislação de
  proteção dos consumidores, mantém integralmente os direitos que dela
  resultem» — que é verdadeira nos dois casos. Há um teste a garanti-lo.
- **Autoridade de controlo: CNPD**, nomeada.

## Versão das condições comerciais (0.216.0)

**Mecanismo.** `lapis.legal.commercial_effective_from` (`LAPIS_LEGAL_COMMERCIAL_DATE`), **vazia por
defeito**. Como a do fornecedor de IA, não se anuncia com antecedência. Sem data, ou antes dela, os Termos
e a Política são os de antes, com as datas de antes. A partir dela: os Termos mostram o texto novo com
esta data (`LegalDocuments::termsEffectiveFrom()`, que é também a versão que `CreateNewUser` e
`IssueConsent` registam — não há re-aceitação); a Política mostra os dados de faturação e passa a ter esta
data se for a mais recente; a faixa volta a aparecer (`privacy_notice_topic = commercial_terms`, texto
próprio com ligação aos Termos). O Acordo de Tratamento de Dados não muda de texto nem de data. A lista de
subcontratantes não muda de texto, mas a sua data segue a da Política (`PrivacyVersion::effectiveDate()`).

**O que se afirma, e de onde vem no código.**

| Afirmação | Origem |
|---|---|
| Contratação com a entidade responsável, que recebe e fatura | `RequestBankTransferPayment`, `BankTransferInstructionsMail` |
| Subscrição anual, pagamento por transferência, ativação depois de confirmada a entrada | `ConfirmBankTransferRequest` (período de um ano), a ativação do plano é um ato à parte |
| Dados de faturação: nome, NIF, morada, email | `BillingProfile` |
| Registo de pedidos e pagamentos | `SubscriptionPayment` |
| Não há renovação automática nem cobranças recorrentes | não existe gateway nem comando agendado de cobrança |
| Faturação como obrigação legal | já constava de «Com que fundamento…» |

**O que o código mostrou e o texto, por isso, NÃO afirma.**

- *Fim do período pago.* O Pro **não termina sozinho**: `ends_at` da subscrição fica aberto e
  `period_ends_at` / `commercial_term_ends_at` só dizem «até quando vale a condição», para o operador
  saber quando falar com a pessoa; nenhum comando agendado fecha a subscrição. Os Termos dizem só que não
  há renovação automática. Dizer «no fim do período anual o plano Pro termina» seria falso hoje.
- *Aviso antes do fim.* O email de confirmação prometia «avisamo-lo antes de terminar», e **não existe**
  nenhuma notificação, comando ou tarefa que o faça. A frase saiu do email na 0.216.0; volta quando o
  aviso existir.
- *Conservação.* O encerramento da conta (`AnonymiseClosedAccount`) não toca em `billing_profiles` nem em
  `subscription_payments`, e nenhuma rotina de retenção os apaga. A Política diz «conservados para as
  obrigações fiscais e contabilísticas, sem prazo automático, e por isso não indicamos um».

**Decisões comerciais por tomar.**

1. O preço apresentado inclui IVA, ou não? Os Termos não o dizem.
2. Política de reembolso fora da livre resolução de 14 dias.
3. Registo no Livro de Reclamações Eletrónico (o rodapé já liga para o portal) e eventual adesão a um
   centro de arbitragem; hoje os Termos só referem a lista oficial e o CNIACC como entidade de âmbito
   nacional, sem declarar adesão.
4. Aviso antes do fim da subscrição: construir a notificação, se se quiser voltar a prometê-la.
5. O que acontece quando o período pago acaba: hoje nada, o Pro continua até alguém o alterar.
   É preciso decidir se termina sozinho (e então os Termos passam a dizê-lo) ou se se mantém por decisão do operador.

## Pontos que continuam a exigir validação jurídica

Escritos de forma prudente, e por confirmar:

1. **Repartição responsável/subcontratante** — a leitura adotada (professor
   responsável, Lapispro subcontratante) é a que corresponde ao que o produto
   faz, mas não foi validada por jurista.
2. **Enquadramento dos dados de menores** — a posição adotada é que o
   tratamento não assenta em consentimento dado ao Lapispro. Por confirmar.
3. **Categorias especiais em texto livre** — o modelo de dados não as tem, mas
   um campo de observações aceita o que lá escreverem. A formulação adotada
   pede que não se escreva; a suficiência dessa formulação é por validar.
4. **Cookies** — a auditoria técnica não encontrou cookies não essenciais. A
   qualificação jurídica de cada elemento fica por confirmar, e o texto diz isso
   em vez de concluir.
5. **Transferências internacionais** — ver acima. Avaliação por fazer.
6. **Limitação de responsabilidade** — formulação prudente, não validada.
7. **Direitos dos titulares** — a distinção entre a exportação do produto e o
   direito de portabilidade está feita; o conjunto exato aplicável por
   confirmar.
8. **Regulamento da IA** — nota interna acima; nenhuma classificação pública.
   Com um fornecedor em utilização, a análise deixou de poder esperar: a
   pergunta sobre definição de perfis e o documento do artigo 6.º, n.º 4, estão
   em «Versão que identifica o fornecedor de IA».
9. **Livro de Reclamações / RAL de consumo** — a versão 0.216.0 (quando publicada)
   refere o Livro de Reclamações Eletrónico, a lista oficial de entidades de RAL
   e o CNIACC como entidade de âmbito nacional, sem declarar adesão a nenhuma.
   Por confirmar: se o registo no livro eletrónico é obrigatório e está feito, e
   se há adesão a um centro de arbitragem (ver «Versão das condições
   comerciais»).
10. **Contrato e acordo institucionais** — ver «Portão institucional».
11. **Descrição pública da IA depois da fatia AI-complete** — a secção
    «Inteligência artificial» da Política e duas passagens do Acordo foram
    **reescritas na 0.86.0** para descreverem o que a aplicação faz: que
    informação pedagógica pode chegar ao fornecedor, que dados nunca chegam, e
    qual é o pipeline real. A correção é factual e está detalhada em «Corrigido
    na fatia AI-complete» acima; `LegalPagesTest` impede que volte a afirmar o
    contrário. **O que fica por validar é a redação**, como em todo o resto
    desta lista — já não é uma afirmação que se saiba falsa.
12. **Métricas de utilização e sinais (0.163.0; o ranking saiu na 0.202.0)** — **por validar, e a
    recolha está ligada em produção desde 2026-10-16**, por decisão do
    responsável pelo produto tomada com esta pendência aberta. O fundamento
    adotado é o interesse legítimo, com ponderação escrita em
    [usage-insights.md](usage-insights.md#fundamento-e-ponderação-interesse-legítimo)
    (2026-10-12) e uma avaliação mais desenvolvida, posterior à ativação, em
    [legitimate-interest-usage-metrics.md](legitimate-interest-usage-metrics.md)
    — adotada a 2026-12-03 como documento interno de referência, **com reserva
    expressa de validação jurídica, que não ocorreu**.
    Acresce às perguntas abaixo a de saber se a informação prestada no instante
    da ativação foi suficiente, e que tratamento dar ao período já decorrido.
    A 2026-12-03 o responsável pelo produto decidiu manter a recolha, retirar o
    ranking e qualquer classificação de utilizadores, e não enviar comunicação
    por email nesta fase
    ([usage-insights-decisions.md](usage-insights-decisions.md#7-decisões-de-2026-12-03));
    são decisões de produto e não respondem a nenhuma destas perguntas.
    As perguntas abertas — definição de perfis (art. 4.º, ponto 4), prazos (35 e
    180 dias, e as datas de primeiros passos), informação e apresentação do
    direito de oposição (arts. 13.º e 21.º, n.º 4, incluindo o texto do aviso
    proposto), a oposição em autosserviço, contexto laboral e avaliação de
    impacto — estão em
    [usage-insights-decisions.md](usage-insights-decisions.md#para-validação-jurídica-não-respondido-aqui),
    com as fontes oficiais consultadas. Nada no repositório as dá por
    respondidas.

## Quando o texto mudar

Atualizar a data em `config('lapis.legal.terms_effective_from')`,
`privacy_effective_from` ou `processing_effective_from`. São escritas à mão de
propósito: uma alteração ao texto legal é um ato deliberado, não algo que deva
mover-se sozinho a cada deploy.

**Mudar `terms_effective_from` muda a versão que é registada nas contas novas.**
As contas já existentes continuam com a versão que aceitaram — o que é o
comportamento correto, e é também o sinal de que é preciso pedir nova aceitação.
