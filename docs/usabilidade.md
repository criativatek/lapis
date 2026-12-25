# Usabilidade: como se aplica o critério de aceitação

Procedimento do critério de aceitação de usabilidade definido em [`PRINCIPIOS-DO-LAPISPRO.md`](PRINCIPIOS-DO-LAPISPRO.md) §4 e §5, que é a referência normativa. Este documento diz como aplicá-lo, na medida certa e sem burocracia.

> **Estado:** os pareceres (`ACEITAR` … `REPENSAR`) e as 12 perguntas foram aprovados pelo responsável. Os **níveis N0–N2** e as **4 perguntas essenciais** são uma **proposta da coordenação, em aplicação provisória** até validação.

## 1. Níveis: a avaliação é proporcional à alteração

| Nível | Quando | O que se exige |
|---|---|---|
| **N0** | Sem efeito na experiência: cálculo invisível, infraestrutura, testes, documentação | As guardas automáticas (secção 6). Sem parecer de usabilidade |
| **N1** | Muda um ecrã existente: texto, campo, botão, estado, mensagem | As **4 perguntas essenciais** (secção 2), com capturas antes e depois a 1366 px e a 390 px. Parecer de usabilidade do revisor |
| **N2** | Funcionalidade nova, percurso novo, ou muda o que acontece depois de uma ação | As **12 perguntas** (secção 3), percurso no browser (secção 4), revisão independente com esta lente e, se aplicável, uma entrada no registo da complexidade (secção 7) |

O autor indica o nível na PR. O revisor pode subi-lo, nunca descê-lo.

## 2. As 4 perguntas essenciais (N1)

1. **Começo e fim:** o professor sabe onde começar e o que aconteceu depois da ação?
2. **Linguagem:** os termos são os do professor e não os do sistema? As mensagens de erro dizem o que fazer?
3. **Engano:** consegue desfazer ou corrigir sem perder trabalho, mesmo recarregando, usando «Atrás» ou mudando de aparelho?
4. **Peso:** quem não precisa disto vê-o? Que passo, clique ou confirmação se pode retirar, ou automatizar com segurança?

## 3. As 12 perguntas (N2)

1. Um professor que nunca usou a plataforma percebe intuitivamente o que deve fazer?
2. Consegue identificar onde iniciar a operação?
3. Compreende a terminologia?
4. Conclui a tarefa sem manual nem ajuda?
5. Há passos, cliques, confirmações ou configurações dispensáveis?
6. A plataforma pode assumir alguma decisão segura e reversível? Só configuração, predefinições e preenchimento; nunca uma decisão pedagógica sobre um aluno.
7. É evidente o que acontece depois de cada ação?
8. É fácil corrigir um engano?
9. As mensagens de erro explicam o problema e como resolvê-lo?
10. Acrescenta complexidade visual ou cognitiva a quem não precisa?
11. Mantém-se simples em computador, tablet e telemóvel?
12. Dificulta algum percurso que era simples?

**Antes de implementar (N2):**
- qual é o problema real e com que frequência acontece;
- quem beneficia;
- se já existe um mecanismo que o resolva;
- que impacto tem no conjunto;
- qual é a alternativa mais simples que resolve tudo.

## 4. Percursos no browser

Nas alterações N2, e no fim de cada lote de integração, percorrer a interface com dados fictícios, conforme o que a alteração toca:
- conta nova, sem dados;
- conta parcialmente configurada;
- conta com uso regular;
- conta com muito volume;
- erro e recuperação: sem rede, sessão expirada, gravação recusada;
- interrupção a meio: recarregar, «Atrás», fechar o separador;
- computador, tablet e telemóvel;
- alternância entre aparelhos.

**Três perfis de utilizador.** Servem-se os três sem obrigar o primeiro à complexidade do terceiro:

| Perfil | Precisa de |
|---|---|
| Pouca experiência digital | Autonomia e orientação imediata |
| Utilizador regular | Rapidez e eficiência |
| Avançado | Flexibilidade e profundidade |

A resposta é a **descoberta progressiva em cada ecrã**: o essencial à vista e o resto a um gesto. Não se usa um interruptor global «modo simples / avançado», que duplica os percursos a testar e confunde.

**Agentes não são professores.** Quem conhece a arquitetura avalia mal a intuitividade. Cada parecer diz se a verificação foi feita por um agente ou validada por professores reais. Os ensaios com professores têm importância crescente e dependem de decisão do responsável.

## 5. O parecer de usabilidade

| Parecer | Significado |
|---|---|
| `ACEITAR` | A experiência é adequada e suficientemente simples |
| `ACEITAR COM NOTAS` | Há melhorias menores, identificadas |
| `CORRIGIR` | Há obstáculos relevantes à utilização |
| `REPENSAR` | A solução traz complexidade estrutural injustificada |

O revisor propõe pelo menos uma simplificação, ou justifica por escrito que não há nenhuma. Uma PR N1 ou N2 sem parecer de usabilidade não se integra.

## 6. Guardas automáticas

O que se pode medir mede-se, em vez de se perguntar.

**Já existem:**
- a 3.ª pessoa no tratamento do professor, em toda a árvore (`resources/js/lib/teacherAddress.test.ts`);
- a referência das superfícies Base (`tests/Feature/Assessment/Advanced/BaseSurfacesUnchangedTest.php`);
- o snapshot da turma de demonstração (`lapis:demo:build --check`).

**Propostas:**
- texto com menos de 12 px;
- alvos de toque com menos de 44 px no telemóvel;
- mensagens de validação com nomes técnicos de campos;
- botões principais com verbos sem objeto.

## 7. Registo da complexidade necessária

Quando a complexidade é pedagógica, legal ou tecnicamente necessária, regista-se aqui:
- o que é;
- porquê;
- como se esconde de quem não precisa.

Assim, a próxima revisão não tenta «simplificar» o que tem razão de ser.

| Complexidade | Razão | Como fica fora do caminho de quem não precisa |
|---|---|---|
| *(a preencher)* | | |

## 8. Padrões de referência

Casos já resolvidos que servem de modelo:
- **Conflito entre aparelhos, Sala de Aula.**
  - Nada se grava por cima em silêncio. Fica uma linha neutra, «Há uma diferença por resolver», e o professor escolhe a versão.
  - O diálogo mostra exatamente o que cada botão vai gravar.
  - Os textos só aparecem depois de um gesto, nunca sozinhos num ecrã que pode estar projetado.
- **Apagar com «Anular»:** um toque, e «Anular» à mão durante uns segundos, no mesmo sítio e acessível pelo teclado. Substitui a confirmação em dois passos.
- **Alterar um elemento já corrigido:** antes de guardar, mostra-se aluno a aluno o que muda. O que se aplica é exatamente o que se mostrou. O que está consolidado nunca muda em silêncio.
- **Estados com identidade:** «Faltou», «Não aplicável — <motivo>», «Por avaliar» e o zero têm o mesmo nome e significado em todos os ecrãs, PDF e Excel. A percentagem é cortada da mesma forma em todo o lado. O Excel guarda o valor exato.
- **Preservação do trabalho na grelha:** sair, usar «Atrás» ou recarregar grava primeiro. Se não puder gravar, pergunta. O cursor abre numa célula vazia.
- **Formulário progressivo:** o que já vem preenchido fica recolhido e é dito num resumo. Um erro reabre o grupo.
