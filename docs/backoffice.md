# Backoffice de plataforma (`/admin`)

Área do **operador do SaaS** (criativatek), fora do scope de tenant. Serve para gerir
todas as organizações/professores e configurar o email do sistema. Um professor normal
recebe **403** — o acesso exige a flag `is_platform_admin`.

> Toda a ação de operador que toca numa conta fica na **trilha de auditoria da org-alvo**
> (`audit_events`, via `CurrentOrganization::runFor`). Nada aqui é silencioso.
>
> Uma ação que **não** toca numa conta — configurar a IA da plataforma — vai para a
> mesma tabela com `organization_id` a NULL, via `AuditLog::recordPlatform()`. Não
> pertence a nenhum tenant e não aparece na trilha de nenhum.

## Tornar-se admin de plataforma

Não há UI para o primeiro admin (ovo-e-galinha) — faz-se por comando, no servidor:

```bash
php artisan lapis:make-admin pedro@exemplo.com      # concede
php artisan lapis:make-admin pedro@exemplo.com --revoke   # revoga
```

Em produção corre-se via plink (ver [deployment.md](deployment.md)):

```bash
plink -ssh -hostkey <SERVER_HOSTKEY> -batch \
  -pw '<pw-deploy>' <utilizador>@<SERVER_IP> \
  'cd <APP_DIR> && php artisan lapis:make-admin <email>'
```

`is_platform_admin` **nunca** é mass-assignable (não está em `#[Fillable]`) — só se muda
por este comando ou pelo botão «conceder admin» dentro do backoffice. A flag é uma coluna
booleana em `users`, não um papel/tabela de permissões (YAGNI: há um só tipo de operador).

Depois: login normal em `/login`, e o **dropdown da conta** (canto inferior da
sidebar, no nome do utilizador) passa a mostrar **«Administração da plataforma»**,
que abre `/admin` — a rota canónica `admin.accounts.index`.

## Como se lá chega

O link é desenhado a partir de **um único booleano partilhado**,
`auth.is_platform_admin` (`HandleInertiaRequests::share`). É a única coisa que o
cliente sabe sobre o backoffice: não vai no payload nenhuma lista de contas,
nenhuma contagem, nada que o payload de um professor comum não pudesse também
transportar.

- **Só o operador o vê.** `is_platform_admin` é uma propriedade da PESSOA, não da
  organização. Não é `organization.is_owner` e não é o módulo `institution_admin`:
  um administrador institucional continua a ver «Administração Institucional» na
  sidebar — que administra o *tenant* dele — e nunca vê esta entrada.
- **Esconder o link não é o controlo de acesso.** `EnsurePlatformAdmin` continua a
  ser a autoridade; um `true` forjado no cliente compra um link para um 403.
- **Não é preciso terminar sessão.** A flag é lida da BD a cada pedido, e o prop é
  partilhado em cada resposta Inertia — assim que o `lapis:make-admin` corre, a
  navegação seguinte já mostra a entrada.

Dentro do backoffice, o `AdminLayout` tem a sua própria navegação (Contas · Nova
conta · Comercial · Email (SMTP) · Inteligência Artificial) e **«Voltar ao
Lapispro»**, que devolve o operador ao `/dashboard` da aplicação normal.

## O que se faz lá

| Página | Ações |
|---|---|
| **Contas** (`/admin`) | Lista **todas** as organizações (cross-org), com dono, plano, estado da subscrição e verificação. Pesquisa por nome/email, paginada. |
| **Detalhe da conta** | Verificar email do dono · mudar plano (Base/Pro/Institucional) · suspender/reativar subscrição · conceder/revogar admin · **acesso técnico** (só quem tem `is_support_technician`). |
| **Nova conta** (`/admin/accounts/create`) | Provisiona professor+organização+plano de uma vez. Email já verificado (contas provisionadas saltam a verificação). Password opcional — em branco gera uma temporária. |
| **Comercial** (`/admin/commercial`) | Contas, subscrições, condição comercial e **receita real** — ver abaixo. |
| **Encerramentos** (`/admin/closures`) | Os encerramentos de conta **pendentes** porque um ficheiro não foi eliminado: causa técnica, tentativas, datas, «Tentar novamente agora» e «Confirmar resolução». A entrada da navegação mostra quantos pedem atenção — ver abaixo. |
| **Email (SMTP)** (`/admin/settings`) | Configura o email do sistema **e o endereço de contacto público** — ver abaixo. |
| **Utilização** (`/admin/usage`) | Visão geral da adoção e acompanhamento individual das contas. **Só** com a autorização `can_view_usage_insights` — ver abaixo. |
| **Inteligência Artificial** (`/admin/ai`) | Liga/desliga a IA, escolhe fornecedor e modelo, define timeout, teto de tokens de resposta, rate limits e quotas, guarda/substitui a credencial e testa a ligação — ver abaixo. |

**Mudar plano** cria uma **nova subscrição** com `starts_at` mais recente (a antiga fica no
histórico) e faz `flush()` aos entitlements. Duas subscrições no mesmo segundo desempatam
por `id` — a mais recente ganha.

## Comercial (`/admin/commercial`)

> **Plano ≠ condição comercial ≠ pagamento.** É a regra que esta área existe para tornar
> difícil de quebrar.

**Três coisas diferentes, em três sítios diferentes:**

| Conceito | Onde vive | O que responde |
|---|---|---|
| **Plano** | `organization_subscriptions.plan_id` | O que a conta **pode usar**. |
| **Condição comercial** | `organization_subscriptions.commercial_condition` | Em que **termos** lá chegou. |
| **Pagamento** | `subscription_payments` | Dinheiro que **entrou mesmo**. |

**«Membro Fundador» não é um plano.** É `plan = pro` + `commercial_condition = founder`, e
um Fundador tem direito exactamente aos mesmos módulos que um Pro standard.
`App\Support\Entitlements\Entitlements` **nunca lê** a coluna — marcar uma conta como
Fundadora não lhe dá nada.

**`trial` não é armazenado.** Deriva-se de `status = trial`, que
`ChangeOrganizationPlan::supersede()` já preserva para sempre — ver
`App\Support\Commercial\SubscriptionCondition::keyOf()`, que é a precedência canónica
(status Trial → coluna → NULL) e o único sítio onde ela está escrita.

**NULL é «Origem não registada», não «standard».** Nenhuma subscrição existente foi
preenchida retroactivamente: uma conta Pro pode ter chegado ali por concessão, por um
trial que converteu ou por uma condição de lançamento, e a base de dados nunca guardou a
evidência. O operador marca cada uma à mão. **A condição nunca é inferida pelo valor
pago.**

### Como se calcula a receita

```
receita = SUM(subscription_payments.amount_cents) WHERE status = 'paid'
          agrupada por paid_at (a data em que o dinheiro chegou)
```

`pending`, `failed`, `cancelled` e `refunded` **não contam** —
`App\Models\PaymentStatus::countsAsRevenue()` é a única autoridade, e é um `match` sem
braço `default`, para que acrescentar um estado sem decidir se é receita seja um erro de
compilação e não um total silenciosamente errado.

**Nunca** `nº de contas Pro × 44,90`. Sem pagamentos registados, o valor correcto é **0 €**
— e o painel diz porquê.

### Registar e corrigir pagamentos

Não há gateway. Um pagamento entra por **registo manual** de algo que já foi recebido
(transferência, MB WAY). Registar um pagamento **não mexe no plano**.

**Um pagamento registado é imutável onde interessa.** `App\Models\SubscriptionPayment`
recusa, no `booted()`, qualquer update que toque no valor, na moeda, na `paid_at`, na
organização, no período, na condição ou em quem o registou. Só o grupo do estado se move:

| Correcção | Estado | Quando |
|---|---|---|
| **Reembolso** | `refunded` | O dinheiro voltou ao cliente. Só a partir de `paid`. **Apenas total** — o esquema tem um valor só, e um reembolso parcial não seria representável com honestidade. |
| **Anulação** | `cancelled` | O registo estava errado (lançado duas vezes, conta errada, valor errado). |

Ambas exigem **motivo** e ficam com **autoria e data**. Corrigir um valor mal lançado é
anular com motivo e registar o certo — duas linhas e uma trilha, nunca uma linha que mudou
de sentido. Um pagamento já corrigido não pode ser corrigido outra vez.

É isto que torna «o preço histórico é preservado» uma propriedade do esquema e não uma
promessa num documento: quando o preço do Pro mudar, não existe caminho de código que
consiga levar o novo valor a um pagamento antigo.

### Vouchers

**Existe um motor de vouchers** (`vouchers` / `voucher_redemptions`), com três famílias
comerciais V1: **preço fixo**, **desconto percentual** e **gratuito até uma data**. Um
voucher move o preço e o termo do contrato — as quatro colunas de prova comercial — e
**nunca** módulos nem versões de plano; `Entitlements` não lê nenhuma destas tabelas.

- **Emissão e desativação** em `Admin > Comercial > Vouchers`. Um voucher emitido é
  imutável: errou-se, desativa-se e emite-se outro, com autoria no rasto.
- **Resgate** só pelo produto: os com preço no checkout (reserva com a janela da
  transferência, confirmada quando o dinheiro entra; caducada, é apagada com rasto e a
  capacidade volta), o `free_until` na página do plano (nasce confirmado). Uma
  organização resgata cada código **uma vez**; a capacidade conta-se das linhas vivas
  sob lock, sem contador desnormalizado.
- **Fundador e voucher não acumulam**: ganha o preço mais baixo, no empate ganha a
  oferta normal (o código fica por usar), e um contrato de voucher nunca toma um lugar.
- **O texto legado continua texto.** `subscription_payments.voucher_code` escrito à mão
  num pagamento manual não é validado nem convertido em resgate — é testemunho, e a
  ficha assinala-o como tal. Nenhum histórico foi inventado.

### Institucional

Sem adesão self-service e **sem preço automático**. Aparece como plano na listagem; não
gera receita nenhuma até alguém registar um pagamento real.

### Privacidade (§19)

A área comercial **não transporta um único dado pedagógico**. O entitlement em vigor vai
como **contagem**, não como lista de chaves, para que `students`/`classes`/`reports` não
apareçam sequer como nomes num payload comercial. Os únicos dados pessoais são o nome e o
email do titular — o mínimo para gerir uma subscrição.
`CommercialPrivacyAndExportTest` guarda isto.

### Exportação

CSV da listagem, **respeitando os filtros no ecrã**, só para superadmin, com BOM UTF-8
(senão o Excel abre «Condição» como mojibake) e sem uma única coluna pedagógica.

### Períodos experimentais Pro

Na listagem, a coluna **«Período experimental»** de cada conta que o teve: início e fim
(DD/MM/AAAA, no fuso da organização), os dias que faltam, os avisos já comunicados (etapa,
data, estado do email ou «Enviado em …» quando houve envio, se foi dispensado), o próximo
aviso previsto e o resultado («Em curso», «Aderiu ao Pro», «Pro por oferta (voucher)», «Pro
por concessão administrativa», «Pro sem pagamento registado», «Passou ao Institucional»,
«Regressou ao Base», «Conta suspensa», «Sem plano em vigor»); e, quando a conta não
recebe avisos, porquê (conta de teste, em encerramento, suspensa). O filtro **«Período
experimental»** mostra as contas cujo período em vigor termina nas próximas 24 horas, ou até
ao fim do 3.º / 7.º dia civil — a contagem em dias dos avisos, para «7 dias» apanhar quem está
na etapa dos 7 dias. Em **Contas**, um resumo (fim, dias, próximo aviso).

O bloco **«Períodos experimentais Pro»**: ativos agora, terminados, conversões para Pro,
taxa de conversão e regresso ao Base. O intervalo «Início desde/até» aplica-se aqui ao
**fim** do período experimental. Tudo sai das subscrições e do registo dos avisos
(`trial_reminders`) — nenhum rastreamento novo. **Aderiu ao Pro** (conversão) exige
**pagamento**: um pagamento recebido no dia civil (Lisboa) do início do período experimental ou
depois. Um Pro por voucher `free_until` é «Pro por oferta (voucher)» e
conta à parte, fora da taxa de conversão; uma concessão administrativa é «Pro por concessão
administrativa»; um Pro mudado à mão sem condição nem pagamento é «Pro sem pagamento
registado»; o Institucional é «Passou ao Institucional». A exportação CSV leva as mesmas
colunas do período experimental. É a mesma regra na linha de cada conta e no agregado
(`TrialNotices::outcomeOf`), e as contas de teste, demonstração e internas não contam nos
indicadores. Código:
`App\Support\Trial\TrialBackoffice`.

**Envio dos emails.** `trial:send-reminders` corre de hora a hora (aos 25 minutos) entre as
08:00 e as 21:00 de Lisboa. `php artisan trial:send-reminders --dry-run` conta, por etapa,
as contas que lá estão agora, sem registar nem enviar. Desligar sem publicar:
`LAPIS_TRIAL_REMINDERS_ENABLED=false` (tudo) ou `LAPIS_TRIAL_REMINDER_EMAILS_ENABLED=false`
(só os emails), e `php artisan config:cache`. Um email em «Email em envio» que não passa a
«enviado» é um processo que morreu a meio: **não se reenvia** (não se sabe se saiu); o aviso
continua na aplicação. Um envio que falha volta a tentar-se 1 h, 4 h e 12 h depois (dentro da
validade da etapa); esgotadas as quatro tentativas, fica **«Email falhou»** — nunca passa a «sem
email» —, e a passagem em que um envio falha termina como falhada (o `onFailure` do agendamento
regista-a). As passagens que só esperam pelo espaçamento terminam bem.

**Sem retroativos na ativação.** Nenhum email sai de uma etapa que começou antes do primeiro dia
em que o mecanismo correu: `LAPIS_TRIAL_REMINDERS_ACTIVE_SINCE` (AAAA-MM-DD) ou, sem valor, o dia
do primeiro registo em `trial_reminders`. O aviso na aplicação mostra sempre a etapa do momento
(incluindo «terminou», até 7 dias). Se o dia civil do fim mudar, a etapa recomeça para a nova
data (uma mudança de hora no mesmo dia não conta): o aviso
volta (mesmo que tenha sido dispensado) e o email da etapa pode sair de novo, com a data nova.

**Dia civil do fim.** A comparação que decide se a data do fim mudou usa o dia em Lisboa
(`TrialReminderRecorder::sameEndDay`), não o fuso da organização. Para uma conta nos Açores,
um fim entre as 00:00 e a 01:00 de Lisboa cai noutro dia local: uma mudança de hora nessa
faixa pode recomeçar (ou não) a etapa de forma diferente do calendário local, que conta no fuso
da organização. Não muda o que o aviso diz nem quando aparece.

**Limitação conhecida.** O aviso «terminou» (e o seu email, até 48 horas depois) aparece sempre
que o período experimental acabou e a conta está no Base — também quando acabou antes do tempo
porque um operador passou a conta ao Base, ou porque foi suspensa e reativada dentro de 7 dias.
O que diz («a sua conta regressou ao plano Base») é verdade nesses casos; o esquema não distingue
um fim antecipado de um fim natural.

**Reverter.** Desligar sem publicar com `LAPIS_TRIAL_REMINDERS_ENABLED=false` (e
`config:cache`), ou reverter o código, **mantendo a tabela** `trial_reminders`: a migração
recusa-se a apagá-la com registos (é a prova do que foi comunicado), e a tabela sem o código não
afeta nada.

## Acesso técnico / Impersonar (suporte)

No detalhe de uma conta, «Iniciar acesso técnico» faz o operador ver a app **como aquele
professor**, para dar apoio. Só aparece a quem tem `is_support_technician` — **não** é toda
a gente com `is_platform_admin`: é uma segunda capability, concedida por defeito a quem é
promovido a admin interno (`lapis:make-admin` / «Tornar admin da plataforma»), mas
revogável individualmente com `lapis:grant-support-access {email} --revoke` sem retirar o
resto do acesso administrativo. Exige uma categoria (assistência técnica, diagnóstico,
manutenção, segurança, incidente, verificação técnica, outro); referência de pedido e nota
são opcionais — nunca é exigido um pedido de suporte prévio.

Enquanto dura, um **banner âmbar** persistente («Acesso técnico ativo — a ver como X —
Terminar acesso») fica no topo; «Terminar acesso» devolve a sessão de operador. **Nunca
impersona outro admin.** Início e fim são **auditados** na org-alvo, correlacionados por um
`support_access_id` — é a ação mais sensível. Qualquer ação normal praticada durante o
acesso fica atribuída ao operador real no registo de atividade, nunca ao professor
(`AuditLog::record()` resolve o causer a partir de `impersonator_id` em sessão). Ver
[ADR-0014](adr/0014-technical-support-access.md).

## Email do sistema (SMTP)

Usado para verificação de conta, reset de password e convites. Sem SMTP real, os registos
ficam presos em `/email/verify`.

- Guardado na tabela `platform_settings` (linha única), password **cifrada** (cast
  `encrypted`), e **sobrepõe o `.env`** em runtime no boot (`AppServiceProvider`). O
  mailer do sistema é **sempre `smtp`** — não há campo «Mailer» (era um footgun).
- A password é **write-only**: a página mostra «•••• definida», e deixar em branco mantém
  a guardada.
- Botão **«Enviar email de teste»** com destinatário à escolha («Enviar teste para») —
  reporta sucesso/erro num toast com a mensagem exata do servidor SMTP.

### Endereço de contacto público

No mesmo ecrã, e **distinto do remetente do sistema**: `contact_email` é o endereço para
onde uma instituição escreve, e é o destino do botão **«Falar connosco»** do plano
Institucional na página pública.

- Enquanto estiver **vazio**, esse botão **não é apresentado** — o cartão fica com o preço
  e o texto complementar, e nada aponta para um endereço que ninguém lê. Nunca cai para o
  `mail_from_address` (esse é o no-reply do sistema).
- Validado como email no servidor: um erro de escrita não chega a produzir um `mailto:`
  partido para todos os visitantes.
- É o **primeiro passo antes de anunciar a página pública** — ver
  `HomeController` e `resources/js/components/landing/LandingPricing.vue`.

### Encriptação → porta

O formulário tem `Encriptação` (Nenhuma/TLS/SSL). O mapeamento para o Symfony Mailer:

| Encriptação | Porta típica | Scheme real |
|---|---|---|
| **SSL** (TLS implícito) | 465 | `smtps` |
| **TLS** (STARTTLS) | 587 | `smtp` (default, STARTTLS) |
| Nenhuma | 25/2525 | `smtp` |

Escolher `SSL` mas apontar a uma porta que só faz STARTTLS (ou vice-versa) → `Connection
refused`. O toast diz qual é o caso.

### Servidor de correio de produção

Sondado a partir do VPS (2026-07-27): `<SMTP_HOST>` (o MX do
domínio do remetente) só aceita **STARTTLS** na porta de submissão; as portas abertas estão no runbook operacional privado. Config correta:

- **Host:** `<SMTP_HOST>`
- **Porta:** a de submissão com STARTTLS (ver o runbook privado)
- **Encriptação:** **TLS**
- **Utilizador:** `<SMTP_ACCOUNT>` (palavra-passe no gestor de palavras-passe; valores concretos no runbook operacional privado)
- **Remetente:** `<SMTP_ACCOUNT>`

> O tráfego de saída do VPS para SSL implícito **não** está bloqueado — é mesmo o host
> `<SMTP_HOST>` que não corre SSL implícito. Por isso TLS (STARTTLS), não SSL.

## Inteligência Artificial (`/admin/ai`)

O motor que atende as funcionalidades assistidas por IA. Detalhe e porquês em
[ADR-0007](adr/0007-ai-core-one-gateway-one-policy.md); o que uma funcionalidade
nova consome está em [ai-core-contract.md](ai-core-contract.md).

**Estado inicial de uma instalação nova:** IA inativa, credencial por configurar.
Toda a aplicação funciona nesse estado — é o estado pretendido, não uma pendência.

**O que se configura:** interruptor geral · fornecedor (Gemini · compatível com
`/chat/completions` · simulado, fora de produção) · modelo · timeout · teto de
tokens de resposta · pedidos por minuto (utilizador e organização) · quotas por
capability (utilizador/dia, organização/mês).

**O que está guardado sobrepõe-se ao `.env`; o que não está cai para lá.** Mesmo
arranjo do SMTP acima. Todas as colunas são nullable e null significa «não decidido
aqui» — a exceção é o interruptor geral, em que `false` bate um `.env` configurado,
porque «desligar» tem de significar desligado.

### A credencial

- Cifrada na base de dados (cast `encrypted`), escrita por um único método, lida por
  um único método (o `AppServiceProvider`, ao arranque).
- **Nunca volta ao ecrã.** Não há rota que a devolva. O painel mostra
  «configurada», a data, e os **últimos 4 caracteres** quando a chave tem 20 ou
  mais. A ação chama-se **«Substituir credencial»**, não «Mostrar chave».
- Não aparece em logs, exceções, payloads Inertia nem linhas de auditoria.
- **Em produção prefira um gestor de segredos externo**, com `LAPIS_AI_KEY`
  injetada no deploy e este campo vazio. Uma coluna cifrada só é tão forte quanto a
  `APP_KEY` que a decifra, e a `APP_KEY` vive no mesmo ficheiro, na mesma máquina.

### «Testar ligação»

Faz um pedido **real** ao fornecedor com as definições em vigor. Custa tokens, fica
medido em `ai_usage_events` — sem organização, portanto sem consumir a quota de
escola nenhuma — e é o único ecrã do produto que diz **qual** foi a falha
(«a credencial foi rejeitada», «o fornecedor não respondeu a tempo»). Um professor
vê sempre a mensagem genérica; um operador a depurar uma chave precisa da
específica.

### Auditoria

Ao contrário do resto desta página, uma alteração à configuração de IA **não
pertence a nenhum tenant** — afeta todas as organizações. Vai para `audit_events`
com `organization_id` a NULL, via `AuditLog::recordPlatform()`, e é invisível na
trilha de qualquer organização.

Eventos: `ai.settings_updated` (com os campos alterados e os valores novos),
`ai.credential_created`, `ai.credential_replaced`, `ai.credential_removed`,
`ai.connection_tested`. **Nenhum deles guarda a credencial** — nem o valor, nem o
comprimento, nem um hash.

### Ainda não há credencial Gemini

E, mais importante, **nenhum plano concede as capabilities novas**
(`help_assistant`, `ai_pedagogical_analysis`): a composição comercial é uma decisão
por tomar. Configurar o motor aqui não faz aparecer nada a ninguém enquanto isso não
mudar — ver [ai-core-contract.md §10](ai-core-contract.md#10-decisões-pendentes).
Para um piloto, o caminho suportado é um override por organização.

## Verificar end-to-end

1. `lapis:make-admin <email>` → login → dropdown da conta → «Administração da
   plataforma» → `/admin` → «Voltar ao Lapispro» → `/dashboard`. Com um professor
   normal, a entrada não existe e `/admin` escrito à mão dá 403.
2. Configurar SMTP (TLS acima) → «Enviar email de teste» para um inbox real → toast verde + email chega.
3. Registar um professor em `/register` com email real → recebe o email de verificação.
4. `/admin/ai` → fornecedor «Simulado», modelo qualquer, IA ativa → «Testar ligação»
   → toast verde. Recarregar: a credencial continua a dizer só «configurada».

## Utilização e acompanhamento (`/admin/usage`)

Painel interno para perceber a adoção e encontrar quem possa beneficiar de
apoio. **Não avalia professores.** Definições, dados recolhidos, conservação e
ponderação em [usage-insights.md](usage-insights.md); desenho técnico em
[superpowers/specs/2026-10-11-usage-insights-design.md](superpowers/specs/2026-10-11-usage-insights-design.md).

- **Acesso à parte do resto do backoffice.** Ser admin da plataforma não chega:
  é preciso `users.can_view_usage_insights`, que **não** é concedida por omissão.
  Primeira vez: `php artisan lapis:grant-usage-insights <email>` (só aceita
  admins; `--revoke` retira). Depois, quem já a tem pode concedê-la ou revogá-la
  a outro admin na ficha da conta, com rasto em `audit_events` de plataforma.
  Revogar o admin revoga também esta autorização. Todas as rotas passam por
  `usage-insights` (`EnsureUsageInsightsAccess`).
- **Duas páginas:** Visão geral (ativos 7/30 dias, novas contas, primeiro registo
  útil, evolução semanal e mensal, utilização por funcionalidade, sinais,
  regresso por semana de adesão) · Acompanhamento (lista pesquisável e detalhe
  semanal/por funcionalidade de cada pessoa). Não há ranking.
- **Segmentos:** quatro, por classificação explícita da organização
  (`usage_classification`: por classificar, real, teste e demonstração, interna),
  independente da marca comercial `is_test_account`, que o painel não lê. «Utilização
  real» é o inicial e o valor de origem; o pessoal interno (`is_platform_admin`/`is_support_technician`)
  conta sempre como «Interno». Todas as organizações nascem «Utilização real» (desde 2026-11-03; «Por classificar» é um
  estado explícito) e nada é
  inferido: classifica-se na ficha da conta («Classificação para métricas de
  utilização») ou com `php artisan lapis:usage-classify` (`--list`; auditado como
  evento de plataforma, não na auditoria da organização).
- **Agregação a cada 15 minutos** (`usage:aggregate`); o painel diz a hora da
  última. **Conservação proposta:** eventos 35 dias (agregados ou não), agregados
  por pessoa 180 dias (`usage:prune`, de hora a hora).
- **Em produção a recolha está ligada desde 2026-10-16** (verificado a
  2026-12-03). Numa instalação nova nasce desligada até à decisão de ativação
  ([usage-insights-decisions.md](usage-insights-decisions.md)); o painel di-lo e
  não há sinais. Liga-se e desliga-se só com
  `php artisan lapis:usage-collection start|stop --operator=<email>` (auditado
  na plataforma; `status` só lê), com efeito imediato. O primeiro `start` é
  também o instante a partir do qual a Política de Privacidade descreve a
  recolha. Procedimento em
  [usage-insights.md](usage-insights.md#procedimento-operacional).
- **Controlo da recolha — autorização separada.** Ligar e desligar exige
  `can_control_usage_collection` (e o estatuto de administrador); ver o painel
  não chega. Primeira concessão no servidor:
  `php artisan lapis:grant-usage-insights <email> --collection-control`; depois,
  na ficha da conta («Controlo da recolha de métricas»), só quem já a tem a dá ou
  retira a outro administrador — nunca a si próprio. Tudo auditado
  (`admin.usage_collection_control_granted` / `…_revoked`); retirar o estatuto
  de administrador retira-a também.
- **Oposição:** nas definições da conta do próprio professor («Não registar a
  minha utilização»); por pedido escrito, `php artisan lapis:usage-opt-out
  <email>` (`--undo` volta a ligar a partir desse momento). Em ambos, o que
  existia é apagado de imediato e a pessoa sai de todos os números do painel.
- Nada aqui envia emails, notificações ou contactos.

## Encerramentos pendentes (`/admin/closures`)

Quando o encerramento de uma conta não pode ser concluído porque um ficheiro
(a fotografia de um aluno ou o ficheiro de uma pauta exportada) não sai, o
encerramento definitivo fica **pendente** e a conta continua bloqueada até a
falha se resolver ([account-closure.md](account-closure.md), «Encerramento
pendente»). Este ecrã é o alerta e o acompanhamento:

- **Sinalização.** A entrada «Encerramentos» da navegação do Backoffice mostra,
  em todas as páginas do Backoffice, quantos encerramentos pedem atenção
  (pendentes e resolvidos por confirmar). A contagem só existe nas páginas
  `admin.*` e para administradores da plataforma (`adminAlerts` nas props).
- **O que se vê.** O estado, a conta pelo número interno (com ligação para a
  ficha da conta), a causa («Ficheiro não eliminado: permissão negada»), as
  contagens, o número de tentativas, a primeira e a última falha, a última
  tentativa, a resolução e a confirmação (quem e quando). As referências
  técnicas (tabela, id do registo, disco, motivo) ficam recolhidas.
  **Nunca** o caminho, o nome do ficheiro, o nome de um aluno, nem o nome ou o
  email do professor.
- **Uma ação por estado.** Num pendente, **«Tentar novamente agora»** (pede
  confirmação; leva o número de tentativas que estava à vista e recusa se mudou
  entretanto; limite de 6 por minuto; o trinco da conta impede trabalho
  duplicado com o agendamento). Num resolvido, **«Confirmar resolução»**, que
  regista quem e quando e só é possível depois de uma tentativa ter concluído o
  encerramento. Um confirmado sai da vista «O que pede atenção» (continua em
  «Todos»).
- **Autorização.** Middleware `platform-admin` e `AccountClosureIncidentPolicy`
  (que acrescenta a condição de estado). Numa sessão de suporte técnico não se
  faz nada. Sem emails, sem avisos a utilizadores.
- **Auditoria.** `account.closure_files_failed`, `account.closure_retry_started`,
  `account.closure_incident_resolved` e `account.closure_incident_confirmed`,
  da plataforma (ver account-closure.md, «Auditoria»).

## Suporte

`Admin > Suporte` fecha o ciclo todo: fila ordenada pelo trabalho (abertos,
em curso, à espera, resolvidos), filtros por estado, assunto, classificação
técnica e suspensão, pesquisa por **referência ou email** — nunca pelo corpo
do pedido —, ficha com o histórico completo, resposta, mudança de estado,
classificação, suspensão/retoma da eliminação e reenvio de notificações.

- **Quem vê o quê.** Um professor vê apenas os pedidos que ele próprio abriu.
  Um colega da mesma organização não vê; o administrador institucional também
  não. `organization_id` é contexto para quem responde, nunca autorização. Um
  visitante cria e mais nada: não há portal, e `SUP-XXXXXX` não é credencial.
- **`technical_code` é do operador.** Nasce NULL e nada o infere — nem do
  texto, nem da categoria escolhida, nem da rota. NULL é «ninguém olhou»;
  `unclassified` é «alguém olhou e não encaixa».
- **Notificações por entregar aparecem no topo, fora dos filtros.** Não há
  worker: um aviso que falhou só volta a sair se uma pessoa carregar em
  «Reenviar», e para isso tem de o ver sem o procurar. O reenvio reconstrói o
  email a partir do pedido — a tabela de entregas não guarda conteúdo nenhum,
  só tipo, destinatário por papel, tentativas e um código de falha fechado.
- **A nota da suspensão vive só nesta ficha.** Não vai para auditoria nem para
  email, e é o único campo do hold que a anonimização apaga.

Ver [ADR-0011](adr/0011-support-centre.md) e [data-lifecycle.md](data-lifecycle.md).
# Capacidades temporárias

`Admin > Capacidades` permite criar presets internos e emitir códigos que dão
acesso temporário a capacidades já existentes no catálogo. Um código congela a
lista de capacidades e a duração no momento da emissão; depois disso só pode ser
desativado. A utilização apresentada é derivada dos resgates, nunca de um
contador editável.

Na ficha comercial de uma conta, o operador pode atribuir diretamente uma ou
mais capacidades com duração e motivo obrigatório, consultar atribuições ativas
e passadas e revogar uma atribuição. A organização também pode resgatar um código
na sua página de Plano, pela mesma autorização usada para gerir a subscrição.

Estes atos não mudam o plano, a versão contratada, a subscrição ou a condição
comercial. Quando uma atribuição termina ou é revogada, o resolver volta a dar
exatamente a resposta normal da `PlanVersion`. Um bloqueio administrativo
explícito continua a vencer uma atribuição temporária. Ver ADR-0015.

## Disponibilizar «Acompanhamento» a uma organização (E13)

A chave de módulo `accompaniment` («Acompanhamento») existe no catálogo e **não está em
nenhum plano**: o acesso é experimental e dá-se por concessão, sem mexer em planos, preços
nem versões de plano.

1. Garantir que a chave existe na base de dados: correr o semeador de referência
   (`ReferenceDataSeeder`). Só cria a linha do módulo; **não publica nenhuma versão de
   plano**, porque a composição dos planos não muda.
2. Na ficha comercial da conta (backoffice), atribuir diretamente a capacidade
   «Acompanhamento» com motivo; ou emitir um código em `Admin > Capacidades` com essa
   capacidade, que a organização resgata na sua página de Plano. **Duração indicativa: 90
   dias** (decisão de 2026-12-09): ao marcar «Acompanhamento» o formulário propõe 90, e um
   pedido sem duração recebe 90 no servidor (`ExperimentalCapabilities`).
3. **Renovar** (botão «Renovar» na lista das capacidades temporárias da ficha): acrescenta
   mais 90 dias **a partir do fim atual** — do fim mais tardio das atribuições não revogadas
   com as mesmas capacidades, ou de agora, se já expiraram. Uma atribuição é imutável
   (ADR-0015), por isso renovar cria uma nova atribuição direta agendada, que a lista mostra
   como «Começa a …». Auditado: `capability.grant_renewed`. Uma atribuição revogada não se
   renova: atribui-se de novo, com motivo.
4. **Revogar** termina já: a atribuição e as renovações agendadas das mesmas capacidades
   ficam revogadas (`capability.grant_revoked`, uma por atribuição). Nada se apaga.
5. **Quando a concessão termina** (expira ou é revogada), a área fecha (403 «módulo
   indisponível»): a capacidade volta à resposta do plano, `Locked`. **Nada pedagógico se
   apaga** — acompanhamentos, objetivos e observações, apoios, sessões, diário e sínteses ficam na base de dados, continuam na
   exportação pessoal («Exportar os meus dados» não depende de módulos) e seguem as regras
   normais de encerramento e conservação; voltam a ver-se, intactos, se a área for concedida de novo ou renovada.
   Enquanto a área está fechada nada deles é servido nem aparece no menu, no diretório, no
   Horário (a sessão de um apoio abre o registo de sempre, sem alunos) ou na «Evolução do
   aluno». O estado «só leitura» (`ReadOnly`) existe hoje só para módulos que um plano deixou
   de incluir (`RetainedOnDowngrade`); não se aplica a concessões, cujo fim devolve a resposta
   do plano (ADR-0015). Manter a área em leitura depois do fim de uma concessão é uma decisão
   por tomar.
6. O mecanismo alternativo é uma linha em `organization_module_overrides` (`enabled = true`,
   com datas opcionais); não tem ecrã nem duração por omissão. Um override `enabled = false`
   em vigor é um bloqueio que vence qualquer atribuição.
7. **Área experimental** (`App\Support\ExperimentalAreas`, infraestrutura **desligada por
   omissão**, ainda sem ecrã). Uma adesão é uma atribuição direta como as outras, com o motivo
   fixo da área («Experimentação da área — Educação Especial e Inclusão») e a data comum de fim
   como validade, seja qual for o dia da adesão. Não cria nem altera subscrições, por isso não
   consome o período experimental do Pro nem mexe noutras atribuições. Configuração em
   `lapis.experimental_areas.accompaniment`:
   - `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION` = `off` (omissão) | `request` (só a
     plataforma concede) | `self_service` (o dono da conta pessoal ativa);
   - `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL` = último dia incluído (AAAA-MM-DD, fim do dia no
     fuso da organização). Sem data, ou com uma data passada ou ilegível, a área está fechada.
     Com data, a sugestão de duração do Backoffice para «Acompanhamento» passa a chegar a esse
     dia (como a do Superior). Os formulários (ficha comercial e códigos) usam os dias que o
     servidor calcula para cada capacidade (`capabilityDefaults.experimentalDaysByKey`); com
     várias capacidades experimentais vale a menor.

   Regras: só contas pessoais vivas com um plano em vigor; numa instituição decide a
   administração; um override `enabled = false` vence; uma atribuição do módulo revogada não se
   repõe pela adesão. Revogar uma atribuição da área revoga as outras da mesma área na mesma
   organização (as manuais não). Renovar uma atribuição da área mantém o motivo fixo (as outras
   renovações continuam a gravar «Renovação: …»). O motivo fixo está reservado: uma atribuição
   manual com o mesmo texto (mesmo com outras maiúsculas ou acentos) é recusada. Na ficha
   comercial, uma atribuição da área terminada e não revogada continua a mostrar «Revogar»:
   revogá-la fecha a consulta. **Fim pela data:** ao contrário do ponto 5, a área fica em
   consulta e exportação (`ReadOnly`) para quem aderiu — nunca fecha a quem lá tem trabalho; uma
   revogação fecha-a (`Locked`). Auditoria: `experimental_area.activated` (pelo próprio, na
   organização) e `experimental_area.granted` (pela plataforma).
8. **Pedidos de acesso experimental** (Admin › Áreas experimentais, `/admin/experimental-access`;
   só com a área em `request` há pedidos novos). O dono de uma conta pessoal pede em
   `/areas-experimentais/educacao-especial` (botão «Pedir acesso experimental», também no ecrã de
   área indisponível e na página pública das condições), aceitando no mesmo passo as condições
   específicas (`docs/legal.md`). Um pedido **não tem texto livre** (organização, pessoa, área,
   estado, quem decidiu) e há **um só pendente** por organização e área.
   - **Aprovar** concede a área pelo caminho do ponto 7 (atribuição da plataforma até à data
     comum). Se a conta já não puder aderir (suspensa, a encerrar, bloqueada, com o módulo
     revogado) ou a área estiver em `off`, a aprovação é recusada e o pedido fica pendente.
   - **Quatro olhos:** quem administra a plataforma não aprova o pedido da própria conta.
   - Se as condições (versão, data de fim ou texto) mudaram desde o pedido, a aprovação é recusada
     até o professor confirmar a versão atual, no mesmo pedido pendente.
   - **Recusar** e **Encerrar sem decisão** só fecham o pedido. O professor vê sempre a resposta,
     também com os pedidos fechados ou depois do fim («Os pedidos de acesso estão fechados. O
     pedido de … não foi aprovado»; no Plano, «Pedido recusado · pedidos fechados»). Só pode voltar
     a pedir enquanto os pedidos estiverem abertos. A diferença vê-se dos dois lados:
     - **Recusar** é uma decisão: o professor vê «não foi aprovado», com «Falar connosco» e, com
       os pedidos abertos, «Pedir novamente»;
     - **Encerrar sem decisão** (estado `cancelled`) é para um engano, um pedido repetido ou um que
       deixou de fazer sentido, por exemplo depois do fim. O professor vê «encerrado sem decisão».
       Não se chama «Anular», porque esse é o rótulo do padrão de desfazer (`docs/usabilidade.md`
       §8).
   - **Retirado pelo professor** (estado `withdrawn`): o próprio professor retira o seu pedido
     PENDENTE, no ecrã do pedido ou em Configurações › Plano («Retirar o pedido», com uma
     confirmação simples), em qualquer modo e momento; numa sessão de suporte é recusado. O pedido
     sai dos pendentes e fica no histórico como «Retirado pelo professor» (sem «quem decidiu»), já
     não se decide, e o professor pode voltar a pedir enquanto os pedidos estiverem abertos. Os
     limites contra abusos são os de sempre: um só pendente por organização e área e os limites de
     ritmo próprios do pedido e da retirada (10 por minuto cada).
   - A resposta a um pedido (recusado, encerrado sem decisão, retirado) diz-se **sempre**, também
     com o acesso por outra via («… Continua a ter acesso a esta área por outra via») e depois de
     uma concessão terminada.
   - **Nota da área fechada no resumo:** depois do fim (seja qual for o modo, também `off`), «os
     pendentes já não podem ser aprovados»; fechada de momento, «podem ser aprovados quando a área
     reabrir, se as condições não mudarem; se mudarem, o professor é convidado a aceitá-las de
     novo». Com a área aberta, «Aprovar» não aparece num pendente da conta do próprio operador nem
     num com as condições mudadas desde o pedido, e a linha diz porquê; os outros casos (conta que já
     não pode aderir) recusam-se com mensagem ao aprovar.
   - **Aprovar todos os pendentes** é uma ação **secundária**: serve a passagem à ativação
     autónoma (Fase 2), não o dia a dia da Fase 1. Aprova um a um, e os que não possam ser
     aprovados ficam pendentes e contam-se no aviso.
   - **Duplicado:** há um só pendente por organização e área (o bloqueio da organização serializa
     dois cliques e a unicidade na base de dados é a última defesa). Um segundo envio com as
     condições em vigor é recusado com «Já tem um pedido pendente». Com as condições mudadas, o
     envio grava a nova aceitação no MESMO pedido. A leitura do pendente não leva `FOR UPDATE`:
     o bloqueio da organização basta, e um `FOR UPDATE` sobre um pendente inexistente bloquearia
     em MySQL o intervalo do índice, e com ele os pedidos de outras organizações.
   - **Um só estado «fechado»** (`requestWindow` em `ExperimentalAreaRequestState`): `open` (em
     `request` ou `self_service`, antes do fim e com a data legal alcançada), `closed` (desligada,
     sem data ou sem a data legal `LAPIS_LEGAL_SPECIAL_EDUCATION_DATE` alcançada) ou `ended` (a
     data de fim já passou, seja qual for o modo). Fechado, nenhum ecrã pede uma ação impossível:
     - o ecrã do pedido, o de área indisponível e Configurações › Plano dizem «Os pedidos de
       acesso estão fechados» ou «A experimentação terminou em 31/08/2027», no formato DD/MM/AAAA
       de todas as superfícies da área (site público, condições, Ajuda, Plano e Backoffice);
     - um pendente nunca pede «confirme as condições» com os pedidos fechados;
     - depois do fim, o pendente «já não pode ser aprovado».
   - **Envio com os pedidos fechados entretanto** (o formulário ficou aberto): volta ao ecrã do
     pedido, sem pedido nem aceitação, com «Os pedidos de acesso fecharam entretanto» ou «A
     experimentação terminou». Não dá um 404. Quem viu o ecrã aberto continua a vê-lo nessa sessão
     (marca na sessão, pela pessoa e pela organização), por isso recarregar diz que fechou. Para quem nunca o viu nem
     tem história, com a área desligada, o endereço continua a dar 404.
   - Um pedido decidido não volta a ser decidido; pedidos e aceitações nunca se apagam.
   - O professor vê o estado (pendente, aprovado, recusado, encerrado sem decisão) no ecrã do
     pedido, no ecrã de área indisponível e em Configurações › Plano. **Não se enviam emails**, e o
     ecrã di-lo: «a resposta aparece no ecrã do pedido e em Configurações › Plano».
   - Numa sessão de suporte técnico ninguém pede nem decide (403). Numa instituição o estado é
     «decide a administração» e não há pedido.
   - **Aprovar todos os pendentes** só aprova até ao último pedido pendente que estava à vista
     quando se carregou no botão; um pedido que chegue depois fica para a próxima vez.
   - **Configurações › Plano** mostra uma entrada fixa «Educação Especial e Inclusão», com o estado
     e um botão de 44 px conforme o estado: «Pedir acesso experimental», «Confirmar as condições
     atuais», «Ver o pedido», «Ver os detalhes» ou, com a área ativa, «Abrir a área». Aparece com
     os pedidos abertos ou quando o professor tem pedido, aceitação ou concessão; depois do fim,
     só para quem tem história. O ecrã do pedido continua a abrir para esse professor mesmo com a
     área desligada (sem pedir). Em `self_service` a entrada e o ecrã existem para todos, com
     «Ativar o acesso experimental».
     Com a área ativa mostra a data da concessão do professor; quem já tem o módulo por outra via
     (atribuição manual, exceção, plano) vê «Já tem acesso».
   - A exportação pessoal leva `configuracao/areas-experimentais.csv` (pedidos e aceitações da
     pessoa, só metadados) quando existirem.
   - **Ativação pelo próprio** (`self_service`, `POST /areas-experimentais/{área}/ativar`,
     `ActivateExperimentalArea`): o dono da conta pessoal lê o resumo, marca a caixa e escolhe
     «Ativar o acesso experimental»; a aceitação versionada (versão, data de fim e texto, provados
     pelo formulário) e a concessão gravam-se na MESMA transação, e segue para
     `/acompanhamento/novo` (o primeiro aluno, sem turma). Idempotente (duplo clique: a mesma
     concessão, sem nova aceitação); sessão de suporte recusada; limite de ritmo próprio
     (`experimental-area-activate`). `GrantExperimentalAreaAccess` só concede ao dono com a
     aceitação em vigor já gravada. Um pendente do modo `request` (mesmo com as condições
     mudadas) fecha-se como aprovado, ligado à concessão e à aceitação nova
     (`experimental_area.request_self_activated`). O site, a Ajuda, o Plano, o ecrã de área
     indisponível e a página das condições dizem «Ativar o acesso experimental».
     **Uma restrição da administração não se ultrapassa ativando**:
     em `self_service`, a conta pessoal não ativa enquanto houver uma restrição por levantar
     (`ExperimentalAreaActivation::restriction()`, lida dentro da transação, depois do bloqueio
     da organização que a recusa, a aprovação e o levantar também tomam primeiro):
     - **um pedido RECUSADO pela plataforma** sem nenhum pedido aprovado depois e sem a recusa
       levantada. Um pedido retirado pelo professor ou encerrado sem decisão não é restrição; um
       pedido novo depois da recusa (no modo `request`) também não a levanta.
       **Levanta-se** em Admin › Áreas experimentais, no pedido recusado, com «Levantar a
       recusa» (`POST /admin/experimental-access/{pedido}/lift-decline`,
       `DecideExperimentalAccessRequest::liftDecline`): o pedido continua «Recusado» e ficam a
       data e quem levantou (`decline_lifted_at`, `decline_lifted_by`;
       `experimental_area.request_decline_lifted`, um por pedido). Com várias recusas por
       levantar na mesma conta e área, a linha di-lo («Esta conta tem N recusas por levantar»)
       e o botão levanta-as todas de uma vez. Nunca na conta do próprio operador e nunca numa
       sessão de suporte. Aprovar um pedido posterior também a levanta (a recusa não impede a
       plataforma de aprovar). Nada se concede ao levantar: o professor ativa, aceitando as
       condições em vigor;
     - **uma concessão do módulo revogada** — **não se levanta**: uma revogação fica para
       sempre na história e a conta não volta a poder pedir nem ativar a área pelo próprio.
       Para lhe dar de novo a área, só uma concessão manual na ficha comercial (Admin ›
       Comercial › conta › atribuições), que não passa pela aceitação destas condições nem pela
       declaração de responsabilidade — e que, quando expira, deixa a conta outra vez sem
       ativação;
     - **uma exceção que desliga o módulo** (`enabled=false`) — levanta-se retirando-a ou
       pondo-a a `enabled=true` na mesma ficha;
     - **a conta suspensa, a encerrar ou desativada** — levanta-se repondo a subscrição ou a
       conta.
     O professor vê, no ecrã do pedido, no Plano e no ecrã de área indisponível, «A ativação desta
     área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.»,
     com «Contactar o suporte» (`restricted` em `ExperimentalAreaRequestState`), sem o motivo.
     No modo `request`, um pedido recusado continua a deixar pedir de novo. Para tirar a área a
     uma conta que já aderiu, revoga-se a concessão na ficha comercial da conta
     (`admin.accounts.capability-grants.revoke`). No
     Backoffice, um pedido fechado pela ativação aparece como «Aprovado · fechado pela ativação do
     professor».
   - Auditoria só com ids: `experimental_area.requested`, `experimental_area.request_withdrawn`,
     `experimental_area.conditions_accepted`, `experimental_area.activated` e
     `experimental_area.request_self_activated` (na organização),
     `experimental_area.request_approved`, `…request_declined`, `…request_cancelled`,
     `…request_decline_lifted` e `…requests_approved_in_bulk` (plataforma).

   **Ordem de ativação** (cada passo só depois de o anterior estar em produção e verificado):
   0. **A versão da Política e do Acordo que descreve a área em vigor**
      (`LAPIS_LEGAL_SPECIAL_EDUCATION_DATE` alcançada; procedimento em `docs/legal.md`). Sem ela a
      área está fechada em todas as superfícies, seja qual for o modo: as condições remetem para a
      Política em vigor, que ainda não a descreveria (`ExperimentalArea::legalTextInForce()`).
   1. Texto das condições revisto e `version` final; data de vigência em
      `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_CONDITIONS_FROM` e último dia em
      `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL`.
   2. Inclusão em Pro/Institucional e aviso prévio preparados (ver o ponto 3 abaixo) com data
      anterior a `UNTIL`.
   3. `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION=request`, `php artisan config:cache`, e
      verificação: `/condicoes-educacao-especial` abre, o ecrã do pedido abre, a fila do Backoffice
      está vazia.
   4. Só depois, se decidido, `self_service` (a ativação pelo próprio professor tem de estar em
      produção). Os pendentes podem ficar: o professor ativa e o pendente fecha-se como aprovado;
      ou decidem-se antes, com «Aprovar todos os pendentes» (que também funciona em
      `self_service`) ou «Encerrar sem decisão» os que não devam seguir. Para fechar: `off` (os pedidos e aceitações ficam; quem tem história continua a
      ver o estado e o texto que aceitou, com «Aceite em <data>»). Depois do fim, os pendentes que
      restem fecham-se com «Encerrar sem decisão»: já não podem ser aprovados (a aprovação di-lo).
      Com `off`, sem data ou sem a data legal alcançada, a aprovação diz que os pedidos estão
      fechados **de momento**: o pedido fica pendente e pode ser aprovado quando a área reabrir.
      Em `self_service`, um pendente cujas condições mudaram não se aprova pela plataforma, mas o
      professor ativa (gravando a aceitação nova) e o pendente fecha-se como aprovado.

   **Procedimento — alterar a data de fim ou o texto das condições.**
   1. `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL` e o texto de `config/experimental_area_conditions.php`
      fazem parte do que cada professor aceitou (fica guardada a cópia do texto, o seu sha256 e a
      data). **Depois da primeira aceitação em produção, nenhum dos dois se altera sem um aviso na
      aplicação com pelo menos 30 dias de antecedência** — é o que as próprias condições prometem.
   2. Mudar o texto obriga a mudar a `version`. Uma mudança (texto ou data) deixa os pedidos
      pendentes à espera de nova confirmação do professor, no mesmo pedido; a aprovação recusa-os
      até lá.
   3. As condições prometem a inclusão em Pro e Institucional sem suplemento depois da
      experimentação e o aviso prévio: **a publicação das versões de plano com `accompaniment`
      (PR-8) e o aviso na aplicação (PR-7) têm de estar em produção antes do dia de
      `LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL`.**
