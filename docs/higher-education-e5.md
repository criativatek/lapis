# Ensino Superior — E5: identidade do ano, esquema 56, cifra e Excel

Decisões da E5 (ramo `feat/superior-copia-esquema56`). A especificação de origem é a proposta E5 da sessão lapis-77.

## 1. Identidade e unicidade do ano letivo

Um ano letivo identifica-se por **(organização, nível, chave da instituição, designação)** — índice único
`academic_years_org_level_inst_label_unique` (migração `2027_03_11_000600`).

- **Escola**: o nível é sempre `school` e a chave é sempre `''`; a unicidade é exatamente a de antes
  (`unique(organization_id, label)`). `AcademicYearRequest` restringe-se a `education_level = school`.
- **Superior**: a chave é o nome da instituição normalizado. A escola e o superior podem ter «2026/2027»; um
  docente em duas instituições pode ter o mesmo ano nas duas; na mesma instituição, a repetição é recusada (422).
- `institution_key` é `NOT NULL DEFAULT ''` (um `UNIQUE` aceitaria duplicados com `NULL`).

### Normalização da chave (`App\Support\HigherEducation\InstitutionKey`)

1. aparar espaços nas pontas; 2. colapsar qualquer sequência de espaços em branco (incluindo tabulações e
espaços não separáveis) num só; 3. minúsculas; 4. remover acentos (transliteração ASCII);
5. cortar aos 160 caracteres. Sem nome (ou só espaços) a chave é `''`.
O nome tal como foi escrito vive à parte, em `institution_name`, e é esse que se mostra.

### Política da mudança de nome da instituição

**A chave acompanha o nome, de forma controlada.** `AcademicYear::booted()` recalcula a chave sempre que o nome
(ou o nível) muda; ninguém a escreve à mão. A alteração passa por `PUT /superior/anos/{year}`
(`UpdateYearRequest`), que revalida a unicidade com a chave nova: se o ano passasse a colidir com outro da mesma
instituição e designação, a resposta é **422** e nada muda. O índice único é a segunda barreira.

### Migração 000600

Aditiva, com backfill (escola `''`, superior com o nome normalizado). O índice novo cria-se **antes** de largar o
antigo (a chave estrangeira de `organization_id` precisa sempre de um índice). `down()` repõe exatamente
`unique(organization_id, label)` e **recusa, com mensagem**, se houver duas designações iguais na mesma
organização. Nomes de índice ≤ 64 caracteres.

## 2. Esquema 56 da cópia de segurança

Ver `docs/backup-schema.md` (linha 56). Resumo:

- `academic_year_ulid` junto da designação nas linhas que apontam para um ano; `institution_key` nos anos
  (derivada do nome: uma chave que não bata certo é recusada); ano repetido (mesmo nível, instituição e
  designação) no mesmo ficheiro é recusado.
- `higher_education_score_events`: o histórico, incluindo `exam_decision` e os fechos coletivos a zero
  (`improvement_concluded_zero`). Só se acrescenta: igual por ulid ⇒ existente; igual por conteúdo (uma
  restauração anterior atribuiu-lhe um ulid novo) ⇒ existente; nada se reescreve nem se duplica.
- `higher_education_regimes.revision` (≤55 ⇒ 1).
- Ficheiros ≤55: o ano resolve-se pela designação **dentro do ficheiro e do nível** (`YearReference`), e cada
  célula escrita recebe uma linha «Importado de cópia (esquema N)» (`action = imported`) que regista o valor tal
  como está e nunca o altera.
- Justificações e motivos viajam **em claro** no ficheiro (como as restantes colunas cifradas) e são cifrados ao
  gravar pelo cast `encrypted`.

## 3. Cifra da justificação das melhorias

`higher_education_improvements.justification` usa o cast `encrypted` (o histórico já o fazia). A migração de dados
`2027_03_11_000700` é idempotente (como a `2027_03_10_000100`): só cifra o que não abre com a chave da instalação,
prova o envelope antes de gravar, grava só se a linha ainda tiver o valor lido, recusa envelopes ilegíveis, e o
`down()` decifra. Sem a `APP_KEY` o que está cifrado não se recupera; não se faz rollback só do código.

## 4. Exportação Excel da pauta

- `GET /superior/unidades/{class}/exportar` — uma folha.
- `GET /superior/anos/{year}/exportar` — uma folha por unidade do ano (as que o utilizador pode ver).

Usa as props da página da unidade (`HigherEducationUnitView::propsFor`, que lê `HigherEducationResults` e decide a
conclusão): nenhum cálculo duplicado. Números reais com as casas guardadas; vazio não é zero (coluna de estado
diz «por lançar», «falta», «não se aplica»…); um resultado provisório nunca aparece em «Resultado», só em
«Resultado provisório», e a conclusão diz «Provisório — falta decidir…». Rodapé com as regras do regime, a revisão
e a data e hora. Autorização igual à de ver a unidade; deixa rasto de auditoria (`report.exported`, só contagens).
