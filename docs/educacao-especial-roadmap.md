# Educação Especial e Inclusão — primeira versão e roadmap

Documento de trabalho da E13, pedido pelo
[referencial funcional](educacao-especial-referencial-funcional.md) («Trabalho solicitado», pontos 5 a
7). Assenta na [matriz de lacunas](educacao-especial-matriz-de-lacunas.md), na
[validação legislativa](educacao-especial-validacao-legislativa.md) e na
[arquitetura proposta](educacao-especial-arquitetura.md). O que precisa de aprovação está em
[decisões a aprovar](educacao-especial-decisoes.md).

**Estatuto: incrementos A a E APROVADOS a 2026-12-09** e em implementação, com os ajustamentos de
[decisões aprovadas](educacao-especial-decisoes.md#decisões-aprovadas): a área chama-se
«Acompanhamento» e tem entrada própria na navegação (D10); os professores da turma conhecem os apoios,
medidas, estratégias e adaptações que lhes dizem respeito (D7); a revisão das medidas distingue
implementação, eficácia, adequação e decisão (D11). Os incrementos F a K continuam por aprovar. A
publicação de qualquer incremento exige autorização própria.

Data: 2026-12-09.

---

## 1. Avaliação crítica do referencial

O referencial tem 24 áreas e marca onze como P0. Confrontadas com o código:

- **O valor diário está em quatro coisas:** saber quem acompanho (EE01, EE03), ver o essencial de cada
  aluno (EE04), ter os apoios no horário (EE08) e registar a sessão em segundos (EE09). O resto dos P0
  ou é consequência destas (EE02 Painel, EE18 Agenda) ou é transversal (EE23).
- **Metade do que o referencial pede sobre medidas já existe** (EE05, EE12): tipo, fundamento,
  estratégia, objetivo, vigência, estado, revisão com apreciação. Faltam pormenores baratos.
- **As adaptações à avaliação (EE07) são o ganho mais barato de todos:** já estão registadas como
  medidas; falta mostrá-las onde fazem falta, no momento de avaliar.
- **A documentação (EE13) é onde o risco é maior e a pressa menor:** a lei mudou, a regulamentação
  falta, e produzir documentos antes de haver registos é a burocracia que o referencial quer evitar.
- **Simplificar:** EE06 (texto por secções, não um planeador curricular), EE18 (integrar, sem motor de
  tarefas), EE17 (etiquetas na biblioteca existente, sem repositório de ficheiros).
- **Adiar:** EE15 (equipas), a colaboração entre contas de EE14, EE16 com ficheiros, EE20, EE24 — por
  dependerem de funções profissionais por definir, de uso institucional real ou de decisões de
  conservação.
- **Não fazer nesta fase:** EE22 sobre dados de Educação Especial.

## 2. A primeira versão recomendada

**«Acompanhamento individual»: saber quem acompanho, ter os apoios no horário e registar cada sessão
em segundos — sem turmas fictícias.**

É a menor versão que um docente de Educação Especial usaria todos os dias, e a que prova a peça
central da arquitetura (o acompanhamento) antes de se construir sobre ela.

| Inclui | Não inclui |
|---|---|
| Acompanhamentos: criar, terminar, listar (EE01) | Papéis profissionais, equipas, sinalizações |
| Alunos acompanhados no diretório existente (EE03) | Leitura de resultados e registos das turmas alheias |
| Página do aluno com o essencial: identificação, medidas ativas, adaptações, apoios, diário (EE04) | Objetivos com indicadores (EE10, EE11) |
| Apoios do horário com participantes, modalidade e local (EE08) | Conflitos entre horários de docentes ou do aluno |
| Sessão com presença e nota por aluno, estado parcial, motivo de não realização (EE09) | Documentos RTP/PEI/PIT/PDI (EE13) |
| Blocos no Painel: alunos, apoios de hoje, revisões a vencer (EE02, EE18) | Anexos, portal de família, IA, integrações |
| Segurança: política única, matriz de rotas, auditoria, cifra, exportação e encerramento (EE23) | Medidas ancoradas fora da turma |

Funciona por inteiro numa **conta pessoal**, que é onde há utilização real; numa **instituição**
funciona com atribuição pelo responsável.

**Critério de sucesso** (o do referencial): a partir da agenda do dia, registar uma sessão realizada
com todos presentes custa um toque e nenhum campo obrigatório; uma falta ou uma nota individual custa
mais um toque cada. Mede-se o tempo, não o volume de registos.

## 3. Incrementos

Cada incremento é uma PR coerente, com testes, e pode ser publicado sozinho.

### A. Enquadramento legal de 2027 — **independente da Educação Especial e com prazo**

O Decreto-Lei n.º 208/2026 produz efeitos a **1 de janeiro de 2027** e altera as listas de medidas que
as Estratégias e Medidas já usam. Não é uma funcionalidade nova: é manter correto o que existe.

- Nova versão do enquadramento, aplicável a partir de 2027-01-01; a de 2018 fica histórica.
- Listas de medidas por versão; códigos distintos para a mesma designação em níveis diferentes.
- Corrigir os dois sítios que resolvem o regime pela data de hoje em vez da data de início da medida.
- Não se re-enquadram medidas existentes: a história legal não se reescreve.
- **Depende de:** leitura final do diploma por quem valida; decisão sobre a apresentação das medidas
  em curso na passagem de ano civil.
- **Aceitação:** uma medida iniciada em dezembro de 2026 mantém o enquadramento de 2018; uma iniciada
  em janeiro de 2027 usa o novo; o Mapa de Medidas mostra cada uma com o seu.

### B. Melhorias baratas no que existe — sem estrutura nova

- **Correção:** uma medida de grupo deixa de aparecer, no relatório individual e na «Evolução do
  aluno», a alunos que não pertencem ao grupo.
- **Fim de vigência** de uma medida editável no formulário.
- **Decisão na revisão** (manter, reformular, reforçar, reduzir, cessar, propor outra), opcional e
  nunca automática (EE12).
- **Adaptações à avaliação à vista** (EE07): aviso discreto no elemento de avaliação e na grelha
  («N alunos com adaptações») e lista operacional da turma, derivados das medidas existentes.
- **Aceitação:** medida concluída ou suspensa não aparece no aviso; medida de grupo só nos seus
  participantes; escolher «cessar» não muda o estado da medida; número de consultas constante.

### C. Acompanhamento — a espinha (requer aprovação da arquitetura)

- Acompanhamento com início, fim, autor e tipo de responsabilidade; política de aluno única.
- Aluno sem inscrição na conta pessoal; diretório «turmas ∪ acompanhamentos».
- Página do aluno em modo de consulta, com o separador do acompanhamento.
- Auditoria, exportação, restauro, encerramento de conta e limite do plano.
- **Aceitação:** sem atribuição nem turma, todas as rotas do aluno respondem como «não existe»;
  terminar corta o acesso no pedido seguinte; um professor com turmas e acompanhamentos vê ambos sem
  trocar de conta; um teste de guarda classifica todas as rotas com dados de aluno.

### D. Apoios e diário (EE08, EE09)

- Participantes, modalidade e local nos apoios do horário.
- Sessão com presença (presente, falta, parcial) e nota por aluno, motivo de não realização, próximos
  passos, ligação opcional a medidas ativas.
- Sessões com participantes passam a história do acompanhamento.
- Interface móvel em primeiro lugar.
- **Aceitação:** o critério de sucesso de 2; um aluno que sai do apoio fica nas sessões anteriores e
  não nas seguintes; encerrar a conta do autor não elimina sessões com participantes.

### E. Painel e agenda (EE02, EE18)

- Blocos «alunos que acompanho», «apoios de hoje» e «revisões a vencer», atrás do módulo.
- Um docente sem turmas vê um Painel útil.
- **Aceitação:** nenhum bloco mostra um aluno sem acompanhamento ou turma; um apoio aparece uma só vez
  no dia; custo de consultas constante.

**A primeira versão é C + D + E.** A e B são anteriores e independentes.

### Depois da primeira versão (ordem indicativa)

| Incremento | Conteúdo | Depende de |
|---|---|---|
| F. Medidas no acompanhamento | Medida ancorada no acompanhamento, sem turma; responsáveis | C; regra de partilha com a turma |
| G. Continuidade | Síntese de transição; «medidas do ano anterior por rever», com decisão expressa | B, F |
| H. Objetivos e progresso | Objetivo com indicador de lista curta e observações datadas; bloco na «Evolução do aluno» | C; enquadramento jurídico |
| I. Articulação pessoal | «Necessidade de articulação»: texto preparado e registo do seguimento | C |
| J. Documentos | Tipo «documento do aluno»; secções alimentadas pelos registos; instrumentos por versão legal | A, F, H; regulamentação e validação jurídica |
| K. Instituição a sério | Delegação da competência de atribuir; regra de leitura alargada; colaboração entre contas | Uso institucional real; funções profissionais |

## 4. Transversal a todos os incrementos

- **Testes:** isolamento entre organizações, matriz de rotas por relação com o aluno, exportação e
  restauro com ficheiros anteriores, encerramento de conta. As migrações e os testes de isolamento
  correm também em MySQL.
- **Privacidade:** nenhum campo clínico; campos novos de texto sensível cifrados; nada em emails,
  notificações, pesquisa ou IA; avaliação de impacto antes de qualquer dado de saúde.
- **Publicação:** cada incremento com migração aditiva e reposição só de código; nenhuma
  funcionalidade da E13 é publicada sem autorização própria.
- **Planos:** sem alteração; piloto por concessão à organização.

## 5. Produto

- **Designação de trabalho:** «Acompanhamento» — descreve o que o professor faz, serve a Educação
  Especial sem a nomear como um módulo à parte, e serve também o diretor de turma ou o professor de
  apoio.
- **Público da primeira versão:** docentes de Educação Especial e de apoio com conta pessoal.
- **Diferenciação:** o registo diário custa segundos e os documentos saem do que já foi registado;
  sem rankings, sem pontuações globais, sem decisões automáticas.
- **Fora do âmbito:** plataforma oficial do processo do aluno, substituto do sistema de gestão da
  escola, repositório clínico.

## 6. Validação com docentes

Pedida pelo referencial (ponto 8) e **por fazer**. Antes de fechar a especificação do incremento D:

1. Que tarefas se repetem todos os dias e quanto tempo levam.
2. Como é hoje registada uma sessão de apoio, e onde.
3. Que documentos são pedidos, por quem, e com que frequência.
4. Quantos alunos e quantos apoios por semana tem uma carteira típica.
5. O que muda de escola para escola.
6. O que seria suficiente para usar a aplicação todos os dias, e o que seria só «bom de ter».

Um protótipo navegável do registo da sessão no telemóvel é a melhor forma de fazer estas perguntas.
