#!/usr/bin/env bash
# Impressão digital das condições de execução que podem mudar o resultado dos
# testes sem mudar o código: imagem do runner, PHP (versão, extensões, ini),
# Composer, Node e npm, a imagem do MySQL (job ci) e a DATA em Europe/Lisbon —
# há testes que dependem de today() e já houve um que começou a falhar sozinho
# num dia (LessonScheduleTest, 0.136.1). Duas execuções só são equivalentes se
# esta impressão for igual.
#
# Uso: ci_env_fingerprint.sh <job> [id-do-contentor-mysql]
# Escreve `env_hash=…` em $GITHUB_OUTPUT e o detalhe no resumo do job.
# Qualquer componente ilegível entra como «indisponível-<run>», o que torna a
# impressão única e impede a equivalência (em dúvida, corre tudo).
set -u
set -o pipefail

job="$1"
mysql_container="${2:-}"
unique="indisponivel-${GITHUB_RUN_ID:-x}-${GITHUB_RUN_ATTEMPT:-x}"

# O valor de um comando, ou «indisponível» se falhar ou não escrever nada.
value() { local out; out="$("$@" 2>/dev/null)" && [ -n "$out" ] && printf '%s' "$out" || printf '%s' "$unique"; }
# O hash do valor de um comando — calculado só depois de o comando ter dado
# saída válida (um pipe esconderia a falha e daria o hash de uma saída vazia).
digest() { local out; out="$(value "$@")"; [ "$out" = "$unique" ] && printf '%s' "$unique" || printf '%s' "$out" | sha256sum | cut -c1-16; }
php_modules() { php -m | LC_ALL=C sort; }
php_extension_versions() { php -r 'foreach (get_loaded_extensions() as $e) { echo $e, "=", phpversion($e), "\n"; }' | LC_ALL=C sort; }
# Escalões e não arredondamento: máquinas da mesma classe variam umas centenas de MB.
mem_class() { awk '/^MemTotal:/ { g = $2 / 1048576; print (g < 6 ? "<6" : g < 12 ? "6-12" : g < 24 ? "12-24" : g < 48 ? "24-48" : ">=48") "GiB" }' /proc/meminfo; }

details="$(
  echo "job=${job}"
  echo "runner=${RUNNER_OS:-?}/${RUNNER_ARCH:-?}/${RUNNER_ENVIRONMENT:-?}"
  echo "image=${ImageOS:-$unique}/${ImageVersion:-$unique}"
  echo "os-release=$(digest cat /etc/os-release)"
  echo "php=$(value php -r 'echo PHP_VERSION;')"
  echo "php-modules=$(digest php_modules)"
  echo "php-extension-versions=$(digest php_extension_versions)"
  echo "php-ini=$(digest php -r 'echo json_encode(ini_get_all(null, false));')"
  echo "composer=$(value composer --version --no-ansi)"
  echo "node=$(value node --version)"
  echo "npm=$(value npm --version)"
  if [ "$job" = "ci" ]; then
    if [ -n "$mysql_container" ]; then
      echo "mysql-image=$(value docker inspect --format '{{.Image}}' "$mysql_container")"
    else
      echo "mysql-image=${unique}"
    fi
  fi
  echo "cpus=$(value nproc)"
  echo "memoria=$(value mem_class)"
  echo "git=$(value git --version)"
  echo "clone-raso=$(value git rev-parse --is-shallow-repository)"
  echo "data-lisboa=$(TZ=Europe/Lisbon date +%F)"
  echo "data-utc=$(TZ=UTC date +%F)"
)"

hash="$(printf '%s\n' "$details" | sha256sum | cut -c1-32)"
echo "env_hash=${hash}" >> "$GITHUB_OUTPUT"
{
  echo "### Condições de execução (${job})"
  echo
  echo '```'
  echo "$details"
  echo "env_hash=${hash}"
  echo '```'
} >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
# Também no log, para se poder auditar qualquer decisão de equivalência.
printf '%s\n' "$details"
echo "env_hash=${hash}"
