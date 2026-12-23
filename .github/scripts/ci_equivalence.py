#!/usr/bin/env python3
"""Decide se um push à main pode dispensar a bateria completa de um job.

Dispensa SÓ quando existe uma execução anterior que prova, para o mesmo job:

  1. o mesmo código       — artefacto `validado-<job>-<code_hash>-<env_hash>`,
                            criado no fim de uma bateria completa com sucesso;
  2. as mesmas condições  — env_hash (ci_env_fingerprint.sh), que inclui a
                            data em Lisboa;
  3. um workflow de confiança a fazer essa prova:
       - execução do workflow tests.yml deste repositório (não de um fork);
       - o job com este nome terminou com sucesso;
       - se foi um push: à main (o workflow é o da main);
       - se foi um pull_request: o PR não alterou NADA em .github/ face à main
         anterior a esta integração (comparação feita pela API do GitHub com
         o head_sha que o próprio GitHub regista — nunca com dados escritos
         pela execução). Assim, o workflow que correu e escreveu o nome do
         artefacto era o da main, e o nome é de confiança.

Qualquer falha, erro, ausência de dados ou resposta inesperada => não
equivalente => bateria completa. Escreve `equivalent=true|false` e `evidence`
em $GITHUB_OUTPUT.

Uso: ci_equivalence.py <job> <code_hash> <env_hash> <main_parent_sha>
Ambiente: GITHUB_TOKEN (actions: read, contents: read), GITHUB_REPOSITORY,
GITHUB_REPOSITORY_ID, GITHUB_API_URL, GITHUB_SERVER_URL, CI_OTIMIZACAO.
"""

from __future__ import annotations

import json
import os
import sys
import urllib.parse
import urllib.request

WORKFLOW_PATH = ".github/workflows/tests.yml"
COMPARE_FILE_LIMIT = 300  # a API não lista mais do que isto: acima, não se prova nada


def api(path: str) -> dict:
    base = os.environ.get("GITHUB_API_URL", "https://api.github.com")
    request = urllib.request.Request(
        f"{base}{path}",
        headers={
            "Authorization": f"Bearer {os.environ['GITHUB_TOKEN']}",
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
            "User-Agent": "lapis-ci-equivalence",
        },
    )
    with urllib.request.urlopen(request, timeout=30) as response:
        return json.load(response)


def run_is_trusted(run: dict, repo: str, main_parent: str) -> tuple[bool, str]:
    if not str(run.get("path", "")).startswith(WORKFLOW_PATH):
        return False, f"workflow {run.get('path')}"
    if (run.get("repository") or {}).get("full_name") != repo:
        return False, "outro repositório"
    if (run.get("head_repository") or {}).get("full_name") != repo:
        return False, "execução vinda de um fork"
    event = run.get("event")
    if event == "push":
        if run.get("head_branch") != "main":
            return False, f"push a {run.get('head_branch')}"
        return True, "push à main"
    if event == "pull_request":
        head = run.get("head_sha")
        if not head:
            return False, "sem head_sha"
        compare = api(
            f"/repos/{repo}/compare/{urllib.parse.quote(main_parent)}...{urllib.parse.quote(head)}"
        )
        files = compare.get("files")
        if files is None or len(files) >= COMPARE_FILE_LIMIT:
            return False, "comparação incompleta"
        touched = [f["filename"] for f in files if f.get("filename", "").startswith(".github/")
                   or str(f.get("previous_filename", "")).startswith(".github/")]
        if touched:
            return False, f"o PR alterou {', '.join(touched[:3])}"
        return True, f"PR sem alterações em .github/ (head {head[:10]})"
    return False, f"evento {event}"


def job_succeeded(repo: str, run_id: int, job: str) -> bool:
    jobs = api(f"/repos/{repo}/actions/runs/{run_id}/jobs?filter=all&per_page=100").get("jobs", [])
    return any(j.get("name") == job and j.get("status") == "completed"
               and j.get("conclusion") == "success" for j in jobs)


def decide(job: str, code_hash: str, env_hash: str, main_parent: str) -> tuple[bool, str]:
    if os.environ.get("CI_OTIMIZACAO", "on").strip().lower() == "off":
        return False, "CI_OTIMIZACAO=off"
    repo = os.environ["GITHUB_REPOSITORY"]
    repo_id = int(os.environ["GITHUB_REPOSITORY_ID"])
    name = f"validado-{job}-{code_hash}-{env_hash}"
    artifacts = api(
        f"/repos/{repo}/actions/artifacts?name={urllib.parse.quote(name)}&per_page=100"
    ).get("artifacts", [])
    reasons = []
    for artifact in artifacts:
        if artifact.get("name") != name or artifact.get("expired"):
            continue
        origin = artifact.get("workflow_run") or {}
        if origin.get("repository_id") != repo_id or origin.get("head_repository_id") != repo_id:
            reasons.append("artefacto de outro repositório")
            continue
        run_id = origin.get("id")
        if not run_id or str(run_id) == os.environ.get("GITHUB_RUN_ID"):
            continue
        run = api(f"/repos/{repo}/actions/runs/{run_id}")
        trusted, why = run_is_trusted(run, repo, main_parent)
        if not trusted:
            reasons.append(f"run {run_id}: {why}")
            continue
        if not job_succeeded(repo, run_id, job):
            reasons.append(f"run {run_id}: job {job} sem sucesso confirmado")
            continue
        server = os.environ.get("GITHUB_SERVER_URL", "https://github.com")
        return True, f"{server}/{repo}/actions/runs/{run_id} ({why})"
    return False, "; ".join(reasons) or "nenhuma execução validada com este código e estas condições"


def main() -> int:
    job = sys.argv[1] if len(sys.argv) > 1 else "?"
    try:
        _job, code_hash, env_hash, main_parent = sys.argv[1:5]
        equivalent, evidence = decide(job, code_hash, env_hash, main_parent)
    except Exception as error:  # em dúvida, corre tudo
        equivalent, evidence = False, f"verificação falhou ({type(error).__name__}: {error})"
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as output:
        output.write(f"equivalent={'true' if equivalent else 'false'}\n")
        evidence = " ".join(evidence.split())  # sem quebras de linha (nem comandos ::)
        output.write(f"evidence={evidence}\n")
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as handle:
            verdict = "**dispensada** — já validada em" if equivalent else "**corre por completo** —"
            handle.write(f"### Equivalência ({job})\n\nBateria {verdict} {evidence}\n")
    print(f"equivalent={equivalent}: {evidence.replace('::', ': :')}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
