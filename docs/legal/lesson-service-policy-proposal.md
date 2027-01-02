# Proposta — atualização da Política de Privacidade e do Acordo (serviço letivo)

**Estado:** PROPOSTA DE REDAÇÃO PARA REVISÃO. Não é texto aprovado, não altera `LegalDocuments`,
e **nenhum fundamento jurídico aqui é dado como validado**. Onde falta decisão de quem tem
competência, está marcado **[A VALIDAR]**. Nada disto bloqueia o desenvolvimento nem os testes:
as chaves `LAPIS_LESSON_NOT_HELD_ENABLED` e `LAPIS_STRIKE_ADHESION_RECORDING` ficam desligadas
em produção até esta validação.

Complementa `docs/legal/strike-adhesion-proposal.md` (comportamento da especificação da greve).

## 1. O que a funcionalidade faz (factos, para a redação)

1. O professor pode registar que uma aula prevista **não se realizou**, escolhendo uma **causa**
   entre opções fechadas: greve; escola sem condições de funcionamento; encerramento por mau tempo;
   problema nas instalações; razão organizacional da escola; outra causa (com descrição breve).
2. Se a causa for **greve**, o professor **pode** (facultativo) especificar «Aderi à greve» ou
   «Não aderi à greve». Registar só «Greve» é o normal e não implica nenhuma das duas. A
   aplicação **nunca infere** a especificação nem a atribui a outro professor.
3. A **causa** descreve o que aconteceu à turma e é lida pelos professores com acesso à turma
   (incluindo em relatórios agregados: «Greve: 2»). A **especificação**, a **descrição de «outra
   causa»** e a **categoria de ausência do professor** só são lidas por quem as registou.
4. Observadores da turma não registam nem alteram resultados.
5. A especificação não vai para a auditoria, para pesquisas, para painéis, para relatórios da
   turma, nem para os assistentes de IA.
6. A **exportação pessoal** (restaurável) contém por inteiro o que o utilizador registou; o que um
   colega reservou viaja no valor válido menos específico («Outro», sem especificação,
   «Reservado»), para o ficheiro continuar restaurável sem entregar o dado. Não é um backup
   integral: esse é a cópia diária da base de dados, só da operação.
7. O relatório pessoal «Serviço letivo» mostra ao professor as causas e a especificação que
   **ele** registou.
8. **Correções.** Quem registou um resultado pode corrigi-lo (a causa, a especificação facultativa,
   a descrição, o motivo da ausência; e trocar «Professor ausente» por «Aula não realizada» e
   vice-versa). Nunca de ou para «Lecionada» nem «Turma noutra atividade letiva» (alteraria a
   numeração e o planeamento). Cada correção guarda **quem**, **quando**, os **valores anteriores e
   novos** e um **motivo em texto livre curto** (3 a 200 carateres), pedido ao professor.
9. **Visibilidade do histórico.** O histórico (que inclui valores reservados e o motivo textual)
   só é lido por quem tem a leitura do dado original (o titular do registo). Não vai para a
   auditoria geral (esta leva só o resultado e a causa, que são da turma), nem para relatórios,
   pesquisas, painéis ou assistentes de IA.
10. **Correção administrativa excecional.** Se o titular deixou de pertencer à turma, a direção da
    instituição (a competência que já tem para as retificações) pode corrigir **apenas a causa**,
    com motivo. Não lê a especificação, a descrição nem o histórico, e não declara nada em nome de
    um professor. O único professor que ficou **não** recebe esta competência por o ser.
11. **Exportação pessoal vs. backup operacional.** A exportação que o professor descarrega
    (`scope: personal`) leva o que ele registou, incluindo o **histórico das suas correções**; o
    dado reservado de colegas viaja reduzido e o histórico dos colegas não viaja. Não é um backup
    integral: esse é a cópia diária da base de dados, só da operação, que guarda tudo.
12. **Restauro.** Restaura-se acrescentando (nunca sobrescreve), sem duplicar correções, sem
    reclamar a autoria de quem não é a conta que importa.

## 2. Redação

O texto em vigor está em `LegalDocuments`. Orientação interna: documentação privada.

## 3. Alterações de código que acompanham a publicação (na mesma alteração)

1. `LegalDocuments`: os dois textos e as duas datas.
2. `LessonOutcomeLegalTest`: passa a fixar os novos campos aceites pelo pedido
   (`cause`, `situation`, `cause_note`, `retroactive`) e a nova redação, em vez de exigir que o
   pedido só tenha `outcome`, `reason`, `note` — hoje esses campos só entram nas regras com
   `lapis.lesson_not_held_enabled` ligada, precisamente para este teste continuar a ser o guarda
   da publicação do texto.
3. Ligar `LAPIS_LESSON_NOT_HELD_ENABLED` e, só depois, `LAPIS_STRIKE_ADHESION_RECORDING`.

## 3b. Estado do texto e da vigência (0.187.x)

O texto concreto desta proposta está em `LegalDocuments` (Política: «Dados do professor», «Dados dos alunos», «Durante quanto
tempo», «Os seus direitos»; Acordo: «Objeto, duração e natureza do tratamento»), com o `LessonOutcomeLegalTest` alterado na mesma
alteração. **Está pronto mas NÃO publicado**, e a vigência funciona assim:

- A versão tem a sua **própria data**, `lapis.legal.lesson_service_effective_from` (`LAPIS_LEGAL_LESSON_SERVICE_DATE`), **vazia
  por defeito**. Definir essa data é o ato deliberado de publicar. Sem data — ou com uma data futura, inválida ou inexistente — os
  dois documentos mostram o **texto anterior com a data anterior** (2026-09-15); a partir da data chegada mostram o texto novo
  **com essa data**. O texto novo nunca aparece sob uma data antiga, e nenhuma frase ou secção anterior é removida.
- **Aviso prévio, como a Política promete** («avisar através da aplicação ou por email antes de produzir efeitos»): a versão é
  **anunciada na aplicação 7 dias antes da data** (`PrivacyVersion::ADVANCE_NOTICE_DAYS`). Durante o anúncio a faixa não
  bloqueante diz «A partir de <data> … passam a descrever …» e dá a ler a versão que vem (`/privacidade?versao=proxima`,
  `/tratamento-de-dados?versao=proxima`, marcadas «versão que entra em vigor em …»); a página em vigor diz que vem uma versão
  nova. Na data, os documentos passam a ser os novos e a faixa diz «Atualizámos …». Quem fechar a faixa durante o anúncio não a
  volta a ver na data (`PrivacyVersion::noticeAt`). **Fechar o aviso não é aceitar** — a Política informa; não se aceita.
- Os **Termos** não mudam (hash fixado em teste) e a aceitação já dada (`users.terms_version`, registada na criação da conta) **não
  é alterada nem presumida**: nada se regista como aceite em nome de ninguém. **Decisão do responsável (2026-11-02):** manter os
  mecanismos de aceitação existentes, sem fluxo de reaceitação, por não ter sido identificada obrigação concreta que o exija —
  a alteração descreve um tratamento novo de dados operacionais do próprio professor e dos factos da escola, com as mesmas
  finalidades e o mesmo fundamento contratual já descritos; a aplicação continua a informar, não a presumir aceitação.

Orientação interna: documentação privada.
