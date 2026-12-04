# Momentos de consolidação no backup — recuperação e rollback

A v25 do esquema do backup (E08, terceira etapa) acrescenta as coleções
`evaluation_sheet_exports` e `assessment_moments` ([backup-schema.md](backup-schema.md)) e
a migração `2026_12_04_000100_let_a_restored_sheet_or_moment_keep_an_unresolved_author`, que
torna anuláveis `evaluation_sheet_exports.exported_by` e `assessment_moments.confirmed_by`
(só alarga; nenhum dado é alterado).

## Regra

O rollback é **de código**. O `down()` da migração só repõe `NOT NULL` se nenhuma linha tiver
autor nulo; senão recusa-se, sem alterar nada. Não se apaga nenhum momento para o conseguir.

## Código anterior (v24) sobre o esquema novo

Funciona: ignora a possibilidade de autor nulo, e um momento restaurado sem autor aparece com
«—» no lugar de quem confirmou. Um backup **v25** é recusado pelo código anterior
(`UnsupportedNewer`); os exportados antes são v≤24 e restauram sem momentos.

## Recuperação integral

É a cópia diária da base de dados, que inclui as duas tabelas sem alteração ao script.