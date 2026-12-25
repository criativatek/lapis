#!/usr/bin/env python3
"""Classifica uma execução da CI e calcula a identidade do código testado.

Escreve em $GITHUB_OUTPUT:

  mode       full | docs | draft
  code_hash  identidade do código (ver code_hash())
  docs_guard on | off
  shards      lista JSON das fatias da bateria PHPUnit (ci_shard.py)
  shard_total quantas são

Regra transversal: em QUALQUER dúvida (erro, git sem histórico, padrão novo),
o resultado é `mode=full` — a bateria completa. Este script nunca faz falhar a
execução por si: se rebentar, o passo do workflow que o chama falha e as
verificações obrigatórias ficam vermelhas, o que também é seguro.

Modos:

  draft  PR em rascunho. O job obrigatório `ci` falha de propósito («bateria
         completa por correr»); os testes da área correm no job `ci-rapida`,
         que NÃO é obrigatório. Um rascunho não se integra; marcá-lo «Ready
         for review» dispara a bateria completa.
  docs   PR cujas alterações são TODAS modificações (estado M — sem ficheiros
         novos, apagados ou renomeados) de ficheiros `docs/**/*.md` já
         existentes, E a guarda de documentação está ligada (docs_guard()).
  full   tudo o resto, incluindo todos os pushes à main. A main só dispensa a
         suíte por equivalência comprovada (ci_equivalence.py), nunca por ser
         documentação.

Desligar tudo: a variável de repositório CI_OTIMIZACAO=off força mode=full e
desliga a equivalência (docs/ci-progressiva.md, «Reversão»).
"""

from __future__ import annotations

import hashlib
import os
import re
import subprocess
import sys

# Em quantas máquinas se reparte a bateria PHPUnit. Com CI_OTIMIZACAO=off: uma.
SHARD_TOTAL = 4

DOCS_FILE = re.compile(r"docs/[^\n]+\.md")  # usar sempre com fullmatch

# Leituras de `docs/` a partir de código. Qualquer ocorrência fora da lista
# aprovada desliga a classificação «docs» (e o mascaramento no code_hash).
# Procura-se em todos os ficheiros versionados exceto docs/, *.md, locks e
# .github (este próprio diretório cita os padrões). As linhas que são só
# comentário (começam por *, /*, // ou #) não contam: o código cita docs/ em
# centenas de comentários, e uma leitura nunca está num comentário.
GUARD_PATTERNS = [
    # Qualquer menção a um caminho docs/ fora de comentário: literais
    # ('docs/x.md', "docs"), interpolações ("{$root}/docs/x", `${dir}/docs`),
    # subidas ('../docs').
    r"(^|[^A-Za-z0-9_-])docs([/\\\"'`]|$)",
    # Quem chega à raiz inteira do repositório (e portanto também a docs/):
    # base_path() sem argumento, em qualquer forma, e os equivalentes.
    r"ls-files"
    r"|base_path\(\s*(''|\"\")?\s*\)"
    r"|getcwd\("
    r"|dirname\(\s*__DIR__"
    r"|allFiles\("
    r"|->in\(\s*base_path\("
    r"|basePath\(\s*\)"
    r"|__DIR__\s*\.\s*['\"](/\.\.)+",
    # O mesmo do lado JavaScript.
    r"process\.cwd|readdirSync|import\.meta\.glob\([^)]*\*\*",
]

# Ocorrências revistas à mão em 2026-12-24 (77), identificadas pelo HASH DO TEXTO da
# linha (sha256 de «caminho:linha sem espaços nas pontas», 16 caracteres): se a
# linha mudar, ou aparecer outra, a guarda desliga-se até nova revisão.
# Gerar a lista: python3 .github/scripts/ci_classify.py --guard-report
# Revistas uma a uma: comentários de config/ e de migrações, URLs de
# documentação externa, textos de interface, base_path() como diretório de
# trabalho de processos, iterações sobre app/, routes/, database/seeders,
# resources/privacy e resources/js/pages, o helper de URL basePath() do
# frontend e caminhos __DIR__ para routes/, vendor/, storage/, bootstrap/ e
# tests/Fixtures — nenhuma chega a docs/.
GUARD_ALLOWED: set[str] = {
    "00efd9326741ad6f",
    "07f17946ef3495d2",
    "1290dc711d1391c7",
    "152e52c990da1bbe",
    "18e0e07f2bc59e21",
    "1907c6d78cce4b6c",
    "19618027ad1bbef5",
    "1ad9c9cadf0ec8ad",
    "1f69ce28b1b93d40",
    "23aba6c86820ae02",
    "28e4c60e6f23e31b",
    "2947a90d80ea2c29",
    "2becd1bdb28d36e2",
    "306472e09ac80303",
    "33a1e9eed78a8479",
    "37116619a0a91ba9",
    "37f8d2c549fae8cf",
    "3878d94625a0ce8b",
    "387d4c48f64a9e45",
    "3a0dd30c133f8456",
    "3a103285ad245cd5",
    "3a92f6972aa5730e",
    "3f04d18eea103dc4",
    "407bdca2acd7369f",
    "4370b8cf022e8496",
    "477b31ab3b3f3b5d",
    "4fba9e034b45cf80",
    "5089b1201b870e22",
    "5518e990d2fd4e2c",
    "57c444f6187012b2",
    "5e567afedec31e17",
    "5ebe2149b3abc0e3",
    "5f20def3793c890a",
    "658ae93f23f6348d",
    "6686c00e3b876c6b",
    "6803fb3e8fdc1eea",
    "68528a410998dcad",
    "6d05542b1392e2db",
    "6f342e20d67387e2",
    "761950ac1124edd9",
    "80e416407273a491",
    "8211bc8d226d41bb",
    "82530b6eaac70824",
    "85ff6211dd319a16",
    "87161dc29a0e2e26",
    "89dedade2c9d7b8c",
    "8a3a3e15456c2e64",
    "977704294b960ab5",
    "99e64b6f8afdecbc",
    "9fcb34716f95ebdd",
    "a4590de1d67787ef",
    "ad32cfeae863330d",
    "af8a6e6ba4382f6b",
    "b76f15005a2c2ee4",
    "b9431e127cfa95ae",
    "bce5519e112ba9d3",
    "bd6a883c8a12a196",
    "c06f0e274eed818a",
    "c355a4dbd09db914",
    "c914c354bfeb9f58",
    "cbd65c56d48ecce6",
    "cecbf4b46e59c257",
    "d388e74e15503ef2",
    "d688d6a64a90731b",
    "da5481e4820df94b",
    "dbe49a934baa78a0",
    "dfad909513ad6406",
    "e5fea97765ae4828",
    "e90d9499d56426c4",
    "e98b3afed326a41f",
    "f213e617e6ec7199",
    "f28e6e0d1691ade2",
    "f2c5530000ca3a49",
    "f7a91baa69982a42",
    "f84b63cb3f3cbaed",
    "fbe0d0c14b4643d2",
    "fce0ca1983082072",
}

GUARD_EXCLUDES = [":!docs", ":!*.md", ":!*.lock", ":!package-lock.json", ":!.github"]
# Só é comentário a linha que é SÓ comentário: «* texto», «// texto», «# texto»
# (mas não «#[Atributo]», que é código PHP), «/**» sozinho, ou «/* … */» fechado
# sem nada depois. «/* x */ código» e «#[Test] function …» contam como código.
COMMENT_LINE = re.compile(r"^\s*(\*/?\s*$|\*\s|//|#(?!\[)|/\*\*?\s*$|/\*(?:(?!\*/).)*\*/\s*$)")


def git(*args: str) -> str:
    return subprocess.run(
        ["git", *args], check=True, capture_output=True, text=True, encoding="utf-8", errors="replace"
    ).stdout


def guard_hits() -> list[tuple[str, str]]:
    """(identificador, «caminho:linha») de cada ocorrência que não é comentário.

    O identificador é o hash de «caminho:texto:n», em que n conta as linhas
    com o MESMO texto no mesmo ficheiro: uma cópia nova de uma linha aprovada
    tem outro identificador e desliga a guarda.
    """
    found: dict[tuple[str, int], tuple[str, str]] = {}
    for pattern in GUARD_PATTERNS:
        result = subprocess.run(
            ["git", "grep", "-nIE", pattern, "--", ".", *GUARD_EXCLUDES],
            capture_output=True,
            text=True,
            encoding="utf-8",
            errors="replace",
        )
        if result.returncode not in (0, 1):  # 1 = sem ocorrências
            raise RuntimeError(f"git grep falhou: {result.stderr.strip()}")
        for line in result.stdout.split("\n"):
            fields = line.split(":", 2)
            if len(fields) != 3 or not fields[1].isdigit():
                continue
            path, number, text = fields
            if COMMENT_LINE.match(text):
                continue
            found[(path, int(number))] = (path, text.strip())
    seen: dict[tuple[str, str], int] = {}
    hits: list[tuple[str, str]] = []
    for (path, number), (_, text) in sorted(found.items()):
        ordinal = seen.get((path, text), 0) + 1
        seen[(path, text)] = ordinal
        key = hashlib.sha256(f"{path}:{text}:{ordinal}".encode()).hexdigest()[:16]
        hits.append((key, f"{path}:{number}: {text[:120]}"))
    return sorted(hits)


def docs_guard() -> tuple[bool, list[str]]:
    """True quando nenhum código lê ficheiros de docs/. Devolve as ocorrências novas."""
    unexpected = [f"{where} [{key}]" for key, where in guard_hits() if key not in GUARD_ALLOWED]
    return not unexpected, unexpected


def changed_entries(base_sha: str) -> list[tuple[str, str, str, str]]:
    """(estado, modo antigo, modo novo, caminho) do que o PR muda face à base.

    Num `pull_request`, o checkout é o merge ref: um commit com DOIS pais cujo
    1.º pai é a base. Verifica-se as duas coisas — se não se confirmarem, não
    há diff fiável e o modo é completo.
    """
    parents = git("rev-list", "--parents", "-n", "1", "HEAD").split()
    if len(parents) != 3:
        raise RuntimeError(f"HEAD não é um commit de merge ({len(parents) - 1} pai(s))")
    if not base_sha:
        raise RuntimeError("sem base.sha no evento")
    if parents[1] != base_sha:
        raise RuntimeError(f"1.º pai {parents[1][:10]} não é a base {base_sha[:10]}")
    out = git("diff", "--raw", "--no-renames", "--no-abbrev", "-z", "HEAD^1", "HEAD")
    parts = [p for p in out.split("\0") if p]
    entries = []
    for i in range(0, len(parts) - 1, 2):
        old_mode, new_mode, _old, _new, status = parts[i].lstrip(":").split(" ")
        entries.append((status, old_mode, new_mode, parts[i + 1]))
    return entries


def code_hash(mask_docs: bool) -> str:
    """Identidade do código: a árvore inteira, com o conteúdo de docs/**/*.md
    mascarado quando a guarda está ligada (o caminho continua a contar).

    Prefixo `m` (mascarado) ou `s` (estrito): duas execuções só são
    equivalentes se usarem o mesmo regime.
    """
    out = git("ls-tree", "-r", "-z", "--full-tree", "HEAD")
    digest = hashlib.sha256()
    for entry in out.split("\0"):
        if not entry:
            continue
        meta, path = entry.split("\t", 1)
        mode, kind, obj = meta.split(" ")
        if mask_docs and DOCS_FILE.fullmatch(path):
            obj = "masked"
        digest.update(f"{mode} {kind} {obj}\t{path}\0".encode())
    return ("m" if mask_docs else "s") + digest.hexdigest()


def main() -> int:
    if "--guard-report" in sys.argv:
        for key, where in guard_hits():
            print(f"{key}  {where}")
        return 0

    event = os.environ.get("EVENT_NAME", "")
    draft = os.environ.get("PR_DRAFT", "") == "true"
    base_ref = os.environ.get("BASE_REF", "")
    base_sha = os.environ.get("BASE_SHA", "")
    switched_off = os.environ.get("CI_OTIMIZACAO", "on").strip().lower() == "off"

    mode, reason = "full", ""
    guard_ok, guard_findings = False, ["não avaliada"]
    try:
        guard_ok, guard_findings = docs_guard()
    except Exception as error:  # dúvida: guarda desligada
        guard_findings = [f"erro: {error}"]

    try:
        digest = code_hash(mask_docs=guard_ok)
    except Exception as error:
        print(f"::error::não foi possível calcular a identidade do código: {error}")
        return 1

    if switched_off:
        reason = "CI_OTIMIZACAO=off — bateria completa em tudo"
    elif event == "pull_request":
        try:
            entries = changed_entries(base_sha)
        except Exception as error:
            entries = []
            reason = f"sem diff fiável ({error}) — bateria completa"
        # Só contra a main: um PR empilhado pode mudar de base sem nova
        # execução, e o resultado «docs» ficaria a valer contra outra base.
        docs_only = (
            base_ref == "main"
            and guard_ok
            and bool(entries)
            and all(status == "M" and old == new == "100644" and DOCS_FILE.fullmatch(path)
                    for status, old, new, path in entries)
        )
        if docs_only:
            mode, reason = "docs", f"{len(entries)} modificação(ões) de conteúdo, todas em docs/**/*.md"
        elif draft:
            mode, reason = "draft", "PR em rascunho — verificação rápida; bateria completa ao marcar «Ready»"
        else:
            reason = reason or "alteração funcional, ou não exclusivamente documental"
    else:
        reason = f"evento {event} — bateria completa, salvo equivalência comprovada"

    total = 1 if switched_off else SHARD_TOTAL
    lines = {
        "shards": "[" + ",".join(str(i) for i in range(1, total + 1)) + "]",
        "shard_total": str(total),
        "mode": mode,
        "code_hash": digest,
        "docs_guard": "on" if guard_ok else "off",
    }
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as output:
        for key, value in lines.items():
            output.write(f"{key}={value}\n")

    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as handle:
            handle.write(f"### Classificação da CI\n\n- modo: **{mode}** — {reason}\n")
            handle.write(f"- identidade do código: `{digest}`\n")
            handle.write(f"- guarda de documentação: {'ligada' if guard_ok else 'desligada'}")
            handle.write("" if guard_ok else f" ({'; '.join(guard_findings)})")
            handle.write("\n")
    print(f"mode={mode} ({reason}); code_hash={digest}; docs_guard={'on' if guard_ok else 'off'}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
