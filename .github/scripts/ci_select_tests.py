#!/usr/bin/env python3
"""Escolhe os testes da verificação RÁPIDA (job `ci-rapida`, PRs em rascunho).

É um auxílio de desenvolvimento, não um portão: o job `ci-rapida` não é uma
verificação obrigatória, e o job obrigatório `ci` falha de propósito enquanto
o PR for rascunho. A bateria completa corre ao marcar o PR «Ready for review».

Seleção (a partir de HEAD^1..HEAD, o que o PR muda):
  - ficheiros de teste alterados;
  - para cada segmento do caminho de um ficheiro alterado (app/Services/
    Assessment/… → «Services», «Assessment»), as pastas tests/Feature/<seg> e
    tests/Unit/<seg> que existam;
  - migrações → tests/Feature/Database;
  - SEMPRE tests/Feature/Tenancy (isolamento entre organizações).

Escreve phpunit.rapida.xml (cópia do phpunit.xml com uma única suite) e
imprime a seleção. Se nada além do Tenancy for escolhido, corre só isso.
"""

from __future__ import annotations

import os
import re
import subprocess
import sys

ALWAYS = ["tests/Feature/Tenancy"]


def changed_files() -> list[str]:
    out = subprocess.run(
        ["git", "diff", "--name-only", "--no-renames", "-z", "HEAD^1", "HEAD"],
        check=True, capture_output=True, text=True,
    ).stdout
    return [path for path in out.split("\0") if path]


def select(paths: list[str]) -> list[str]:
    chosen: list[str] = list(ALWAYS)

    def add(target: str) -> None:
        if target not in chosen and os.path.exists(target):
            chosen.append(target)

    for path in paths:
        if path.startswith("tests/") and path.endswith("Test.php"):
            add(path)
            continue
        if path.startswith("database/migrations/"):
            add("tests/Feature/Database")
        for segment in path.split("/")[:-1]:
            add(f"tests/Feature/{segment}")
            add(f"tests/Unit/{segment}")
    # Uma pasta já escolhida cobre os ficheiros lá dentro.
    folders = [c for c in chosen if os.path.isdir(c)]
    return [c for c in chosen
            if os.path.isdir(c) or not any(c.startswith(f + "/") for f in folders)]


def write_config(selection: list[str]) -> None:
    with open("phpunit.xml", encoding="utf-8") as handle:
        config = handle.read()
    entries = "\n".join(
        f"            <directory>{s}</directory>" if os.path.isdir(s) else f"            <file>{s}</file>"
        for s in selection
    )
    suite = f"<testsuites>\n        <testsuite name=\"Rapida\">\n{entries}\n        </testsuite>\n    </testsuites>"
    replaced, count = re.subn(r"<testsuites>.*?</testsuites>", suite, config, flags=re.S)
    if count != 1:
        raise SystemExit("phpunit.xml sem um bloco <testsuites> único")
    with open("phpunit.rapida.xml", "w", encoding="utf-8") as handle:
        handle.write(replaced)


def main() -> int:
    selection = select(changed_files())
    write_config(selection)
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    text = "\n".join(f"- `{s}`" for s in selection)
    if summary:
        with open(summary, "a", encoding="utf-8") as handle:
            handle.write("### Verificação rápida — testes escolhidos\n\n" + text + "\n\n"
                         "_Não substitui a bateria completa, que corre ao marcar o PR «Ready for review»._\n")
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main())
