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
    # Quem enumera a raiz inteira do repositório (e portanto também docs/).
    r"ls-files"
    r"|base_path\(\s*(''|\"\")?\s*\)\s*[,)]"
    r"|getcwd\("
    r"|dirname\(\s*__DIR__"
    r"|allFiles\("
    r"|->in\(\s*base_path\(",
]

# Ocorrências revistas à mão em 2026-12-23, identificadas pelo HASH DO TEXTO da
# linha (sha256 de «caminho:linha sem espaços nas pontas», 16 caracteres): se a
# linha mudar, ou aparecer outra, a guarda desliga-se até nova revisão.
# Gerar a lista: python3 .github/scripts/ci_classify.py --guard-report
# Revistas uma a uma: comentários de config/ e de migrações, URLs de
# documentação externa, textos de interface, base_path() como diretório de
# trabalho de processos, e iterações sobre app/, routes/, database/seeders,
# resources/privacy e resources/js/pages — nenhuma chega a docs/.
GUARD_ALLOWED: set[str] = {
    "01760698876016ab",
    "07373cf757401482",
    "12a8d602629fa1a8",
    "1c5b2b5bfd53d970",
    "1cdd673e14903bd4",
    "1ebde3d14bb2a22f",
    "22b2bd4dc730f98c",
    "278c5b7e28798d75",
    "2a1c6dc9a56308cc",
    "317e87e9dd9b9575",
    "31b355cbba3e087e",
    "31bace76a5b62f50",
    "32c55faafae991ae",
    "3e36fc64940be977",
    "415e7cd2f62ce4b9",
    "43df0d3cc3cad106",
    "4720ce18aac83738",
    "4a8c697b5ff8e094",
    "4cb51fcfd06a5c91",
    "52001ca122122234",
    "532c62c6c8cd0f1f",
    "540487f04ac4ea25",
    "571cb2a242af8f7a",
    "59494c8e5030d68b",
    "59604c9bebe64a65",
    "5a8e932b3fa83e26",
    "5bbc454447d6d381",
    "5c329ef948afaad7",
    "5c54178c97087653",
    "67d024bd6f709640",
    "6a9e10cc199c2124",
    "7192cbe6e706801f",
    "71d742bc786e31dc",
    "73ca244e000ec9ea",
    "7e85cad4bf620306",
    "81497ee68ef04fa4",
    "818a522b444b1929",
    "83bec04559d9b539",
    "8c523cdc0293182a",
    "a7d9d80f8d94724c",
    "b45d994ac48e81c5",
    "b4b50061826f74a7",
    "b5bb7dfb87b262fe",
    "b8bf293dce33047b",
    "be1ba40b4d41c6f4",
    "c26e770e64894ff3",
    "c9818ccb127447b4",
    "cfd9ec20f567431d",
    "d9709c887af8edbb",
    "dfe2e08d670ab37f",
    "e39d4f284121cbc5",
    "f4df155eca05c371",
    "f9106f6e685099d4",
    "fc4be62945a1210e",
}

GUARD_EXCLUDES = [":!docs", ":!*.md", ":!*.lock", ":!package-lock.json", ":!.github"]
COMMENT_LINE = re.compile(r"^\s*(\*|/\*|//|#)")


def git(*args: str) -> str:
    return subprocess.run(
        ["git", *args], check=True, capture_output=True, text=True, encoding="utf-8", errors="replace"
    ).stdout


def guard_hits() -> list[tuple[str, str]]:
    """(identificador, «caminho:linha») de cada ocorrência que não é comentário."""
    hits: dict[str, str] = {}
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
        for line in result.stdout.splitlines():
            path, _number, text = line.split(":", 2)
            if COMMENT_LINE.match(text):
                continue
            key = hashlib.sha256(f"{path}:{text.strip()}".encode()).hexdigest()[:16]
            hits[key] = f"{path}:{_number}: {text.strip()[:120]}"
    return sorted(hits.items())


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
    if base_sha and parents[1] != base_sha:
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
            and all(status == "M" and old == new and DOCS_FILE.fullmatch(path)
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
            handle.write("" if guard_ok else f" ({'; '.join(guard_findings)})")
            handle.write("\n")
    print(f"mode={mode} ({reason}); code_hash={digest}; docs_guard={'on' if guard_ok else 'off'}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
