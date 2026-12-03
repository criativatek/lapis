# Lembretes pessoais das aulas — recuperação e rollback

A 0.203.0 (issue #76) cria a tabela `lesson_reminders` (um lembrete por aula e
por professor) e move para lá as notas de `lesson_summaries.private_notes`
(migração `2026_12_02_000100`). A coluna antiga fica na tabela, **vazia e
obsoleta**; o código novo nunca a lê nem escreve.

## Regra

**O rollback desta versão é só de código. Não correr `migrate:rollback`.**

A coluna `lesson_summaries.private_notes` é lida por todos os professores da
turma. Devolver-lhe os lembretes voltaria a mostrar a cada professor os textos
dos colegas — o defeito que esta versão corrige. Por isso o `down()` da
migração:

- **recusa-se** (lança `RuntimeException`) enquanto `lesson_reminders` tiver
  linhas, sem alterar nada;
- só remove a tabela quando está vazia;
- nunca escreve na coluna antiga.

## Código anterior (≤ 0.202.0) sobre o esquema novo

O código anterior não conhece `lesson_reminders` e ignora a tabela. Funciona,
com estas consequências enquanto estiver instalado:

| Aspeto | Comportamento do código anterior |
|---|---|
| Lembretes já gravados | Ficam na tabela, intactos e invisíveis: o campo «Notas privadas» aparece vazio. Ninguém vê os de ninguém. |
| Notas escritas durante o rollback | Vão para a coluna partilhada antiga, com o comportamento antigo (visíveis a todos os professores da turma). |
| Aula não realizada | O planeamento desce para a aula seguinte; os lembretes ficam na aula de origem. |
| Aula só com lembretes | É tratada como vazia. Uma correção do horário ou do calendário pode eliminá-la, e a base de dados apaga os lembretes com ela (`ON DELETE CASCADE`). |
| Eliminar aula, encerrar conta | Os lembretes são apagados pela base de dados (`CASCADE` em `lesson_id` e `user_id`), como no código novo. |
| `migrate:status` | A migração `2026_12_02_000100` aparece como executada sem ficheiro. É esperado. |

## Backup

- Um backup **v24** (exportado pela 0.203.0) é **recusado** pelo código
  anterior (`UnsupportedNewer`). Só se restaura com a 0.203.0 ou posterior.
- Uma exportação feita pelo código anterior é v23 e **não leva lembretes**:
  eles continuam só na base de dados.
- A recuperação integral é a cópia diária da base de dados, que inclui
  `lesson_reminders`.

## Voltar à 0.203.0 depois de um rollback de código

A migração já está registada e não volta a correr. As notas escritas na coluna
antiga durante o rollback ficam lá, sem serem mostradas. Para as contar (só
leitura, sem ler texto):

```sql
SELECT COUNT(*) FROM lesson_summaries WHERE private_notes IS NOT NULL;
```

- `0`: nada a fazer.
- `> 0`: repetir o movimento de dados. O `up()` da migração é idempotente:
  entrega cada nota ao titular único (`owner`) da turma, ou guarda-a sem titular
  quando não há um só; se já existir lembrete desse titular nessa aula, junta o
  texto ao fim; esvazia a coluna. É uma operação de dados em produção e precisa
  de autorização expressa e de cópia de segurança prévia.

## Instalação em produção (2026-12-03)

A 0.203.0 foi instalada a 2026-12-03 (manutenção 10:23:31–10:24:08 CET), a
partir da 0.201.1. Só números, sem ler texto:

- Antes: 66 sumários com notas, em 8 turmas de 2 organizações, todas com
  titular único; nenhuma turma com mais de um professor.
- Depois: 66 lembretes, todos com titular, e o titular é o `owner` da turma da
  aula; 0 sem titular; coluna antiga com 0 valores não nulos. O número de
  linhas, a soma dos comprimentos e a soma dos CRC32 dos textos coincidem antes
  e depois.
- Cópia da base de dados imediatamente anterior à migração:
  `lapis-daily-20261203-102344.sql.gz` (no servidor).
- Reposição de código, se for precisa: `update-0.201.1.tgz` — só código, nunca
  `migrate:rollback`.
