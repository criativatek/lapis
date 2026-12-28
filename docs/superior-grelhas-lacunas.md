# Grelhas do Ensino Superior — comparação técnica com as grelhas do básico/secundário

## Já existia

Criação e edição de questões com cotação livre e grupo por rótulo; pontuações parciais com estados
distintos (por corrigir, em branco, não aplicável, faltou, dispensado); gravação automática, rascunho no
dispositivo, versão por célula e conflitos explícitos; conferência e transferência para a pauta com
histórico; provas do regime e épocas de exame; fração exata com truncagem a duas casas e mínimos do regime;
proteção das pontuações perante alterações posteriores; Excel da pauta. Qualquer componente do regime
(incluindo trabalhos e apresentações) pode ter grelha.

## Lacunas tratadas

| Lacuna | Solução |
|---|---|
| Reutilizar a estrutura noutra prova, época ou unidade do mesmo docente | Numa grelha sem questões, copia questões, cotações e critérios para o formulário; nada de pontuações nem estudantes; só grava ao guardar |
| Subquestões e subtotais | «Dividir em alíneas» (cada alínea é uma questão; sem hierarquia nova) e subtotais por grupo |
| Critérios de correção | `higher_education_grid_items.criterion_note` |
| Exportação | CSV e XLSX (`GridSheet` + `HigherEducationGridFileWriter`), sobre os mesmos valores da conferência |
| Impressão | `GridPrint.vue` com `PrintableDocument`, em blocos de 12 questões |
| Comentários por estudante | Cifrados e com versão própria; atrás de `lapis.higher_education.grid_comments`, desligado por omissão |

Cópia de segurança: esquema 60 (`docs/backup-schema.md`).

## Limites atuais

Sem importação de pontuações por ficheiro nem estatística por questão.
