#!/usr/bin/env python3
"""Classifica uma execução da CI e calcula a identidade do código testado.

Escreve em $GITHUB_OUTPUT:

  mode       full | docs | draft
  code_hash  identidade do código (ver code_hash())
  docs_guard on | off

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

DOCS_FILE = re.compile(r"^docs/.+\.md$")

# Leituras de `docs/` a partir de código. Qualquer ocorrência fora da lista
# aprovada desliga a classificação «docs» (e o mascaramento no code_hash).
# Procura-se em todos os ficheiros versionados exceto docs/, *.md, locks e
# .github (este próprio diretório cita os padrões).
GUARD_PATTERNS = [
    # Um literal que começa em docs/ ou é «docs»: base_path('docs/x.md'),
    # "docs", '/docs/…'.
    r"[\"']/?docs([/\"']|$)",
    # Um caminho relativo que sobe até docs: '../docs', __DIR__.'/../../docs'.
    r"[\"'][^\"'\n]*\.\./docs",
    # Quem enumera a raiz inteira do repositório (e portanto também docs/).
    r"ls-files"
    r"|RecursiveDirectoryIterator\(\s*base_path\(\s*\)\s*[,)]"
    r"|->in\(\s*base_path\(\s*\)\s*\)"
    r"|(glob|scandir|opendir)\(\s*base_path\(\s*\)",
]

# Ocorrências revistas à mão em 2026-12-23. O pacote de release enumera os
# CAMINHOS versionados (`git ls-files`) e compara-os com o conteúdo do .tgz:
# como o modo «docs» só aceita modificações de conteúdo (estado M), a lista de
# caminhos não muda. Conta-se o número de linhas por ficheiro: se mudar, a
# guarda desliga-se até nova revisão.
GUARD_ALLOWED = {
    "app/Console/Commands/BuildPackageCommand.php": 2,
    "tests/Feature/Release/BuildPackageCommandTest.php": 2,
}

GUARD_EXCLUDES = [":!docs", ":!*.md", ":!*.lock", ":!package-lock.json", ":!.github"]


def git(*args: str) -> str:
    return subprocess.run(["git", *args], check=True, capture_output=True, text=True).stdout


def docs_guard() -> tuple[bool, list[str]]:
    """True quando nenhum código lê ficheiros de docs/. Devolve também as ocorrências."""
    counts: dict[str, int] = {}
    for pattern in GUARD_PATTERNS:
        result = subprocess.run(
            ["git", "grep", "-nIE", pattern, "--", ".", *GUARD_EXCLUDES],
            capture_output=True,
            text=True,
        )
        if result.returncode not in (0, 1):  # 1 = sem ocorrências
            raise RuntimeError(f"git grep falhou: {result.stderr.strip()}")
        for line in result.stdout.splitlines():
            path = line.split(":", 1)[0]
            counts[path] = counts.get(path, 0) + 1
    unexpected = [
        f"{path} ({count})"
        for path, count in sorted(counts.items())
        if GUARD_ALLOWED.get(path) != count
    ]
    return not unexpected, unexpected


def changed_entries() -> list[tuple[str, str]]:
    """(estado, caminho) de HEAD^1 para HEAD, sem deteção de renomeações.

    Num `pull_request`, o checkout é o merge ref: HEAD^1 é a base no momento
    da execução, por isso isto é exatamente o que o PR muda.
    """
    out = git("diff", "--name-status", "--no-renames", "-z", "HEAD^1", "HEAD")
    parts = [p for p in out.split("\0") if p]
    return [(parts[i], parts[i + 1]) for i in range(0, len(parts) - 1, 2)]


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
        if mask_docs and DOCS_FILE.match(path):
            obj = "masked"
        digest.update(f"{mode} {kind} {obj}\t{path}\0".encode())
    return ("m" if mask_docs else "s") + digest.hexdigest()


def main() -> int:
    event = os.environ.get("EVENT_NAME", "")
    draft = os.environ.get("PR_DRAFT", "") == "true"
    switched_off = os.environ.get("CI_OTIMIZACAO", "on").strip().lower() == "off"

    mode, reason = "full", ""
    guard_ok, guard_hits = False, ["não avaliada"]
    try:
        guard_ok, guard_hits = docs_guard()
    except Exception as error:  # dúvida: guarda desligada
        guard_hits = [f"erro: {error}"]

    try:
        digest = code_hash(mask_docs=guard_ok)
    except Exception as error:
        print(f"::error::não foi possível calcular a identidade do código: {error}")
        return 1

    if switched_off:
        reason = "CI_OTIMIZACAO=off — bateria completa em tudo"
    elif event == "pull_request":
        try:
            entries = changed_entries()
        except Exception as error:
            entries = []
            reason = f"sem diff fiável ({error}) — bateria completa"
        docs_only = (
            guard_ok
            and bool(entries)
            and all(status == "M" and DOCS_FILE.match(path) for status, path in entries)
        )
        if docs_only:
            mode, reason = "docs", f"{len(entries)} modificação(ões), todas em docs/**/*.md"
        elif draft:
            mode, reason = "draft", "PR em rascunho — verificação rápida; bateria completa ao marcar «Ready»"
        else:
            reason = reason or "alteração funcional, ou não exclusivamente documental"
    else:
        reason = f"evento {event} — bateria completa, salvo equivalência comprovada"

    lines = {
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
            handle.write("" if guard_ok else f" ({'; '.join(guard_hits)})")
            handle.write("\n")
    print(f"mode={mode} ({reason}); code_hash={digest}; docs_guard={'on' if guard_ok else 'off'}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
