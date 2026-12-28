# Comandos de apagamento assistido (Ensino Superior)

Os dois comandos que escrevem **simulam por omissão**: só `--apply` altera dados. As saídas têm ids, ULID e contagens, nunca nomes.

## `lapis:student-erase`

```bash
php artisan lapis:student-erase <organização> <ulid-estudante>
php artisan lapis:student-erase <organização> <ulid-estudante> --apply --operator=<id> --instructed-by=<id-titular> --ref=REF-2027-001
```

Sem `--unit`, retira a identificação do estudante: o nome passa a uma designação neutra e saem o número, a data de nascimento e os textos livres (justificações, motivos, retificações e comentários das grelhas de correção). As classificações ficam sob o pseudónimo, por isso não é anonimização.

| Opção | Efeito |
|---|---|
| `--unit=<ulid>` | Elimina as classificações, o histórico e as inscrições nessa unidade curricular. Para perante dependências que não conhece (por exemplo, grelhas). A identidade só sai se mais nada no registo depender dela; a simulação diz `identity_will_be_deleted` e `identity_reason` |
| `--include-school` | Aceita que o nome mude também numa turma da escola |
| `--purge-exports` | Apaga as exportações pessoais da organização que ainda tenham ficheiro |
| `--dry-run` | Só relata (é o comportamento por omissão) |
| `--apply` | Executa. Exige `--operator` (administrador da plataforma), `--instructed-by` (titular da conta) e `--ref` (prefixo e números) |

Cada execução fica no registo de auditoria.

## `lapis:erasures-list` e `lapis:erasures-reapply`

```bash
php artisan lapis:erasures-list <AAAA-MM-DD> [--organization=<id>] > lista.json
php artisan lapis:erasures-reapply lista.json
php artisan lapis:erasures-reapply lista.json --apply --operator=<id>
```

`erasures-list` só lê: tira da auditoria, desde a data dada, os apagamentos (`operations`) e, à parte (`manual`), as correções de estudantes e os encerramentos de conta. `erasures-reapply` repete as `operations`, é idempotente e não trata a lista `manual`.
