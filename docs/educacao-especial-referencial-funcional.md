<!--
  NOTA DE INTEGRAÇÃO (não faz parte do documento original)

  Referencial estratégico permanente do Lapispro para a Educação Especial e a
  Inclusão, disponibilizado pelo responsável do produto e integrado na
  documentação a 2026-12-08. O texto abaixo da linha «INÍCIO DO DOCUMENTO
  ORIGINAL» é o original, integral e sem alterações: a numeração EE01–EE24, as
  prioridades, os requisitos, as referências e as limitações são para manter.

  Como ler:
  - É um referencial estratégico, não uma especificação rígida nem uma obrigação
    de implementar tudo.
  - Não regista estado de implementação. Conclusões de auditoria, matriz de
    lacunas, validação legal e decisões de implementação NÃO se escrevem aqui:
    ficam em documentos próprios, referidos em product-direction.md (secção 8).
  - As referências legislativas e externas estão por confirmar em fontes
    oficiais, como o próprio documento diz.
  - Não editar o original. Uma revisão do referencial pelo responsável do
    produto entra como versão nova, datada, preservando esta.
-->

<!-- INÍCIO DO DOCUMENTO ORIGINAL -->

# LAPISPRO — Educação Especial e Inclusão | Referencial funcional

## Missão e orientações
Ajudar o professor a acompanhar alunos, não apenas a preencher documentos. Criar uma área integrada, transversal às turmas, para organização, intervenção, monitorização, colaboração e redução da burocracia. Auditar previamente código, documentação, arquitetura, permissões, testes, PR e roadmap. Reutilizar entidades e serviços; evitar duplicações; preservar compatibilidade, continuidade pedagógica, contextos pessoal/institucional e acumulação de funções.

## Enquadramento legal
Confirmar em fontes oficiais o DL 54/2018 na redação aplicável e a referência, ainda por validar, ao DL 208/2026, incluindo entrada em vigor, disposições transitórias, PDI, Gestor de Apoio à Inclusão, ELAI e EMAEI. Suportar coexistência e transição entre RTP, PEI, PIT e novos instrumentos quando legalmente aplicáveis. Preservar histórico e parametrizar terminologia, medidas e modelos. Cumprir RGPD, legislação nacional, Regulamento Europeu da IA e requisitos de acessibilidade. Não implementar pressupostos legais sem validação.

## Necessidades
Burocracia excessiva, informação dispersa, duplicação, gestão transversal de alunos e apoios, monitorização, recolha de contributos, prazos, relatórios, articulação e continuidade.

## Catálogo funcional
| ID | Área | Funcionalidades | Prioridade |
|---|---|---|---|
| EE01 | Perfil | Função acumulável; atribuição de alunos e responsabilidades; acesso transversal autorizado | P0 |
| EE02 | Painel | Alunos, apoios diários, tarefas, prazos, reuniões, monitorizações, documentos e colaboração pendentes | P0 |
| EE03 | Alunos | Lista transversal; filtros por escola, ciclo, ano, turma, medidas, modalidade, responsáveis, estado e revisão; grupos | P0 |
| EE04 | Ficha individual | Perfil, potencialidades, interesses, barreiras, medidas, objetivos, apoios, avaliação, documentos, evidências e histórico | P0 |
| EE05 | Medidas | Tipo, fundamento, vigência, disciplinas, contextos, estratégias, responsáveis, recursos, objetivos, indicadores e decisões | P0 |
| EE06 | Adaptações curriculares | ACNS/ACS; aprendizagens, objetivos, conteúdos, competências, estratégias, recursos, avaliação e colaboração | P0 |
| EE07 | Adaptações à avaliação | Matriz aluno/turma/disciplina; condições, validade, alertas nas provas; avaliação interna/externa | P0 |
| EE08 | Horários e apoios | Individual, grupo, sala, CAA, colaboração; recorrência, conflitos, alterações, cancelamentos e reagendamentos | P0 |
| EE09 | Diário | Sessões, presença, duração, objetivos, atividades, estratégias, resultados, observações e próximos passos | P0 |
| EE10 | Objetivos | Ponto de partida, meta, prazo, critérios, indicadores, estratégias, responsáveis, evidências e estado | P1 |
| EE11 | Progresso | Evolução qualitativa/quantitativa, gráficos, metas e histórico por objetivo/competência | P1 |
| EE12 | Eficácia | Implementação, eficácia, adequação, fundamentação e revisão das medidas | P1 |
| EE13 | Documentação | RTP, PEI, PIT, PDI e instrumentos aplicáveis; modelos, versões, aprovação, arquivo, importação/exportação | P1 |
| EE14 | Colaboração | Pedidos contextualizados, formulários, prazos, respostas, lembretes, consolidação e histórico | P1 |
| EE15 | Equipas | Sinalizações, processos, responsáveis, tarefas, reuniões, decisões e monitorização institucional | P1 |
| EE16 | Portefólio | Trabalhos, grelhas, produções, autoavaliações e evidências ligadas a objetivos, medidas e intervenções | P1 |
| EE17 | Recursos | Biblioteca pessoal/institucional, estratégias, materiais adaptados, modelos, pesquisa e partilha | P2 |
| EE18 | Agenda | Integrar mecanismos existentes; distinguir tarefas institucionais de lembretes privados | P0 |
| EE19 | Continuidade | Histórico, estratégias eficazes, objetivos, medidas, evidências, recomendações e reatribuição autorizada | P1 |
| EE20 | Aluno/família | Preferências, interesses, objetivos, autoavaliação, contributos, expectativas e partilha controlada | P2 |
| EE21 | Relatórios | Sínteses individuais, por período, objetivos, medidas, intervenções, reuniões, final de ano e transição | P1 |
| EE22 | LIA | Estratégias, objetivos, materiais adaptados, grelhas, sínteses, relatórios, tendências e apoio legislativo | P2 |
| EE23 | Segurança | Autorização granular, isolamento institucional, confidencialidade, auditoria, anexos, exportações e backups | P0 |
| EE24 | Interoperabilidade | Importação/exportação estruturada e integração externa viável e autorizada | P2 |

## Requisitos pedagógicos
- Medidas: coexistência de diferentes níveis; distinguir definição, implementação, eficácia e adequação. Estados: não avaliada, informação insuficiente, eficaz, parcialmente eficaz, sem eficácia demonstrada. Decisões fundamentadas: manter, reformular, reforçar, reduzir, cessar ou propor outra. Nunca decidir automaticamente.
- Objetivos: comunicação, linguagem, leitura, escrita, matemática, autonomia, organização, métodos de trabalho, competências sociais, autorregulação, participação, competências funcionais e transição. Indicadores configuráveis: frequência, percentagem, duração, autonomia, escalas qualitativas, observação e narrativa. Sem quantificação artificial ou pontuação global.
- Diário: objetivo de registo simples em menos de 60 segundos; preenchimento a partir do horário; reutilização de objetivos/estratégias/recursos; registo de grupo com observações individuais; distinguir sessões previstas, realizadas, parciais, ausências e cancelamentos; interface móvel.
- Avaliação: leitura de enunciados, tempo suplementar, sala separada, fases, diversificação, formatos acessíveis, produtos de apoio e outras adaptações autorizadas. Alertas discretos e listas operacionais; distinguir interna/externa.
- Documentação: preenchimento automático, modelos pessoais/institucionais, versões, estados, autores, responsáveis, histórico, validação, Word/PDF e preservação dos aprovados. Aprovação interna não equivale a assinatura eletrónica legal. Produzir documentos a partir dos registos existentes.
- Colaboração: contributos contextualizados de docentes, DT, Educação Especial, equipas, psicólogos e técnicos sobre evolução, estratégias, barreiras, medidas, adaptações e propostas.
- Recursos: organização por necessidades, não por diagnóstico; DUA, pictogramas, rotinas, textos graduados, grelhas, organizadores e modelos; respeitar direitos de autor.
- Continuidade: rever medidas na transição; não renovar indiscriminadamente; não transferir lembretes privados; preservar informação institucional autorizada.

## Fluxo e navegação
Identificação de potencialidades/barreiras → medidas e objetivos → planeamento → intervenção → evidências → monitorização → avaliação colaborativa → revisão → continuidade. Reutilizar informação entre etapas.
Navegação indicativa: visão geral, alunos, horário/apoios, diário, objetivos, monitorização, adaptações à avaliação, processos/documentação, articulação, recursos e relatórios. Preferir separadores e componentes integrados a menus redundantes.

## Contextos e permissões
| Perfil | Acesso |
|---|---|
| Educação Especial | Alunos atribuídos e informação necessária |
| DT | Informação pertinente da turma |
| Docente disciplinar | Medidas, estratégias e adaptações relevantes |
| Equipas de inclusão | Processos abrangidos pelas competências |
| Gestor de Apoio à Inclusão | Processos atribuídos, conforme legislação validada |
| Psicólogos/técnicos | Informação necessária à intervenção autorizada |
| Direção | Informação necessária às competências institucionais |
| Família/aluno | Informação especificamente disponibilizada |
Autorização por instituição, função, atribuição, contexto e finalidade; sem acesso irrestrito por perfil. Contexto pessoal: organização, lembretes privados, modelos, recursos e instrumentos não identificativos. Institucional: processos, medidas, intervenções, documentação, monitorização, articulação e decisões. Contexto pessoal não contorna obrigações de proteção de dados.

## Segurança e privacidade
RGPD, minimização, finalidade, proporcionalidade, fundamento jurídico, conservação, direitos e avaliação de impacto quando exigível; proteção reforçada de menores e categorias especiais; isolamento institucional; autorização no servidor; menor privilégio; verificação de pertença e atribuição; proteção contra manipulação de identificadores; auditoria; encriptação adequada; proteção de anexos, exportações, sessões e backups; revogação de permissões; prevenção de fugas por notificações, emails, pesquisas, relatórios e IA; testes de segurança e isolamento. Ocultar elementos da interface não constitui autorização.

## LIA
Apoiar diferenciação, objetivos, indicadores, grelhas, adaptação de textos/tarefas, materiais, sínteses, relatórios, reuniões, tendências e consulta legislativa fundamentada. Não diagnosticar, determinar medidas, classificar autonomamente, inventar observações ou substituir decisões pedagógicas. Não enviar automaticamente dados sensíveis, identificativos ou documentação clínica. Minimização, pseudonimização quando adequada (não equivale a anonimização), revisão humana, transparência, políticas e contratos aprovados, avaliação do enquadramento no Regulamento Europeu da IA.

## UX e sucesso
Simplicidade, rapidez, mobilidade, flexibilidade, WCAG 2.2 AA como referência, campos essenciais e preenchimento contextual. Sem rankings de professores, alunos, turmas ou instituições; volume de registos não mede qualidade. Medir redução de burocracia, tempo, duplicação e preparação de relatórios; melhoria de organização, consulta, articulação, monitorização, continuidade, evidências, satisfação e acessibilidade.

## Roadmap indicativo
P0: EE01–EE09, EE18, EE23 e compatibilidade legislativa. P1: EE10–EE16, EE19, EE21. P2: EE17, EE20, EE22, EE24. Rever após auditoria; segurança, privacidade e conformidade transversais.

## Referências a verificar
- https://diariodarepublica.pt/
- https://diariodarepublica.pt/dr/legislacao-consolidada/decreto-lei/2018-115654476
- https://www.dge.mec.pt/node/2527
- https://pessoas2030.gov.pt/
- https://www.cnpd.pt/
- https://eur-lex.europa.eu/legal-content/PT/TXT/?uri=CELEX%3A32016R0679
- https://eur-lex.europa.eu/eli/reg/2024/1689/oj
- https://www.reddit.com/r/professoresPT/
- https://www.reddit.com/r/specialed/
- https://www.reddit.com/r/specialed/comments/10rr2ep
- https://www.reddit.com/r/specialed/comments/1amaivl
- https://www.sipe.pt/
- https://www.ablespace.io/
- https://iepprogress.com/
- https://www.aeidh.pt/emaei-equipa-multidisciplinar-de-apoio-a-educacao-inclusiva/
- Inovar: funcionalidades de inclusão e Educação Especial.
Limitações: levantamento qualitativo, sem acesso a grupos privados do Facebook nem testes diretos das plataformas; referências e alterações legislativas carecem de confirmação oficial; validar com docentes portugueses. Referências internacionais são funcionais, não legais.

## Trabalho solicitado ao projeto Lapispro
1. Auditoria EE01–EE24: confrontar com código, documentação, modelos, rotas, permissões, testes, decisões e trabalhos em curso. Não inventar estado.
2. Matriz de lacunas: ID, estado (existente/parcial/inexistente/redundante/desaconselhado), evidência, reutilização, lacuna, solução, prioridade, complexidade, dependências, riscos e critérios de aceitação.
3. Validação legal: legislação vigente, transição e consequências funcionais.
4. Arquitetura: navegação, entidades, relações, serviços, permissões, contextos, integrações, migrações e compatibilidade.
5. Avaliação crítica: valor pedagógico/comercial; eliminar redundâncias e burocracia; simplificar, adiar ou rejeitar propostas quando adequado.
6. Roadmap: épicos, incrementos, dependências, critérios de aceitação, testes, segurança, privacidade, integração e publicação.
7. Produto: designação, posicionamento, público, contextos, diferenciação e âmbito da primeira versão.
8. Validação com docentes: tarefas frequentes, tempo gasto, documentos, lacunas, diferenças institucionais e funcionalidades essenciais.
9. Documentar conclusões nos referenciais persistentes do projeto.
10. Considerar produção, main, PR, versões, auditorias e desenvolvimentos em curso, sem interferências indevidas.

Não alterar automaticamente planos comerciais, contratos, código ou produção nesta etapa. Referencial estratégico, não especificação rígida nem obrigação de implementar tudo. Maximizar valor pedagógico, minimizar burocracia e preservar coerência, segurança e qualidade.
