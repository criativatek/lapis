# Usabilidade: como se aplica o critério de aceitação

Procedimento do critério de aceitação de usabilidade definido em [`PRINCIPIOS-DO-LAPISPRO.md`](PRINCIPIOS-DO-LAPISPRO.md) §4 e §5, que é a referência normativa. Este documento diz como aplicá-lo, na medida certa e sem burocracia.

> **Estado:** **[A]** aprovados pelo responsável: os pareceres (`ACEITAR` … `REPENSAR`), as 12 perguntas, os percursos e os três perfis. **[P]** proposta da coordenação, em aplicação provisória até validação: os **níveis N0–N2** e as **4 perguntas essenciais**.

## 1. Níveis: a avaliação é proporcional à alteração

| Nível | Quando | O que se exige |
|---|---|---|
| **N0** | Sem efeito na experiência: cálculo invisível, infraestrutura, testes, documentação | As guardas automáticas (secção 6). Sem parecer de usabilidade |
| **N1** | Muda um ecrã existente: texto, campo, botão, estado, mensagem | As **4 perguntas essenciais** (secção 2), com capturas antes e depois a 1366 px e a 390 px. Parecer de usabilidade do revisor |
| **N2** | Funcionalidade nova, percurso novo, ou muda o que acontece depois de uma ação | As **12 perguntas** (secção 3), percurso no browser (secção 4), revisão independente com esta lente e, se aplicável, uma entrada no registo da complexidade (secção 7) |

O autor indica o nível na PR. O revisor pode subi-lo, nunca descê-lo.

**Modelo de PR:** `gh pr create --body` (ou `--body-file`) ignora o modelo `.github/pull_request_template.md`. Quem abre a PR assim tem de incluir no texto os campos do modelo: nível, respostas com prova, «Verificado por» e o parecer de usabilidade do revisor.

## 2. As 4 perguntas essenciais (N1)

1. **Começo e fim:** o professor sabe onde começar e o que aconteceu depois da ação?
2. **Linguagem:** os termos são os do professor e não os do sistema? As mensagens de erro dizem o que fazer?
3. **Engano:** consegue desfazer ou corrigir sem perder trabalho, mesmo recarregando, usando «Atrás» ou mudando de aparelho?
4. **Peso:** quem não precisa disto vê-o? Que passo, clique ou confirmação se pode retirar, ou automatizar com segurança?

## 3. As 12 perguntas (N2)

As doze perguntas, e o que avaliar antes e durante a implementação, estão em [`PRINCIPIOS-DO-LAPISPRO.md`](PRINCIPIOS-DO-LAPISPRO.md) §5 e não se repetem aqui.

## 4. Percursos reais no browser **[A]**

Os testes automáticos são indispensáveis, mas a avaliação da facilidade de utilização exige também a observação de percursos reais. Sempre que relevante, fazem-se ensaios no navegador, com dados fictícios, considerando:
- uma conta nova, sem dados;
- uma conta parcialmente configurada;
- uma conta com utilização regular;
- uma conta com elevado volume de informação;
- situações de erro e recuperação;
- interrupções durante uma operação;
- utilização em computador, tablet e telemóvel;
- alternância entre dispositivos.

«Importa distinguir claramente a verificação técnica realizada por agentes da validação efetiva por utilizadores humanos.» Quem conhece a arquitetura avalia mal a intuitividade. Cada parecer diz se a verificação foi feita por um agente ou validada por professores reais; os ensaios com professores reais têm importância crescente.

**Três perfis de utilização [A]:**

| Perfil | Necessidade principal |
|---|---|
| Professor com pouca experiência digital | Autonomia e orientação imediata |
| Professor utilizador regular | Rapidez e eficiência |
| Professor avançado | Flexibilidade e profundidade funcional |

«Devemos conseguir servir os três sem obrigar o primeiro a enfrentar a complexidade de que apenas o terceiro necessita.»

**[P]** A resposta é a **descoberta progressiva em cada ecrã**: o essencial à vista e o resto a um gesto. Não se usa um interruptor global «modo simples / avançado», que duplica os percursos a testar e confunde.

## 5. O parecer de usabilidade

| Parecer | Significado |
|---|---|
| `ACEITAR` | A experiência é adequada e suficientemente simples |
| `ACEITAR COM NOTAS` | Há melhorias menores, identificadas |
| `CORRIGIR` | Há obstáculos relevantes à utilização |
| `REPENSAR` | A solução traz complexidade estrutural injustificada |

**[P]** O revisor propõe pelo menos uma simplificação, ou justifica por escrito que não há nenhuma. Uma PR N1 ou N2 sem parecer de usabilidade não se integra.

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
| Uma caixa de aceitação no registo e um ecrã de reconfirmação único para quem já tem conta (aceitação transversal) | Prova expressa e versionada da aceitação dos Termos, da Declaração de Responsabilidade do Utilizador e do Acordo, para todo o Lapispro. Substitui as aceitações repetidas das áreas (`docs/legal.md`, «Aceitação transversal»). | Uma só caixa, sem abrir documentos, sem temporizadores; a reconfirmação aparece uma vez, e quem não quer aceitar continua a consultar e exportar («Continuar só para consultar»). |
| Confirmação em vez de «Anular» na partilha entre contas («Retirar» e «Recusar») | Retirar apaga de imediato por requisito legal (não há o que repor), e retirar ou recusar uma partilha ainda não aceite conta na regra de repetição. A confirmação diz a consequência e a data antes do clique (`ConsequenceConfirmDialog`). | Só aparece a quem retira ou recusa; a partilha na mesma escola continua sem confirmação, porque se volta a partilhar com um gesto. |
| Confirmação em «Publicar confirmadas» (Classificações) | Depois de publicada, uma classificação só se altera por retificação, com motivo e histórico; com a unidade terminada, publicar consolida também o momento final. A confirmação diz quantas, de que período e o que acontece depois (ensaio transversal de 31/12/2026). | Só aparece a quem publica; confirmar e alterar uma classificação antes de publicar continua sem confirmação. |

## 8. Padrões de referência

Casos já resolvidos que servem de modelo:
- **Conflito entre aparelhos, Sala de Aula.**
  - Nada se grava por cima em silêncio. Fica uma linha neutra, «Há uma diferença por resolver», e o professor escolhe a versão.
  - O diálogo mostra exatamente o que cada botão vai gravar.
  - Os textos só aparecem depois de um gesto, nunca sozinhos num ecrã que pode estar projetado.
- **Apagar com «Anular»:** um toque, e «Anular» à mão durante uns segundos, no mesmo sítio e acessível pelo teclado. Substitui a confirmação em dois passos.
- **Alterar um elemento já corrigido:** antes de guardar, mostra-se aluno a aluno o que muda. O que se aplica é exatamente o que se mostrou. O que está consolidado nunca muda em silêncio.
- **Estados com identidade:** «Faltou», «Não aplicável — <motivo>», «Por avaliar» e o zero têm o mesmo nome e significado em todos os ecrãs, PDF e Excel. A percentagem é cortada da mesma forma em todo o lado. O Excel guarda o valor exato.
- **Formulário progressivo:** o que já vem preenchido fica recolhido e é dito num resumo. Um erro reabre o grupo.
