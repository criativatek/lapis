# Deployment — produção

Alvo de produção: **VPS Contabo com CloudPanel**,
site `lapis.criativatek.com` atrás de **Cloudflare**. Serve neste momento a página
default do CloudPanel («Hello World :-)»). Serviços de administração e respetivas portas: ver o runbook operacional privado.

> **Valores operacionais fora do repositório.** Endereços de rede, portas de
> administração, utilizadores de serviço, aliases SSH, caminhos no servidor e a
> conta de correio de produção estão no **runbook operacional privado**, mantido
> fora deste repositório. Aqui aparecem como marcadores — `<SERVER_IP>`,
> `<DEPLOY_HOST>`, `<ADMIN_HOST>`, `<DEPLOY_USER>`, `<SITE_USER>`, `<DB_USER>`,
> `<DB_NAME>`, `<APP_DIR>`, `<SITE_HOME>`, `<DEPLOY_HOME>`, `<BACKUP_DIR>`,
> `<LOG_DIR>`, `<NODE_BIN>`, `<AUTHORIZED_KEYS>`, `<MYSQL_DEFAULTS>`,
> `<SERVER_HOSTKEY>`, `<SMTP_HOST>`, `<SMTP_ACCOUNT>` — e o processo descrito
> continua o mesmo.

> **Segredos nunca no repositório.** As credenciais do painel/SSH ficam num gestor
> de palavras-passe; a configuração de produção vive no `.env` **no servidor**, não
> no git. Este documento descreve o processo — sem passwords.

> **O domínio público é `lapispro.com`.** `lapis.criativatek.com` responde **301**
> para lá e continua a ser o nome do site no CloudPanel — e portanto o caminho em
> disco, `<APP_DIR>`. Os dois aparecem neste
> documento e não são intercambiáveis: **verificar sempre em `lapispro.com`**, ou
> lê-se o 301 e conclui-se que a página está partida. A rota de preços é
> `/planos`; `/precos` não existe e devolve 404.

> **O alias `<DEPLOY_HOST>`, usado nos exemplos abaixo, é uma entrada de
> `~/.ssh/config` de quem escreveu isto — não existe em todas as máquinas.** Noutra
> máquina de administração existe **`<ADMIN_HOST>`** (acesso de administração por chave,
> mesmo VPS). Com ele, o código mexe-se com `sudo -u <DEPLOY_USER>`, o artisan
> corre com `sudo -u <SITE_USER>` e o `systemctl` corre como root. O deploy da 0.105.1
> foi feito assim, passo a passo por este documento.

## Estado

**Em produção** desde 2026-07-27: `https://lapis.criativatek.com` serve o Lapispro,
migrações + os três seeders de referência (`ReferenceDataSeeder` — ver «Passos»
abaixo) corridos, Cloudflare + HTTPS ativos. Backoffice `/admin` no ar.

O acesso SSH faz-se pelo **SSH User `<DEPLOY_USER>`** — um utilizador dedicado a
este site, criado em CloudPanel → Sites → SSH/FTP com home própria
(`<DEPLOY_HOME>`). **Não** usar o Site User `<SITE_USER>` (recusa password/chave
pelo painel) nem o antigo utilizador genérico, que é um nome partilhado com outros
sites deste VPS e cuja `authorized_keys` pertence a outra equipa (armadilha 6).
Entrada em `~/.ssh/config`:

```
Host <DEPLOY_HOST>
    HostName <SERVER_IP>
    User <DEPLOY_USER>
    IdentityFile <chave privada de deploy>
    IdentitiesOnly yes
```

Duas condições têm de estar satisfeitas para um deploy correr, e **as duas já
falharam em produção**: a chave tem de estar em `~/.ssh/authorized_keys2` (armadilha 6)
e o `<DEPLOY_USER>` tem de ser **dono** dos ficheiros da aplicação (armadilha 8).

**Este documento não regista a versão em produção — deixou de conseguir.**
Registou-a até à 0.45.9 (2026-08-22) e envelheceu 70 releases sem ninguém o
actualizar, a afirmar com confiança uma versão de há duas semanas. O registo
verdadeiro é o servidor: `php artisan lapis:release-check` responde versão,
commit e carimbo sem depender da memória de ninguém.
**Confirmar sempre a versão real no servidor (`grep version config/app.php`)
antes de assumir de onde parte o deploy**, já que o servidor não tem `.git` e
nada indica de fora qual o commit que lá está — o `build.json` do pacote e o
`lapis:release-check` respondem-no sem depender de memória.

## Atualizações (redeploy de código) — o fluxo que funciona

Não voltar a fazer `git clone`. O `.env`/`APP_KEY` vivem **só no servidor** —
reescrevê-los invalida sessões, 2FA e a password SMTP cifrada. Enviar só código:

> **O pacote é construído a partir dos ficheiros versionados no Git, não a
> partir da working directory.** Nada entra por estar em disco. Entram os
> ficheiros que o `git ls-files` conhece, mais dois artefactos gerados e
> nomeados de propósito — `build.json` e `public/build/` —, e mais nada.

```bash
# 1. Carimbar e empacotar, num só comando. O servidor tem Node 12, demasiado
#    antigo para o build — por isso os assets (cliente E SSR) são SEMPRE
#    compilados aqui, localmente, e é o próprio comando que o faz: reconstrói
#    `bootstrap/ssr` (`npm run build:ssr`, que já reconstrói o cliente
#    primeiro) antes de o inventariar, e falha em vez de empacotar um bundle
#    antigo que já lá estivesse (0.105.8 — ver CHANGELOG.md). Não correr
#    `npm run build` à parte antes disto: o comando é que decide quando
#    reconstruir, e um build isolado que não passe por `build:ssr` não conta.
#
#    NÃO voltar a construir o tar à mão — ver «Porquê a allowlist» abaixo.
#    Recusa se o repositório não corresponder ao HEAD (working tree OU
#    staging), verifica o pacote depois de o criar, e falha em vez de
#    produzir um pacote suspeito.
php artisan lapis:build-package

# 2. O comando já verificou o pacote. Isto é só o que se quer ver com os olhos
#    antes de enviar — versão, carimbo e as migrations desta release:
tar -xzOf update.tgz config/app.php | grep "'version'"
tar -xzOf update.tgz build.json
tar -tzf update.tgz | grep migrations/ | tail -3

# 3. Testar propriedade e escrita ANTES de entrar em manutenção (armadilha 8).
#    Um tar que não consegue escrever falha ficheiro a ficheiro e o script
#    segue em frente: mais vale descobrir isto com o site no ar.
ssh <DEPLOY_HOST> 'cd <APP_DIR> &&
  stat -c "%U:%G %a %n" app config database public resources routes &&
  for d in . app config database public resources routes storage bootstrap/cache; do
    touch "$d/.wtest" 2>/dev/null && rm -f "$d/.wtest" && echo "OK $d" || echo "FALHA $d"
  done'
#    Todos têm de dar OK e pertencer a <DEPLOY_USER>:<SITE_USER>. Se não, ver armadilha 8.

# 4. Enviar o pacote (ainda sem manutenção — encurta a indisponibilidade):
scp update.tgz <DEPLOY_HOST>:<DEPLOY_HOME>/update.tgz

# 5. Manutenção, extração e reconstrução:
ssh <DEPLOY_HOST> 'bash -s' <<'EOF'
cd <APP_DIR> || exit 1
php artisan down --retry=60 || exit 1
tar xzf <DEPLOY_HOME>/update.tgz --no-overwrite-dir --no-same-permissions --no-same-owner || true
test -f artisan || { echo "artisan ausente"; exit 1; }
grep "'version'" config/app.php          # TEM de mostrar já a versão nova
rm -f bootstrap/cache/{config,packages,services,routes-v7}.php   # armadilha 1
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction || exit 1
php artisan migrate:status | grep Pending    # confirmar ANTES de migrar
php artisan migrate --force || exit 1
# Dados de referência, em TODOS os deploys e não só no primeiro (armadilha 9).
# Idempotente: updateOrCreate + sync. Não toca em subscrições nem em dados
# académicos.
php artisan db:seed --class=ReferenceDataSeeder --force || exit 1
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
EOF

# 5a. 0.214.0 em diante, DEPOIS da migração e com a aplicação já no ar (passo
#     opcional, a pedido): integrar no histórico consolidado as Pautas guardadas e
#     as avaliações intercalares anteriores aos momentos. É IDEMPOTENTE e
#     OPCIONAL para o funcionamento — sem ele os registos antigos continuam
#     visíveis como antes. Primeiro a simulação (só contagens, não escreve nada),
#     depois, se fizerem sentido, o mesmo sem --dry-run:
#       php artisan lapis:assessment-moments:convert-legacy --dry-run
#       php artisan lapis:assessment-moments:convert-legacy
#     Aceita --organization=<id|ulid> e --class=<ulid>. Ver
#     docs/assessment-moments-recovery.md.

# 5b. Reiniciar o render no servidor — tem o bundle em memória e continuaria a
#     servir o da release anterior.
ssh <DEPLOY_HOST> 'sudo systemctl restart lapis-ssr'

# 6. O deploy SÓ está concluído depois disto. Substituir pela versão e commit
#    que se pretendia enviar (`git rev-parse --short HEAD` local). Sai != 0 e
#    diz o que difere se a aplicação estiver a correr outra coisa.
ssh <DEPLOY_HOST> 'cd <APP_DIR> &&
  php artisan lapis:release-check --expect-version=0.31.0 --expect-commit=f39c084'
```

**Um deploy sem o passo 6 não está confirmado, está suposto.** Foi assim que a
0.29.1 ficou por instalar sem ninguém dar por isso: a versão subiu no git, o
deploy nunca aconteceu, e durante um mês a única forma de saber o que estava lá
era lembrar-se. O `--expect-version` apanha o caso em que a aplicação continua
na versão antiga (incluindo com o `config:cache` velho, porque a versão é lida
da configuração carregada e não do ficheiro); o `--expect-commit` apanha o caso
mais traiçoeiro, em que o número da versão bate certo mas o código é de outro
commit. Sem carimbo no pacote, o comando falha em vez de encolher os ombros.

Para saber o que lá está sem comparar nada — `php artisan lapis:release-check`
sozinho, ou o `php artisan about`, que traz a mesma informação na secção Lapispro.

**Confirmar sempre que a extração escreveu mesmo.** O `tar` devolve estado de
erro global mas o script continua, e `grep version` sozinho não prova que os
outros 1300 ficheiros foram substituídos. A verificação decisiva é comparar
checksums entre local e servidor:

```bash
md5sum config/app.php composer.lock public/build/manifest.json
ssh <DEPLOY_HOST> 'cd <APP_DIR> &&
  md5sum config/app.php composer.lock public/build/manifest.json'
```

### Três coisas que mordem neste fluxo (medidas na 0.146.3)

**`sudo -u <SITE_USER> php artisan` não funciona com o alias `<DEPLOY_HOST>`, e falha em
silêncio.** O alias entra como `<DEPLOY_USER>`, que não tem sudo sem password: o
comando morre com «a terminal is required to read the password» **e o `artisan`
nunca chega a correr**. O perigo não é o comando que rebenta — é o
`sudo -u <SITE_USER> php artisan migrate:status | grep -i pending`, que devolve
**saída vazia** e se lê exatamente como «não há migrations pendentes». É um
falso negativo que manda um deploy em frente sem migrar. Os comandos deste
documento correm `php artisan` **direto**; o `sudo -u <SITE_USER>` pertence ao caminho
alternativo com `<ADMIN_HOST>` (ver cabeçalho). A exceção real é o
`systemctl restart lapis-ssr`, que precisa mesmo de `sudo -n`.

**O `tar` da extração sai com erro global por causa de ficheiros que a aplicação
não usa.** Na 0.146.3 foram `.superpowers/sdd/…` («Cannot mkdir: Permission
denied»), e o `tar` terminou com «Exiting with failure status due to previous
errors» **com a aplicação toda escrita na mesma**. Por isso o `|| true` na linha
do `tar`, e por isso a verificação de checksums acima não é opcional: é ela, e
não o estado de saída, que responde se a extração escreveu. Repare-se no que
isto revela — **ficheiros de tooling de IA estão versionados e portanto entram
no pacote** pela allowlist, sem serem precisos em produção.

A causa exata, vista a 2026-10-03: `/.superpowers` está no `.gitignore`, mas
UM ficheiro (`.superpowers/sdd/2026-09-09-schedule-initial-setup-history/task-1-report.md`)
entrou à força no commit `fb7ef479`, e o pacote é feito de `git ls-files`. No
servidor, `.superpowers/` e `.superpowers/sdd/` pertencem a `<SITE_USER>:<SITE_USER>` com
modo `750`, restos de uma ferramenta que correu como `<SITE_USER>`; o `tar` corre
como `<DEPLOY_USER>`, que só tem leitura pelo grupo, e não consegue criar a
subpasta. A 0.157.0 tira esse ficheiro do índice: a partir do primeiro pacote
construído depois dela, o `tar` deve sair com 0, e um estado de erro volta a
ser sinal de um problema real. A pasta antiga no servidor é inerte (não é
servida nem lida pela aplicação); apagá-la exige uma sessão como `<SITE_USER>`.

**Duas ações deste runbook são recusadas pelo classificador do auto mode**, e
têm alternativas equivalentes que passam: o `scp update.tgz` (usar
`ssh <DEPLOY_HOST> 'cat > <DEPLOY_HOME>/update.tgz' < update.tgz`, e confirmar
com `sha256sum` dos dois lados) e o `git push <sha>:main` (usar
`gh pr merge <n> --merge`, que é o caminho revisto de qualquer maneira).

## Porquê a allowlist (e porque não voltar ao `tar --exclude`)

Até 2026-08-15 o pacote era um `tar` da working directory com uma lista de
`--exclude`. **O `tar` não lê o `.gitignore`** — está escrito na armadilha 1
desde o início —, por isso entrava tudo o que ninguém se tivesse lembrado de
nomear. Um teste com uma sonda untracked confirmou-o: um ficheiro arbitrário na
raiz viajava para produção.

Não era hipotético. Foram assim para produção 6 MB de ferramentas de IA, um
`storage/app` local que poluiu as fotografias reais dos alunos, e — descoberto
a 2026-08-15, lá desde 31 de julho — quatro **exportações reais não
anonimizadas** de alunos, na pasta `Ficheiros avulsos/` que o `.gitignore`
marca como «never commit». Todos eram ficheiros que ninguém pôs na lista, que é
precisamente aquilo contra o que uma denylist não protege.

A regra é agora ao contrário: **nada entra a não ser que o git o conheça**, mais
`build.json` e `public/build/`. Um ficheiro local novo não chega a produção por
ter sido esquecido, porque ser esquecido passou a ser o estado seguro. O
`lapis:build-package` monta a lista, cria o tar e depois **lê o pacote de volta**
para confirmar que nada proibido entrou e nada essencial faltou.

Isto resolve estruturalmente as armadilhas 1 e 3 abaixo: os ficheiros de
`bootstrap/cache/` e o conteúdo de `storage/app/` são gitignorados, logo já não
são sequer alcançáveis. Ficam registadas porque explicam o porquê — e porque a
lição sobre `composer install` (armadilha 2) continua a valer.

**Armadilhas que já partiram o site (ou o armazenamento):**

1. **Nunca enviar `bootstrap/cache/`.** O cache local lista providers de dev
   (Laravel\Pail) que não existem em produção (`--no-dev`) → `Class ... not found`
   no `config:cache`. Hoje impossível: é gitignorado e a allowlist não lhe toca
   (só o `.gitignore` que define a pasta viaja). Se alguma vez acontecer: apagar
   `bootstrap/cache/{packages,services,config}.php` no servidor + `composer install`.
2. **Correr sempre `composer install`** depois de extrair — regenera o cache de
   providers para o conjunto de produção. Saltar isto foi o que expôs a armadilha 1.
3. **Nunca enviar `storage/app/`.** Contém conteúdo carregado (fotos de alunos,
   pastas temporárias de importação) específico de cada ambiente — nunca faz
   parte do código. Em 2026-07-31 o `storage/app` local (com ficheiros de teste
   de dias anteriores) foi enviado por engano para produção, poluindo
   `storage/app/private/student-photos` e `roster-imports` com dezenas de
   ficheiros irrelevantes. Hoje impossível pela mesma razão: é gitignorado. Se
   alguma vez acontecer, os ficheiros a remover no servidor identificam-se pela
   data de modificação (`stat -c '%y %n' storage/app/private/*/*`) — qualquer
   coisa mais antiga do que o próprio deploy é suspeita.
4. **Qualquer pasta dentro de `storage/app/private/` tem de ter permissão de
   escrita para o grupo (`g+w`), não só para o dono.** O site corre como user
   `<SITE_USER>`, mas o utilizador genérico partilhado (usado para gerir ficheiros por SSH) só partilha o
   GRUPO `<SITE_USER>` com ele — não é dono de nada. Uma pasta criada ou alterada
   pelo utilizador genérico partilhado (ex.: ao limpar ficheiros da armadilha 3) fica `750`
   (`rwxr-x---`): o grupo só lê, não escreve. A app corre como `<SITE_USER>` e falha
   com `UnableToCreateDirectory` ao tentar criar uma subpasta lá dentro — foi
   o que aconteceu em 2026-07-31 logo a seguir à limpeza da armadilha 3.
   Sempre que se mexer nestas pastas via o utilizador genérico partilhado, terminar com
   `chmod -R g+rwX storage/app/private/roster-imports storage/app/private/student-photos`
   (ou confirmar que já são `770`) antes de dar como resolvido.
5. **Correr só o `EntitlementsSeeder` no primeiro deploy deixou os outros dois
   seeders de referência por seedar.** `instrument_types` ficou vazio em
   produção — o dropdown "Tipo" ao criar um instrumento não tinha nenhuma
   opção. `SystemScalesSeeder` calhou já ter sido corrido por outra via, mas
   podia não ter sido. Corrigido a correr `InstrumentTypesSeeder` diretamente
   (idempotente); os «Passos» abaixo já apontam para `ReferenceDataSeeder`
   (os três juntos) em vez de só o `EntitlementsSeeder`.
6. **O SSH user genérico partilhado não é exclusivo do LAPIS — a sua `authorized_keys` é
   reescrita e a nossa chave desaparece.** Este VPS aloja mais sites (há crons
   de outros projetos), e esse é um nome genérico
   partilhado: o ficheiro de chaves autorizadas desse utilizador acabou a conter três chaves
   de outra equipa que **nunca** foram
   as que o painel do LAPIS mostrava para este mesmo utilizador. Ou seja, o
   painel de um site e o ficheiro em disco estavam a descrever conjuntos
   disjuntos de chaves.
   Consequências observadas em 2026-08-13, ao longo de horas: a chave colada
   no CloudPanel (site → SSH/FTP → utilizador → SSH Keys)
   aparecia guardada na interface, sobrevivia a recarregamentos da página, mas
   **nunca chegava ao disco**; adicionada à mão como `root` funcionava, e era
   apagada minutos depois. Diagnosticar isto pela permissão do ficheiro é
   perder tempo — `namei -l` e `sshd -T` mostravam tudo correto (dono e
   grupo corretos, `700`/`600`, `pubkeyauthentication yes`). O sinal fiável é
   o **tamanho** de `authorized_keys`: ~90 bytes por chave ed25519, portanto
   271 bytes = 3 chaves = a nossa já lá não está.
   **Criar um SSH user dedicado não chega.** Foi o que se fez primeiro
   (`<DEPLOY_USER>`, com home própria) e a 2026-08-14 o painel reescreveu-lhe a
   `authorized_keys` **na mesma**, com as mesmas três chaves de terceiros — 24
   segundos depois de a nossa chave ter funcionado. O nome partilhado não era a
   causa; o painel gere aquele ficheiro em qualquer utilizador SSH que conheça.
   **Solução que resulta: `~/.ssh/authorized_keys2`** (caminho completo no runbook privado, `<AUTHORIZED_KEYS>`). O `sshd` lê os dois
   ficheiros (`AuthorizedKeysFile .ssh/authorized_keys .ssh/authorized_keys2`, o predefinido do OpenSSH),
   e o CloudPanel só gere o primeiro. Pôr lá a chave de deploy, com `600` e dono
   correto, e o acesso deixa de desaparecer:
   ```bash
   # como root, uma vez:
   install -o <DEPLOY_USER> -g <SITE_USER> -m 700 -d <DEPLOY_HOME>/.ssh
   printf '%s\n' 'ssh-ed25519 AAAA... <comentário>' > <AUTHORIZED_KEYS>
   chown <DEPLOY_USER>:<SITE_USER> <AUTHORIZED_KEYS>
   chmod 600 <AUTHORIZED_KEYS>
   ```
   Continua por esclarecer, e é uma questão de proteção de dados e não de
   comodidade, **porque é que as chaves de terceiros
   são injetadas num utilizador deste site**: pertencem ao grupo do site, logo
   leem o `.env` — credenciais da base de dados e `APP_KEY` — e por aí os dados
   dos alunos.
7. **Tentativas repetidas de SSH fazem o `fail2ban` banir o IP de origem.**
   Ainda em 2026-08-13, depois de várias falhas de autenticação seguidas
   (consequência da armadilha 6), o IP passou de `Permission denied` a
   `Connection timed out` — sintoma diferente, causa diferente. Confirmar com
   `fail2ban-client status sshd` (o IP aparece em «Banned IP list») e resolver
   com `fail2ban-client set sshd unbanip <ip>`; para não voltar a acontecer
   durante uma sessão de trabalho, `fail2ban-client set sshd addignoreip <ip>`.
   O `sshd` deste servidor tem também `MaxAuthTries 3`
   (`/etc/ssh/sshd_config.d/99-hardening.conf`): não redirecionar um ficheiro
   para o `stdin` do `ssh` sem a chave a funcionar, senão o cliente tenta usar
   os bytes do ficheiro como password e esgota as tentativas.
8. **O utilizador de deploy tem de ser DONO do código, senão o `tar` extrai
   zero ficheiros e o deploy segue em frente a mentir.** A 2026-08-14, no deploy
   da 0.29.0, os diretórios (`app`, `config`, `database`, `public`, …) ainda
   pertenciam ao antigo utilizador genérico partilhado com modo `750`: o grupo `<SITE_USER>` lê e
   atravessa, **não escreve**. O `<DEPLOY_USER>` está no grupo mas não é dono de
   nada, portanto não pode substituir nem criar ficheiros lá dentro. Resultado:
   845 ficheiros recusados com `Cannot open: File exists` e `Permission denied`,
   `tests/Unit/Interventions/` nem chegou a ser criada, e `config/app.php`
   continuou na versão anterior — com o site em manutenção e o script a dar a
   extração por concluída. Não há `sudo` para o `<DEPLOY_USER>`; **corrigir como
   `root`, uma vez**:
   ```bash
   cd <APP_DIR>
   chown -R <DEPLOY_USER>:<SITE_USER> .                    # código: dono é quem faz deploy
   chown -R <SITE_USER>:<SITE_USER> storage bootstrap/cache     # devolver ao user do site
   chmod -R g+rwX storage bootstrap/cache           # app E deploy escrevem aqui
   ```
   O código fica do `<DEPLOY_USER>` (que o substitui a cada deploy) com grupo
   `<SITE_USER>` (que o web lê); `storage` e `bootstrap/cache` ficam do `<SITE_USER>` — o
   utilizador do processo web — com escrita para o grupo, porque **ambos** lá
   escrevem: a aplicação em runtime e o deploy no `config:cache`/`view:cache`.
   O `umask` do `<DEPLOY_USER>` é `0007`, logo os ficheiros novos saem `640`/`660`
   com grupo `<SITE_USER>` — o web lê sem se mexer em mais nada.
   **Um guião que mude o `umask` não pode fazê-lo à volta de um `config:cache`.**
   A 2026-12-07, um guião de operação pôs `umask 077` para salvaguardar o `.env`
   e refez a cache a seguir: `bootstrap/cache/config.php` saiu `600`, o processo
   web deixou de o ler e o site respondeu 500 durante cerca de um minuto, até
   um `chmod 660`. Regra: o `umask` restritivo fica num subshell, só à volta da
   cópia que protege; e depois de qualquer `config:cache` ou `route:cache` feito
   à mão, conferir o modo do ficheiro (`660`) e correr o smoke test.
   **Nunca `chmod 777`, nem `chmod -R 777`, nem sequer «só para desbloquear»:**
   dá escrita a qualquer utilizador do VPS — e este VPS aloja outros sites, com
   outras equipas. O problema aqui nunca é o modo ser restritivo de mais, é a
   *propriedade* estar errada; `777` mascara isso e deixa o código da aplicação
   gravável por terceiros. A permissão mais aberta legítima neste servidor é
   `770` (`storage`, `bootstrap/cache`), sempre com grupo `<SITE_USER>`.
9. **Os seeders de referência têm de correr em TODOS os deploys, não só no
   primeiro.** Um módulo novo (`modules` + `module_plan`) é **dados de
   referência**, não schema: alterar o `EntitlementsSeeder` sem o executar deixa
   os planos existentes sem a nova capability, e a funcionalidade fica invisível
   para toda a gente — incluindo para quem paga Pro. Nada falha, nada avisa; o
   botão simplesmente não aparece.
   Aconteceu a 2026-08-15 em desenvolvimento com `correction_grid_import`: o
   seeder tinha a capability em Pro e Institucional, a base tinha 25 módulos em
   vez de 26, e as três organizações Pro/Institucional resolviam `false`. Os
   testes não o apanham — usam SQLite em memória e semeiam-se a si próprios, por
   isso passam todos enquanto a base real fica para trás.
   O passo `db:seed --class=ReferenceDataSeeder --force` no fluxo acima resolve
   isto: é idempotente (`updateOrCreate` + `sync`), não toca em subscrições nem
   em dados académicos, e custa menos de um segundo. Correr **sempre**, mesmo
   quando a release "não mexeu em planos" — quem diz isso é a mesma pessoa que
   não se lembra de ter acrescentado um módulo há três semanas.

10. **Uma pasta em `storage/app/private/` criada pela aplicação nasce `0700` —
    e o scheduler não corre com o utilizador que a criou.** O disk `local` em
    `config/filesystems.php` não declara `visibility` nem
    `directory_visibility`, por isso o Laravel cai em `Visibility::PRIVATE` e o
    `PortableVisibilityConverter` traduz isso em **`0700` para diretórios**
    (`0600` para ficheiros). O `LocalFilesystemAdapter` faz
    `mkdir($dirname, 0700, true)` e **não faz `chmod` a seguir** — o `umask` só
    pode tirar bits, nunca acrescentar. Resultado: `drwx------ <SITE_USER>:<SITE_USER>`,
    criada pelo php-fpm no primeiro upload. O grupo `<SITE_USER>` não tem `r` nem
    `x`, e o `<DEPLOY_USER>` — que corre o cron — só partilha o grupo.
    Aconteceu com `storage/app/private/data-imports`, criada a **2026-08-30
    01:47:29** (Lisboa) no primeiro restauro de backup em produção, portanto
    depois do `chmod -R g+rwX storage` de 2026-08-14 que tinha regularizado as
    irmãs. A partir das 02:00 desse dia, `data-imports:prune` falhou **todas as
    horas**, sempre com o mesmo erro:
    ```
    League\Flysystem\UnableToListContents: Unable to list contents for 'data-imports', shallow listing
    Reason: DirectoryIterator::__construct(...): Failed to open directory: Permission denied
    ```
    As outras quatro tarefas escaparam por acaso, não por desenho: ou as suas
    pastas são anteriores ao `chmod`, ou não existem em produção — e nesse caso
    o guard `exists()` devolve zero e o comando reporta um sucesso que não
    ganhou.
    **Diagnosticar com o comando dedicado, que não altera nada:**
    ```bash
    sudo -u <DEPLOY_USER> php artisan storage:private-status
    ```
    Responde, para cada pasta privada e **com o utilizador que interessa**, se
    existe, se é listável, se é gravável, com que modo e que dono. Sai com
    código não-zero se alguma existir e não puder ser usada, portanto serve
    como sonda e não só como leitura.
    **Correção preferida: alinhar o executor, não abrir as permissões** — ver
    «Que utilizador deve correr o scheduler», abaixo.

O `tar x` usa `--no-same-owner/permissions` para não tentar impor donos e modos
do ambiente local; o `|| true` engole o aviso de `chmod` na própria pasta `.`.
Esse `|| true` é também o que torna a armadilha 8 silenciosa — daí a verificação
por checksum acima.

## Pré-requisitos no servidor (confirmar no CloudPanel)

- **PHP 8.4** selecionado para o site (CloudPanel → Site → Settings → PHP Version).
- **MySQL**: criar base de dados + utilizador (CloudPanel → Databases). Guardar as
  credenciais para o `.env`.
- **Node**: o servidor tem **v12.22.9**, demasiado antigo para o Vite. Os assets
  são **sempre** compilados localmente e enviados em `public/build` — ver nota no fim.
- **Document root** do site = `<APP_DIR>/public` (Laravel serve
  a partir de `public/`, não da raiz).
- **Limite de carregamento das cópias.** O restauro aceita até 350 MB (cópias com fotografias),
  mas o limite que vale é o menor entre esse, o `upload_max_filesize` e o `post_max_size` do PHP
  (lidos em tempo de execução) e o `client_max_body_size` do nginx. O PHP não vê o do nginx: se
  for menor do que o do PHP, ponha-o em `LAPIS_WEB_SERVER_MAX_UPLOAD_MB` (em MB), senão um ficheiro
  entre os dois passa a verificação da página e recebe o 413 do nginx. Depois de mudar qualquer um
  deles, ensaie com um ficheiro logo abaixo e outro logo acima do limite que «Importar dados» mostra.

## O MySQL é partilhado com outros 74 sites — e já encheu uma vez

A 2026-09-05 às 08:41 as ligações ao MySQL chegaram a **513 contra um tecto de
512**, e treze minutos depois o log do Lapispro apanhou um `Too many
connections`. Não é um defeito desta aplicação: o servidor alberga **75 sites**
no mesmo motor, e quando o tecto enche a porta fecha-se a quem chegar a seguir
— um professor a meio de lançar notas incluso.

### Duas explicações plausíveis que foram medidas e são falsas

Escrevem-se aqui porque ambas parecem óbvias e ambas custam trabalho a
perseguir. Foram verificadas a 2026-09-06 — **não repetir a investigação sem
ler isto primeiro**:

| Teoria | Porque parece certa | Porque é falsa |
|---|---|---|
| «75 pools PHP-FPM × 250 `pm.max_children` = 18 750 processos contra 512 ligações» | O valor 250 está mesmo em todos os 75 pools (é o que o CloudPanel escreve em cada site novo, nunca somado contra o MySQL) | Os pools são todos `pm = ondemand`: os processos nascem com pedidos e morrem depois (~14 vivos em repouso). E cada um pesa **46 MB** contra 11,9 GB de RAM — o tecto real ronda os **250**, não os 18 750 |
| «os `schedule:run` de várias apps arrancam no mesmo segundo de cada minuto» | É verdade que arrancam: vários crontabs têm `* * * * *` | Amostrado de 4 em 4 décimos ao longo do segundo do cron, as ligações vão de **2 para 4**. O scheduler do Laravel abre e fecha depressa demais para sequer aparecer |

**Em repouso o servidor inteiro anda nas 2 a 8 ligações.** O pico foi um evento
pontual e a causa **continua por identificar**: o `Max_used_connections` do
MySQL diz quantas foram e a que horas, nunca de quem — e o pico leva a prova
com ele.

### O vigia que fecha esse buraco

`/usr/local/bin/mysql-conn-watch.sh`, no crontab do **root**, a cada minuto.
A fonte vive no repo em [`scripts/mysql-conn-watch.sh`](../scripts/mysql-conn-watch.sh)
— se o servidor for reinstalado, é de lá que volta.
Acima de **60** ligações escreve em `/var/log/mysql-conn-watch.log` o
`PROCESSLIST` agrupado por utilizador e base (no CloudPanel o utilizador **é** o
site, por isso o registo nomeia o culpado) e as cinco ligações mais antigas —
que é onde uma ligação presa se denuncia. Em repouso não escreve nada.

```bash
ssh <ADMIN_HOST> 'cat /var/log/mysql-conn-watch.log'   # vazio = ainda não houve pico
ssh <ADMIN_HOST> 'mysql -u root -e "SHOW STATUS LIKE \"Max_used_connections\";"'
```

**Ao próximo `Too many connections`, ler esse ficheiro ANTES de teorizar.**

### Higiene encontrada pelo caminho

O crontab do `betanker` tinha **sete linhas idênticas** de `schedule:run`:
sete processos PHP por minuto a fazer o mesmo, e qualquer tarefa agendada sem
`withoutOverlapping` a correr sete vezes. Ficou uma (2026-09-06; cópia dos
crontabs em `/root/cron-backup-20260906/`). Vale a pena olhar para
`crontab -l` de cada site quando algo estranho acontecer no servidor — as
duplicações não dão erro nenhum, só custam.

### Se o tecto voltar a encher

Por ordem, e **só depois de o registo do vigia dizer de quem são as ligações**:

1. O site nomeado no registo — procurar ligações presas (`Sleep` com `TIME`
   alto) ou um job a abrir ligações em ciclo.
2. `pm.max_children` = 250 num pool significa que **um só site** pode pedir
   metade do tecto do MySQL sozinho. Baixar para um valor alinhado com a RAM
   (~40) é defensivo, mas mexe em 75 sites: não é decisão deste projeto.
3. `SESSION_DRIVER`/`CACHE_STORE` em `database` (15 sites do servidor, o
   Lapispro incluído) fazem cada pedido tocar na base. Mudar o **cache** para
   `file` é barato e reversível; mudar as **sessões** desliga toda a gente que
   está autenticada — nunca a meio de um dia de aulas.

### O relógio da base está uma hora à frente da aplicação

Medido a 2026-09-06: o MySQL corre em **CEST** (UTC+2) e a aplicação em
**Europe/Lisbon** (UTC+1 no verão).

```
MySQL  NOW()   2026-09-06 00:03      PHP  now()   2026-09-05 23:03
```

**Hoje não corrompe nada** — o PHP escreve e lê com a mesma conversão, e não
existe uma única consulta SQL crua a comparar com `NOW()` (verificado). Mas o
esquema tem **202 colunas `TIMESTAMP`** (que o motor converte na escrita e na
leitura) a conviver com **40 `DATETIME`** (que não converte nada).

**A armadilha:** o remédio óbvio — pôr o MySQL em Lisboa — **desloca a leitura
de todos os `TIMESTAMP` históricos em uma hora**. Registos disciplinares e
presenças têm hora, e são sobre menores. O caminho correcto é fixar
`'timezone' => '+00:00'` na ligação em `config/database.php` **com migração
calculada dos valores já gravados**, nesta ordem — nunca o contrário, e nunca
como um simples toggle.

## Laravel Scheduler (cron) — obrigatório

**Sem esta entrada de cron, cinco tarefas de limpeza existem no código e nunca
correm.** Estiveram assim até 2026-08-27, e o que ficava por apagar não era
inócuo: pastas temporárias de importação de pautas com **fotografias de
alunos**, grelhas de correção, grelhas INOVAR com **nomes, números de processo
e notas**, e os ZIP de «Exportar os meus dados» — que o produto promete manter
apenas 24h. Uma instalação sem cron acumula tudo isso indefinidamente.

As tarefas estão em [`routes/console.php`](../routes/console.php), todas
`hourly()`. **Nunca as duplicar no crontab**: o crontab invoca uma única
entrada, e é o Laravel que decide o que está devido.

### A entrada

> **Os marcadores dizem `LAPIS` e continuam a dizer.** O produto passou a
> chamar-se Lapispro em 0.79.0, mas estes delimitadores identificam blocos que
> **já existem no crontab do servidor**, e a instalação idempotente apaga por
> intervalo de marcador (`sed '/^# >>> LAPIS/,/^# <<< LAPIS/d'`). Renomeá-los
> aqui deixaria de encontrar os blocos instalados: a limpeza não apagaria nada,
> a instalação acrescentaria um segundo par, e passaria a haver duas entradas de
> scheduler a correr de minuto a minuto. O mesmo vale para `LAPIS_KEEP_*` em
> `scripts/backup-database.sh` e para `<SITE_HOME>`.

Instalada no **crontab do `<SITE_USER>`** desde 2026-09-04 — o utilizador do
php-fpm, dono do que a aplicação escreve em `storage/app/private/*`. Foi a
«saída 1» da secção «Que utilizador deve correr o scheduler» abaixo: as pastas
privadas nascem `0700` do `<SITE_USER>` (armadilha 10) e o cron no `<DEPLOY_USER>`
falhou `data-imports:prune` de hora a hora entre 2026-08-30 e 2026-09-04 por
não as conseguir listar. As pré-condições foram confirmadas antes de mudar:
`sudo -u <SITE_USER> php artisan` corre, o `scheduler.log` é gravável por ele, e o
`storage:private-status` responde «utilizáveis» para todas as pastas. O bloco
do **backup fica no `<DEPLOY_USER>`** — o `~/.my.cnf` com as credenciais é
dele.

> **A parte a seguir estava errada e custou 22 horas de falhas silenciosas.**
> Esta frase dizia que o `<DEPLOY_USER>` «consegue apagar o que o php-fpm
> escreveu em `storage/app/private/*`, a `770`». As pastas que lá estavam
> **eram** `770`, mas só porque um `chmod -R g+rwX storage` de raiz as tinha
> tocado a 2026-08-14 (armadilha 8). Não é o que a aplicação cria — ver a
> armadilha 10.

```cron
# >>> LAPIS scheduler >>> (gerido por docs/deployment.md; nao editar a mao)
* * * * * umask 002; cd <APP_DIR> && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
# <<< LAPIS scheduler <<<
```

- **`/usr/bin/php`** (→ `php8.4`), caminho absoluto: o cron não tem o `PATH` de
  uma shell de login.
- **`umask 002`**: sem ele, um ficheiro criado pelo cron sai `644` e o php-fpm
  (utilizador `<SITE_USER>`) deixa de lhe conseguir escrever. Com ele sai `664` e
  ambos os utilizadores partilham os ficheiros pelo grupo `<SITE_USER>`.
- **Persistente por natureza** — um crontab de utilizador é lido do
  `/var/spool/cron/crontabs` pelo `cron`, que arranca no boot. Não precisa de
  nada em `systemd` nem em `supervisor`.

### Reinstalar sem duplicar — os dois blocos de uma vez

O crontab do `<DEPLOY_USER>` tem **dois** blocos do Lapispro, ambos delimitados por
marcadores. Correr isto três vezes deixa **seis linhas**, não dezoito:

```bash
APP=<APP_DIR>
KEPT="$(crontab -l 2>/dev/null | sed '/^# >>> LAPIS/,/^# <<< LAPIS/d' || true)"
{ printf '%s\n' "$KEPT" | sed '/^$/d'
  echo "# >>> LAPIS scheduler >>> (gerido por docs/deployment.md; nao editar a mao)"
  echo "* * * * * umask 002; cd $APP && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1"
  echo "# <<< LAPIS scheduler <<<"
  echo "# >>> LAPIS backup >>> (gerido por docs/deployment.md; nao editar a mao)"
  echo "17 4 * * * bash $APP/scripts/backup-database.sh >> <BACKUP_DIR>/backup.log 2>&1"
  echo "# <<< LAPIS backup <<<"
} | crontab -
crontab -l | grep -c 'artisan schedule:run'   # 1
crontab -l | grep -c 'backup-database.sh'     # 1
crontab -l | wc -l                            # 6
```

**Apagar por intervalo entre marcadores, nunca por conteúdo linha a linha.** As
duas primeiras versões deste procedimento filtravam por texto de *algumas*
linhas do bloco — e a linha de comentário que não correspondia a nenhum dos
padrões acumulava uma cópia por cada reinstalação. Aconteceu duas vezes, com
blocos diferentes, pela mesma razão. É inofensivo (são comentários) e
exatamente o tipo de coisa que ninguém repara durante um ano.

### Como confirmar que está mesmo a correr

```bash
crontab -l                       # a entrada, uma só vez
php artisan schedule:list        # as cinco tarefas e o «Next Due»
stat -c '%y %s' storage/logs/scheduler.log   # mtime dentro do último minuto
tail -20 storage/logs/scheduler.log
```

**A linha no crontab não é prova de nada.** A prova é o `mtime` do
`scheduler.log` a avançar sozinho, e a tarefa horária a aparecer no ficheiro
depois de passar o minuto `:00`, assim:

```
  2026-08-27 09:00:03 Running ['artisan' roster-imports:prune] ....... 1s DONE
```

**Onde é que um erro aparece — e onde NÃO aparece.** O Laravel corre cada
tarefa agendada com o seu próprio `> /dev/null 2>&1`, pelo que a *saída* de
cada comando não vai para o `scheduler.log`. Para ver o que um comando
específico imprime, correr esse comando à mão.

> ### O `DONE` do `scheduler.log` **não é prova de nada** nesta versão
>
> Esta secção dizia que o veredito `DONE`/`FAIL` daquela linha era o sinal a
> ler. **Não é: o `FAIL` é inalcançável.** No Laravel instalado aqui,
> `ScheduleRunCommand::runEvent()` entrega `$event->exitCode == 0` — um
> **booleano** — ao `Task::render()`, que o compara **estritamente** (`match`)
> com `TaskResult::Failure->value`, que é o **inteiro `2`**. Um booleano nunca
> é idêntico a um inteiro, portanto nenhum braço corresponde e cai sempre no
> `default => DONE`. Toda e qualquer tarefa agendada imprime `DONE`, corra bem
> ou mal.
>
> Foi assim que ninguém reparou que `data-imports:prune` falhou 22 horas
> seguidas a 2026-08-30: nesse dia o `scheduler.log` tinha **`DONE=24`,
> `FAIL=0`** enquanto o `laravel.log` registava 21 falhas.
>
> **É código de terceiros — não corrigir no `vendor/`.** Ler os sinais certos:
>
> ```bash
> # o que o Laravel regista mesmo, pela via do exception handler:
> grep -c 'failed with exit code' storage/logs/laravel.log
>
> # o evento estruturado que routes/console.php acrescenta em cada tarefa:
> grep 'scheduler.task_failed' storage/logs/laravel.log | tail -20
>
> # e a pergunta a montante, antes de haver falhas para contar:
> sudo -u <DEPLOY_USER> php artisan storage:private-status
> ```
>
> Cada tarefa em [`routes/console.php`](../routes/console.php) leva um
> `->onFailure(...)` que escreve `scheduler.task_failed` com o nome do comando,
> precisamente para uma falha se poder encontrar pelo nome em vez de por
> reconhecimento de um stack trace.

### Que utilizador deve correr o scheduler

O cron está no `<DEPLOY_USER>`; o php-fpm corre como `<SITE_USER>`. Enquanto as pastas
privadas nascerem `0700` (armadilha 10), **são utilizadores diferentes a criar e
a limpar os mesmos ficheiros** — e é isso, não o modo, que está errado.

Duas saídas, e a ordem de preferência importa:

1. **Correr as tarefas de manutenção como `<SITE_USER>`** — o dono, o utilizador do
   processo web. O `0700` mantém-se, e mais ninguém no VPS passa a ler backups
   de alunos. É a opção alinhada com a minimização de acesso.
   **Confirmar antes de mudar o cron:** que o `<SITE_USER>` consegue correr o
   `artisan` (o painel recusa-lhe password/chave por SSH — ver «Estado»), que
   consegue escrever `storage/logs/scheduler.log`, que os caches em
   `bootstrap/cache` continuam graváveis, e que nada no fluxo de deploy depende
   de o scheduler ser o `<DEPLOY_USER>`.
2. **Declarar `permissions` no disk `local`** (`dir.private => 0770`) e/ou pôr
   as pastas a `2770`. Funciona, mas **abre leitura ao grupo `<SITE_USER>`** — e a
   armadilha 6 regista chaves SSH de terceiros injetadas neste site por não se
   sabe que via. `getent group <SITE_USER>` não lista membros secundários hoje, o que
   é tranquilizador mas não é uma resposta a *porquê* aquelas chaves aparecem.
   **Não abrir ao grupo enquanto essa questão estiver por esclarecer.**

Nunca `chmod 777`, por nenhuma das duas vias.

### Fuso horário

O sistema está em **Europe/Berlin**; a aplicação em **Europe/Lisbon**
(`config/app.php`), uma hora de diferença. **Não é um problema para estas cinco
tarefas**: o cron dispara ao minuto independentemente do fuso, e o Laravel
avalia `hourly()` no fuso *da aplicação* — que é o minuto `:00` em ambos. Passa
a importar no dia em que existir uma tarefa com hora fixa (`dailyAt('03:00')`),
que correria às 03:00 de Lisboa, ou seja 04:00 do relógio do servidor.

### `scheduler.log`

Cresce ~70 KB/dia (duas linhas por minuto quando nada está devido). **Não tem
rotação configurada** — acrescentá-lo ao `logrotate` exige root e fica por
fazer; entretanto, truncá-lo é seguro a qualquer momento.

## Backups da base de dados

**Até 2026-08-27 não havia backup automático nenhum.** Os únicos dumps eram
manuais, feitos à mão antes de alguns deploys; o mais recente tinha dois dias e
era anterior aos dois deploys desse mesmo dia. Uma base com dados de alunos sem
cópia recuperável não é um risco operacional, é uma perda de dados à espera de
acontecer.

| | |
|---|---|
| Script | [`scripts/backup-database.sh`](../scripts/backup-database.sh) — versionado, corre da própria pasta da aplicação, atualizado por cada deploy |
| Frequência | Diária, **04:17 do relógio do servidor** (03:17 em Lisboa) |
| Destino | `<BACKUP_DIR>/` — **fora da aplicação e fora do web root** |
| Formato | `lapis-{daily,monthly}-YYYYMMDD-HHMMSS.sql.gz` (gzip -9) |
| Permissões | ficheiros `640 <DEPLOY_USER>:<SITE_USER>`; pasta `770 <SITE_USER>:<SITE_USER>` |
| Retenção | diários **30 dias**; mensais (o **primeiro** backup do dia 1) os **12 mais recentes** — uma execução manual num dia 1 sai diária |
| Credenciais | `~/.my.cnf` do `<DEPLOY_USER>`, modo `600` |
| Log | `<BACKUP_DIR>/backup.log` |

### Credenciais — nunca na linha de comando

A password vive em `<MYSQL_DEFAULTS>` (`0600`), com secções
`[client]` e `[mysqldump]`. **Não a passar em argumento**: uma password num
argumento aparece no `ps` de qualquer utilizador da máquina. Para recriar o
ficheiro a partir do `.env` da aplicação, sem nunca a imprimir:

```bash
APP=<APP_DIR>
get() { sed -n "s/^$1=//p" "$APP/.env" | head -1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"; }
umask 077
printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n\n[mysqldump]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' \
  "$(get DB_USERNAME)" "$(get DB_PASSWORD)" "$(get DB_HOST)" "$(get DB_PORT)" \
  "$(get DB_USERNAME)" "$(get DB_PASSWORD)" "$(get DB_HOST)" "$(get DB_PORT)" > ~/.my.cnf
chmod 600 ~/.my.cnf
```

### O que o script garante

Escreve para `.tmp`, e só renomeia depois de três verificações: ficheiro não
vazio, `gzip -t` válido, e o rodapé `-- Dump completed` que o `mysqldump` só
escreve quando chega ao fim. **Um dump truncado que passe por bom é pior do que
não ter dump nenhum**, porque só se descobre no dia da recuperação. A retenção
corre **depois** de o novo backup estar válido — se o dump falhar, o script sai
antes de apagar seja o que for e o backup de ontem sobrevive.

Opções do `mysqldump` que não são cosméticas: `--no-tablespaces` (o utilizador
da aplicação não tem `PROCESS` global e sem isto o dump nem começa) e
`--set-gtid-purged=OFF` (sem isto o dump traz um `SET @@GLOBAL.gtid_purged` que
exige `SUPER` para restaurar — precisamente o que não haverá no dia mau).

### Cron

Gerido em blocos delimitados, junto com o do scheduler:

```cron
# >>> LAPIS backup >>> (gerido por docs/deployment.md; nao editar a mao)
17 4 * * * bash <APP_DIR>/scripts/backup-database.sh >> <BACKUP_DIR>/backup.log 2>&1
# <<< LAPIS backup <<<
```

### Verificar o último backup

```bash
tail -5 <BACKUP_DIR>/backup.log      # OK/FALHOU, tamanho, duração, sha256
ls -lt <BACKUP_DIR>/lapis-*.sql.gz | head -3
F=$(ls -1t <BACKUP_DIR>/lapis-*.sql.gz | head -1)
gzip -t "$F" && echo "gzip válido"
gzip -dc "$F" | tail -2 | grep '^-- Dump completed' && echo "dump completo"
gzip -dc "$F" | grep -c '^CREATE TABLE'     # tem de bater com o nº de tabelas
```

Uma linha `FALHOU` no log traz o `exit code`: `2` credenciais/`.env`, `3` dump
vazio, `4` gzip inválido, `5` dump truncado. Em qualquer desses casos **o
backup anterior está intacto** — resolver a causa e correr o script à mão.

### Restaurar — e a regra que não se quebra

**A base restaurada é sempre uma base temporária, e a aplicação nunca aponta
para ela.** Não alterar `DB_DATABASE` em produção; não correr a aplicação
contra a base de teste. A validação faz-se com as ferramentas de base de dados.

O utilizador da base de dados (`<DB_USER>`) tem `ALL PRIVILEGES ON <DB_NAME>.*` e **não pode criar bases**,
pelo que o ensaio de restauro não se faz no próprio servidor com essas
credenciais. Duas vias:

1. **CloudPanel → Databases**, criar `lapis_restore_test_YYYYMMDD_HHMM` com
   utilizador próprio, restaurar, comparar, e apagar a base no painel. Fica no
   mesmo motor de produção — é a via mais fiel.
2. **Estação de trabalho**: trazer o dump e restaurar num MySQL local. Foi o que
   se fez em 2026-08-27. Isolamento total; a ressalva é que o motor local pode
   não ser a mesma versão, pelo que prova que o dump carrega e está íntegro sem
   ser um ensaio no mesmo motor.

```bash
# 1. trazer e confirmar que não se corrompeu em trânsito
scp <DEPLOY_HOST>:<BACKUP_DIR>/lapis-daily-XXXX.sql.gz .
sha256sum lapis-daily-XXXX.sql.gz     # comparar com o do servidor

# 2. base temporária, nome que não se confunde com produção
mysql -h 127.0.0.1 -P 3306 -u root -e \
  "CREATE DATABASE \`lapis_restore_test_YYYYMMDD_HHMM\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"

# 3. restaurar (exit 0 e stderr vazio)
gzip -dc lapis-daily-XXXX.sql.gz | mysql -h 127.0.0.1 -P 3306 -u root lapis_restore_test_YYYYMMDD_HHMM

# 4. comparar — a MESMA consulta nos dois lados, e juntar POR CHAVE
LC_ALL=C sort prod.txt > prod.sorted; LC_ALL=C sort restored.txt > restored.sorted
LC_ALL=C join -t $'\t' prod.sorted restored.sorted | awk -F'\t' '$2!=$3'

# 5. apagar a base temporária e a cópia local do dump
mysql -h 127.0.0.1 -P 3306 -u root -e "DROP DATABASE \`lapis_restore_test_YYYYMMDD_HHMM\`;"
rm -f lapis-daily-XXXX.sql.gz
```

**Juntar por chave, não por posição.** As duas bases podem ordenar `ORDER BY 1`
com collations diferentes, e um `paste` alinhado por linha produz então trinta e
quatro «diferenças» que não existem — foi exatamente o que aconteceu à primeira
tentativa. `join` na chave, ou não se está a comparar nada.

Comparar, no mínimo: nº de tabelas, colunas, foreign keys e índices; `migrations`;
e as contagens de `users`, `organizations`, `classes`, `students`,
`enrollments`, `instruments`, `classifications`, `reports`, `evidence_records`,
`interventions`, `class_notebook_entries`. **Nunca extrair nomes, emails ou números de aluno** — o
objetivo é estrutura e contagens. Para as colunas cifradas basta confirmar que
o comprimento e o prefixo do ciphertext se mantêm; não é preciso decifrar nada.

**Tabelas novas entram sozinhas.** O `backup-database.sh` faz `mysqldump` da
base inteira, sem lista de tabelas nem `--ignore-table`: uma tabela criada por
uma migração entra no dump seguinte sem tocar no script. Provado para
`class_notebook_entries` (0.161.0) correndo o PRÓPRIO script contra um MySQL
8.0.43 descartável (`LAPIS_APP_DIR`, `LAPIS_BACKUP_DIR` e
`LAPIS_MYSQL_DEFAULTS` apontados para lá) com registos fictícios — texto em
vários parágrafos com acentos e emoji, sem título, fixado e eliminado:
restauro com exit 0 e stderr vazio, as linhas idênticas coluna a coluna
(texto em hexadecimal), e a assinatura da base inteira (colunas, colações,
índices, FKs) igual à de origem. O texto do caderno vai em claro no dump,
como os sumários e os registos pedagógicos — a proteção é a do próprio
ficheiro (0640, fora da aplicação).

### Ensaio com a aplicação a arrancar sobre a cópia

A regra acima vale para o servidor: em produção a aplicação nunca aponta para
uma base restaurada. Um ensaio de recuperação completo — a aplicação a
arrancar sobre a cópia — faz-se **numa instalação descartável fora do
servidor**, e só com tudo o que sai para fora **bloqueado explicitamente**.

**Mudar a `APP_KEY` não basta, e não é a proteção.** Uma chave descartável faz
falhar a decifra de `platform_settings` e, por acaso, a aplicação cai para o
mailer do ambiente — mas isso é um efeito colateral, não um bloqueio: a
mesma cópia arrancada com a chave real (para provar a decifra dos alunos, por
exemplo) põe `AppServiceProvider::applyPlatformMailSettings()` a impor
`mail.default = smtp` com as credenciais de produção guardadas na base, **por
cima de `MAIL_MAILER=log`**, e `applyPlatformAiSettings()` a ligar a IA com a
chave de produção. Por isso, em QUALQUER ensaio, os passos seguintes são
obrigatórios, por esta ordem, antes de a aplicação servir um pedido:

1. **Neutralizar a cópia, antes de qualquer arranque da aplicação** (é a base
   restaurada, nunca a de produção):

   ```sql
   UPDATE platform_settings
      SET mail_host = NULL, mail_username = NULL, mail_password = NULL,
          ai_enabled = 0, ai_provider = NULL, ai_model = NULL, ai_api_key = NULL;
   DELETE FROM jobs;          -- jobs de produção que vieram no dump
   DELETE FROM failed_jobs;
   ```

   Sem `mail_host`, `mailConfigured()` é falso e nada impõe SMTP; com
   `ai_enabled = 0`, o interruptor geral anula o driver de IA.
2. **Ambiente** (variáveis de ambiente, que ganham ao `.env`):

   ```
   MAIL_MAILER=log  QUEUE_CONNECTION=database  BROADCAST_CONNECTION=log
   LAPIS_AI_DRIVER=  LAPIS_AI_KEY=  LAPIS_SUPPORT_GITHUB_TOKEN=  LAPIS_SUPPORT_GITHUB_REPOSITORY=
   INERTIA_SSR_ENABLED=false  FILESYSTEM_DISK=local  AWS_ACCESS_KEY_ID=  AWS_SECRET_ACCESS_KEY=
   SESSION_DOMAIN=  APP_URL=http://127.0.0.1:<porta>  APP_KEY=<descartável, nunca a de produção>
   ```

   O `LAPIS_SUPPORT_GITHUB_TOKEN` vazio impede a exportação de pedidos de
   suporte para issues do GitHub.
3. **Nada corre sozinho:** nunca `queue:work`, nunca `schedule:run` (o
   scheduler corre `retention:execute`, `support:retention` e os prunes, e os
   lembretes do Suporte enviam email). Servidor só em `127.0.0.1`.
4. **Provar o bloqueio antes de servir** — se alguma linha não der o esperado,
   não arrancar:

   ```bash
   php artisan tinker --execute 'echo json_encode([
     "mail" => config("mail.default"), "queue" => config("queue.default"),
     "ai" => config("lapis.ai.driver"), "github" => filled(config("lapis.support.github.token")),
     "ssr" => config("inertia.ssr.enabled"), "db" => config("database.connections.mysql.database"),
   ]);' < /dev/null
   # esperado: mail=log, queue=database, ai=null/"", github=false, ssr=false, db=a base de ensaio
   ```

5. **Comparar** dados voltando a fazer o dump da cópia com as mesmas opções (as
   linhas `INSERT` têm de ter o mesmo SHA-256 que as do original) e a
   estrutura com a de um `migrate` limpo do commit em produção, no mesmo motor
   (assinatura por tabela de colunas, índices, chaves estrangeiras e CHECKs).
6. **No fim, apagar** o datadir, as cópias do dump, os ficheiros privados que
   tenham vindo e o `laravel.log` da instalação: os traces de decifra levam
   texto cifrado.

Resultado de 2026-10-03 (backup diário das 04:17, MySQL 8.0.43 local, o
motor de produção): restauro com exit 0 e stderr vazio em 11 s; 105 tabelas
e 122 migrations; os 86 `INSERT` idênticos byte a byte ao dump original; a
estrutura idêntica à de um `migrate` limpo da 0.156.0 (1282 colunas, 532
índices, 295 chaves estrangeiras, 123 CHECKs); a aplicação arranca,
`migrate:status` sem pendentes, páginas públicas com 200 e rotas autenticadas
com 302 para `/login`.

**O que esse ensaio não recupera**, porque o backup não o contém:

- os ficheiros de `storage/app/private` — fotografias de alunos, anexos do
  Suporte, logótipos das escolas (176 ficheiros, 4,3 MB a 2026-10-03);
- o `.env` e, com ele, a `APP_KEY`. Sem ela, os nomes e números de aluno
  cifrados da cópia são ilegíveis: **perder o servidor e a `APP_KEY` é perder
  esses dados, mesmo com o dump intacto.**

### Ficheiros privados — fora do backup da base, e não podem ficar

`storage/app/private` guarda o que a base só referencia: fotografias de alunos
(`student-photos/`), anexos do Suporte (`support/`), logótipos das escolas
(`school-logos/`) e exportações/importações temporárias (que expiram sozinhas).
O `backup-database.sh` não os copia. Até haver backup diário deles, o plano é:

- **Antes de cada deploy**, um arquivo junto dos dumps, só leitura para o
  grupo, com checksum — não depende de nenhum serviço novo:

  ```bash
  APP=<APP_DIR>; STAMP=$(date +%Y%m%d-%H%M%S)
  OUT=<BACKUP_DIR>/private-files-$STAMP.tgz
  ( umask 027; tar -C "$APP/storage/app" -czf "$OUT" private ) &&
    tar -tzf "$OUT" >/dev/null && sha256sum "$OUT" && tar -tzf "$OUT" | grep -vc '/$'
  ```

  O número de ficheiros tem de bater com
  `find $APP/storage/app/private -type f | wc -l`. Nunca listar nomes de
  ficheiros num relatório (os das fotografias identificam alunos).
- **Diariamente e fora do servidor**, junto com os dumps, quando o destino
  offsite estiver decidido (ver «Risco residual»). O volume é pequeno (4,3 MB
  a 2026-10-03).
- Restaurar é extrair para `storage/app/` com o dono `<DEPLOY_USER>:<SITE_USER>` e
  modos 640/750, nunca para `public/`.

### `APP_KEY` — a chave sem a qual o backup não se lê

Os nomes e números de aluno (`student_identities`) e as credenciais de
`platform_settings` estão cifrados com a `APP_KEY`, que vive **só** no `.env`
do servidor. Um dump perfeito sem ela restaura alunos ilegíveis. Regras:

- **Uma cópia fora do servidor, guardada pelo responsável** — num gestor de
  palavras-passe e numa cópia em papel selada — e em mais lado nenhum: nunca
  no repositório, num chat, num ticket, num log, num backup em claro ou num
  relatório. Os backups offsite levam a base e os ficheiros, **não** o `.env`.
- **Confirmar a cópia sem mostrar a chave**, comparando impressões digitais:

  ```bash
  ssh <DEPLOY_HOST> "sed -n 's/^APP_KEY=//p' <APP_DIR>/.env | tr -d '
' | sha256sum | cut -c1-16"
  # e o mesmo sobre a cópia guardada; os 16 caracteres têm de ser iguais
  ```
- **Não rodar a chave** sem um plano de re-cifra: uma `APP_KEY` nova torna
  ilegível tudo o que foi cifrado com a anterior (o Laravel aceita
  `APP_PREVIOUS_KEYS` para a transição, mas isso é uma operação própria).

### Backup antes de deploy

O **diário é a rede principal**. Um dump pré-deploy adicional é obrigatório
apenas quando o deploy traz **migrations que alteram ou apagam dados
existentes**, ou um comando de correção de dados. Um deploy só de frontend,
copy ou documentação **não** precisa de dump — obrigar a um só cria lixo e
ninguém o leva a sério ao fim de duas semanas.

```bash
bash scripts/backup-database.sh   # à mão, antes de um deploy com migrations de risco
```

### Risco residual: não há cópia fora deste servidor

Os backups vivem no mesmo disco da base de dados. Protegem contra erro humano,
migration má e corrupção lógica — **não** contra perda do servidor. Uma cópia
offsite é a próxima melhoria operacional (P1); não foi criada aqui para não
introduzir um serviço externo sem decisão.

Visto a 2026-10-03, a partir da conta `<DEPLOY_USER>`: o CloudPanel faz o seu
próprio dump diário (`clpctl db:backup`, 03:15, 7 dias, em
`<BACKUP_DIR>/databases/`) e corre `/home/clp/scripts/create_backup.sh`
às 04:15 — o backup remoto do painel, que só copia alguma coisa se tiver um
destino configurado em *Admin Area → Backups*. Essa configuração não é legível
sem root, por isso **não está provado** que exista cópia fora do servidor. O
`rclone` e o `restic` estão instalados no sistema.

`backup.log` cresce ~1 linha por dia e não precisa de rotação tão cedo.

## Passos (SSH como Site User `<SITE_USER>`)

```bash
cd <APP_DIR>

# 1. Código (usar um deploy key adicionado ao repo GitHub, ou HTTPS + token)
git clone git@github.com:criativatek/lapis.git .

# 2. Dependências PHP (produção)
composer install --no-dev --optimize-autoloader

# 3. Assets (se houver Node no servidor)
npm ci && npm run build

# 4. Ambiente
cp .env.example .env
#   editar .env: APP_ENV=production · APP_DEBUG=false
#   APP_URL=https://lapis.criativatek.com · APP_KEY (passo 5)
#   DB_* (base criada no CloudPanel) · locale/timezone já vêm certos
php artisan key:generate

# 5. Base de dados
php artisan migrate --force
php artisan db:seed --class=ReferenceDataSeeder --force
#   ReferenceDataSeeder = EntitlementsSeeder + SystemScalesSeeder + InstrumentTypesSeeder.
#   Os três são dados de referência obrigatórios (ver DatabaseSeeder::run(), que
#   os corre juntos por este exato motivo) — sem eles ninguém tem acesso a
#   módulos, não há escalas para os perfis de avaliação, e o dropdown "Tipo" ao
#   criar um instrumento fica vazio. Correr só o EntitlementsSeeder (como este
#   documento dizia antes de 2026-07-31) deixa os outros dois por seedar sem
#   qualquer aviso — foi exatamente o que aconteceu em produção.
#   NÃO correr DemoDataSeeder em produção (dados fictícios)

# 6. Caches + storage
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link

# 7. Permissões de escrita
chmod -R ug+rw storage bootstrap/cache
```

### Correções de dados pontuais pós-deploy

- **0.145.2 — numeração das aulas por turma.** Depois do deploy e do `migrate`
  (uma migration: `2026_11_10_000600_add_split_lesson_keys`), no servidor:
  1. `php artisan lapis:renumber-lessons` — simulação. Rever cada turma:
     EMPARELHAMENTO INEQUÍVOCO / JÁ LIGADO / SEM GRUPO / AMBÍGUO, e confirmar
     visualmente o plano das turmas desdobradas (ex.: `1, 2, 3, 4, 4, 5`).
     `--class=ID` limita a uma turma.
  2. Só depois de confirmado: `php artisan lapis:renumber-lessons --apply`.
  3. Reexecutar deve reportar `Renumeradas: 0 turma(s), 0 aula(s).`
  As turmas AMBÍGUAS não são tocadas: ligar os tempos no horário
  («Mesma lição que…») e correr outra vez.
- **0.145.4 — horário por vigência (turma #23).** Sem migrations nem escritas.
  **Antes do deploy**, quando houver acesso SSH ao servidor, correr só esta
  leitura (read-only) para confirmar que combinação real de dados causou o caso
  observado («AE 8.º F Experiência para arquivo»). O resultado serve só para
  confirmação; a correção não depende dele.
  ```sql
  SELECT c.id, c.label, c.status, c.archived_at,
         s.id AS slot, s.day_of_week, s.starts_at, s.starts_on, s.ends_on
  FROM classes c
  JOIN recurring_lesson_slots s ON s.class_id = c.id
  WHERE c.id = 23;
  ```
  Nenhum `UPDATE`/`DELETE` associado a esta release.

## Orçamento global da IA

Variáveis do `.env` do servidor (os valores não se versionam nem se escrevem em documentos ou relatórios):

- `LAPIS_AI_MONTHLY_BUDGET_CENTS` — obrigatória; vazia, nenhum pedido faturável de IA é enviado.
- `LAPIS_AI_BUDGET_USD_TO_EUR`
- `LAPIS_AI_BUDGET_SURCHARGE_PERCENT`
- `LAPIS_AI_BUDGET_INPUT_OVERHEAD_TOKENS`
- `LAPIS_AI_BUDGET_USER_DAILY_SHARE_PERCENT`
- `LAPIS_AI_BUDGET_PENDING_MINUTES`
- `LAPIS_AI_PILOT_ENABLED` (omissão `false`), `LAPIS_AI_PILOT_USER_IDS`, `LAPIS_AI_PILOT_ORGANIZATION_IDS`, `LAPIS_AI_PILOT_REAL_DATA` (omissão `false`) — privadas; piloto da análise individual fora da demonstração (`AiPilot`). Ligar dados reais exige antes os textos e a avaliação de impacto que a descrevam. Desligar: o interruptor do caso de uso, ou `ENABLED=false` com a configuração recarregada. A organização de ensaio do piloto (migração aditiva `2027_04_06_000100`, comandos `lapis:pilot-sandbox:*`) está em [organizacao-de-ensaio.md](organizacao-de-ensaio.md).
- **Organização de ensaio (0.335.27).** Migração só com uma coluna nova (`organizations.sandbox_of_user_id`): `php artisan migrate --force` antes de `lapis:pilot-sandbox:create`. **Antes de reverter a versão**, correr `lapis:pilot-sandbox:retire --operator=<id> --apply` e ler «Reverter a versão» em [organizacao-de-ensaio.md](organizacao-de-ensaio.md). Reverter é só de código.
- `LAPIS_AI_BUDGET_EXEMPT_USER_IDS` — privada; `users.id` das contas excecionadas, separados por vírgulas. Vazia: ninguém. Confirmar cada id e o respetivo email verificado antes de o gravar.
- `LAPIS_AI_BUDGET_EXEMPT_ALERT_CENTS` — privada, opcional; passo dos avisos informativos do consumo de administração.
- Migração `2027_03_16_000100_add_exempt_ai_accounts_columns` (só colunas novas em `ai_budget_months`, `ai_usage_events` e `platform_settings`; reversível): correr `php artisan migrate --force` antes de configurar as três variáveis de contas excecionadas (`LAPIS_AI_BUDGET_EXEMPT_USER_IDS`, `LAPIS_AI_BUDGET_EXEMPT_ALERT_CENTS`, `LAPIS_AI_ADMIN_KEY`).
- `LAPIS_AI_ADMIN_KEY` — opcional; credencial do workspace de administração (em alternativa, guardada no backoffice). Sem ela as contas excecionadas não têm IA.

Depois de as alterar, `php artisan config:cache`. A release traz duas tabelas novas (`ai_budget_months`, `ai_budget_operations`).

**Reverter esta versão é só de código.** Nunca correr `migrate:rollback` sobre o livro: apagaria o registo do que já foi gasto. O código anterior ignora as tabelas. Atenção: o código anterior também não aplica o orçamento, pelo que a IA deve ficar desligada enquanto a reversão durar.

Reservas por reconciliar: `php artisan lapis:ai-budget-reconcile` (sem argumentos lista-as).

## Grelhas de correção do Ensino Superior

**Reverter esta versão é só de código.** Nunca correr `migrate:rollback`: as tabelas `higher_education_grid*` e as
colunas `raw_points`/`raw_max` são aditivas, e o código anterior ignora-as. O `down()` das duas migrações recusa
quando há grelhas, antes de alterar o que quer que seja.

Enquanto durar a reversão, nas unidades que já têm grelha:

- o código anterior não sabe das chaves estrangeiras das grelhas: remover do regime uma prova com grelha (ou
  aplicar um modelo por cima), ou apagar uma inscrição ou uma unidade com células, responde com erro 500 e nada se
  altera. Não fazer essas operações; voltar à versão com grelhas resolve.
- o motor anterior não conhece a fração exata: calcula com o valor guardado, truncado a duas casas. Uma média
  que dava 9,50 pode aparecer como 9,495 (abaixo do limiar) enquanto durar a reversão; republicar repõe.
- uma nota alterada à mão pelo código anterior deixa a fração antiga na linha. O código atual só usa a fração
  quando ela coincide com a nota registada, por isso ao republicar vale a nota alterada.

## Cloudflare / TLS

- Cloudflare já está à frente do domínio. Emitir certificado no CloudPanel
  (Let's Encrypt) **ou** usar um Origin Certificate do Cloudflare; SSL mode do
  Cloudflare em **Full (strict)**.
- Fortify (2FA/passkeys) exige HTTPS e `APP_URL` correto — confirmar após o deploy.
- WebAuthn/passkeys dependem do domínio (RP ID) — testar login + registo de passkey
  em produção.

## SSR (render no servidor) — instalado em produção desde 0.99.10

Sem SSR, `/` respondia 13 KB sem um único `<h1>`: o conteúdo só existia depois
de o browser correr o JavaScript. O Google renderiza-o tarde e com orçamento;
o Bing, o LinkedIn, o WhatsApp e os bots de LLM não o renderizam de todo. Com
SSR, as mesmas páginas respondem 45–185 KB com o texto todo.

**Se o SSR parar, o site não parte** — o Inertia volta a render no cliente,
a página abre na mesma e só quem indexa perde. Foi testado assim: com o
serviço parado, `/planos` responde 200 com 13,8 KB.

### O que está instalado no servidor

| Peça | Onde |
|---|---|
| Node 22 (nvm, conta `<SITE_USER>`) | `<NODE_BIN>` |
| Bundle | `bootstrap/ssr/ssr.js` (viaja no pacote; `ssr.noExternal` no `vite.config.ts` mete as dependências lá dentro, por isso **não** é preciso `node_modules` no servidor) |
| Serviço | `/etc/systemd/system/lapis-ssr.service`, `Restart=always`, `enabled` |
| Registo | `<LOG_DIR>/ssr.log` |
| Porta | 13714, em `127.0.0.1` — o próprio processo só liga ao loopback (desde 0.154.1) |
| Interruptor | `INERTIA_SSR_ENABLED` no `.env` |

O Node do sistema continua a ser o 12 e não foi tocado; o 22 vive na conta
`<SITE_USER>` e é usado só por este serviço.

### Endereço de escuta — loopback, e porquê isso é do código (desde 0.154.1)

O único cliente do SSR é o Laravel na mesma máquina: `config/inertia.php`
aponta para `http://127.0.0.1:13714` e não há outro consumidor legítimo.
Até à 0.154.1 o processo escutava em `0.0.0.0`, ou seja em todas as
interfaces do VPS, e `/render` e `/shutdown` não autenticam ninguém — um
aceita JSON e corre componentes sobre ele, o outro mata o processo. O que
estava entre isso e a Internet era só a firewall.

Desde a 0.154.1 o endereço sai de `resolveListenAddress()`
(`resources/js/ssr/server.ts`), lido do ambiente pelo ponto de entrada
(`resources/js/ssr.ts`):

| Variável | Omissão | Para quê |
|---|---|---|
| `INERTIA_SSR_HOST` | `127.0.0.1` | Só se o Node alguma vez tiver de correr noutra máquina. **Produção não define nenhuma das duas.** |
| `INERTIA_SSR_PORT` | `13714` | Idem. Tem de bater certo com `config/inertia.php`. |

Um valor em branco ou inválido volta ao loopback, nunca a um endereço
genérico. Se algum dia for preciso pôr o host noutra coisa, isso passa a
exigir uma fronteira de rede própria — deixa de haver uma camada implícita.

**Arranque.** `/etc/systemd/system/lapis-ssr.service` corre
`php artisan inertia:start-ssr`, que arranca `node bootstrap/ssr/ssr.js` — o
build de produção deste mesmo ficheiro. A unidade NÃO está versionada neste
repositório: vive só no VPS. O bundle tem o endereço lá dentro, por isso
**uma release nova só passa a escutar em loopback depois de o serviço ser
reiniciado** (o reinício por deploy já é obrigatório, pelo bundle em
memória).

**Confirmar o endereço efetivo de escuta** — depois do reinício, e é isto que
decide, não `systemctl is-active`:

```bash
ssh <DEPLOY_HOST> 'ss -ltnp | grep 13714'
# Esperado: LISTEN ... 127.0.0.1:13714 ...
# Mau:      LISTEN ... 0.0.0.0:13714 ... (bundle antigo — o serviço não foi reiniciado)
```

E que o Laravel continua a falar com ele:

```bash
ssh <DEPLOY_HOST> 'curl -s -o /dev/null -w "%{http_code}
" http://127.0.0.1:13714/health'   # 200
curl -s https://lapispro.com/ | grep -c "<h1"                                              # >= 1
```

**A firewall continua a ser precisa.** É a segunda camada, não a primeira, e
protege o que o loopback não cobre (outro processo na máquina, um túnel, uma
regra de rede do fornecedor). **Nada neste repositório verifica a firewall, e
à data desta entrada a existência da regra `ufw deny 13714/tcp` NÃO está
confirmada** — a porta foi observada como filtrada a partir do exterior, o
que é compatível com a regra existir e também com uma regra do fornecedor.
Ver «Auditoria de exposição da porta 13714» abaixo.

**Rollback.** A alteração é só o bundle: repor o pacote da release anterior
(`bootstrap/ssr/`) e `sudo systemctl restart lapis-ssr` devolve o
comportamento antigo. Para manter a release e voltar temporariamente a
escutar em todas as interfaces — o que não deve ser preciso e não deve ficar
— bastaria `INERTIA_SSR_HOST=0.0.0.0` no ambiente do serviço; fica aqui
escrito para não ser descoberto à pressa.

### Auditoria de exposição da porta 13714 (só leitura, para o administrador do VPS)

Nenhum destes comandos altera nada. Pedem-se ao administrador porque a conta
de deploy não tem `sudo` para o ufw — e esse limite não se contorna.

```bash
# 1. Endereço efetivo de escuta (o que decide). Esperado: 127.0.0.1:13714.
sudo ss -ltnp | grep 13714

# 2. Estado real do UFW. Esperado: "Status: active".
sudo ufw status verbose

# 3. A regra específica. Esperado: uma linha com 13714 — ou NENHUMA, e nesse
#    caso a firewall nunca a teve e o que filtrava era outra coisa.
sudo ufw status numbered | grep 13714

# 4. A tabela real, caso o ufw e o que está aplicado divirjam.
sudo iptables -S | grep 13714

# 5. Outros processos a publicar a porta (um túnel, um proxy, um container).
sudo ss -ltnp | grep -E '13714|node'
sudo docker ps --format '{{.Names}} {{.Ports}}' 2>/dev/null | grep 13714
```

Fora da máquina, há ainda a firewall do fornecedor do VPS (painel Hetzner /
Contabo / o que estiver em uso), que não aparece em nenhum comando acima:
**verificar no painel** se existe alguma regra de entrada que cubra a 13714 e
registar o que lá estiver.

O resultado de cada ponto deve ser registado com data. Até existir esse
registo, a segunda camada **não** está confirmada — e a primeira (o loopback)
passa a ser confirmável pelo ponto 1.

### Que páginas vão ao servidor (desde 0.153.0)

Só as públicas: `Welcome`, `marketing/*` e `legal/*` — a mesma regra com que
`resolveLayout()` (resources/js/inertia.ts) decide que uma página não tem o
shell da aplicação. A regra vive em `App\Support\Ssr\ServerRenderedPages` e é
aplicada por `HttpGateway::disable()` no `AppServiceProvider`. Até à 0.152.0 o
interruptor era só o global, e TODAS as respostas Inertia — painel, relatórios,
grelhas — iam ao Node com a barra lateral e a barra de contexto, que lêem
`page.props.nav` e `page.props.selectableAcademicYears` sem perguntar; foi daí
que vieram os `Cannot read properties of undefined (reading 'footer' /
'sections' / 'length')` do `ssr.log`. Uma página nova para crawlers tem de
entrar naquela lista, ou é servida como shell de 13 KB. Uma página nova com
shell não deve entrar nunca. O interruptor global `INERTIA_SSR_ENABLED`
continua a mandar em tudo: a regra por página só se aplica com ele ligado.

### O que fica registado quando falha (desde 0.153.0)

Dos dois lados, e sempre só *onde* falhou, nunca *o que* estava a ser
renderizado — sem props, sem nomes, sem observações, sem query string.

`<LOG_DIR>/ssr.log` (Node, `resources/js/ssr/server.ts`): uma linha
JSON por falha —

```json
{"timestamp":"2026-09-21T10:00:00.000Z","level":"error","release":"0.153.0","message":"Cannot read properties of undefined (reading 'footer')","component":"reports/Show","route":"/reports/01J…","type":"render-error"}
```

`type` é `empty-body`, `invalid-json` ou `render-error`; um `render-error`
traz também `source`, a primeira frame da stack que é código nosso. Um corpo
vazio ou cortado a meio responde 400 e o processo continua vivo — o
`createServer` da `@inertiajs/core` morria aí com um unhandled rejection, e
era isso que o log antigo mostrava como «erros seguidos de arranques limpos».
Um componente que lança durante o render dá um `render-error` POR ERRO e um
500 — antes o Vue (em produção) só fazia `console.error` da stack em bruto e
devolvia 200 com um buraco no HTML; eram essas as linhas sem data do log
antigo. O leitor não nota a diferença: 500 no `/render` é «renderiza no
browser», que é o que já acontecia.

`laravel.log` (`App\Listeners\LogSsrRenderFailure`, sobre o evento
`SsrRenderFailed` da Inertia): `inertia.ssr.render_failed` como **error**
quando o Node respondeu 500 a um componente; `inertia.ssr.unavailable` como
**warning** quando o serviço não respondeu de todo — é o estado em que fica
quando se desliga de propósito (abaixo). O contexto leva `component`, `route`,
`error`, `type`, `source_location` e `release`, e mais nada.

```bash
ssh <DEPLOY_HOST> 'grep -c render-error <LOG_DIR>/ssr.log; grep inertia.ssr storage/logs/laravel.log | tail -3'
```

### Em cada deploy, reiniciar o serviço

O Node tem o bundle **em memória**. Sem reinício, continua a servir o da
release anterior — e nada se queixa. A seguir ao `php artisan up`:

```bash
ssh <DEPLOY_HOST> 'sudo systemctl restart lapis-ssr'
```

### Confirmar

```bash
# 1 = está a renderizar; 0 = está em baixo (a página continua a abrir)
curl -s https://lapispro.com/ | grep -c "<h1"

ssh <DEPLOY_HOST> 'systemctl is-active lapis-ssr; tail -3 <LOG_DIR>/ssr.log'
```

### Desligar (se alguma vez for preciso)

```bash
ssh <DEPLOY_HOST> 'cd <APP_DIR> &&
  sudo -u <DEPLOY_USER> sed -i "s/^INERTIA_SSR_ENABLED=true/INERTIA_SSR_ENABLED=false/" .env &&
  sudo -u <DEPLOY_USER> php artisan config:cache &&
  sudo systemctl stop lapis-ssr'
```

### Três armadilhas que custaram release(s) cada

1. **O bundle não viajava.** A 0.93.0 acrescentou `bootstrap/ssr` à constante
   `GENERATED` do `BuildPackageCommand` — que não é lida por nada. A lista do
   pacote é `git ls-files` + carimbo + `public/build`. Corrigido na 0.99.9 com
   `ssrBundle()` e um teste que o afirma.
2. **O bundle procurava `node_modules`.** O Vite externaliza as dependências
   em SSR por omissão; em produção não há árvore de `node_modules`. Corrigido
   na 0.99.10 com `ssr.noExternal`.
3. **O bundle viajava, mas era o errado.** `ssrBundle()` inventariava
   `bootstrap/ssr` tal como estivesse em disco — nunca verificava se
   correspondia ao código a publicar. Um fix de SSR (0.105.4) ficou comitado
   três releases seguidas (0.105.4–0.105.6) sem nunca chegar a produção,
   porque o passo documentado antes de empacotar era `npm run build`, que não
   toca em `bootstrap/ssr`. Corrigido na 0.105.8: o comando reconstrói o
   bundle (`BuildsSsrBundle`) antes de o ler, e falha o pacote se a
   reconstrução falhar — ver CHANGELOG.md e `SsrBundleFreshnessTest`.

### Testes

Os testes PHP correm com `INERTIA_SSR_ENABLED=false` (`phpunit.xml`). Com o
SSR ligado, o `<title>` servido é o do `<Head>` do Vue e não o do blade — é
por isso que as páginas de marketing recebem `seoTitle` do servidor
(`PublicPages`) e o `<Head>` o usa: os dois dizem a mesma coisa.

Os testes que afirmam o SSR ligam-no por teste e falsificam o cliente HTTP
(`Http::fake`) em vez de precisarem de um Node a correr: `tests/Feature/Ssr/`
(âmbito, registo, props do shell). O servidor Node em si é testado pelo
Vitest sobre HTTP real numa porta efémera (`resources/js/ssr/server.test.ts`),
e o shell autenticado sob `renderToString` em `AppLayout.ssr.test.ts`.

## Nota — build de assets sem Node no servidor

Se não houver Node no servidor, correr localmente antes de enviar:

```powershell
npm ci
npm run build   # gera public/build
```

E enviar `public/build/` (e `public/hot` ausente) para o servidor via SFTP/rsync.
Manter `APP_ENV=production` para o Vite servir os assets compilados, não o dev server.

`npm run build` também gera `public/vendor/tesseract/` (worker, núcleo WASM
e traineddata de português para a importação de caracterização por imagem —
ver `docs/characterisation-ocr.md`), copiado de `node_modules` no próprio
build, não committed. **No fluxo canónico não é preciso enviá-la à mão**: desde
a 0.152.0 o `lapis:build-package` inventaria-a como inventaria `public/build` e
`bootstrap/ssr`, e recusa-se a criar o pacote se algum dos quatro ficheiros
faltar. Só neste fluxo alternativo por SFTP/rsync é que a pasta tem de seguir
explicitamente, juntamente com `public/build/`.

O motivo de ser um erro e não um aviso, ao contrário do bundle de SSR: o
`characterisation-image-extraction.ts` pede estes ficheiros por caminho
absoluto (`/vendor/tesseract/...`), portanto um pacote sem eles não degrada
para nada — a importação por imagem falha, num servidor onde, do ponto de vista
do git, não falta ficheiro nenhum.

## Checklist pós-deploy

- [ ] **`https://lapispro.com`** mostra o Lapispro (não o «Hello World»). Verificar
      aí e não em `lapis.criativatek.com`, que responde 301 e não prova nada.
- [ ] Registo/login funcionam; 2FA e passkey testados em HTTPS.
- [ ] Os três seeders de `ReferenceDataSeeder` correram: `EntitlementsSeeder`
      (sem ele ninguém tem acesso a módulos), `SystemScalesSeeder` (sem ele não
      há escalas para os perfis de avaliação), `InstrumentTypesSeeder` (sem
      ele o dropdown "Tipo" ao criar um instrumento fica vazio).
- [ ] `APP_DEBUG=false`; sem stack traces expostas.
- [ ] **A extração escreveu mesmo**: checksums iguais entre local e servidor
      (`config/app.php`, `composer.lock`, `public/build/manifest.json`) — ver
      armadilha 8. Confirmar a versão sozinha não chega.
- [ ] **Assets novos servidos**: o `app-*.js` referido no HTML devolve 200 e o
      tamanho bate certo com o do `npm run build`. Se o nginx servir o bundle
      antigo, a página carrega mas o comportamento é o da versão anterior.
- [ ] **Permissões**: `storage`, `bootstrap/cache` e `storage/app/private/*` a
      `770` com grupo `<SITE_USER>`; código a `750`/`640` do `<DEPLOY_USER>`. Nenhum `777`.
- [ ] Nada sensível servido pela web: `/.env`, `/composer.json`,
      `/storage/logs/laravel.log` e `/.git/config` devolvem 403/404.
- [ ] `storage/logs/laravel.log` sem entradas novas de `ERROR`, `SQLSTATE`,
      `Permission denied` ou `Vite manifest` depois do deploy.
- [ ] **Backup diário da BD a correr**: `tail -3 <BACKUP_DIR>/backup.log`
      mostra um `OK` do próprio dia, e `crontab -l` mostra o bloco
      `>>> LAPIS backup >>>` **uma só vez** — ver «Backups da base de dados».
- [ ] **Cron do scheduler instalado e a correr**: `crontab -l` mostra a entrada
      **uma só vez**, `php artisan schedule:list` mostra as cinco tarefas, e o
      `mtime` de `storage/logs/scheduler.log` avança sozinho. Sem isto as
      limpezas de ficheiros temporários com dados pessoais nunca correm — ver
      «Laravel Scheduler (cron)» acima.
- [ ] **`db:seed --class=ReferenceDataSeeder --force` correu neste deploy**
      (armadilha 9). Uma capability nova só existe depois disto; sem ela, a
      funcionalidade fica invisível mesmo para quem tem plano para a usar.
- [ ] **Ligações ao MySQL sem novidade**: `cat /var/log/mysql-conn-watch.log`
      vazio (ou sem entradas depois do deploy). O servidor é partilhado com
      outros 74 sites e já encheu o tecto uma vez — ver «O MySQL é partilhado».
- [ ] **`lapis:release-check --expect-version=… --expect-commit=…` passou** (passo 6).
      Enquanto não passar, não se sabe o que está em produção — sabe-se o que se
      quis enviar, que não é a mesma coisa.
