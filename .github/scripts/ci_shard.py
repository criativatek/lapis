#!/usr/bin/env python3
"""Divide a bateria PHPUnit em fatias e prova que nenhum teste ficou de fora.

A bateria do job `ci` corre em N máquinas (job `ci-fatia`), cada uma com uma
parte dos ficheiros de teste. O job `ci` só fica verde se a união dos testes
EXECUTADOS (JUnit) for igual à lista completa dada pelo próprio PHPUnit com o
phpunit.xml — uma lista que não depende desta divisão.

Subcomandos:

  plano <fatia> <total>   escreve phpunit.fatia.xml (cópia do phpunit.xml só com
                          os ficheiros da fatia) e fatia-resultado/fatia.json.
  verificar <pasta> <total>
                          lê <pasta>/ci-fatia-<i>/ e falha se a cobertura não
                          for total, se um teste correr em duas fatias ou se
                          faltar uma fatia. Escreve `env_hash` em
                          $GITHUB_OUTPUT quando a bateria pode ser registada.
  pesos <junit.xml>...    regenera .github/ci-pesos.json (segundos por
                          ficheiro), a partir dos JUnit de uma execução.

Os pesos só servem para equilibrar o tempo das fatias: um peso errado ou em
falta nunca altera O QUE corre.
"""

from __future__ import annotations

import glob
import json
import os
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter

SUITE_DIRS = ["tests/Unit", "tests/Feature"]  # as <directory> do phpunit.xml
WEIGHTS = ".github/ci-pesos.json"
RESULT_DIR = "fatia-resultado"
NS = "{https://xml.phpunit.de/testSuite}"

# Sem peso medido (ficheiro novo): 0,4 s por teste, mais uma nova migração
# completa do MySQL (~16 s) por teste em ficheiros que mexem no esquema.
SECONDS_PER_TEST = 0.4
SECONDS_PER_MIGRATION = 16.0
SCHEMA_PATTERN = re.compile(r"Schema::(create|table|drop)|artisan\(\s*'migrate|RefreshDatabaseState")
TEST_PATTERN = re.compile(r"#\[Test\]|function\s+test")


def fail(message: str) -> None:
    print(f"::error::{message}")
    raise SystemExit(1)


def test_files() -> list[str]:
    files: list[str] = []
    for directory in SUITE_DIRS:
        found = glob.glob(f"{directory}/**/*Test.php", recursive=True)
        files += sorted(path.replace(os.sep, "/") for path in found)
    return files


def check_config(config: str) -> None:
    """A divisão assume estas suites: se o phpunit.xml mudar, para aqui."""
    suites = ET.fromstring(config).find("testsuites")
    entries = [(e.tag, (e.text or "").strip(), e.attrib) for s in suites for e in s]
    if entries != [("directory", d, {}) for d in SUITE_DIRS]:
        fail(f"phpunit.xml mudou as testsuites ({entries}); atualizar SUITE_DIRS em ci_shard.py")


def weight(path: str, measured: dict[str, float]) -> float:
    if path in measured:
        return measured[path]
    with open(path, encoding="utf-8", errors="replace") as handle:
        source = handle.read()
    tests = max(1, len(TEST_PATTERN.findall(source)))
    per_test = SECONDS_PER_TEST + (SECONDS_PER_MIGRATION if SCHEMA_PATTERN.search(source) else 0)
    return tests * per_test


def split(files: list[str], total: int, measured: dict[str, float]) -> list[list[str]]:
    """Determinística: do mais pesado ao mais leve, sempre para a fatia mais leve."""
    loads = [0.0] * total
    shards: list[set[str]] = [set() for _ in range(total)]
    for load, path in sorted(((weight(f, measured), f) for f in files), key=lambda x: (-x[0], x[1])):
        target = min(range(total), key=lambda i: (loads[i], i))
        loads[target] += load
        shards[target].add(path)
    print("peso estimado por fatia (s): " + ", ".join(f"{load:.0f}" for load in loads))
    return [[f for f in files if f in shard] for shard in shards]


def plan(shard: int, total: int) -> None:
    if not 1 <= shard <= total:
        fail(f"fatia {shard} de {total} inválida")
    measured: dict[str, float] = {}
    if os.path.exists(WEIGHTS):
        with open(WEIGHTS, encoding="utf-8") as handle:
            measured = json.load(handle)
    files = test_files()
    mine = split(files, total, measured)[shard - 1]
    if not mine:
        fail(f"fatia {shard} sem ficheiros")

    with open("phpunit.xml", encoding="utf-8") as handle:
        config = handle.read()
    check_config(config)
    entries = "\n".join(f"            <file>{f}</file>" for f in mine)
    suite = f"<testsuites>\n        <testsuite name=\"Fatia\">\n{entries}\n        </testsuite>\n    </testsuites>"
    replaced, count = re.subn(r"<testsuites>.*?</testsuites>", lambda _: suite, config, flags=re.S)
    if count != 1:
        fail("phpunit.xml sem um bloco <testsuites> único")
    with open("phpunit.fatia.xml", "w", encoding="utf-8") as handle:
        handle.write(replaced)

    os.makedirs(RESULT_DIR, exist_ok=True)
    with open(f"{RESULT_DIR}/fatia.json", "w", encoding="utf-8") as handle:
        json.dump({"fatia": shard, "total": total, "ficheiros": mine}, handle)
    print(f"fatia {shard}/{total}: {len(mine)} de {len(files)} ficheiros de teste")


def relative(path: str) -> str:
    path = path.replace("\\", "/")
    return path[path.rindex("/tests/") + 1:] if "/tests/" in path else path


def listed(path: str) -> tuple[dict[str, str], set[str]]:
    """De --list-tests-xml: {id do teste: ficheiro} e os ids do grupo «serial»."""
    root = ET.parse(path).getroot()
    tests: dict[str, str] = {}
    for test_class in root.iter(f"{NS}testClass"):
        for method in test_class.iter(f"{NS}testMethod"):
            tests[method.get("id")] = relative(test_class.get("file"))
    serial = {
        test.get("id")
        for group in root.iter(f"{NS}group") if group.get("name") == "serial"
        for test in group.iter(f"{NS}test")
    }
    if root.find(f"{NS}tests/{NS}phpt") is not None:
        fail("há testes PHPT, que esta verificação não sabe contar")
    return tests, serial


def executed(path: str) -> Counter:
    """Os ids («Classe::método#conjunto») dos testes num JUnit."""
    ids: Counter = Counter()
    for case in ET.parse(path).getroot().iter("testcase"):
        name, data = case.get("name"), ""
        match = re.fullmatch(r'(.*?) with data set (?:#(\d+)|"(.*)")', name, flags=re.S)
        if match:
            name = match.group(1)
            data = "#" + (match.group(2) if match.group(2) is not None else match.group(3))
        ids[f"{case.get('class')}::{name}{data}"] += 1
    return ids


def sample(ids) -> str:
    ids = sorted(ids)
    return f"{len(ids)}, p. ex.: " + " | ".join(i.replace("\n", " ") for i in ids[:5])


def verify(folder: str, total: int) -> None:
    states, lists, runs = {}, {}, {}
    for shard in range(1, total + 1):
        base = f"{folder}/ci-fatia-{shard}"
        if not os.path.exists(f"{base}/fatia.json"):
            fail(f"falta o resultado da fatia {shard}")
        with open(f"{base}/fatia.json", encoding="utf-8") as handle:
            state = states[shard] = json.load(handle)
        if state["fatia"] != shard or state["total"] != total:
            fail(f"fatia {shard}: resultado de outra divisão")
        if state.get("equivalente"):
            continue
        lists[shard] = listed(f"{base}/completa.xml")
        counts = executed(f"{base}/paralelo.xml")
        if shard == 1:
            counts += executed(f"{base}/serie.xml")
        runs[shard] = counts

    if not runs:
        report("Todas as fatias dispensadas por equivalência — nada a contar.")
        return

    complete, serial = lists[min(lists)]
    for shard, (tests, group) in lists.items():
        if set(tests) != set(complete) or group != serial:
            fail(f"fatia {shard}: a lista completa de testes difere entre fatias: "
                 + sample(set(tests) ^ set(complete)))
    if not complete:
        fail("lista completa de testes vazia")

    union: Counter = Counter()
    for counts in runs.values():
        union += counts
    skipped_files = {f for s in states.values() if s.get("equivalente") for f in s["ficheiros"]}
    excused = {i for i, f in complete.items() if f in skipped_files and i not in serial}
    if states[1].get("equivalente"):
        excused |= serial

    missing = set(complete) - set(union) - excused
    unknown = set(union) - set(complete)
    repeated = {i for i, n in union.items() if n > 1}
    if missing:
        fail("testes da lista completa que NÃO correram: " + sample(missing))
    if unknown:
        fail("testes executados que não estão na lista completa: " + sample(unknown))
    if repeated:
        fail("testes executados mais de uma vez: " + sample(repeated))

    per_shard = " + ".join(str(sum(runs[s].values())) for s in sorted(runs))
    report(f"Lista completa: **{len(complete)}** testes. Executados: {per_shard} = "
           f"**{sum(union.values())}**, sem faltas nem repetições"
           + (f" ({len(excused)} dispensados por equivalência)." if excused else "."))

    # Só se regista a bateria se TODAS as fatias correram nas mesmas condições.
    hashes = {s.get("env_hash") or "" for s in states.values()}
    if len(runs) == total and len(hashes) == 1 and "" not in hashes:
        output = os.environ.get("GITHUB_OUTPUT")
        if output:
            with open(output, "a", encoding="utf-8") as handle:
                handle.write(f"env_hash={hashes.pop()}\n")


def report(text: str) -> None:
    print(text.replace("**", ""))
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as handle:
            handle.write(f"### Cobertura da bateria\n\n{text}\n")


def weights(junits: list[str]) -> None:
    seconds: dict[str, float] = {}
    for junit in junits:
        for case in ET.parse(junit).getroot().iter("testcase"):
            path = relative(case.get("file", "")).split("(")[0]
            seconds[path] = seconds.get(path, 0.0) + float(case.get("time", 0))
    current = set(test_files())
    with open(WEIGHTS, "w", encoding="utf-8", newline="\n") as handle:
        json.dump({p: round(s, 1) for p, s in sorted(seconds.items()) if p in current}, handle, indent=0)
        handle.write("\n")


def main() -> int:
    command, args = (sys.argv[1] if len(sys.argv) > 1 else ""), sys.argv[2:]
    if command == "plano" and len(args) == 2:
        plan(int(args[0]), int(args[1]))
    elif command == "verificar" and len(args) == 2:
        verify(args[0], int(args[1]))
    elif command == "pesos" and args:
        weights(args)
    else:
        print(__doc__)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
