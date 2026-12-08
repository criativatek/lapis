# Educação Especial e Inclusão — decisões a aprovar

Documento de trabalho da E13. Reúne as decisões do responsável do produto de que dependem a
[arquitetura](educacao-especial-arquitetura.md) e o [roadmap](educacao-especial-roadmap.md). Os factos
em que assentam estão na [matriz de lacunas](educacao-especial-matriz-de-lacunas.md) e na
[validação legislativa](educacao-especial-validacao-legislativa.md).

**Estatuto: POR DECIDIR.** Cada decisão traz uma recomendação; nenhuma está aprovada. Quando for
aprovada, regista-se em [product-direction.md](product-direction.md) (secção 8) como «Decidido», e só
então se implementa.

Data: 2026-12-09.

---

## Como ler

| Marca | Significado |
|---|---|
| **Bloqueia** | Sem esta decisão, o incremento indicado não começa. |
| **Condiciona** | O incremento começa, mas a decisão muda o seu desenho. |
| **Pode esperar** | Só é precisa para incrementos posteriores à primeira versão. |

## Decisões

### D1. Enquadramento legal de 2027 nas Estratégias e Medidas — **Bloqueia o incremento A; tem prazo**

O Decreto-Lei n.º 208/2026 produz efeitos a 1 de janeiro de 2027 e altera as listas de medidas. A
aplicação usa hoje o catálogo de 2018.

- **Recomendação:** autorizar o incremento A como trabalho próprio, antes e independentemente da
  Educação Especial, com a leitura final das listas por quem valida.
- **Se nada se fizer:** a partir de janeiro, as medidas novas continuam a ser registadas com as
  designações e os níveis de 2018.

### D2. A espinha: o acompanhamento — **Bloqueia C, D e E**

Aprovar que o acesso a um aluno passe a ter uma segunda origem, o acompanhamento (ligação
profissional–aluno com início, fim, autor e tipo de responsabilidade), reutilizando o aluno existente,
em vez de papéis profissionais ou de turmas de apoio.

- **Recomendação:** aprovar.
- **Alternativas rejeitadas na análise:** turma de apoio como contentor (obriga a turma e disciplina
  fictícias); papel «docente de Educação Especial» no utilizador (acesso por perfil, que o referencial
  proíbe); segunda entidade de aluno (duplicação).

### D3. Aluno sem turma na conta pessoal — **Bloqueia C**

Permitir criar um aluno diretamente num acompanhamento, sem inscrição numa turma, contando para o
limite de alunos ativos do plano.

- **Recomendação:** aprovar.

### D4. Identificação do aluno acompanhado numa conta pessoal — **Bloqueia C**

O referencial reserva o contexto pessoal a «instrumentos não identificativos». As contas pessoais já
guardam hoje alunos identificados das turmas do professor.

- **Opções:** (a) nome, como nas turmas; (b) só pseudónimo ou iniciais, à escolha do professor, com o
  nome opcional; (c) só pseudónimo, sem campo de nome.
- **Recomendação:** (b) na primeira versão, sem qualquer campo clínico, e com a questão jurídica
  fechada antes de se alargar.

### D5. Quem atribui um acompanhamento numa instituição — **Condiciona C**

- **Recomendação:** o responsável da organização, num único ponto de decisão, delegável mais tarde
  quando as funções profissionais forem definidas. O profissional nunca pesquisa alunos da
  organização.
- **A decidir mais tarde:** a quem se delega (coordenação da equipa multidisciplinar, por exemplo).

### D6. O que lê quem acompanha um aluno de turmas alheias — **Condiciona C**

- **Recomendação para a primeira versão:** identificação mínima, turma e ano; medidas ativas e
  adaptações à avaliação; e o que o próprio regista. Resultados, registos, comentários e caracterização
  escritos pelos professores da turma **não**.
- **A decidir mais tarde:** que mais se abre, por tipo de informação, e com que consentimento.

### D7. O que os professores da turma veem do acompanhamento — **Condiciona D**

- **Recomendação para a primeira versão:** nada, salvo que o aluno tem um apoio em determinado horário
  (sem conteúdo). A partilha de conteúdo fica para a regra de colaboração.

### D8. Titularidade do diário de intervenção — **Bloqueia D**

- **Recomendação:** uma sessão com alunos é história do acompanhamento, com autor, e não é eliminada
  com a conta do autor. Numa instituição pertence à instituição; numa conta pessoal, ao professor.
  Notas privadas do professor continuam privadas e nunca se transferem.

### D9. Texto sensível — **Condiciona C e D**

- **Recomendação:** nenhum campo clínico nem de diagnóstico; orientação visível para descrever
  funcionamento, necessidades e estratégias; campos novos cifrados; sem anexos na primeira versão;
  avaliação de impacto e validação jurídica antes de qualquer dado de saúde.

### D10. Navegação — **Condiciona C e E**

- **Opções:** (a) sem menu novo: Alunos, Horário e Painel; (b) uma entrada «Acompanhamento».
- **Recomendação:** (a) na primeira versão, a rever depois da validação com docentes.

### D11. Linguagem da revisão das medidas — **Condiciona B**

O referencial usa «eficaz / parcialmente eficaz / sem eficácia demonstrada». A aplicação usa, de
propósito, linguagem de observação («Evolução favorável observada»).

- **Recomendação:** manter a linguagem de observação e acrescentar a **decisão** como campo próprio e
  opcional. Não renomear valores guardados.

### D12. Módulo e planos — **Condiciona a publicação, não o desenvolvimento**

As funcionalidades novas ficam atrás de uma chave de módulo própria. Os apoios dependem do horário,
que pertence hoje ao módulo das aulas.

- **A decidir pelo responsável do produto:** em que plano ficam o acompanhamento e os apoios. Até lá,
  piloto por concessão à organização; os planos não mudam.

### D13. Documentos do processo (RTP, PEI, PIT, PDI) — **Pode esperar**

- **Recomendação:** não iniciar antes de existir regulamentação e validação jurídica do regime
  transitório. Quando avançar: documento gerado dos registos, com designações vindas do enquadramento
  legal, e aprovação interna nunca apresentada como assinatura.

### D14. Âmbito das E14 e E15 — **Condiciona o roadmap**

Estas designações não têm definição escrita no repositório. A arquitetura tratou-as como a
**colaboração entre profissionais** (secção 1.3 de product-direction) e a **continuidade pedagógica e
substituição de docentes** (secção 2), assentes na mesma espinha.

- **A confirmar:** se é este o âmbito pretendido.

### D15. Validação com docentes — **Condiciona D**

- **Recomendação:** antes de fechar a especificação do diário, validar com dois ou três docentes de
  Educação Especial, com um protótipo do registo da sessão no telemóvel. Indicar quem contactar.

## O que não precisa de decisão

Decorre de orientações já aprovadas e fica como está: os perfis profissionais não se implementam
nesta fase; não se antecipa o menu; medidas e intervenções não se renovam indiscriminadamente; a IA
não trata dados de Educação Especial; os planos não se alteram; nada da E13 é publicado sem
autorização própria.
