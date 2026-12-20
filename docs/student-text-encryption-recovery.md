# Cifra dos textos livres sobre alunos: salvaguarda e recuperação

Âmbito: candidata 0.309.0, depois da integração da 0.308.0. Migração `2027_03_10_000100_encrypt_free_text_about_students`. Complementa [deployment.md](deployment.md) e [domain-model.md](domain-model.md), §10.26. **Não é uma autorização de publicação.**

## Antes de autorizar

1. Confirmar em Git a revisão candidata e a ordem 0.308.0 → 0.309.0; confirmar versão e carimbo correntes com `lapis:release-check`. Se produção ainda estiver na 0.307.0, não confundir o merge Git da 0.308.0 com um deploy.
2. Exigir CI verde para o commit candidato e rever os testes de ida-e-volta, retoma após falha, exportação/restauro e MySQL. Congelar escritas durante o ensaio de publicação e verificar no MySQL a duração da alteração das colunas e da conversão.
3. O responsável confirma a chave original recuperável fora do servidor, pelo procedimento aprovado, sem a copiar para logs, Git, chat ou este registo. Verificar a salvaguarda da base de dados e dos ficheiros privados; prontidão exige restauro ensaiado e isolado. Nesse ensaio, confirmar que a aplicação em execução abre valores cifrados conhecidos, sem os mostrar, e que todas as tabelas e colunas esperadas existem. Bloquear email, IA e outras saídas externas antes de arrancar uma cópia. Não apontar produção a uma base restaurada.
4. Separar o backup diário do **dump consistente imediatamente antes da migração**. Na janela autorizada, entrar em manutenção e drenar/suspender filas, scheduler/cron e quaisquer outros escritores antes do checkpoint da base e dos ficheiros privados; manter a suspensão até validar a migração ou concluir a recuperação. Verificar integridade, possibilidade de leitura e espaço disponível, registar data, hash do artefacto, contagens agregadas e quem autoriza; alinhar o ponto de restauro dos ficheiros privados e definir o intervalo máximo de perda aceitável. Não copiar dados ou segredos para o repositório.

## Publicação autorizada e verificações

5. Construir o pacote oficial de um checkout limpo, verificar o commit, assets cliente e SSR e migrações. Seguir o procedimento de permissões e manutenção; suspender entradas/escritas concorrentes, incluindo jobs que alterem estas tabelas. Confirmar a lista exata de migrações pendentes antes de correr as migrações.
6. Enquanto ainda em manutenção, confirmar migração registada, total de valores não cifrados igual a zero em todas as colunas da migração (contagens de `unsealedCounts()` apenas), as contagens esperadas de linhas e a leitura pelo código novo. Validar também exportação e restauro em ambiente isolado, com dados fictícios ou com uma cópia autorizada e neutralizada. Nunca expor texto de alunos, valores cifrados, credenciais ou a chave no relatório.
7. Só depois de aprovação das verificações, seguir a reposição dos serviços, incluindo SSR, e o `lapis:release-check --expect-version --expect-commit` definido no procedimento geral.

## Se a publicação falhar

- Manter manutenção e suspender escritas. Guardar somente contagens e identificadores técnicos de falhas em canal restrito. Uma linha que tenha mudado, não grave ou contenha um envelope reconhecível que a chave em execução não abre impede o sucesso. Não recifrar nem descartar esse valor. Uma migração de dados parcialmente concluída pode não constar da tabela `migrations`; não assumir que o mecanismo genérico de rollback a conhece.
- **Falha parcial corrigível:** manter código e chave esperados, diagnosticar a causa, e repetir a migração após confirmar o estado. Já cifrado não é recifrado; só se prossegue com contagens a zero e confirmação explícita.
- **Reversão após sucesso:** usar a reversão da migração específica, com o código novo ainda presente e a chave original, pelo procedimento da secção seguinte (em produção o comando genérico está bloqueado). Confirmar antes o lote e a lista de migrações visadas; nunca reverter um lote inteiro por engano. A reversão deixa colunas largas de propósito. Verificar que concluiu sem falhas e que o código anterior pode ler os dados antes de repor esse código. Nunca fazer apenas rollback de código.
- Se a migração não estiver registada, a reversão também falhar ou as contagens divergirem, não trocar código às cegas nem abrir o serviço. O responsável deve escolher entre completar em manutenção ou recuperar do backup após ensaio separado, avaliando perda de escritas e validando a base e os ficheiros privados antes do regresso.

## Exceção controlada às proteções de produção (reversão desta migração)

Em produção a aplicação bloqueia os comandos destrutivos da base de dados, incluindo a reversão genérica de migrações.
Essa proteção mantém-se. A reversão desta migração é a **única** exceção prevista, porque é a única forma segura de voltar
ao código anterior depois dela (repor só o código não é alternativa). A forma exata de a executar consta do
procedimento operacional privado da instalação, e só se aplica com **todas** estas condições:

1. **Decisão registada do responsável do produto**, com motivo, data e autor, no relatório da publicação. Nenhum
   automatismo, guião de publicação ou agendamento a executa.
2. **Manutenção e escritores suspensos** — filas, tarefas agendadas e qualquer outro escritor parados, e a IA
   suspensa — desde antes da verificação.
3. **Cópia de segurança imediatamente anterior**, verificada e com restauro já ensaiado.
4. **Mesma chave**: a impressão digital da chave em execução coincide com a registada para a instalação.
5. **Âmbito exato**: o último lote contém só esta migração; caso contrário, parar e decidir caso a caso.

A exceção vale só para o processo que executa a reversão; a proteção é reposta logo a seguir, mesmo que a reversão
falhe. Se falhar, a aplicação fica em manutenção e não se repõe código. Se concluir, verificar que a migração voltou a
pendente, que as contagens de linhas são as de antes e que o código anterior lê os dados, e só então repor esse código.

O procedimento foi ensaiado numa instância isolada, com uma cópia autorizada e neutralizada da base: a reversão
concluiu sem falhas, o conteúdo de todas as colunas ficou igual ao original (comparação por impressões digitais, sem
expor texto) e migrar de novo voltou a cifrar tudo.
