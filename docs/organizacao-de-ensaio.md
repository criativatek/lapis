# Organização de ensaio

Uma **segunda organização pessoal, só com dados fictícios**, para uma pessoa do piloto experimentar funcionalidades na sua própria conta, pela interface normal: escolhe-a no seletor de organização e volta à sua quando quiser. A sessão abre sempre na organização real. Dentro da de ensaio há sempre a faixa «Organização de ensaio — dados fictícios».

Não é a [conta de demonstração interna](conta-demonstracao-interna.md): essa é uma conta inteira, sem titular nem credenciais. Aqui a conta é a da pessoa, e por isso **a marca é sobre a organização e nunca sobre a pessoa**. O email, a colaboração, as partilhas, os indicadores e a organização real ficam como estavam.

## A marca

`organizations.sandbox_of_user_id` (nulo por omissão, único): de quem é o ensaio.

- fora do `#[Fillable]`; o único escritor é `ProvisionPilotSandbox`;
- distinta de `is_internal_demo`, cujas invariantes não mudam;
- as regras estão em `App\Support\PilotSandbox\PilotSandbox`.

A organização fica ainda com `is_test_account` e a classificação «Teste e demonstração», que não se retiram.

## O que fica de fora

| Área | Efeito |
|---|---|
| Indicadores comerciais | fora das contas, planos, receita, listagem, CSV, Fundadores, transferências pendentes e períodos experimentais; não compra nem resgata |
| Backoffice | fora da lista de contas e dos seletores; as rotas com esta organização respondem 404 |
| Métricas de utilização | sem eventos nem agregados; as suas turmas, plano e classificação não contam para a pessoa |
| Comunicações | sem avisos de período experimental. Os emails **da pessoa** continuam a sair |
| Colaboração e partilha | nada se convida, partilha ou colabora a partir dela; não torna ninguém encontrável. Na organização real, tudo igual |
| Membros | só o dono; adicionar ou convidar é recusado |
| Áreas experimentais e Ensino Superior | não se pedem nem se ativam a partir dela |
| Alunos | só «Fictícia N»/«Fictício N», sem fotografia, data de nascimento nem número de processo, recusado na escrita (criar, importar, restaurar, fotografar) |

**A Sala de Aula fica acessível nesta organização** quando a pessoa também está no piloto da Sala (`LAPIS_CLASSROOM_PILOT_USER_IDS`) ou quando a Sala está ligada para todos. É intencional: a Sala não mostra dados de alunos e não grava nada na organização. As preferências e os textos do próprio professor ficam na conta dele (`classroom_settings` e `classroom_items`), pelo que são os mesmos nas duas organizações.

Pontos que **não** mudam, de propósito:

- `SuppressInternalDemoMail`, `SupportNotifier`, `OnlineNow`, `InternalDemo::memberIds()` e `assertIsolated` por pessoa ou endereço: são regras sobre a pessoa, e a pessoa é real;
- a sessão de demonstração e o seu rasto: não se aplicam, porque entra-se com a própria conta;
- o consumo de IA: entra no orçamento como o de qualquer operação da pessoa, porque é dinheiro gasto.

## IA

Com o plano Pro (sem condição comercial, porque não foi vendido), tem `ai_followup` e `advanced_analytics`.

«Analisar evolução com IA» abre nesta organização quando, ao mesmo tempo:

- `LAPIS_AI_PILOT_ENABLED=true`;
- o id da pessoa está em `LAPIS_AI_PILOT_USER_IDS` (**não** é preciso pôr a organização em `LAPIS_AI_PILOT_ORGANIZATION_IDS`);
- a pessoa é a dona e não é uma sessão de suporte;
- todos os alunos da turma são fictícios, **mesmo com `LAPIS_AI_PILOT_REAL_DATA=true`**;
- o caso de uso e o motor estão ligados, e as outras exclusões deixam (turma de apoio, Ensino Superior).

O texto livre que a pessoa escrever não é conferido: não escrever ali nada sobre alunos reais.

## Comandos

```bash
php artisan lapis:pilot-sandbox:create                          # só descreve
php artisan lapis:pilot-sandbox:create --operator=<id> --apply  # cria o que falta
php artisan lapis:pilot-sandbox:verify                          # só lê
php artisan lapis:pilot-sandbox:retire --operator=<id> --apply  # tira-a do seletor
```

- A pessoa é a de `LAPIS_AI_PILOT_USER_IDS`; com mais do que uma, indicar `--user=<id>` (um de cada vez).
- `--operator` é um administrador da plataforma, e fica no rasto (`admin.pilot_sandbox_provisioned`, `admin.pilot_sandbox_retired`).
- Idempotente. O cenário é o mesmo da conta de demonstração interna.
- Nunca imprime nomes nem emails.

## Desligar e retirar

- **De imediato:** `LAPIS_AI_PILOT_ENABLED=false` e `php artisan config:cache`. A organização continua, sem a análise.
- **Retirar:** `lapis:pilot-sandbox:retire`. Tira a pertença (sai do seletor, e uma sessão que lá estivesse volta à organização real no pedido seguinte) e termina o plano Pro de ensaio. Nenhum dado é apagado; `create` volta a pô-la e repõe o plano. `retire` e `verify` funcionam mesmo depois de o id sair de `LAPIS_AI_PILOT_USER_IDS`: indicar `--user=<id>`.
- Não há comando de eliminação.

## Encerramento de conta

O encerramento anonimiza a organização real como sempre e aplica os mesmos passos à de ensaio: identidades, tudo o que a pessoa lá escreveu, documentos e ficheiros de pautas.

Um efeito a conhecer: a eliminação imediata de uma conta sem dados (`DeleteUserAccount`, e «apagar» no Backoffice) é recusada enquanto existir uma organização de ensaio, porque esta tem dados. O encerramento normal funciona.

## Reverter a versão

**Antes** de repor código anterior a esta versão: `lapis:pilot-sandbox:retire --operator=<id> --apply`, um id de cada vez, e confirmar com `verify` (`retirada=1`). Sem isto a pessoa continua a ver a organização no seletor, e o código anterior trata-a como uma organização comum.

O que o `retire` **não** resolve: tira a pertença e o plano, mas o código anterior continua a encontrar a organização pelo dono no encerramento de conta, na eliminação e nas contas comerciais (aparece como conta de teste, sem plano em vigor). Enquanto a reversão durar, não encerrar nem eliminar a conta dessa pessoa sem confirmar sobre qual organização a operação vai agir.

A migração fica: o código anterior ignora a coluna. Não correr `migrate:rollback` (o `down()` apaga a marca e deixa os dados, que passariam a parecer reais).
