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
- **Sem caixa de seleção — até à versão com a Declaração de Responsabilidade do
  Utilizador.** Aceitar os Termos é condição do contrato, não uma escolha
  separada; uma checkbox obrigatória não acrescenta consentimento nenhum, só um
  passo. A página de registo diz o que se está a aceitar e liga para os três
  documentos. **A partir da data dessa versão**, uma única caixa obrigatória,
  desmarcada, antes de «Criar conta» — ver «Aceitação transversal», abaixo.
- **Nulo é um estado legítimo**: contas anteriores à coluna, e contas
  provisionadas por um administrador no backoffice, ficam a `null`. Não se
  inventa uma aceitação que ninguém deu.

> **Por fechar:** as contas provisionadas em `/admin/accounts/create` nunca
> passam pelo formulário de registo e por isso nunca registam aceitação. São
> raras e criadas com acompanhamento; o mecanismo de recolha para esse caminho
> é uma fatia própria. **Com a versão da declaração em vigor fica fechado:** a
> primeira utilização de uma conta provisionada passa pelo ecrã de reconfirmação
> (`RequireCurrentLegalAcceptance`), como qualquer conta sem a aceitação.

## A auditoria que sustenta o texto

Cada afirmação foi verificada no código antes de ser escrita:

| Afirmação | Onde foi verificada |
|---|---|
| Identidade do aluno cifrada, resto por pseudónimo | `student_identities` (`display_name`/`school_number` binários, cast `encrypted`), `students` só com `pseudonym_code` |
| Índice cego para pesquisa exata | `display_name_index` (HMAC), `App\Support\Privacy\BlindIndex` |
| Sessões guardam IP e navegador | migração `sessions`: `ip_address`, `user_agent` |
| Registo de atividade **não** guarda IP nem navegador | migração `audit_events` — só causer, evento, subject, summary, properties |
| **Sem campos de saúde, NEE ou categorias especiais** (até à versão da Educação Especial e Inclusão; com ela, a Política diz que nenhum campo pede saúde ou diagnósticos, mas que a caracterização, as medidas e o acompanhamento podem revelar necessidades específicas — ver a secção própria) | `docs/domain-model.md` §11.3; `enrollments.import_note` documenta a exclusão deliberada; `EnrollmentCharacterisation` (`needs`, `barriers`) |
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
| Contabo GmbH | VPS onde correm aplicação, base de dados, ficheiros e cópias | `docs/deployment.md` §1 (VPS com CloudPanel) | Alemanha |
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
- **Até à versão geral do ensino superior**, a página não invoca cláusulas
  contratuais-tipo nem outro mecanismo de transferência e declara a avaliação
  em curso. A partir dessa versão passa a nomear os mecanismos (ver abaixo).

**Avaliação concluída (27/12/2026), publicada com a versão geral do ensino superior.** O texto aprovado
(`TEXTOS-FINAIS-AJUSTADOS.md` §5, com a redação da pseudonimização ajustada depois da revisão independente, ao abrigo do mandato AA §5) só aparece com `LAPIS_LEGAL_HIGHER_EDUCATION_DATE` (e na pré-visualização
`?versao=proxima` durante o anúncio): Cloudflare e GitHub certificadas no Data Privacy Framework; para a IA, as
cláusulas contratuais-tipo do DPA da Anthropic (módulos 2 e 3), que **não** está no DPF, com a avaliação do
impacto. Antes dessa data a secção, a data e as versões aceites ficam como estavam
(`InternationalTransfersLegalVersionTest`).

**Verificações datadas:**

- Reverificar a certificação DPF da Cloudflare e do GitHub antes de 03/08/2027.
- Rever a avaliação do impacto da transferência para a Anthropic até 27/12/2027 (o texto da Política promete uma revisão anual), e sempre que mudem as regiões, a retenção, os subcontratantes ou o modelo usado. A avaliação está registada na documentação privada de conformidade.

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
- São **seis** funcionalidades desde a 0.86.0 (sete com a reescrita da
  descrição de ocorrências), e a distinção entre elas é relevante para esta
  análise. Uma não vê dados pedagógicos de todo (o assistente do Centro de
  Ajuda). Três **interpretam** resultados que o motor determinístico já produziu
  e devolvem texto (estatística da turma, resultados do período, síntese de
  acompanhamento). Uma **propõe** estratégias que só o professor pode criar. Uma
  **reescreve** texto que o Lapispro já compôs, e aí o `RewriteGuard` recusa o
  retorno se um valor tiver sido alterado. Desde a ativação por funcionalidade,
  a síntese de acompanhamento e a reescrita de ocorrências estão **fechadas no
  código** (`AiUseCase::exclusion()`), e cada uma das restantes tem o seu
  interruptor, desligado por omissão (`AiFeatureSwitches`).
- Nenhuma delas escreve. `AiNonWriteTest` tira um checksum de todas as tabelas
  pedagógicas antes e depois de cada uma e falha se um byte mudar.
- Não há decisões automatizadas com efeitos jurídicos ou significativos: nada do
  que um modelo devolve produz por si só um efeito na avaliação de um aluno.
- O anexo III do Regulamento cobre sistemas usados para **avaliar resultados de
  aprendizagem** e para **determinar acesso ou admissão**. Que o produto caia ou
  não nessa alínea depende de uma leitura que não é nossa — mas os três factos
  acima são o que a análise vai precisar, e estão verificados no código.
- Antes de ativar um fornecedor real, esta análise tem de estar feita. Foi
  feita em dezembro de 2026, funcionalidade a funcionalidade; o texto público
  continua sem qualquer classificação (o teste acima). Ver também «Versão que identifica o fornecedor de IA».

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

**Definir a data é um ato deliberado.** Em produção, a data desta versão é 2026-12-07.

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

## Segundo prestador de IA (0.250.0)

**Mecanismo.** `lapis.legal.ai_second_provider_effective_from` (`LAPIS_LEGAL_AI_SECOND_PROVIDER_DATE`),
**vazia por defeito**. Só produz efeitos com a data do fornecedor de IA também em vigor. Sem data, os
documentos públicos ficam palavra por palavra como estavam.

**Anúncio com antecedência**, pelo mesmo mecanismo da versão do serviço letivo: nos 7 dias anteriores à data a
faixa diz a data (`privacy_notice_topic = ai_second_provider`), e a Política, o Acordo e a lista de
subcontratantes dizem que vem uma versão nova, que se lê em `?versao=proxima`. Os textos em vigor não mudam
até à data. **Definir a data com pelo menos 7 dias de antecedência**, para o anúncio durar os 7 dias.

A partir da data:

- a lista de subcontratantes identifica a Anthropic (API Claude) ao lado da Google — os dois motores
  continuam disponíveis e cada pedido segue para o que estiver configurado;
- a Política passa a falar de prestadores e das transferências que daí resultam;
- o Acordo passa a falar de subcontratantes de IA no plural;
- os Termos e a página de Segurança não mudam. Só a lista nomeia prestadores.

O motor não é ativado antes da data (ver «Subcontratantes: procedimento»): `AiProviderListing` só dá um
fornecedor como listado com a versão da lista que o identifica em vigor, e até lá o motor fica indisponível
(`provider_not_listed`) e o backoffice recusa ativá-lo.

### O que se afirma sobre o segundo prestador, e de onde vem

Fontes oficiais lidas a 2026-12-12 e relidas a 2026-12-16.

| Afirmação | Fonte | Texto de origem |
|---|---|---|
| Para um cliente residente no EEE, a contraparte é a Anthropic Ireland, Limited | [Commercial Terms of Service](https://www.anthropic.com/legal/commercial-terms), em vigor desde 2025-06-17 | «"Anthropic" means Anthropic Ireland, Limited if Customer resides in the European Economic Area» |
| Sede em Dublin, Irlanda | [Privacy Policy](https://www.anthropic.com/legal/privacy) | «Anthropic Ireland, Limited with a registered address at […] Dublin 4 (Ireland)» |
| Não treina modelos com pedidos nem respostas | Commercial Terms, secção B | «Anthropic may not train models on Customer Content from Services» |
| Atua como subcontratante | [Data Processing Addendum](https://www.anthropic.com/legal/data-processing-addendum), em vigor desde 2025-02-24, incorporado nos Commercial Terms; B.1 | «Customer is the controller and Anthropic is Customer's processor» |
| Cláusulas contratuais-tipo para transferências | Mesmo acordo, A.8 e I.1 | «to the extent required by Applicable Data Protection Laws, […] the SCCs Module Two […] and/or Module Three […] are hereby incorporated by reference» |
| Eliminação em 30 dias, com exceções | [Retenção para produtos comerciais](https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-my-organization-s-data) | «we automatically delete inputs and outputs on our backend within 30 days of receipt or generation, except […] to enforce our Usage Policy […] In compliance with the law» |
| Conteúdo assinalado: até 2 anos; pontuações: até 7 anos | Mesma página | «inputs and outputs for up to 2 years and trust and safety classification scores for up to 7 years» |
| Sem opção de tratamento na UE; inferência em qualquer região; a única localização de armazenamento disponível é a dos EUA | [Data residency](https://platform.claude.com/docs/en/manage-claude/data-residency) | «Only "us" and "global" are available»; «Currently, "us" is the only available workspace geo» |
| Lista dos subcontratantes da Anthropic | Data Processing Addendum, Schedule 4 | «available at https://www.anthropic.com/subprocessors» |
| Sem categorias especiais de dados declaradas; titulares e dados definidos pelo cliente | Data Processing Addendum, Schedule 1, B.3 | «Special categories of personal data (if applicable)»: «None.»; categorias de titulares e de dados: «Determined by Customer» |
| Notificação de violação de dados em 48 horas | Data Processing Addendum, G.1 | «without undue delay, but in any event within 48 hours» |
| Novos subcontratantes: aviso, com oposição em 15 dias por razões de privacidade ou segurança | Data Processing Addendum, C.3 | «reasonable notice of the new Subprocessor»; objeção em 15 dias, «on the basis of reasonable data privacy or data security concerns» |
| Cláusulas contratuais-tipo (Módulos 2 e 3), adenda do Reino Unido e adenda suíça, lei irlandesa | Data Processing Addendum, Schedule 3 | SCCs (Módulos 2 e 3), UK Addendum e Swiss Addendum, lei irlandesa |
| Eliminação no prazo de 30 dias após o termo do serviço, com exceções | Data Processing Addendum, H.1 | «Within thirty (30) days of the date of termination or expiration of the Agreement»; exceções: exigência legal, resolução de litígio, combate à utilização abusiva |
| Retenção zero só por acordo | Página de retenção, atualizada em «July 1, 2026» | «agreed otherwise (e.g. zero data retention agreement)» |
| O acordo de tratamento de dados faz parte dos termos comerciais | Commercial Terms, secção C | o DPA é «incorporated into these Terms by reference» |

A lista não afirma retenção zero, residência de dados na União Europeia, decisões de adequação nem
certificações.

## Registos de utilização da IA (0.250.0)

**Mecanismo.** `lapis.legal.ai_usage_records_effective_from` (`LAPIS_LEGAL_AI_USAGE_RECORDS_DATE`),
**vazia por defeito**. Independente de qualquer prestador e das outras datas. Sem data, os documentos públicos
ficam como estavam. A partir da data, a Política de Privacidade descreve:

- o que cada registo contém e quem o pode consultar por pessoa
  ([ADR-0019](adr/0019-leitura-do-consumo-de-ia-por-utilizador.md));
- o fundamento dessa consulta: interesse legítimo do operador na gestão do custo e da capacidade do serviço,
  com o direito de oposição;
- o prazo de conservação (`retention.ai_usage_months`), também em «Durante quanto tempo»;
- que a opção «Não registar a minha utilização» não abrange estes registos (quando a Política a oferece);
- o limite mensal por utilizador.

A faixa volta a aparecer na própria data, com texto próprio (`privacy_notice_topic = ai_usage_records`). Os
avisos das duas versões mostram-se em conjunto enquanto ambos estiverem por ler (`privacy_notice_ai`).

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
> transacional em produção continua a ser um endereço de outro domínio, e não `@lapispro.com`. O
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

**Em produção.** Em vigor desde 2026-12-08, o dia da publicação, sem efeito retroativo; anunciada só pela faixa de aviso.

**O que se afirma, e de onde vem no código.**

| Afirmação | Origem |
|---|---|
| Contratação com a entidade responsável, que recebe e fatura | `RequestBankTransferPayment`, `BankTransferInstructionsMail` |
| Subscrição anual, pagamento por transferência, ativação depois de confirmada a entrada | `ConfirmBankTransferRequest` (período de um ano), a ativação do plano é um ato à parte |
| Dados de faturação: nome, NIF, morada, email | `BillingProfile` |
| Registo de pedidos e pagamentos | `SubscriptionPayment` |
| Os dados de pagamento têm um prazo de validade, indicado no pedido | `subscription_payments.expires_at` (15 dias, `billing.bank_transfer.window_days`), mostrado em `settings/CheckoutPending` e em `BankTransferInstructionsMail`; os pedidos anteriores à coluna guardam-no em `metadata.expires_at` (`SubscriptionPayment::transferExpiresAt()`) |
| Não há renovação automática nem cobranças recorrentes | não existe gateway nem comando agendado de cobrança |
| Faturação como obrigação legal | já constava de «Com que fundamento…» |

**O que o texto deliberadamente não afirma.** Preços, impostos, política de reembolso fora da livre
resolução e o que acontece no fim do período pago: os Termos só descrevem o que a aplicação faz hoje. Uma
subscrição paga não é renovada nem cobrada automaticamente, e o email de confirmação deixou de prometer um
aviso antes do fim, que nenhuma rotina enviava.

## Renovação dos Membros Fundadores (ADR-0023)

**Mecanismo.** O instante é `billing.founder.legacy_until` (`BILLING_FOUNDER_LEGACY_UNTIL`, data e hora de Lisboa,
definido na publicação; sem valor em produção esta secção não aparece), o mesmo que separa os dois regimes de preço. A partir dele a secção «Planos e condições comerciais» dos Termos descreve
os dois regimes, os Termos passam a ter a data desse instante (é a versão que uma conta nova regista; não há nova aceitação) e a
faixa volta a aparecer com ligação aos Termos (`privacy_notice_topic = founder_renewal`). A Política, o Acordo e as
respetivas datas não mudam. **Requer a validação jurídica que os outros textos destes documentos pedem.**

## Colaboração entre contas (0.259.0)

**Mecanismo.** `lapis.legal.personal_collaboration_effective_from` (`LAPIS_LEGAL_PERSONAL_COLLABORATION_DATE`),
**vazia por defeito** e independente de todas as outras datas. Sem data (ou com uma data futura ou inválida) os
Termos, a Política, o Acordo e a lista de subcontratantes são byte a byte os de antes
(`PersonalCollaborationLegalVersionTest`). A partir dela:

- os **Termos** ganham a secção «Colaboração entre contas» e passam a ter esta data
  (`LegalDocuments::termsEffectiveFrom()`, que é a versão que `CreateNewUser` e `IssueConsent` registam — não há
  re-aceitação, como na versão das condições comerciais);
- a **Política** ganha a secção «Colaboração entre contas», uma finalidade em «Para que usamos os dados» e uma
  remissão em «Durante quanto tempo», e passa a ter esta data se for a mais recente;
- o **Acordo** descreve, em «Objeto, duração e natureza do tratamento» e em «As suas instruções», a transmissão de
  um pedido a outra conta como instrução de quem envia, e passa a ter esta data se for a mais recente;
- a **faixa** volta a aparecer, com texto próprio e ligação aos Termos (`privacy_notice_topic =
  personal_collaboration`), e um aviso próprio, `privacy_notice_personal_collaboration`, que se mostra ao lado dos
  da IA enquanto estiver por ler — nenhum cala o outro.

**Sem anúncio prévio — decisão.** A versão vale no próprio dia em que é publicada, como a do fornecedor de IA e a
das condições comerciais, e não com os 7 dias de antecedência do serviço letivo e do segundo prestador. A razão: a
versão descreve uma funcionalidade **nova e facultativa**, que só trata dados quando um utilizador a usa por
iniciativa própria: os seus, o endereço que escreve para convidar (cifrado, e apagado quando o convite termina) e o
que escrever sobre um aluno, pelo qual responde nos termos descritos. Na data nada muda para quem não a usa, e quem a usa encontra os textos já em
vigor no primeiro momento em que a pode usar — a informação chega antes de qualquer tratamento que lhe diga
respeito. Nenhum tratamento existente passa a ter outro alcance. A data define-se no mesmo momento em que se liga a
funcionalidade (`LAPIS_PERSONAL_COLLABORATION_ENABLED`), nunca depois
([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md), secção 13).

**Responsabilidades, como ficam escritas.** Cada profissional responde pelos dados que comunica e pela
legitimidade da comunicação, nos termos das regras e instruções da organização escolar no âmbito da qual intervém,
que, enquanto responsável pelo tratamento dos dados dos alunos, define as condições. A plataforma guarda e transmite
o pedido entre as duas contas, por conta de quem o utiliza (a mesma qualidade de subcontratante do Acordo), aplicando
minimização, isolamento e cifra; o destinatário só lê o que lhe foi enviado. A redação é tecnologicamente neutra e
não nomeia fornecedores.

**O que se afirma, e de onde vem no código.**

| Afirmação | Origem |
|---|---|
| A relação existe só com um convite aceite | `CollaborationInvitations::accept`, `redeemCode` |
| O endereço convidado é guardado cifrado e apagado quando deixa de ser preciso; fica um índice cego | `collaboration_invitations.email` (cifrado), anulado em `revoke`, `accept` e `sweep` (um recusado, no fim da validade); `email_hash` |
| A aplicação não revela se o endereço tem conta | resposta única em `PersonalCollaborationController::invite` |
| Identificação do aluno opcional, mínima, escrita por quem pede; nada mais do aluno | `DirectCollaborationRequests::create`, envelope sem chaves de alunos, turmas ou organizações |
| Só as duas partes leem; nem a administração da escola, nem o suporte em acesso técnico | `DirectCollaborationAccess::mayView` (404) |
| Texto cifrado, fora das organizações | casts cifrados em `DirectCollaborationRequest` e `DirectCollaborationRequestEvent`; tabelas sem `organization_id` |
| Nada em IA, pesquisa ou emails | nenhum contexto de IA nem índice de pesquisa lê o envelope; `PersonalCollaborationNotice` |
| Terminar, bloquear, desligar convites | `CollaborationRelationships`, `PersonalCollaborationSetting` |
| Avisos por email sem conteúdo, desligáveis, só a contas verificadas | `PersonalCollaborationNotifier` |
| Encerramento: relações terminam, convites e bloqueios saem, sai o texto de quem fechou; «Conta encerrada» | `ErasePersonalCollaboration`, `AnonymiseClosedAccount::stripIdentity` |
| Exportação dos pedidos em que é parte, sem endereços; o restauro não recria | `DirectCollaborationBackupRows` (esquema v47+), restauro sem esta coleção |
| Convite expira aos 14 dias, eliminado 30 dias depois | `lapis.personal_collaboration`, `collaboration:sweep-invitations` (diário); os números do texto leem-se daí |
| Denúncia com o tipo e uma referência, nunca o conteúdo | `ReportCollaborationAbuse` |

**Utilização abusiva.** Os Termos acrescentam o que não se deve fazer com a funcionalidade e que uma utilização
contrária aos Termos pode levar a limitar o acesso da conta responsável à funcionalidade ou ao serviço. A denúncia
chega pela Central de Suporte; o tratamento está descrito em
[colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md), secção 8.

## Pesquisa de colegas pelo nome (0.271.0)

**Mecanismo.** `lapis.legal.colleague_search_effective_from` (`LAPIS_LEGAL_COLLEAGUE_SEARCH_DATE`), **vazia por
defeito**. Só vale com a versão da colaboração entre contas em vigor, que completa. Sem data (ou com uma data futura ou
inválida) os documentos são byte a byte os de antes **e a funcionalidade não existe** (`ColleagueSearch::available`):
não há maneira de a ligar sem os textos. A partir da data:

- a **Política**, em «Colaboração entre contas», diz que ninguém é encontrado sem o permitir, o que se vê, como se
  desliga e o que se guarda;
- os **Termos**, na mesma secção, dizem o mesmo em resumo e para que não pode servir a pesquisa;
- a **faixa** aparece uma vez, com texto próprio (`privacy_notice_topic = colleague_search`);
- o **Acordo** não muda: nada disto é de alunos.

**Sem anúncio prévio**, pela razão da colaboração entre contas: descreve uma opção nova e desligada por omissão.

| Afirmação | Origem |
|---|---|
| Desligada, a não ser que a pessoa a ligue | `personal_collaboration_settings.findable_by_name`, falsa por omissão |
| Só o nome e a informação escrita pela própria pessoa | `ColleagueSearch::search` |
| Não mostra o endereço a quem convida | `CollaborationInvitations::inviteFound` (o convite não o guarda) |
| Não se guardam os nomes procurados nem quem foi encontrado | `ColleagueNameSearchTest` |
| Guarda-se a preferência até a alterar ou encerrar a conta | `SetColleagueDiscovery`, `ErasePersonalCollaboration` |

## Partilha de materiais pedagógicos entre utilizadores

**Mecanismo: duas datas, vazias por defeito.**

| Data | O que publica | Depende de |
|---|---|---|
| `lapis.legal.material_sharing_effective_from` (`LAPIS_LEGAL_MATERIAL_SHARING_DATE`) | A partilha entre contas existentes: Termos, Política e Acordo | — (independente das outras datas) |
| `lapis.legal.material_sharing_invitations_effective_from` (`LAPIS_LEGAL_MATERIAL_SHARING_INVITATIONS_DATE`) | Os convites a quem não tem conta: Termos e Política (o Acordo não muda) | Só vale com a primeira também em vigor |

Sem a primeira (ou com uma data futura ou inválida), os Termos, a Política, o Acordo e a lista de subcontratantes são
byte a byte os de antes, mesmo com a segunda definida (`MaterialSharingLegalVersionTest`, com os três estados:
nenhuma, só a partilha, partilha e convites). A partir da primeira:

- os **Termos** ganham a secção «Partilha de materiais pedagógicos» (responsabilidade de quem partilha pelo texto que
  escreve e pela ausência de dados pessoais de alunos e de terceiros; cópias que pertencem a quem as fez; sem acesso à
  conta, turmas ou alunos de quem partilha; revogação; utilização abusiva) e passam a ter esta data;
- a **Política** ganha a secção «Partilha de materiais pedagógicos», uma finalidade em «Para que usamos os dados», uma
  frase no fim do parágrafo dos fundamentos (o endereço de quem recebe tem fundamento próprio) e uma remissão em
  «Durante quanto tempo», e passa a ter esta data se for a mais recente;
- o **Acordo** ganha uma frase em «As suas instruções»: partilhar a estrutura é uma instrução do professor, sem dados
  pessoais, e a aplicação não inclui os dados registados sobre os alunos. Com a colaboração entre contas também em
  vigor, o «Fora disso, não cruzamos…» dessa frase passa para o fim, como «Fora destes dois casos», para não a
  contradizer;
- a **faixa** aparece uma vez, com texto próprio (`privacy_notice_topic = material_sharing`, aviso
  `privacy_notice_material_sharing`);
- a **lista de subcontratantes** não muda de conteúdo; a data acompanha a da Política, como sempre.

A partir da segunda, a Política ganha a secção «Convites de partilha a quem não tem conta» (e uma finalidade e uma
remissão nos prazos), os Termos passam a falar de convites, e a faixa tem um aviso próprio
(`privacy_notice_material_sharing_invitations`).

**Sem anúncio prévio**, pela razão da colaboração entre contas: descreve uma funcionalidade nova e facultativa, que
só trata dados quando alguém a usa. Cada data define-se no mesmo momento em que se liga a parte correspondente da
funcionalidade, nunca depois.

**Efeito nas aceitações do Ensino Superior — ponderar a data.** Cada uma destas datas muda as versões dos documentos
(`LegalDocuments::documentVersions()`). As aceitações das condições do Ensino Superior são procuradas com essas
versões (`Conditions::currentAcceptance`), por isso **quem usa o Ensino Superior tem de aceitar de novo as condições**
no dia em que a data entra em vigor (`HigherEducationConditionsTest::test_the_material_sharing_version_asks_for_the_acceptance_again`).
É o comportamento existente para qualquer versão nova. Sempre que possível, a data deve coincidir com outra mudança
já anunciada dos documentos, para não pedir duas aceitações em pouco tempo.

**Convites a quem não tem conta: o que fica escrito.** O endereço é indicado por quem partilha e tratado só para
entregar um único convite transacional, sem a mensagem, sem o título do material e sem conteúdo comercial.
Fundamento: interesse legítimo de quem partilha e da plataforma em entregar o convite (art. 6.º, n.º 1, al. f) do
RGPD), o mesmo fundamento que a Política já usa, em «Contactos e suporte», para os contactos de outra natureza. O
próprio convite presta a informação do art. 14.º: quem é o responsável, porque recebe a mensagem, de onde veio o
endereço, como recusar e, num parágrafo próprio, o direito de oposição e o contacto de privacidade, com ligação à
Política. A oposição é **só aos convites de partilha de materiais**.

**O que se afirma, e de onde tem de vir no código.** O texto descreve o comportamento previsto. Antes de definir cada
data, cada linha da tabela correspondente tem de estar cumprida e testada na implementação.

| Afirmação | Data | Origem / requisito |
|---|---|---|
| Só a estrutura do material, fixada no envio; a aplicação não inclui os dados registados sobre os alunos. O material é um elemento de avaliação | partilha | snapshot com lista explícita de campos, com teste dos campos excluídos; `cross_account_shares_type_check` só admite elementos de avaliação |
| Quem recebe tem de ter conta com o email confirmado e aceitar convites («Receber convites de colaboração e partilhas de materiais»); sem conta, nada é enviado e, se não for criada e confirmada uma conta com esse endereço dentro da validade, a partilha expira | partilha | procura da conta só entre contas verificadas; `PersonalCollaborationSetting::acceptsInvitations` em `CrossAccountShares::pendingFor` e no aviso; sem envio a endereços sem conta antes da segunda data |
| **Envio recusado sem a data em vigor** | partilha | **requisito:** sem `material_sharing_effective_from` em vigor, o envio é recusado no servidor, seja qual for a chave da funcionalidade |
| A aplicação não indica a escola de quem partilha; mostra o nome da conta | partilha | apresentação da partilha sem nome da organização |
| Quem partilha vê que a partilha foi aceite e por que conta | partilha | lista «partilhados por mim» com o estado e a conta que aceitou |
| O endereço é guardado cifrado e apagado ao aceitar, revogar ou no fim da validade; fica um índice cego | partilha | o padrão de `collaboration_invitations.email` / `email_hash`, replicado |
| A aplicação não revela se o endereço tem conta nem se a partilha foi recusada | partilha | resposta única no envio; a recusa não muda o estado visto por quem enviou até ao fim da validade |
| Aviso por email sem conteúdo nem mensagem | partilha | o padrão de `PersonalCollaborationNotifier` |
| Pré-visualizar, aceitar, recusar e bloquear quem enviou | partilha | ações do destinatário; o bloqueio reutiliza `CollaborationRelationships::block` |
| Partilhar depende do plano da organização do material; receber, aceitar e copiar em todos os planos | partilha | `collaboration_initiate` na organização atual; `collaboration` para receber |
| **Revogar, recusar e bloquear a qualquer momento** | partilha | **requisito:** estas ações não dependem do plano nem ficam bloqueadas pelo modo só de leitura |
| O conteúdo de uma partilha pendente revogada é apagado na revogação; o de uma recusada, no fim da validade | partilha | `snapshot` anulado na revogação e na rotina de expiração |
| Revogar uma partilha aceite apaga o conteúdo enviado; as cópias ficam | partilha | `snapshot` anulado; as cópias são elementos de quem copiou |
| As cópias pertencem a quem as fez (ou à organização em que as fez) | partilha | a cópia é um elemento da organização de destino |
| Na saída de quem partilhou de uma instituição, as partilhas pendentes dos materiais dessa instituição terminam | partilha | revogação das pendentes na remoção do membro |
| Encerramento: durante o período de recuperação, as enviadas deixam de aparecer a quem se destinam e voltam se o encerramento for cancelado, exceto as que entretanto expiraram ou foram retiradas; terminado o período, as enviadas são revogadas e perdem o conteúdo, a mensagem, o endereço e o índice cego; nas recebidas e aceites sai o mesmo; as dirigidas à conta que esperam resposta (ou que recusou) não se tocam e seguem a validade e a rotina diária, para não revelar a quem enviou que o endereço tinha conta; as cópias de outros utilizadores ficam, com as regras da organização em que estão | partilha | `CrossAccountShares::fromActiveSenders` (`closure_requested_at`; `CancelPersonalAccountClosure` repõe-no a nulo); `CrossAccountShares::eraseFor`, chamado por `AnonymiseClosedAccount` |
| As partilhas não entram na exportação; as cópias entram | partilha | backup sem a tabela da partilha, como `material_shares` |
| Validade e eliminação das partilhas que terminaram sem aceitação | partilha | `lapis.personal_collaboration` (`invitation_days`, `purge_after_days`), lidos daí pelo texto; a rotina da partilha tem de aplicar os mesmos valores ou o texto passa a ler a configuração própria |
| O registo de uma partilha aceite (e de uma revogada depois de aceite, já sem o conteúdo) conserva-se enquanto existirem as contas envolvidas | partilha | **requisito:** o registo é eliminado ou anonimizado quando deixa de existir uma das contas envolvidas |
| Denúncia a partir da conta, com uma referência e nunca o conteúdo | partilha | `ReportCollaborationAbuse` com referência própria |
| Um único convite por partilha, com a finalidade de entregar a partilha, sem mensagem, título nem conteúdo comercial | convites | texto fixo do email de convite; nenhum reenvio para a mesma partilha |
| O endereço do convite é apagado quando o convite é aceite ou revogado e, nos restantes casos, no fim da validade | convites | o mesmo padrão do endereço da partilha |
| **Quem bloqueou o remetente não recebe convite** | convites | **requisito:** se o endereço pertencer a quem bloqueou o remetente, não segue aviso nem convite, e a resposta a quem envia é a mesma |
| **Limites e suspensão sem efeito visível** | convites | **requisito:** os limites de convites e a suspensão por recusas repetidas não mudam a resposta mostrada a quem envia |
| O convite indica o nome da conta (ou, quando esse nome contém um contacto, um endereço de sítio ou outros carateres além de letras, espaços, apóstrofos, hífenes e pontos de abreviatura, ou tem mais de 80 carateres, «Um utilizador do Lapispro»), o responsável, porque recebe, a origem do endereço, como recusar e, em parágrafo próprio, a oposição e o contacto de privacidade, com ligação à Política | convites | texto fixo do email de convite; `ContactDetails::plainName` |
| Não se cria conta; aceitar exige criar conta e confirmar o mesmo endereço | convites | visibilidade pelo índice cego do email verificado; sem verificação automática ao aceitar |
| Recusa pelo próprio email, sem conta | convites | rota pública de recusa por token |
| Pedido para não voltar a receber convites de partilha: fica só o índice cego, sem prazo automático | convites | tabela de opt-out com o índice cego; nenhuma rotina a elimina |
| Convite abusivo sem conta: pelo contacto de privacidade | convites | sem formulário de denúncia sem conta |

**Convites: onde está cumprido.** As linhas «convites» estão implementadas e testadas em
`MaterialShareInvitations`, `MaterialShareInvitationMail` e `MaterialShareInvitationController`
(`MaterialShareInvitationTest`; detalhe em [partilha-de-materiais-entre-contas.md](partilha-de-materiais-entre-contas.md)
§7). A Política diz, como o código faz, que o nome de quem partilha passa à indicação genérica «Um utilizador do
Lapispro» quando contém um contacto, um endereço de sítio ou outros carateres além de letras, espaços, apóstrofos,
hífenes e pontos de abreviatura, ou tem mais de 80 carateres. O pedido para não receber convites reconhece as
variantes do mesmo endereço (`+sufixo` e, no Gmail, os pontos) e pode também ser registado pelo contacto de
privacidade (`lapis:material-share-opt-out`); depois de recusar um convite, a ligação do email continua a permitir
esse pedido até ao fim da validade.

**Requer a validação jurídica que os outros textos destes documentos pedem.**

## Acesso do aluno à autoavaliação (0.285.0)

**Mecanismo.** `lapis.legal.self_assessment_access_effective_from`, com a data de publicação (`2026-12-17`) escrita na
própria configuração: não pede nada ao `.env` de produção (`LAPIS_LEGAL_SELF_ASSESSMENT_ACCESS_DATE` só serve para a
substituir). Sem data (ou com uma data futura ou inválida) os documentos são byte a byte os de antes
(`SelfAssessmentAccessLegalVersionTest`). A partir da data:

- os **Termos** deixam de dizer que não há sessão nem acesso para alunos e passam a ter esta data, que é a versão que
  uma conta nova regista — não há re-aceitação;
- a **Política** muda em «Dados dos alunos», «Dados técnicos», «Dados de menores» e «Cookies e armazenamento no
  navegador»;
- o **Acordo** acrescenta às categorias de dados o código de acesso e os dados técnicos da sessão do aluno;
- a **faixa** aparece uma vez (`privacy_notice_topic = self_assessment_access`, e o aviso próprio
  `privacy_notice_self_assessment_access`);
- a versão anunciada do segundo prestador de IA (`?versao=proxima`) inclui estas alterações.

**Sem anúncio prévio — decisão do responsável pelo produto.** Parte do que o texto corrige já acontecia com a ligação
assinada anterior. **Nenhuma base jurídica nova é afirmada.**

| Afirmação | Origem |
|---|---|
| Sessão de 45 minutos no máximo, só para essa autoavaliação | `SelfAssessmentGrant::LIFETIME_MINUTES`, verificada contra o acesso em cada pedido |
| Termina ao entregar, ao sair, ao abrir `/auto`, com outro código ou quando o acesso deixa de valer | `PublicSelfAssessmentController` |
| Registo de sessão com IP, navegador e último endereço | tabela `sessions` (`SESSION_DRIVER=database`) |
| Respostas na sessão por instantes quando a validação falha | `old input` do Laravel no redirecionamento |
| Tentativas falhadas, 10 minutos, chave derivada do IP | `SelfAssessmentCodeAttempts` |
| Código cifrado, com validade de 7 dias | `self_assessment_accesses`, `SelfAssessmentAccesses::LIFETIME_DAYS` |
| Código (valor cifrado e impressão digital) apagado um dia depois de expirar; a linha fica, sem código | `self-assessment-codes:prune` (diário, 03:20), `SelfAssessmentAccesses::EXPIRED_CODE_RETENTION_DAYS` |
| O histórico global do navegador pode guardar o endereço da página de entrada, código incluído (QR e ligação pessoal) | `docs/domain-model.md`, «Código no endereço»; limite que não se resolve do lado do servidor |
| Chaves de cifra do histórico no armazenamento de sessão | `Inertia::encryptHistory()` |

**Correção no mesmo texto (0.301.0).** O parágrafo do Acordo sobre o código de acesso passou a dizer que o código é apagado um dia depois de expirar e que o histórico do navegador pode guardar o endereço de entrada. Corrige-se no próprio texto da versão de `2026-12-17`, sem nova data, sem nova faixa e sem nova aceitação: descreve melhor o que já acontecia e não acrescenta tratamento.

As ligações assinadas geradas antes da 0.285.0 continuam a valer até expirarem (7 dias), mas passam a abrir a mesma autorização curta do código (45 minutos, nunca para além da validade da ligação), a que se aplica tudo o que está dito acima.

## Ensino superior: condições específicas, vigência geral e aceitações

**Textos legais.** Os parágrafos vivem em `App\Support\Legal\HigherEducationLegalTexts` e publicam-se em dois
momentos independentes:

1. **Condições específicas** (`/condicoes-ensino-superior`), com `LAPIS_LEGAL_HIGHER_EDUCATION_CONDITIONS_DATE`.
   Sem antecedência: aplicam-se só a quem as aceita, no ecrã de condições, com a caixa única. Os Termos, a
   Política, o Acordo, as suas datas e a faixa ficam como estavam. É o que abre a modalidade «dados reais».
2. **Documentos gerais**, com `LAPIS_LEGAL_HIGHER_EDUCATION_DATE` (anúncio 7 dias antes,
   `PrivacyVersion::ADVANCE_NOTICE_DAYS`, inalterada). Entram as secções do superior, a terminologia (TERM-1 a
   TERM-5), os deveres de quem usa e, havendo o segundo prestador de IA em vigor, a Google passa a «Prestadores
   anteriores».

**Prazo aplicável.** Nenhuma norma legal fixa prazo para acrescentar esta área. O art. 28.º, n.º 2, do RGPD só
respeita à alteração de subcontratantes (aqui não se acrescenta nenhum). Os Termos e o Acordo dizem
«procuraremos avisar (…) antes de a nova versão produzir efeitos»: para quem adere, a aceitação expressa de
documentos que pode ler antes satisfaz essa cláusula; para os restantes mantém-se o anúncio normal.

**Versão do anexo.** A aceitação regista a versão das condições; um teste prende o texto do anexo a essa versão
(mudar o texto obriga a subi-la). Os textos dizem «prevista até 31 de agosto de 2027 e que pode ser prolongada»;
uma nova data de termo escrita nos textos é um texto novo e obriga a nova versão.

**Auditoria das afirmações.** Cifra do nome e do número: `StudentIdentity` (casts `encrypted`). Justificações,
motivos e valores anteriores cifrados: `HigherEducationImprovement`, `HigherEducationScoreEvent`,
`HigherEducationCorrection`. Anular e repor sem apagar: `AnnulHigherEducationEnrollment`,
`SaveHigherEducationExamAttempt`. Acesso técnico da equipa: registado, previsto no Acordo e nos Termos. Corrigir: `CorrectHigherEducationStudent`, `UpdateHigherEducationUnit`.
Exportação sem a capacidade, com folha por UC: `HigherEducationPersonalExportSheetTest`. Encerramento:
`AnonymiseClosedAccount::eraseHigherEducationTexts`. IA excluída: grupo `school-class`,
`HelpAssistantController`, `ReportWritingAssistant`, `ReportPolicy`. Pontuações por questão: declaradas sempre
(as grelhas de correção publicam-se antes ou junto das condições específicas). Retirada da identificação e reaplicação após restauro são **procedimentos
assistidos** (privados), não funcionalidades: têm de existir no runbook. A eliminação total das classificações
não se promete. Os 15 dias de conclusão restrita não se anunciam (não existem).

**Condições no ecrã.** `config/higher_education_conditions.php` tem duas modalidades, `synthetic` e `real_data`
com UMA só caixa de aceitação; os deveres de quem usa explicam-se nos documentos, sem segunda
declaração. Cada aceitação (versão das condições, data de vigência dos Termos, do Acordo e da Política, e momento) fica em `higher_education_condition_acceptances` (só acrescenta) e no
registo de atividade. Mudar um dos três documentos volta a pedir a adesão — até à versão dos Termos com a Declaração de
Responsabilidade do Utilizador; a partir dela, a caixa só aceita as condições do superior e a adesão deixa de depender
das versões dos documentos gerais (ver «Aceitação transversal»). Sem aceitar a versão em vigor, as rotas de escrita de `/superior` redirecionam para o ecrã;
consulta e exportação continuam, e a faixa limita aos dados fictícios.

«Dados reais» exige, ao mesmo tempo: autorização da conta (`LAPIS_HIGHER_EDUCATION_REAL_DATA_ORGANIZATIONS`, ids
separados por vírgulas, ou a chave global `LAPIS_HIGHER_EDUCATION_REAL_DATA_ENABLED`), as condições específicas
publicadas, um acesso que não venha da ativação autónoma e autenticação em dois passos ativa. Quem já aceitou dados
reais e desativa a 2FA fica sem escrita até a reativar. A IA continua excluída do superior. O restauro de uma
cópia de segurança não passa por este portão (é recuperação de trabalho próprio), mas numa organização autorizada a
dados reais uma cópia com dados do superior exige 2FA ativa. Unir ou regularizar fichas de alunos repetidas passa
pelo portão quando algum deles tem inscrições no superior.

## Condições específicas das áreas experimentais (Educação Especial e Inclusão)

**Desligadas por omissão.** O texto vive em `config/experimental_area_conditions.php` (um bloco
por área: `version`, `items` para o ecrã do pedido, `intro` e `sections` para a página pública);
`App\Support\ExperimentalAreas\ExperimentalAreaConditions` lê-o. Mudar qualquer texto obriga a
mudar a `version`.

- **Página pública** `/condicoes-educacao-especial` (`legal.experimental-accompaniment`, componente
  `legal/Document`): só existe com `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION` em `request` ou
  `self_service` E com a área aberta (data de fim configurada e futura **e a versão da Política que
  descreve a área já em vigor**, `LAPIS_LEGAL_SPECIAL_EDUCATION_DATE` alcançada — ver a secção
  seguinte); com `off`, sem data, sem a data legal alcançada ou depois do fim dá 404 — não se
  convida a aderir a uma experimentação fechada, nem a condições que remetem para uma Política que
  ainda não descreve a área. **Exceção:** quem
  aceitou continua a ler, autenticado, o texto que aceitou (a cópia guardada com a última
  aceitação), sem botão de pedido, com «Aceite em <data>» em vez da data de vigência e uma
  introdução que diz porquê (pedidos fechados ou experimentação terminada). O texto aceite não
  muda. A data de vigência mostrada vem de
  `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_CONDITIONS_FROM`; sem ela a página não mostra nenhuma. O fim da
  experimentação vem de `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL`; sem ele, o texto não escreve
  nenhuma data (sai o parêntese «(até …)»). Nenhum prazo é escrito como número se não estiver em
  configuração; os únicos números do texto são os da decisão aprovada (aviso prévio de pelo menos
  30 dias).
- **Aceitação** no mesmo passo do pedido de acesso, com UMA caixa nunca pré-selecionada e a versão
  que a pessoa teve à vista (versão desatualizada recusada). Cada aceitação fica em
  `experimental_area_condition_acceptances` (só acrescenta; organização, pessoa, área, versão,
  último dia da experimentação mostrado, **cópia do texto tal como se mostrou e o seu sha256**,
  versões dos três documentos gerais como prova e momento) e no registo de atividade
  (`experimental_area.conditions_accepted`).
- A data de fim vem da configuração e não muda a `version`; por isso grava-se à parte, e o pedido
  é recusado se a data que a pessoa viu já não for a atual. Uma aceitação só vale para aprovar um
  pedido se for da mesma organização e se a versão, a data E o texto (pelo sha256) forem os atuais;
  se mudaram, o professor confirma no mesmo pedido. Um teste prende o hash do texto à `version`:
  mudar o texto sem mudar a versão parte a CI. Depois da primeira aceitação, nem o texto nem
  `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL` se alteram sem aviso de pelo menos 30 dias
  (`docs/backoffice.md`).
- **Diferente do Superior, de propósito:** a validade da aceitação depende só da versão das
  condições da área. Uma mudança dos Termos, do Acordo ou da Política não volta a pedir a adesão.
- O texto remete para a Política de Privacidade e o Acordo de Tratamento de Dados em vigor; não os
  altera. A revisão desses documentos para a área está na secção seguinte, atrás de data própria.
- **A área só abre com essa data alcançada** (`ExperimentalArea::legalTextInForce()`, dentro de
  `ExperimentalArea::isOpen()`): sem `LAPIS_LEGAL_SPECIAL_EDUCATION_DATE`, com uma data futura ou
  com uma data recusada, a área está fechada em todas as superfícies — site público, Centro de
  Ajuda, página das condições, ecrã e envio do pedido, Configurações › Plano, aprovação pela
  plataforma e `self_service` —, mesmo com o modo e a data de fim configurados. O ecrã do pedido
  mostra o estado `closed` («Os pedidos de acesso estão fechados»); quem tem história continua a
  vê-la (`ExperimentalAreaLegalDateTest`).

## Educação Especial e Inclusão (área `accompaniment`)

**Porquê.** A área já trata dados por concessão a organizações selecionadas, e três frases da versão anterior da
Política deixam de ser verdadeiras com ela ativa: «O Lapispro não foi concebido para tratar categorias especiais de
dados», «O modelo de dados do aluno não tem campos de saúde nem de necessidades educativas especiais» e «[as medidas]
Não afirmam nem inferem o estatuto formal do aluno». A caracterização pedagógica — que existe em **todas** as
organizações, e não só nas que têm a área — também já guarda necessidades e barreiras à aprendizagem. O Acordo não
nomeava estas categorias nem os titulares da área (art. 28.º, n.º 3, do RGPD). A versão corrige isso (exatidão e
transparência, arts. 5.º, n.º 1, alínea a), 12.º e 13.º) sem afirmar base jurídica nenhuma: o fundamento — incluindo a
condição do art. 9.º, n.º 2 — é do responsável pelo tratamento, e o texto diz isso mesmo.

**Mecanismo.** `lapis.legal.special_education_effective_from` (`LAPIS_LEGAL_SPECIAL_EDUCATION_DATE`), **vazia por
omissão**. Sem data, com uma data futura ou inválida, ou com uma data **anterior a
`PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE` (2026-12-31)**, os documentos são byte a byte os de antes
(`SpecialEducationLegalVersionTest`). Uma data anterior a essa só pode ser retroativa — mudaria o texto de versões já
publicadas sem mudar a sua data, sem faixa e sem nova aceitação no Ensino Superior —, e por isso é ignorada, com um
aviso no registo (`warning`, uma vez por pedido ou job). A partir da data:

- a **Política** ganha a secção «Educação Especial e Inclusão» (a seguir a «Dados de menores»), reescreve
  «Categorias especiais de dados» (nomeando a caracterização pedagógica de todas as organizações) e acrescenta uma
  frase a «Dados dos alunos» e a «Durante quanto tempo»;
- o **Acordo** acrescenta, em «Objeto, duração e natureza do tratamento», a natureza do tratamento na área, um
  parágrafo para **todas as organizações** (caracterização pedagógica e medidas da turma, que podem revelar categoria
  especial) e um parágrafo de titulares e categorias da área («quando disponível»), e uma frase em «As suas
  instruções» (sem IA), em «Confidencialidade» (o acesso técnico não inclui o conteúdo da área — nem leitura, nem alterações; ver a adenda abaixo) e em «Apoio ao responsável pelo
  tratamento» (informação para a avaliação de impacto);
- os **Termos não mudam** (nem a sua versão);
- a **faixa** aparece com o aviso próprio (`privacy_notice_topic = special_education`,
  `privacy_notice_special_education`), que nenhuma outra versão cala. No dia seguinte à data, o instante do aviso passa
  para o início desse dia (`PrivacyVersion::specialEducationNoticeAt`): quem fechou a faixa no próprio dia — por
  exemplo a de outro aviso, antes de a data estar aplicada no servidor — volta a vê-la uma vez. A versão dos documentos
  continua a ser a da data.

**Sem anúncio prévio**, pela razão da versão que identifica o fornecedor de IA: não introduz tratamento novo, corrige
a descrição de um que já existe. Adiar sete dias um texto verdadeiro para mostrar entretanto um que não o é seria o
contrário do que o aviso serve.

**Reaceitação do Ensino Superior.** A data muda `privacy_version` e `processing_version` em
`LegalDocuments::documentVersions()`, que `Conditions::currentAcceptance` compara: quem aceitou as condições do
Ensino Superior volta a ter de as aceitar (`HigherEducationConditionsTest::test_the_special_education_version_asks_for_the_acceptance_again`).
Por isso a data deve, sempre que possível, coincidir com outra mudança já prevista dos documentos. Condições
específicas próprias da experimentação da área, quando existirem, valem pela sua própria versão e não dependem desta
data.

### Ordem de integração e procedimento de publicação

1. **Dependência cumprida no código: a correção que recusa a sessão de suporte técnico também na caracterização
   pedagógica, na importação da caracterização e nas medidas da turma** (ramo `fix/caracterizacao-sessao-suporte`,
   PR #542) está fundida neste ramo, e esta versão integra-se depois dela ou com ela, no mesmo lote — nunca antes.
   A antiga lista `AWAITING_GUARD` de `SupportSessionWriteGuardArchitectureTest` foi esvaziada e retirada: o teste
   exige a guarda em todas as rotas de escrita da área, sem exceções à espera, e exige que a pesquisa continue a
   encontrar as doze rotas que estiveram na lista. **A data continua a não poder ser definida enquanto essa correção
   não estiver em produção**: a afirmação do acesso técnico sem alterações depende dela.
2. **Aviso às organizações afetadas** antes de definir a data, a cargo do responsável pelo produto: as que usam a área
   e as que aderiram às condições do Ensino Superior (vão ter de as aceitar de novo).
3. **A data define-se antes de chegar**, para um dia futuro, e a configuração aplica-se **fora do horário letivo** e
   fora da janela das cópias de segurança. O código recusa uma data anterior a 2026-12-31, mas não consegue ver uma
   data posterior a essa que já tenha passado no momento em que é definida — essa verificação é humana: antes de
   definir, confirmar que a data é posterior a `privacy_version` e a `processing_version` em vigor
   (`LegalDocuments::documentVersions()`).
4. O mecanismo não muda com este procedimento: é a mesma data, lida da configuração.
5. **Ativação da experimentação depois da data legal.** `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION=request`
   pode ser configurada antes, mas a área só abre ao público e aos pedidos quando a data legal chegar
   (`ExperimentalArea::legalTextInForce()`). Até lá o site não a anuncia, as condições dão 404 e o ecrã do pedido diz
   que os pedidos estão fechados. A verificação da ativação (`docs/backoffice.md`, ponto 8, «Ordem de ativação»)
   faz-se por isso depois da data.

**Prova de que nada muda sem a data.** Além do teste (hash dos documentos com e sem datas que não publicam, incluindo
datas retroativas), o hash SHA-256 dos documentos completos — Termos, Política, Acordo, lista de subcontratantes, as
pré-visualizações e as versões —, com a configuração do teste e sem a data, foi calculado sobre a `main` e sobre este
ramo, e é igual (ver a PR). A secção «Categorias especiais de dados» sem a data é afirmada palavra por palavra no
teste.

| Afirmação | Origem no código |
|---|---|
| A área só existe onde foi ativada | `routes/web.php`, grupo `module:accompaniment`; concessão por `organization_module_overrides` |
| O que a área regista (acompanhamento, objetivos e áreas, apoios e diário com presença e apreciação, perfil, caderneta, sínteses, medidas ancoradas, adaptação curricular) | `Accompaniment`, `StudentGoal` (+ `GoalArea`), `StudentGoalObservation`, `StudentGoalReview`, `TimetableActivitySession`, `TimetableActivitySessionParticipant` (+ `SessionPresence`), `SessionAppraisal`, `StudentPedagogicalProfile`, `StudentExternalActivity`, `StudentNotebookEntry`, `Report` tipo `accompaniment_synthesis`, `Intervention` com `accompaniment_id` e campos `curricular_*` |
| Caracterização pedagógica, em todas as organizações, com potencialidades, interesses, necessidades, barreiras e participação | `EnrollmentCharacterisation` (`summary`, `strengths`, `interests`, `needs`, `barriers`, `participation`); rotas `classes.characterisation.*` fora de `module:accompaniment` |
| Medidas seletivas e adicionais registadas na turma, em todas as organizações | `Intervention` (`support_measure_code`, `SupportMeasureLevel`), rotas `interventions.*` (`module:interventions`) |
| Campos estruturados sem diagnóstico, relatório clínico nem saúde; sem anexos sobre o aluno | esquema das tabelas da área (nenhuma coluna clínica nem de ficheiro); `docs/educacao-especial-arquitetura.md` §6 «Minimização» |
| Minimização: registar o funcionamento, as necessidades e as estratégias, não diagnósticos | regra de utilização (não há verificação técnica); a mesma regra nas condições de adesão |
| Pseudónimo, iniciais ou nome; o nome nunca é obrigatório | `CreateAccompaniment`, `UpdateStudentIdentification` (D4) |
| Só profissionais com relação em vigor; o acesso cai no pedido seguinte | `StudentAccess` (sem cache; `Accompaniment::scopeCurrent`) |
| Quem escreveu continua a ler as suas sessões do diário e os seus registos da caderneta depois de o acompanhamento terminar — enquanto pertencer à organização: numa instituição, a saída tira-lhe a pertença e, com ela, o acesso; a história fica na instituição. Numa conta pessoal, o encerramento elimina os textos; numa instituição ficam na história da instituição. Cada registo da caderneta deixa também de se ler quando o próprio o elimina | `StudentReadingTable` (`SUPPORT_OWN_SESSIONS`, `STUDENT_NOTEBOOK_OWN`); `TimetableActivitySessionPolicy` e `StudentNotebookReader::mayOpen` (autoria, sem relação em vigor); o inquilino exige a pertença (`LeaveOrganization` retira-a; ADR-0002); `AnonymiseClosedAccount` (`eraseSupportTexts` e a caderneta só na conta pessoal) |
| Pertencer ou administrar a organização não dá acesso ao conteúdo; quem atribui vê a lista | `StudentAccess` (docblock «O que NÃO é uma relação»), `AccompanimentPolicy`, `AccompanimentTermsTest` |
| Quem acompanha não lê classificações, registos nem caracterização da turma, salvo o perfil e a caderneta partilhada com os professores do aluno | `StudentReadingTable` (`CLASSIFICATIONS`, `RECORDS`, `CHARACTERISATION`: `accompanying => false`; `PEDAGOGICAL_PROFILE`, `STUDENT_NOTEBOOK_STUDENT_TEACHERS`: `accompanying => true`) |
| A turma sabe quem acompanha e com que responsabilidade, vê os apoios planeados, as medidas aplicáveis, as adaptações e o que for partilhado item a item; o perfil pedagógico é comum; não vê o diário nem as observações e os próximos passos não marcados para partilha; privado nunca | `StudentReadingTable` (`OTHER_ASSIGNMENTS`, `SUPPORTS_PLANNED`, `ANCHORED_MEASURES`, `CURRICULAR_ADAPTATION`, `GOALS_SHARED`, `SHARED_NOTES`, `SUPPORT_SHARED_NOTES`, `PEDAGOGICAL_PROFILE`, `SUPPORT_UNSHARED_AND_OTHERS`, `DIARY_APPRAISAL`, `STUDENT_NOTEBOOK_*`) |
| Numa instituição, a história fica com a autoria e o novo profissional lê o permitido, nunca o privado | `docs/data-lifecycle.md` «Acompanhamentos» (D8), `StudentAccess::mayReadAccompanimentHistory`, `CONTINUITY_NEVER_TRANSFERRED` |
| Textos livres cifrados em repouso | casts `encrypted` de `Accompaniment` (`purpose`, `shared_note`), `StudentGoal`, `StudentGoalObservation`, `StudentGoalReview`, `TimetableActivitySession` (`next_steps`; `summary` com participantes por `ProtectedSessionSummary`), `TimetableActivitySessionParticipant` (`observation`), `StudentPedagogicalProfile`, `StudentExternalActivity`, `StudentNotebookEntry`, `Intervention`, `InterventionReview`, `AssessmentAdaptationException`, `EnrollmentCharacterisation`, `CharacterisationRevision`; `Report`/`ReportSection` por `ProtectedReportContent` |
| Não cifrados: designação e local dos apoios, etiquetas do diário, dados estruturados | `TimetableActivity` (título e local sem cast de cifra), `DiaryTag` (`label`, `default_sentence`), códigos e níveis de medida, `GoalArea`, datas, `SessionPresence`, `SessionAppraisal`; também `EnrollmentCharacterisationSourceMeasure` (`raw_token`, `unresolved_annotations`), que é texto importado e não escrito pelo professor |
| Nenhuma funcionalidade de IA recebe dados da área; das medidas seletivas e adicionais nem a existência | `AccompanimentAiExclusionTest`, `AiSensitiveInformationArchitectureTest` (inclui `Characteris*` e `App\Services\Characterisation`), `MeasureDisclosure` (seletivas, adicionais e adaptações à avaliação: `null`) |
| O Acordo: nenhum dado da área transmitido a um subcontratante de IA | as mesmas três origens |
| Sessão de suporte técnico: vê, não altera — também na caracterização pedagógica, na sua importação e nas medidas da turma, desde a correção `fix/caracterizacao-sessao-suporte` (PR #542; dependência cumprida no código, a publicar antes da data) | `RefusesDuringImpersonation` nos controladores (acompanhamentos, objetivos, apoios e diário via `TimetableActivityController`/`ActivitySessionController`, medidas, perfil, caderneta, sínteses, continuidade, etiquetas, recursos, identificação, caracterização e sua importação, medidas da turma); `SupportSessionWriteGuardArchitectureTest` (todas as rotas de escrita de `accompaniment.*`, da caracterização e de `module:interventions`, e a inscrição numa turma de um aluno que já existe, a partir da ficha do aluno acompanhado — `classes.existing-students.store`; sem exceções à espera); `AccompanimentWritesDuringSupportSessionTest`, `CharacterisationWritesDuringSupportSessionTest`, `ClassMeasureWritesDuringSupportSessionTest`, `SupportSessionWriteRouteMatrixTest` |
| Um acompanhamento não se apaga: termina | `docs/data-lifecycle.md` «Acompanhamentos» (chaves `restrict`, `ended_at`/`ended_by`) |
| Exportação: os acompanhamentos de que o profissional é titular, com as medidas ancoradas e todas as suas revisões; do resto da área, só o que ele registou | `GenerateDataExport` (acompanhamentos do exportador com `measures.reviews`; objetivos, etiquetas, sínteses, perfil e caderneta pelos respetivos `*BackupRows`); `docs/backup-schema.md` (v33–v41, v43, v50) |
| Encerramento de conta pessoal: textos e identificação dos alunos sem turma eliminados | `AnonymiseClosedAccount` (`accompaniment_texts`, `goal_texts`, `support_texts`, `pedagogical_profiles`, `student_notebook_entries`, `accompaniment_synthesis_texts`, `enrollment_characterisation_texts`, `student_identities`) |
| Saída de um membro de uma instituição termina os acompanhamentos; a história fica | `LeaveOrganization`, `CloseMemberSupports`; `docs/data-lifecycle.md` |
| «Durante quanto tempo»: sem prazo próprio; os acompanhamentos terminam e ficam | ausência de rotina de eliminação para a área; `docs/data-lifecycle.md` |
| Papéis: professor ou escola responsável, Horizonlevel subcontratante; fundamento do art. 9.º, n.º 2, do responsável | os mesmos documentos («Quem é quem» do Acordo, «Dados de menores» da Política); nenhuma base afirmada |
| Direitos dos titulares perante o responsável, com a assistência do Lapispro | Acordo, «Apoio ao responsável pelo tratamento» |
| Assistência à avaliação de impacto | compromisso do Acordo; não é um mecanismo da aplicação |
| A data só vale se não for retroativa | `PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE`, `PrivacyVersion::specialEducationAt` |

**O que o texto deliberadamente não afirma.** Uma base do art. 9.º, n.º 2 (é do responsável); que a área é
«experimental» ou «por concessão» (é estado comercial, não informação sobre o tratamento); prazos de conservação
próprios (não há rotina que os aplique).

## Avisos de fim do período experimental Pro

O período experimental Pro tem quatro avisos: 7, 3 e 1 dia antes do fim e no
próprio fim. Todos aparecem na aplicação (faixa no topo, cartão no Painel,
Configurações › Plano); dois vão também por email — 7 dias antes e no fim.
Código: `App\Support\Trial\TrialNotices`, `TrialReminderMessages`,
`App\Mail\TrialReminderMail`; comando `trial:send-reminders`.

**Os emails são de serviço.** Dizem a data do fim, que a conta regressa ao
plano Base e que os registos se mantêm, com uma ligação para o Plano a partir
de `config('app.url')`. Não levam preços, a condição Membro Fundador nem
convites a aderir; isso fica na aplicação, sempre a partir da configuração
comercial em vigor. `TrialReminderMail` recebe apenas a etapa e a data, e o
teste `TrialRemindersTest::the_email_carries_only_service_information_and_a_link_built_from_the_app_url`
falha se o email passar a conter «€», «Fundador», «Aderir», «Voltar ao Pro»,
«apenas» ou «desconto». Sem dados de alunos e sem nome; só a contas com o email
confirmado. A Política passa a nomear estes avisos de serviço na próxima revisão
dos textos legais.

## Aceitação transversal e Declaração de Responsabilidade do Utilizador

Vale para todo o Lapispro — planos, experimentações, concessões, áreas e funcionalidades, incluindo as futuras.

**O modelo.** Uma só caixa obrigatória no registo, desmarcada, imediatamente antes de «Criar conta», com a frase
(`TransversalAcceptance::LABEL`): «Li e aceito os Termos de Utilização, o Acordo de Tratamento de Dados, quando
aplicável, e a Declaração de Responsabilidade do Utilizador. Tomei conhecimento da Política de Privacidade.» Os quatro
elementos são ligações (Termos, Acordo, a secção da Declaração em `/termos#declaracao-de-responsabilidade`, Política)
que abrem num separador novo. Não é preciso abrir nenhum documento; não há temporizadores, percorrer até ao fim,
confirmações individuais nem janelas obrigatórias; a declaração não aparece por extenso no formulário. Não se guarda
rascunho no navegador: as ligações abrem num separador novo (e o leitor de ecrã anuncia-o), e o formulário fica como
estava. As páginas legais têm «Imprimir ou guardar em PDF».

**A declaração é uma secção dos Termos**, com âncora permanente (`LegalDocuments::DECLARATION_ANCHOR`), logo a seguir a
«Proteção de dados: quem responde pelo quê» — não um documento contratual à parte. O texto vive em
`LegalDocuments::responsibilityDeclarationParagraphs` e está preso à sua versão por um teste. Cobre: quem trabalha por
conta própria e quem trabalha numa instituição; os poderes de representação só para quem aceita o Acordo em nome de
uma entidade (a quem não os tem não se pedem); os deveres de minimização e confidencialidade; as responsabilidades da
HORIZONLEVEL, que a declaração não exclui; e o caráter transversal (não volta a ser pedida em cada ação ou área).

Na versão geral do Ensino Superior, os deveres de quem usa (`userDutiesParagraphs`) repetiam parte da declaração; nos
Termos com a declaração ficam só os que ela não diz (campos de texto, informar os titulares, credenciais, confirmar
resultados) e o que cabe à HORIZONLEVEL. O documento das condições específicas do superior não muda.

**Mecanismo.** `lapis.legal.terms_responsibility_effective_from` (`LAPIS_LEGAL_TERMS_RESPONSIBILITY_DATE`), **vazia
por defeito**. Sem data, com uma data futura fora do anúncio, inválida ou anterior a
`PrivacyVersion::TERMS_RESPONSIBILITY_FIRST_DATE` (2027-01-01, recusada com aviso no registo) tudo fica byte a byte
como estava — documentos, versões, registo, props (`TermsResponsibilityLegalVersionTest`, `TransversalAcceptanceTest`).

- **Anúncio de 7 dias** (`PrivacyVersion::ADVANCE_NOTICE_DAYS`): a faixa diz a data (`privacy_notice_terms_responsibility`,
  aviso próprio que nenhuma outra versão cala) e liga a `/termos?versao=proxima#declaracao-de-responsabilidade`; os Termos
  e a Política em vigor dizem que vem uma versão nova. O Acordo não muda nem a anuncia.
- **Na data**: os Termos passam a ter a declaração e a data (é a versão que se regista); a Política muda uma frase
  («Dados do professor»: o registo das aceitações) e passa a ter a data; o Acordo e a lista de subcontratantes não mudam
  de texto (a data da lista segue a da Política, como sempre).
- **Registos novos**: a caixa única aplica-se desde a data (`CreateNewUser`, `TransversalAcceptance::rules`).
- **Quem já tinha conta**: na primeira navegação depois da data, o ecrã «Atualizámos as condições de utilização do
  LÁPISPRO» (`auth/ConditionsUpdate`), com a mesma caixa e «Aceitar e continuar». Uma vez: depois de aceite, nenhum
  pedido se repete, nem com versões posteriores dos Termos que não mudem a declaração (a reconfirmação depende da
  versão da declaração, `declaration_version`, e não da dos Termos). Nada se atribui retroativamente: uma conta antiga
  fica com «aceitação pendente» até aceitar; `users.terms_version` continua a dizer o que se aceitou no registo.
- **Quem não aceita** («Continuar só para consultar», uma vez por sessão): navega e lê tudo (incluindo mudar de ano
  letivo e procurar alunos), exporta os seus dados (incluindo a exportação INOVAR e a partilha de configuração; não a
  exportação INOVAR das pautas, cuja confirmação consolida o momento de avaliação), gere a segurança da
  conta, retifica o perfil e opõe-se às métricas, pede ajuda ao suporte, recusa partilhas e convites (aceitá-los não),
  retira acessos (membros e convites da equipa, substituições, cartões de autoavaliação, relações e convites de
  colaboração, partilhas, terminar um acompanhamento, sair de uma organização), **apaga** (todos os DELETE: registos,
  alunos, fotografias, medidas, importações, partilhas, a conta), usa as **saídas de privacidade** (deixar de ser
  encontrável pelo nome, deixar de receber avisos por email ou convites, dispensar avisos, denunciar, recusar, anular ou
  desistir de pedidos de colaboração), pede ou cancela o encerramento da conta e termina sessão. Só criar e alterar
  informação fica suspenso até aceitar (`RequireCurrentLegalAcceptance`, lista do que é permitido;
  `LegalAcceptanceRouteMatrixTest` percorre as rotas). Cada gravação recusada mostra o aviso (com um identificador fixo, substitui o anterior em vez de se empilhar); a
  faixa de pendente substitui, enquanto durar, os avisos de versões. Nada é apagado, e a subscrição, os códigos, as concessões
  e os acessos mantêm-se. A exportação das pautas para o INOVAR fica suspensa (confirma a pauta), e os DELETE que
  repõem (turma ou grupo arquivados, a ajuda inicial) também. As páginas públicas nunca são interrompidas.
- **Sem email generalizado**: o anúncio é a faixa, e a aceitação é o ecrã. Na data, a faixa deixa de falar desta versão
  (`termsResponsibilityAnnouncementAt`), e aceitar **não** carimba `privacy_notice_dismissed_at`: outras versões
  anunciadas continuam por ler.
- **Uma página já aberta** quando a data chega: a gravação recusada volta à página com 303 (também em PUT e DELETE) e
  o aviso, e a sessão passa a «só consulta», para o regresso não levar ao ecrã e o que se escreveu não se perder. Só as
  navegações são encaminhadas (não imagens, ficheiros nem pedidos JSON).
- **Convites para uma instituição** esperam pela aceitação: o link (ou o regresso depois de entrar) leva ao ecrã e,
  aceite, volta ao convite.

**Prova** (`legal_acceptances` + `legal_acceptance_texts`, só se acrescentam; `RecordLegalAcceptance`): pessoa,
organização em vista, o seu tipo e a qualidade da pessoa nela (titular ou membro — contexto, não declaração de poderes),
contexto (`registration` ou `reconfirmation`), data e hora, versões dos Termos, do Acordo, da Política e da Declaração,
e o sha256 do texto apresentado (a frase da caixa, as versões, a identidade do responsável, os três documentos tal como
as ligações os abrem e a lista de subcontratantes para que o Acordo remete), guardado uma vez por texto, com a string
JSON exata. Uma aceitação por pessoa e por versão da declaração (índice único). O texto da declaração está preso à sua
versão por um teste (`the_declaration_text_is_tied_to_its_version`): mudá-lo é uma versão nova, com data nova e nova
aceitação de todos — a data é a versão, e mudá-la no ambiente volta a pedir a aceitação a toda a gente. **Atenção:** uma
data futura desliga tudo até chegar (saem a secção, a caixa e as versões derivadas das áreas, e as adesões feitas nas
derivadas deixam de contar até lá); nunca se recua nem se adia a data depois de estar em vigor.

**Alterações futuras que exijam aceitação.** `lapis.legal.terms_acceptance_required_from` e
`processing_acceptance_required_from` (`LAPIS_LEGAL_TERMS_ACCEPTANCE_REQUIRED_FROM`,
`LAPIS_LEGAL_PROCESSING_ACCEPTANCE_REQUIRED_FROM`), vazias por defeito: quem aceitou uma versão dos Termos ou do Acordo
anterior à data volta a aceitar, uma vez, na mesma caixa e no mesmo ecrã. Só valem quando a versão em vigor do
documento já é igual ou posterior. É este o mecanismo que cumpre a promessa dos Termos («pedimos a aceitação uma única
vez») e que torna dispensável a readesão do Superior às versões dos documentos gerais. Sem IP nem navegador. O formulário leva o
hash do que apresentou; o servidor recalcula-o ao submeter e recusa se os documentos mudaram, e o formulário volta com
a versão nova. As versões registadas são as do servidor, nunca as do pedido. **Não se duplica no registo de atividade**:
uma linha aí, com a pessoa como causadora, impediria apagar uma conta que só aceitou as condições (`audit_events` é
RESTRICT). Apagar uma conta (só possível sem dados) leva as suas aceitações (`cascadeOnDelete`); encerrá-la anonimiza
a pessoa e a prova fica ligada à conta anonimizada, sem dados pessoais. O texto apresentado não é de ninguém e fica.

**Consulta.** Configurações › Perfil › «Condições aceites» (`settings/condicoes-aceites`): o histórico, as versões e o
texto exato de cada documento aceite, com «Imprimir ou guardar em PDF». No backoffice, na página da conta, só com a
autorização **própria** `can_view_legal_acceptances` (`php artisan lapis:legal-acceptances-access <email>`; ser
administrador não chega; revogar o estatuto de administrador revoga-a) e nunca numa sessão de suporte. Numa sessão de
suporte, aceitar, adiar e consultar o histórico são recusados (`EnforceSupportSessionAccountBoundaries`) e o ecrã diz
que só o titular aceita; a conta não aceita alterações até lá.

**Redundâncias eliminadas** (a partir da data):

| Onde | Antes | Depois |
|---|---|---|
| Registo | Frase «Ao criar conta aceita…», sem caixa | Caixa única com as quatro ligações; a frase antiga sai |
| Condições do Ensino Superior (ecrã) | A caixa voltava a aceitar os Termos, o Acordo e a Política | Aceita só as condições do superior (versão derivada, `config/legal_acceptance.php`); as aceitações anteriores valem |
| Condições do Ensino Superior (validade) | Qualquer mudança dos Termos, do Acordo ou da Política voltava a pedir a adesão | A versão da declaração não volta a pedir (`LegalDocuments::acceptableDocumentVersions`); uma aceitação da versão derivada, que já não aceita os documentos gerais, não depende das versões deles — uma alteração futura dos documentos gerais que exija aceitação pede-se na caixa única |
| Condições da Educação Especial (`educacao-especial-experimental-3`) | Declaração de responsabilidade própria, na caixa e no texto | Remissão para a declaração dos Termos (versão derivada); as aceitações da v3 valem (`ExperimentalAreaConditions::isCurrent`) |
| Termos (deveres do superior) | Dois deveres e «não equivale ao consentimento» repetiam a declaração | Ficam na declaração; os deveres dizem só o resto |

Mantêm-se, por serem condições efetivamente distintas: as condições do Ensino Superior e da Educação Especial
(experimentais, gratuitidade e datas, dados reais, 2FA, salvaguardas, medidas técnicas do R14), o consentimento do
reporte de problema (`IssueConsent`, para a equipa ver dados de diagnóstico) e as confirmações de operações pedagógicas
(retificar uma classificação publicada, uma exceção, substituir aulas), que não são declarações sobre a pessoa.

**Versão derivada das condições das áreas.** Com a declaração em vigor, `ExperimentalAreaConditions::version()` e
`Conditions::version()` passam a `<versão de base>` + `legal_acceptance.version_suffix`: o mesmo texto, com a
declaração própria da área substituída pela remissão, e a frase da caixa sem a declaração nem os documentos gerais. Na
Educação Especial (`educacao-especial-experimental-3`), a declaração está no bloco `declaration` junto à caixa e na
secção com `id` `responsibility_declaration`: na derivada, o bloco passa a dizer a remissão (com o título «Declaração de
Responsabilidade do Utilizador») e a secção é trocada pela da remissão; o resumo não ganha um ponto novo. Numa área sem
declaração própria, a remissão entra como ponto do resumo e secção. A versão de base continua aceite: a diferença é
só a remissão para uma declaração que toda a gente aceita na caixa única antes de qualquer escrita (o middleware
garante a ordem). Mudar o texto da remissão obriga a mudar o sufixo (`the_remission_text_is_tied_to_its_version_suffix`).

**Ordem dos middlewares.** No grupo web, `EnforceSupportSessionReservedAreas` vem antes de `RequireCurrentLegalAcceptance`.

**Procedimentos de seguimento (ainda manuais).**

- *Sala de Aula* (desligada em produção): uma alteração recusada por condições por aceitar fica na fila e diz o motivo,
  mas a Sala de Aula não tem ligação para as aceitar. Acrescentá-la é pré-requisito para a ligar.

- *Nova aceitação por uma alteração futura dos Termos ou do Acordo* (`*_ACCEPTANCE_REQUIRED_FROM`): o aviso prévio
  que os Termos prometem não é gerado por estas chaves. Antes de as usar: (1) publicar a versão nova do documento com a
  sua data, com antecedência (por prática interna, pelo menos 7 dias) e a faixa própria dessa versão; (2) adaptar o texto do ecrã de
  reconfirmação (hoje fala só da declaração) para dizer o que mudou; (3) definir a chave com a data da versão, que só
  pede a aceitação quando essa versão entra em vigor.
- *Mudança futura do texto da declaração*: é uma versão nova. Mudar o texto, mudar a data
  (`LAPIS_LEGAL_TERMS_RESPONSIBILITY_DATE`) para a nova entrada em vigor e atualizar o hash de
  `the_declaration_text_is_tied_to_its_version`. Atenção: até à nova data, a declaração e a caixa desaparecem (a data é
  a versão); por isso, uma mudança do texto deve vir com um mecanismo de versões da declaração antes de ser feita —
  fica como seguimento.

**Data — procedimento.** A primeira data admissível é **2027-01-01** (`PrivacyVersion::TERMS_RESPONSIBILITY_FIRST_DATE`):
a partir dela, a versão dos Termos com a declaração pode entrar em vigor. O código recusa datas anteriores a 2027-01-01.
O anúncio na aplicação começa `ADVANCE_NOTICE_DAYS` (7, prática interna) antes da data ou, se a data for definida mais
perto, logo que é definida; o texto dos Termos com a declaração não fixa um número de dias («uma antecedência adequada
e razoável, respeitando os prazos legalmente aplicáveis»). A data aplica-se fora do horário letivo e fora da janela das
cópias.

## Textos da inteligência artificial (ativação por funcionalidade)

**O que mudou e porquê.** Desde a ativação por funcionalidade (`AiFeatureSwitches`, `AiExclusions`), o código faz menos
do que a secção «Inteligência artificial» da Política descrevia: a reescrita da descrição de ocorrências e a síntese de
acompanhamento estão fechadas no código (`AiUseCase::exclusion()`), e o que sai sobre domínios e estratégias é mais
restrito (`DomainLabels`, `MeasureDisclosure`). Esta versão acerta o texto com o código, sem descrever nenhum tratamento
novo. Data própria: `lapis.legal.ai_texts_effective_from` (`LAPIS_LEGAL_AI_TEXTS_DATE`), **vazia por defeito**; só vale
com as versões que identificam o fornecedor e que descrevem o ensino superior também em vigor (`PrivacyVersion::aiTextsAt`):
estes textos completam a segunda (a Google em prestadores anteriores, o mecanismo das transferências na Política).

| Documento | O que muda | De onde vem cada frase |
|---|---|---|
| Política, «Inteligência artificial» | As finalidades deixam de citar o percurso de um aluno e a descrição de uma ocorrência; a reescrita é «de uma secção de relatório já composta» | `AiUseCase::exclusion()` (`free_text_occurrence`, `awaiting_legal_validation`); `ReportSectionRewrite` é o único caso de reescrita aberto |
| idem | Parágrafo novo: cada funcionalidade é ativada separadamente; a IA não é usada com dados do ensino superior nem de turmas de apoio, nem na síntese de acompanhamento, nem para reescrever ocorrências | `AiFeatureSwitches` (tudo desligado por omissão); `AiExclusions::reasonFor` (`higher_education`, `special_education`, `use_case`) |
| idem, «A) No contexto…» | Domínios pelo nome só quando é uma designação curricular habitual, e «Domínio N» nos restantes; família genérica das estratégias já aplicadas; as medidas que revelam uma necessidade específica não são enviadas nem contadas. Saem «critérios», «contagens de registos por tipo» e «pela designação do catálogo», que só a síntese (fechada) enviava | `DomainLabels::STANDARD`; `InterventionStrategySuggester` (`MeasureDisclosure::onlyVocabulary`); `MeasureDisclosure` (itens retidos sem linha, contagem nem total); `ResultsAnalysisContext` (autoavaliação estruturada) |
| idem, parágrafo novo a seguir a «A) No contexto…» | Só na análise da estatística da turma: seguem apenas valores agregados, sem linha por aluno; com contagens de 1 ou 2, os números do grupo (distribuição e sucesso, evolução, sucesso de um domínio) não são enviados, e uma contagem isolada segue como «menos de 3» | `ClassAnalysisContext` (regras 1 a 3; mínimo de 5 alunos com resultado e por média, `SMALL_CELL = 3`), `ClassAnalyst::hasEnoughEvidence`. Não descreve as outras funcionalidades |
| idem, «Também não é incluído…» | Só a sugestão de estratégias, que recebe a família genérica | `InterventionStrategySuggester::context` |
| idem, «B) No texto…» e o parágrafo do aperfeiçoamento da redação | Sem o rascunho da ocorrência; a reescrita é só de uma secção de relatório. O aviso para não escrever nomes existe na pergunta ao assistente, no objetivo da estratégia e junto das secções de relatório que a IA pode reescrever; numa secção de relatório, os nomes que a aplicação conhece são substituídos antes do envio | `EvidenceDescriptionRewrite` fechado; `ReportSectionRewrite`, `RewriteGuard`; `HelpAssistantPanel.vue` (placeholder), `student-progress/Show.vue` (`AiTextPrivacyNotice`), `reports/Show.vue` (aviso `rewrite-privacy-notice`), `ReportWritingAssistant` (`PseudonymMap`, `FreeTextGuard::forRewrite`) |
| Acordo, «Objeto, duração e natureza» | As funcionalidades são ativadas uma a uma pelo operador, desligadas por omissão, e não tratam dados do ensino superior nem de turmas de apoio | `AiFeatureSwitches`; `AiExclusions` |
| Acordo, «Outros subcontratantes» | Quem se opuser a um prestador de IA pode pedir que as funcionalidades de IA fiquem desligadas na sua organização | Exceção de módulo por organização (`organization_module_overrides`, `enabled = false`) para todas as chaves da capacidade (`AiCapability::moduleKeys()`); `AiGateway::isEntitled` respeita-a também para as contas sem plano |
| Termos, «Dados pedagógicos e decisões» | As funcionalidades de IA estão sujeitas a limites de utilização e à disponibilidade do serviço; atingido um limite, a funcionalidade fica temporariamente indisponível e o resto continua a funcionar | `AiQuota`, `AiMonthlyAllowance`, orçamento global (`AiBudgetLedger`, falha fechada). Sem valores: nenhum montante é publicado |
| Lista de subcontratantes, Anthropic | A Anthropic não está certificada no Data Privacy Framework; a transferência assenta nas cláusulas contratuais-tipo, completadas pela nossa avaliação; a ligação passa a `trust.anthropic.com/subprocessors` | Registo oficial do DPF, DPA da Anthropic e página de subcontratantes (fontes em «O que se afirma sobre o segundo prestador»); a Política já o diz desde a versão geral do ensino superior |

**Como se publica.**
- Sem anúncio com antecedência, como a versão que identifica o fornecedor: não introduz um tratamento novo e descreve
  menos do que a anterior. A faixa aparece no dia da data (`privacy_notice_topic = ai_texts`,
  `privacy_notice_ai_texts`), uma vez.
- **Não pede nova aceitação.** A data muda as versões dos Termos, do Acordo e da Política (e a da lista, que segue a
  Política), mas nenhuma chave `*_acceptance_required_from` é definida: com a declaração em vigor, a aceitação
  transversal e a adesão às condições do Ensino Superior continuam válidas (`AiTextsLegalVersionTest`,
  `HigherEducationConditionsTest`).
- A primeira data admissível é **2027-01-05** (`PrivacyVersion::AI_TEXTS_FIRST_DATE`), o dia seguinte ao da versão geral
  do ensino superior, já anunciada: uma data anterior mudaria essa versão durante o anúncio ou juntaria textos que se
  contradizem (transferências «em curso», dois prestadores). É ignorada, com um aviso no registo.
- **Definir a data com antecedência** (pelo menos na véspera), e não no próprio dia: a faixa conta desde as 00:00 da
  data, e quem a fechar nesse dia antes de a data estar no servidor não a volta a ver.
- **Desligar a IA numa organização** (o que o Acordo passa a dizer): uma exceção de módulo por organização
  (`organization_module_overrides`, `enabled = false`, sem data de fim) em cada chave de IA — `help_assistant` (o
  assistente do Centro de Ajuda), `ai_pedagogical_analysis`, `ai_assessment`, `ai_followup`, `ai_strategies`,
  `ai_reports` e a chave histórica `ai_assistance` (`AiCapability::moduleKeys()`). `Entitlements` dá-lhes o estado
  `Locked` e `AiGateway::isEntitled` recusa o pedido (`not_entitled`), também às contas sem plano
  (`isSwitchedOffFor`). Não há ecrã nem comando que a escreva: faz-se pela nossa equipa, com o motivo no campo
  `reason`, e confirma-se no Backoffice › Comercial › organização (lista das exceções).
- Na véspera, confirmar no registo oficial do Data Privacy Framework que a Anthropic continua sem certificação (se a
  tiver obtido, a frase da lista muda antes da data).
- A partir da data, o hash dos textos em vigor que os guiões de publicação verificam muda: recalculá-lo com a data
  definida e passá-lo ao vigia.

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
   Com a versão da Educação Especial e Inclusão em vigor, a Política deixa de
   dizer que o modelo de dados não tem campos de necessidades educativas: diz
   que nenhum campo pede saúde ou diagnósticos, mas que a natureza do
   acompanhamento pode revelar necessidades específicas ou informação
   relacionada com deficiência ou saúde. A suficiência desta formulação, e a
   qualificação desses dados como categoria especial, ficam também por validar.
4. **Cookies** — a auditoria técnica não encontrou cookies não essenciais. A
   qualificação jurídica de cada elemento fica por confirmar, e o texto diz isso
   em vez de concluir.
5. **Transferências internacionais** — ver acima. Avaliação concluída a 27/12/2026 e confirmada a 28/12/2026
   (armazenamento nos EUA, inferência global, retenção de 30 dias); o texto entra com a versão geral do ensino superior.
6. **Limitação de responsabilidade** — formulação prudente, não validada.
7. **Direitos dos titulares** — a distinção entre a exportação do produto e o
   direito de portabilidade está feita; o conjunto exato aplicável por
   confirmar.
8. **Regulamento da IA** — nota interna acima; nenhuma classificação pública.
9. **Livro de Reclamações / RAL de consumo** — os Termos referem os meios de
   resolução alternativa «legalmente previstos» sem nomear entidade nem
   declarar adesão. Se existir obrigação de disponibilizar livro de reclamações
   eletrónico, é aqui que entra.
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

## Versões por data (`?versao=AAAA-MM-DD`)

Os Termos, a Política, o Acordo e a lista de subcontratantes leem-se em qualquer versão com data a partir de
`LegalVersions::FIRST_DATE` (2026-12-31): a que vigorava nesse dia, a em vigor e as que já têm data definida e ainda não
entraram em vigor — também as que não se anunciam com antecedência (partilha de materiais, Educação Especial), e também
antes do anúncio das que o têm. A página de cada documento tem uma linha «Versões:» com as datas (anterior, em vigor,
futura) quando há mais do que uma, e `?versao=AAAA-MM-DD` mostra essa versão: a futura diz «Versão que
entra em vigor em …», a anterior diz até quando vigorou e liga à atual, e «Ver também» abre os outros documentos na
versão desse dia. Uma data que não é de nenhuma versão mostra a em vigor. `?versao=proxima` (a ligação do anúncio, que
faz parte do documento em vigor e por isso não muda) mostra a mesma página que a data anunciada.

- **Uma versão reconstrói-se, não se guarda:** é o que o código atual, com a configuração atual, mostra no fim do dia em
  que vigorava (`PrivacyVersion::asOf`). No fim, e não no início, porque uma versão pode começar a meio do dia (o corte
  dos Membros Fundadores, `BILLING_FOUNDER_LEGACY_UNTIL`, tem hora). Se a reconstrução não der uma versão com a data
  pedida, a página mostra a em vigor.
- **O que o garante no código:** `LegalVersionsByDateTest` fixa o sha256 de cada versão publicada desde `FIRST_DATE`
  (Termos, Política, Acordo e subcontratantes), com as datas de produção, e o hash do conjunto em vigor pela expressão
  dos guiões de publicação — também as que uma data já definida cria e ainda não entraram em vigor (a da declaração, com
  a sua data). Uma edição que mude uma dessas versões faz falhar o teste. **Cada versão nova acrescenta-se ao teste**,
  com o seu hash, quando a sua data é definida.
- **O que nada garante — a configuração de produção:** mudar um prazo (`config/retention.php`), um contacto, os valores
  dos Membros Fundadores (`config/billing.php`) ou retirar uma data legal do `.env` muda ou faz desaparecer em silêncio
  uma versão passada. Por isso: estes valores não se mudam enquanto uma versão publicada os cite sem uma data nova, e
  uma data legal que já chegou não se retira.
- **As datas escritas à mão** (`terms_`, `privacy_` e `processing_effective_from`) são a base de cada documento e não
  dependem do relógio. Nada anterior a elas se reconstrói (`LegalVersions::floor`): se uma for subida, as versões
  anteriores deixam de se oferecer — em vez de aparecerem com um texto que não vigorou. Ver «Quando o texto mudar».
- **Não é prova do que alguém aceitou:** essa está nas aceitações (`legal_acceptance_texts`, com o hash do texto visto).
- **Os documentos em vigor não mudam:** a lista das versões viaja numa prop própria (`versions`), fora de `document`, e
  o hash dos textos em vigor (Termos, Política, Acordo, subcontratantes e identidade) e o da aceitação transversal são
  iguais aos de antes.

## Quando o texto mudar

**Um texto já em vigor não se revê no próprio sítio.** Cada alteração tem a sua data própria em `config/lapis.php`
(`LAPIS_LEGAL_*_DATE`), lida em `PrivacyVersion` e usada em `LegalDocuments` para escolher o texto: até à data, o texto
anterior palavra por palavra; a partir dela, o novo. É isso que mantém legíveis as versões anteriores
(«Versões por data») e que os guiões de publicação verificam pelo hash.

**Não subir `terms_effective_from`, `privacy_effective_from` nem `processing_effective_from`** para publicar uma
alteração. Essas datas são a base dos documentos, não dependem do relógio, e subi-las corta as versões anteriores
(`LegalVersions::floor`) e põe a data nova num texto que ninguém viu chegar. O teste
`the_written_dates_are_older_than_the_first_date_offered` falha se uma delas passar a ser posterior a
`LegalVersions::FIRST_DATE`.

**Mudar a data dos Termos muda a versão que é registada nas contas novas.** As contas já existentes continuam com a
versão que aceitaram; uma nova aceitação, quando for necessária, pede-se com `terms_acceptance_required_from` ou
`processing_acceptance_required_from` («Aceitação transversal»).

### Adenda — Educação Especial e Inclusão: suporte sem leitura e declaração de responsabilidade

- **Acesso técnico sem leitura da área.** Numa sessão de suporte técnico, as rotas da área
  (`accompaniment.*` e `timetable-activities.*`) e os pedidos de colaboração (`collaboration.*`)
  respondem 403 «Área reservada: em acesso técnico, o conteúdo desta área não é mostrado.» —
  leituras, exportações, impressões e descarregamentos incluídos (`EnforceSupportSessionReservedAreas`,
  antes da associação de modelos; `SupportSessionReservedAreaMatrixTest`). Nas outras páginas o
  conteúdo da área não se serve: Painel, Horário e Aulas da semana (sem os apoios), sessões das
  outras atividades (sem os apoios), ficha do aluno, página e mapa de medidas da turma (também em
  PDF), adaptações à avaliação, Alunos, calendário (`ReservedAreas::canRead`; prova em
  `SupportSessionReservedFragmentsTest`). Ainda não há autorização excecional. A Política
  («Acesso técnico», na secção da área) e o Acordo («Confidencialidade») dizem-no na versão da
  data da Educação Especial, que ainda não está em vigor; os textos em vigor não mudam.
- **Condições v3** (`educacao-especial-experimental-3`): a declaração de responsabilidade passa a fazer parte das
  condições (identificador estável `responsibility_declaration`: bloco próprio, com título, junto
  à caixa no ecrã da adesão, e secção na página pública), aceite na mesma caixa única
  («Li e aceito as condições específicas … e a declaração de responsabilidade.»). Funde o compromisso que antes vivia
  em «Os dados dos alunos» (usar os dados no âmbito das funções e das regras da escola), e inclui quem exerce por
  conta própria. Quando a declaração passar para os Termos, o item pode dar lugar a uma remissão; as aceitações da v3
  continuam a provar o texto que se aceitou (`accepted_text` e `text_hash`).
