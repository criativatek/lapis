# Validação técnica do modelo de IA (0.311.0) e procedimento de escolha

Resultados da validação feita a 2026-12-20, depois da publicação da 0.311.0, com o texto fictício fixo da sonda de
capacidades (`AiCapabilityProbe`). Nada foi gravado na configuração e nenhum dado de utilizadores foi enviado.

## Resultados

| Verificação | Resultado |
|---|---|
| Catálogo de modelos do fornecedor | Disponível, 14 modelos; três do tipo Sonnet elegíveis |
| Valor atualmente guardado | Não consta do catálogo (é um nome de família, não um identificador); sugestão: `claude-sonnet-5-5` |
| Teste de capacidades com `claude-sonnet-5-5` | Aprovado; 8,5 s no total (uma única corrida) |
| Seleção automática | Não adotou nenhum modelo: o preço do modelo guardado é desconhecido, por isso a mudança fica a aguardar decisão humana (comportamento previsto) |
| Configuração da IA antes e depois | Igual |
| Tokens de entrada e saída | Não medidos |
| Recusa, corte por limite de saída, tempo esgotado, teto de consumo | Não medidos com a credencial real; cobertos apenas pelos testes automáticos com fornecedor simulado |

O preço de `claude-sonnet-5-5` já consta de `config/lapis.php`. O «preço desconhecido» referia-se ao valor guardado
inválido e deixa de se aplicar quando o identificador é corrigido.

## Procedimento para escolher o modelo (por um administrador)

1. No backoffice, em Administração, IA, escolher o identificador `claude-sonnet-5-5` em **modo manual** e gravar.
   O formulário confirma o identificador no catálogo do fornecedor antes de aceitar.
2. Correr o teste de capacidades e verificar que passa.
3. Só depois, se for desejado, passar ao modo automático. Este adota, sem intervenção, apenas versões estáveis mais
   recentes que não custem mais, que a aplicação saiba pedir e cujo preço esteja configurado; o resto fica a
   aguardar aceitação.
4. A impressão da configuração da IA muda de propósito neste momento; registar o novo valor como referência.

A disponibilização a dados reais de alunos é uma decisão separada e não faz parte deste procedimento.
