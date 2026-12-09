# Recuperação da 0.170.0 (registo por sessão das «Outras atividades»)

Este procedimento cobre o caso de a 0.170.0 ter de ser retirada ou contida depois do deploy. Nunca apaga sumários,
sessões nem auditoria, e não usa o restauro integral da base como recuperação normal. O ciclo de vida dos dados está
em `docs/data-lifecycle.md` e o formato do backup em `docs/backup-schema.md`.

**O que a 0.170.0 escreve que a 0.169.1 não sabe ler:**

| Dado novo | Como a 0.169.1 (e anteriores) o trataria |
|---|---|
| Tabela `timetable_activity_sessions` (o sumário, o estado e o número de cada sessão) | Ninguém a lê. Fica na base, **inerte**, com os sumários intactos. |
| `timetable_activities.numbering_enabled` e `numbering_start` | Ninguém as lê. Ficam na base, inertes. |
| `timetable_activities.kind = 'club'` (o tipo «Clube») | **Rebenta.** A 0.169.1 não conhece o valor no enum `TimetableActivityKind` e falha ao ler uma atividade desse tipo (o Horário do Professor deixa de abrir). |
| A CHECK de `kind` alargada a `club` | A 0.169.1 não a repõe nem precisa dela. |
| Backups com `schema_version` 19 | A 0.169.1 recusa-os como mais recentes que o suportado. |

As tabelas e as colunas ficam na base em qualquer cenário: **nunca `migrate:rollback`**, que apagaria a tabela das
sessões com os sumários lá dentro (e falha, de propósito, se já houver atividades «Clube»).

## 1. Que cenário? (com a 0.170.0 ainda instalada)

```bash
cd $APP_DIR            # o diretório da aplicação, ver docs/deployment.md
php artisan lapis:activity-sessions-recovery-check
```

O comando só lê. Diz, por organização e no total, quantas sessões há (e quantas com registos), quantas atividades são
do tipo «Clube» e quantas numeram as sessões — só contagens e ids de organização, nunca títulos nem sumários.

- **sai com 0** → cenário a): não há atividades «Clube»;
- **sai com 1** → cenário b): há atividades «Clube».

## 2. Cenário a) — sem atividades «Clube»

O rollback só de código para a 0.169.1 é uma **recuperação funcional completa**: a tabela e as colunas novas ficam
inertes e as sessões guardadas ficam intactas (voltam a aparecer quando se reinstalar a 0.170.0 ou posterior).

1. Em manutenção (`php artisan down --retry=60`), repor o pacote da 0.169.1 com o bloco de deploy de
   `docs/deployment.md`, **sem** `migrate` e **sem** `migrate:rollback`.
2. `php artisan config:cache && php artisan route:cache && php artisan view:cache`, `php artisan up`, reiniciar o SSR.
3. `php artisan lapis:release-check --expect-version=0.169.1 --expect-commit=<commit dessa versão>`.

O que o professor perde enquanto o código estiver recuado: o registo por sessão deixa de aparecer (os textos
continuam na base) e o histórico. Um backup feito pela 0.170.0 (`schema_version` 19) **não** se restaura no código
anterior — os dumps diários da base continuam válidos.

## 3. Cenário b) — com atividades «Clube»

**Não se repõe código abaixo da 0.170.0.** A 0.169.1 falharia ao ler o tipo. A alternativa segura é avançar:

- **O defeito é do registo por sessão:** corrigir numa 0.170.x a partir de `main`, instalá-la pelo fluxo normal.
- **O defeito é noutra parte da 0.170.0 e o código tem de sair:** construir uma 0.170.x com `git revert` do commit
  culpado, mantendo o enum com `club`. Nunca a 0.169.1.
- **Só se for mesmo indispensável voltar ao código anterior**, e por decisão do responsável: trocar primeiro o tipo
  das atividades «Clube» para «Outra» (uma atualização à mão, de `kind`, que perde a distinção «Clube» mas não toca
  nas sessões) e só depois fazer o cenário a). Nunca apagar as atividades: as sessões ficariam órfãs, identificadas
  pela cópia que levam, mas deixariam de ter um bloco a que voltar.

## 4. O que não se faz

- Repor código abaixo da 0.170.0 havendo atividades «Clube».
- `migrate:rollback` (apaga a tabela das sessões).
- Apagar linhas de `timetable_activity_sessions` ou de `timetable_activities` à mão.
- Restaurar a base inteira a partir de um dump como recuperação normal.

## 5. Verificar no fim

- `php artisan lapis:activity-sessions-recovery-check` — as contagens são iguais às de antes da intervenção.
- `php artisan lapis:release-check` com a versão esperada.

## 6. Ensaio

Coberto por testes automáticos (`tests/Feature/Console/ActivitySessionsRecoveryCheckTest.php`): 0 sem «Clube», 1 com
«Clube», só contagens e nunca títulos nem sumários, e nenhuma escrita.

---

# Apoios e diário de intervenção (E13, incremento D)

Este incremento é **aditivo**: uma migração (`2026_12_14_000100_add_support_timetable_and_intervention_diary`)
acrescenta colunas e tabelas, sem tocar nos dados existentes. O rollback é **só de código**, e só quando o
código anterior consegue ler o que já se gravou.

**O que o incremento escreve que a versão anterior não sabe ler:**

| Dado novo | Como a versão anterior o trataria |
|---|---|
| Tabelas `timetable_activity_participants`, `timetable_activity_session_participants` e `timetable_activity_session_interventions`; colunas `modality`, `location`, `duration_minutes`, `next_steps`, `share_next_steps`, `not_held_reason`, `has_participants`, `rescheduled_from_id` | Ninguém as lê. Ficam na base, **inertes**, com os dados intactos. |
| `timetable_activity_sessions.status = 'partial'` | **Rebenta.** O enum anterior não conhece o valor e falha ao ler a sessão (o Horário e «Aulas e Sumários» deixam de abrir). |
| Sessões com participantes (`has_participants`): o sumário escreve-se **cifrado** (`lapis-enc:v1:…`) | O código anterior mostraria o texto cifrado, e uma edição sua devolvê-lo-ia a claro. |
| A chave `RESTRICT` dos participantes | No código anterior, o encerramento de conta de um autor com sessões com participantes **falharia** em vez de as preservar. |
| Backups com `schema_version` 34 | O código anterior recusa-os como mais recentes que o suportado. |

**Nunca `migrate:rollback`**: a reversão da migração recusa-se, de propósito, quando há apoios com
participantes ou diário gravados (`RuntimeException`), porque as tabelas novas são a única cópia dessa história
e dos textos cifrados.

## 1. Que cenário?

```bash
cd $APP_DIR
php artisan lapis:support-diary-recovery-check
```

Só lê: diz, por organização e no total, quantas sessões estão «parcialmente realizadas», quantas têm
participantes e quantos apoios têm participantes — só contagens e ids de organização, nunca títulos, nomes nem
texto.

- **sai com 0** (nem sessões parcialmente realizadas nem sessões com participantes) → o rollback só de código é
  seguro: repor o pacote da versão anterior com o bloco de deploy de `docs/deployment.md`, **sem** `migrate` e
  **sem** `migrate:rollback`; depois `config:cache`, `route:cache`, `view:cache`, `up`, SSR, e
  `lapis:release-check --expect-version=… --expect-commit=…`. Os apoios e os participantes ficam inertes e
  voltam quando se reinstalar o incremento.
- **sai com 1** → **não se repõe código abaixo desta versão.** Corrigir para a frente numa versão seguinte (um
  `git revert` do commit culpado que mantenha o enum com `partial` e a leitura do sumário cifrado). Voltar ao
  código anterior só por decisão do responsável e depois de passar as sessões «parcialmente realizadas» a
  «realizadas» à mão (o estado, nunca o texto) — e, com sessões com participantes, nunca: o código anterior não
  as protege.

## 2. O que não se faz

- Repor código abaixo desta versão havendo sessões parcialmente realizadas ou com participantes.
- `migrate:rollback`.
- Apagar linhas de `timetable_activity_session_participants`, `timetable_activity_sessions` ou
  `timetable_activity_participants` à mão, nem a cascata de uma conta: a base recusa-o de propósito.
- Restaurar a base inteira a partir de um dump como recuperação normal.

## 3. Ensaio

Coberto por testes automáticos: `tests/Feature/Console/SupportDiaryRecoveryCheckTest.php` (0 sem dados que o
código anterior não saiba ler, 1 com eles, só contagens, nenhuma escrita) e
`tests/Feature/Accompaniment/SupportOwnershipTest.php` (a reversão recusa-se com dados; a base recusa apagar
uma sessão com alunos e a conta do seu autor). A garantia de chave estrangeira repete-se em MySQL 8.0.

