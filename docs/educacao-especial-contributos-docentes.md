# Educação Especial e Inclusão — contributos de docentes

Registo permanente dos contributos recebidos diretamente de docentes sobre o seu trabalho
quotidiano. Complementa o [referencial funcional](educacao-especial-referencial-funcional.md), que
não é alterado, e alimenta o [roadmap](educacao-especial-roadmap.md).

Cada contributo tem três partes, que se mantêm separadas:

| Parte | O que é |
|---|---|
| **Contributo** | O que a docente disse, registado de forma anonimizada. Não se reescreve nem se interpreta. |
| **Decisão do responsável do produto** | O que foi aprovado a partir do contributo. |
| **Proposta de implementação** | Como se pensa responder, no código e no roadmap. Pode mudar. |

Os contributos são anonimizados: não se regista o nome, a escola nem qualquer dado de alunos.

---

## Contributo 1 — professora de Educação Especial (recebido a 2026-12-09)

Primeiro contributo direto, fundamentado nas necessidades reais do trabalho quotidiano de uma
professora de Educação Especial.

### 1.1 Contributo

**Perfil individual do aluno**

- Identificação, ano, turma e contactos dos encarregados de educação.
- Terapias e intervenções técnicas.
- Atividades extraescolares e interesses.
- Horário individual completo.
- Resumo discreto da condição e das necessidades do aluno.
- Medidas universais, seletivas e adicionais.
- Resumo das adaptações necessárias em aula.
- Mapa de adaptações ao processo de avaliação.

**Documentação**

- Consulta rápida de RTP, PEI, PIT e PDI, conforme o regime aplicável.
- Armazenamento de documentação pedagógica e relatórios de diagnóstico.

**Caderneta interna**

- Anotações rápidas sobre conquistas e dificuldades, úteis aos profissionais que acompanham o aluno.

**Sumários e intervenções**

- Registo das sessões de acordo com o horário.
- Etiquetas predefinidas e personalizáveis para atividades recorrentes.
- Avaliação qualitativa do desempenho e do progresso em cada sessão.
- Comentários complementares.

**Recursos**

- Biblioteca pessoal de recursos e estratégias.
- Organização por áreas e necessidades.
- Partilha rápida com professores das disciplinas.

**Monitorização**

- Notificações automáticas para avaliação e revisão das medidas.
- Ligação direta ao registo ou documento a avaliar.
- Produção de sínteses de avaliação com base nos sumários e nas apreciações das sessões.

A professora destacou expressamente a **produção de sínteses** como uma funcionalidade de grande
importância.

**Identificação de necessidades**

- Alertas e pedidos de observação ou consultoria enviados pelos professores titulares e diretores de
  turma aos professores de Educação Especial.

**Assistente especializado**

- Possibilidade futura de obter respostas sobre Educação Especial, considerando a legislação e os
  procedimentos do respetivo agrupamento.

### 1.2 Decisões do responsável do produto (2026-12-09)

1. **Sínteses de avaliação passam a P0**: são essenciais à primeira versão pedagogicamente completa do
   Acompanhamento. Primeira versão **sem IA**, sobre o motor de relatórios existente, editável e
   validada pelo profissional; não inventa observações, não tira conclusões que os registos não
   sustentem e não confunde frequência das intervenções com eficácia das medidas.
2. **Medidas independentes da turma** (em curso) cobrem também: adaptações necessárias em aula; mapa de
   adaptações ao processo de avaliação; âmbito por disciplina e contexto; responsabilidades; vigência e
   datas de revisão; avisos contextualizados de avaliação e revisão; consulta rápida pelos professores
   autorizados. Um só sistema de medidas.
3. **Objetivos individuais**: qualitativos e quantitativos, situação inicial, resultado pretendido, prazo,
   estratégias, indicadores, apreciações de progresso, evidências e observações, revisão. Distinguem
   autonomia, necessidade de apoio, desempenho e evolução. Sem quantificação artificial. Preparados para
   a ligação a atividades e sessões do Diário.
4. **Diário com etiquetas**: biblioteca personalizável de atividades e estratégias frequentes, várias por
   sessão, favoritos, associação aos objetivos, sumário editável gerado das seleções **sem IA**,
   apreciação qualitativa por aluno e comentários. Integrada no Diário existente (sem segundo mecanismo
   de sumários), mantendo o registo habitual em menos de 60 segundos e sem obrigar a avaliar todos os
   objetivos em todas as sessões.
5. **Ficha individual e horário do aluno** sobem de prioridade: visão transversal, dentro das permissões,
   com a informação essencial, ano e turma, contactos autorizados dos encarregados de educação,
   potencialidades e interesses, atividades extraescolares, medidas e adaptações, objetivos, horário
   curricular, apoios, outros compromissos, Diário e evolução; deteção de conflitos de horário. Sem
   diagnósticos, relatórios médicos nem campos de saúde nesta fase; terapias e intervenções técnicas são
   tratadas pela sua finalidade e sensibilidade, porque podem revelar dados de saúde.
6. **Caderneta pedagógica partilhada** antecipada no roadmap: anotações rápidas de conquistas,
   dificuldades, estratégias úteis e observações, com autoria, data, contexto e permissões; distinta do
   Diário e dos lembretes pessoais; nunca disponível automaticamente a todos os professores. Depois dos
   incrementos de medidas, objetivos, Diário e sínteses.
7. **Banco de recursos e estratégias** (EE17) parcialmente antecipado: pessoal e institucional,
   organizado por competências, áreas e necessidades pedagógicas — nunca só por diagnóstico —, favoritos,
   reutilização e partilha contextual. Sem armazenamento generalizado de anexos.
8. **Pedidos de colaboração** (E14) antecipados: observação, consultoria, apoio, colaboração e apreciação
   de necessidades, encaminhados por titulares e diretores de turma aos profissionais competentes;
   distintos dos procedimentos legais de identificação; sem chat genérico.
9. **Documentação oficial**: sobe a prioridade da consulta de documentos pedagógicos existentes,
   distinguindo consulta e armazenamento, elaboração automática e documentação clínica. Antes de
   qualquer anexo: autorização, armazenamento, auditoria, conservação, exportação e recuperação
   definidos. **Sem relatórios médicos nesta fase.**
10. **Assistente de Inclusão (LIA)**: registado como evolução futura — legislação, procedimentos e
    orientações do agrupamento, documentos autorizados, estratégias, circuitos de encaminhamento —,
    distinguindo legislação geral de procedimentos próprios. **Não se implementa nesta fase**; a IA não é
    reativada; nada clínico ou sensível segue para fornecedores externos; sem diagnósticos nem decisões
    pedagógicas autónomas.

### 1.3 Proposta de implementação

| Necessidade do contributo | Onde fica no roadmap | Observações |
|---|---|---|
| Medidas, adaptações em aula, mapa de adaptações à avaliação | Medidas do aluno (em curso) | Sobre Estratégias e Medidas; leitura por papel já definida (D6, D7). |
| Objetivos | Objetivos individuais | Ligação às sessões preparada desde o início. |
| Sumários por horário, etiquetas, apreciação por sessão, comentários | Diário com etiquetas | O registo por horário já existe (0.230.0); acrescentam-se etiquetas e apreciações. |
| Sínteses de avaliação | Monitorização e sínteses (P0) | Motor de relatórios existente; sem IA. |
| Notificações para revisão com ligação direta | Monitorização e sínteses | Primeiro como pendências no Painel e na visão geral (já existem para medidas); avisos ativos depois. |
| Perfil individual e horário completo | Ficha e horário do aluno | Reutiliza turmas, horários, apoios e caracterização; contactos de encarregados de educação só com fundamento e permissões definidos. |
| Terapias e intervenções técnicas | Ficha e horário do aluno | Como compromissos do horário com finalidade descrita em termos pedagógicos; nunca como dado clínico. |
| Caderneta interna | Caderneta partilhada | Depois das sínteses. |
| Biblioteca de recursos e estratégias | Recursos (EE17) | Evolução da biblioteca pedagógica existente; as etiquetas do Diário são o primeiro passo. |
| Pedidos de observação e consultoria | Pedidos de colaboração (E14) | Sobre acompanhamentos e atribuições. |
| RTP, PEI, PIT, PDI — consulta | Documentação | Depois de definidas as regras de anexos. |
| Relatórios de diagnóstico | — | Fora desta fase (documentação clínica). |
| Assistente especializado | LIA — Inclusão | Evolução futura; não se implementa nesta fase. |

### 1.4 Estado (2026-12-10)

Os passos 1 a 7 do [ajustamento do roadmap](educacao-especial-roadmap.md) estão implementados em `main`, da
0.233.0 à 0.238.0. **Ainda não estão disponíveis a utilizadores reais**: o módulo «Acompanhamento» está fora
dos planos e só se abre por concessão.

| Passo | Versão | Onde |
|---|---|---|
| 1. Medidas e adaptações independentes da turma | 0.233.0 | [domain-model §10.14](domain-model.md) |
| 2. Objetivos individuais | 0.234.0 | §10.15 |
| 3. Diário com etiquetas | 0.234.0 | §10.16 |
| 4. Sínteses de avaliação (sem IA) | 0.235.0 | §10.17 |
| 5. Ficha individual e horário do aluno | 0.236.0; perfil pedagógico, atividades externas e horário curricular na 0.238.0 | §10.18, §10.20 |
| 6. Continuidade pedagógica | 0.237.0; regras de continuidade na 0.238.0 | §10.19 |
| 7. Caderneta partilhada, pedidos de colaboração e recursos | 0.238.0 | §10.22–§10.24 |

Do contributo ficam por fazer: os contactos dos encarregados de educação (proposta em §10.20), as terapias e
intervenções técnicas (só preparadas), os avisos ativos de revisão, a consulta de documentos oficiais e os
relatórios de diagnóstico (fora desta fase) e o assistente especializado (evolução futura).

---

## Contributo 2 — validação experimental (recebido a 2026-12-12)

Dificuldades encontradas por uma professora de Educação Especial em validação experimental do módulo
«Educação Especial e Inclusão», numa conta pessoal, ao usá-lo no seu trabalho.

### 2.1 Contributo

1. **Responsabilidades múltiplas.** O mesmo profissional pode ter mais de uma responsabilidade para com o
   mesmo aluno — por exemplo, coadjuvação e apoio direto. A aplicação só deixava escolher uma por
   acompanhamento, o que levava a pensar em criar dois acompanhamentos do mesmo aluno.
2. **Perda de texto por guardar.** Ao escrever num formulário da área e carregar em «Novidades», a página
   mudou sem aviso e o texto perdeu-se.
3. **Horários e apoios.** Marcar um apoio a um aluno acompanhado que não tem turma com a professora não era
   intuitivo: o diálogo é o das «outras atividades» do Horário geral, e o título, a descrição e a ordem dos
   campos escondiam essa possibilidade.
4. **Medidas e adaptações.** O separador lista as medidas, mas não deixava começar uma: era preciso saber
   que o registo se faz na ficha de cada aluno.

### 2.2 Decisões do responsável do produto (2026-12-12)

As quatro intervenções foram aprovadas.

1. **Responsabilidades múltiplas no mesmo acompanhamento** (por exemplo, coadjuvação e apoio direto). Nunca
   obrigar a criar dois acompanhamentos do mesmo aluno. Distinguir as responsabilidades do profissional das
   **modalidades dos apoios**. Avaliar o efeito nos pedidos de colaboração, nos profissionais competentes,
   nos horários, nas pendências, nas salvaguardas e no restauro. Preservar os dados e os históricos.
2. **Proteção de alterações por guardar** nos formulários de Educação Especial e Inclusão, reutilizando o
   mecanismo que já existe noutras áreas. Não criar um mecanismo paralelo.
3. **Diálogo de apoios adaptado** quando aberto a partir de Educação Especial e Inclusão, para ser intuitivo
   criar apoios de alunos acompanhados sem turma. Reutilizar o mecanismo existente.
4. **«Medidas e adaptações» com uma ação para registar uma medida por aluno**, reutilizando o formulário da
   ficha individual.

As sugestões de docentes tratam-se em intervenções próprias, sem alterar planos nem concessões.

### 2.3 Implementação

| Dificuldade | Resposta | Onde |
|---|---|---|
| 1. Responsabilidades múltiplas | Um acompanhamento passa a ter uma ou mais responsabilidades, escolhidas por caixas de verificação ao criar, ao atribuir numa instituição e nas condições do acompanhamento; tem de haver pelo menos uma. São as do profissional para com o aluno — a modalidade continua a escolher-se em cada apoio do horário. Um pedido de colaboração chega a quem acompanha hoje o aluno com essa responsabilidade entre as suas, e já não se cria um segundo acompanhamento do mesmo aluno pelo mesmo profissional no mesmo período. Os acompanhamentos existentes mantêm a sua responsabilidade e o histórico. | [domain-model §10.11](domain-model.md) |
| 2. Perda de texto por guardar | A guarda de alterações por guardar das Aulas e Sumários (`useUnsavedChangesGuard`) e o seu diálogo «Tens alterações por guardar» passam a servir a aplicação inteira: cada formulário da área regista-se (`useUnsavedForms`) e uma só guarda, no esqueleto da aplicação, responde por todos. Sair com um formulário mexido — por uma ligação ou menu (incluindo «Novidades», o seletor de organização e o menu do telemóvel), pelo «voltar» do browser, ou fechando ou recarregando o separador — pergunta primeiro; fechar um diálogo ou cancelar uma edição com texto mexido também. Um formulário intacto não avisa; depois de gravar, também não. | [domain-model §10.12](domain-model.md) («Alterações por guardar») |
| 3. Horários e apoios | Aberto de «Horários e apoios», de «Apoios por agendar» ou da ficha do aluno («Marcar apoio»), o diálogo apresenta-se como «Novo apoio»: os alunos que a professora acompanha vêm primeiro, à vista e com um toque cada — tenham ou não turma com ela —, depois a modalidade do apoio, o dia e as horas, o local e a vigência; o que é do Horário geral (nome no horário, turma, numeração) fica em «Mais opções», com o nome já preenchido. É o mesmo componente, com o mesmo pedido e as mesmas regras; no Horário geral o diálogo não mudou. | [domain-model §10.12](domain-model.md) («O diálogo dos apoios») |
| 4. Medidas e adaptações | O separador tem a ação «Registar medida»: escolhe-se o aluno entre os acompanhados hoje (com um só, vai direto) e abre-se o formulário de sempre, o das medidas da ficha do aluno, que volta ao separador depois de gravar. Quem pode registar continua a ser decidido pelo servidor. | [domain-model §10.14](domain-model.md) («Onde se regista») |

### 2.4 Estado (2026-12-13)

As quatro dificuldades estão respondidas: as dificuldades 2, 3 e 4 na **0.245.0** e a dificuldade 1 na
**0.246.0**.
