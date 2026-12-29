#!/usr/bin/env python3
"""Small headless OBI harness. Never reads secret files or DBs."""
import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parents[1]
ID = re.compile(r"OBI-\d{3}")
SHA = re.compile(r"[0-9a-f]{40}")
REPO = "marioromero/Obi-intelligence-MCP"
STAGES = ("ONBOARDING", "SETUP", "BACKEND", "INTEGRATION", "RELEASE")
CONTROL = (".obi/", ".opencode/", "docs/harness/", "docs/specs/", "tests/harness/", "tools/", "AGENTS.md", "START-HERE.md", "README.md", ".github/workflows/harness.yml", ".gitignore")


class Block(Exception):
    pass


def need(ok, message):
    if not ok:
        raise Block(message)


def read(root, path):
    return json.loads((root / path).read_text(encoding="utf-8"))


def clean_path(path):
    if not isinstance(path, str) or not path:
        return False
    p = PurePosixPath(path.rstrip("/"))
    return (bool(path) and not path.startswith("/")
            and "\\" not in path and not p.is_absolute() and ".." not in p.parts
            and "." not in p.parts and str(p) == path.rstrip("/") and ":" not in path
            and not any(ord(c) < 32 for c in path))


def inside(path, rule):
    return path.startswith(rule) if rule.endswith("/") else path == rule


def sensitive(path):
    p = PurePosixPath(path.lower())
    name = p.name
    return (any(x in (".git", ".local") for x in p.parts)
            or (name.startswith(".env") and name != ".env.example")
            or name.startswith("scr.env")
            or p.suffix in (".key", ".pem", ".p12", ".pfx", ".sqlite", ".sqlite3", ".log")
            or (p.suffix == ".sql" and not path.startswith("tests/fixtures/")))


def allowed(path, rules):
    return clean_path(path) and not sensitive(path) and not any(inside(path, r) for r in CONTROL) and any(inside(path, r) for r in rules)


def validate(root=ROOT):
    s = read(root, ".obi/state.json")
    r = read(root, ".obi/roadmap.json")
    g = read(root, ".obi/gates.json")
    need(s.get("schema") == r.get("schema") == g.get("schema") == 1, "schema inválido")
    need(s["repository"] == REPO and s["default_branch"] == "main", "identidad de repositorio incorrecta")
    need(s["phase"] in STAGES, "fase inválida")
    need(s["next_actor"] in ("OWNER", "ARCH", "OC", None), "actor inválido")
    known = {}
    prev = -1
    for x in r["groups"]:
        k = x["id"]
        need(ID.fullmatch(k) and k not in known, "ID duplicado/inválido")
        n = STAGES.index(x["stage"])
        need(n >= prev and set(x["depends_on"]) <= known.keys() and x["requirements"], "roadmap fuera de orden")
        known[k] = x
        prev = n
    completed = s["completed"]
    need(isinstance(completed, list) and len(set(completed)) == len(completed) and set(completed) <= known.keys(), "completados inválidos")
    for k in completed:
        need(set(known[k]["depends_on"]) <= set(completed), "dependencias no completadas: " + k)
    if s["status"] == "ACTIVE":
        tid = s["active_task"]
        need(isinstance(tid, str) and ID.fullmatch(tid) and tid in known and tid not in completed, "tarea activa inválida")
        need(known[tid]["stage"] == s["phase"] and set(known[tid]["depends_on"]) <= set(completed), "fase/dependencias incorrectas")
        t = read(root, ".obi/tasks/" + tid + ".json")
        need(t["id"] == tid and t["status"] == "APPROVED" and SHA.fullmatch(t["base"]), "paquete no aprobado/base inválida")
        need(t["branch"] == "obi/" + tid, "rama no autorizada")
        need(t["acceptance"] and t["allowed_paths"] and t["gates"], "paquete incompleto")
        need(all(clean_path(x) and not sensitive(x) and not any(inside(x, z) or inside(z, x) for z in CONTROL) for x in t["allowed_paths"]), "alcance peligroso o reservado")
        need(set(t["gates"]) <= g["gates"].keys() and "harness" in t["gates"], "gates desconocidos o sin gate harness")
        if s["phase"] in ("BACKEND", "INTEGRATION", "RELEASE"):
            need(g["product_ready"] is True and any(g["gates"][x].get("category") == "PRODUCT" for x in t["gates"]), "faltan gates de producto reales")
    else:
        need(s["active_task"] is None, "tarea activa sin estado ACTIVE")
    for name, gate in g["gates"].items():
        a = gate["argv"]
        need(isinstance(a, list) and bool(a) and all(isinstance(x, str) and x and "\x00" not in x for x in a), "argv inválido: " + name)
        need(type(gate["timeout_s"]) is int and 1 <= gate["timeout_s"] <= 600, "timeout inválido: " + name)
    return s


def invoke(args, root=ROOT, timeout=10, env=None):
    return subprocess.run(args, cwd=root, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout, check=False, env=env)


def git(args, root=ROOT, *, raw=False):
    p = invoke(["git", *args], root)
    need(p.returncode == 0, "Git falló: " + args[0])
    return p.stdout.decode("utf-8", errors="strict") if raw else p.stdout.decode("utf-8", errors="strict").strip()


def origin_ok(value):
    return bool(re.fullmatch(r"(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)" + REPO + r"(?:\.git)?/?", value.strip(), re.I))


def version(cmd):
    try:
        p = invoke(cmd, timeout=8)
        if p.returncode:
            return {"status": "UNAVAILABLE"}
        line = p.stdout.decode("utf-8", "replace").splitlines()
        m = re.search(r"(?<!\d)\d+\.\d+(?:\.\d+)?(?:[-+][A-Za-z0-9.]+)?\b", line[0] if line else "")
        return {"status": "FOUND", "version": m.group() if m else "UNKNOWN"}
    except (OSError, subprocess.TimeoutExpired):
        return {"status": "UNAVAILABLE"}


def doctor(root=ROOT):
    report = {"versions": {n: version(c) for n, c in {
        "git": ["git", "--version"], "gh": ["gh", "--version"], "python3": ["python3", "--version"],
        "opencode": ["opencode", "--version"], "php": ["php", "--version"], "composer": ["composer", "--version"],
        "node": ["node", "--version"], "npm": ["npm", "--version"]}.items()},
        "python_running": ".".join(str(x) for x in sys.version_info[:3]),
        "checkout": "UNVERIFIED", "gh_auth": "UNVERIFIED", "php_modules": [],
        "note": "No verifica transporte web, cPanel, BD ni cuenta cliente; no ejecuta conexiones privadas"}
    try:
        report["checkout"] = {"root_matches": Path(git(["rev-parse", "--show-toplevel"], root)).resolve() == root.resolve(),
                              "origin_matches": origin_ok(git(["remote", "get-url", "origin"], root)),
                              "branch": git(["branch", "--show-current"], root),
                              "head": git(["rev-parse", "HEAD"], root),
                              "clean": not git(["status", "--porcelain"], root)}
    except (Block, OSError, subprocess.TimeoutExpired):
        pass
    try:
        report["gh_auth"] = "AVAILABLE" if invoke(["gh", "auth", "status"], root, 8).returncode == 0 else "UNAVAILABLE"
        if report["gh_auth"] == "AVAILABLE" and isinstance(report["checkout"], dict) and report["checkout"]["origin_matches"]:
            p = invoke(["gh", "repo", "view", REPO, "--json", "nameWithOwner"], root, 10)
            report["gh_repo_read"] = "VERIFIED" if p.returncode == 0 and json.loads(p.stdout).get("nameWithOwner", "").lower() == REPO.lower() else "UNVERIFIED"
    except (OSError, ValueError, subprocess.TimeoutExpired):
        pass
    try:
        p = invoke(["php", "-m"], root, 8)
        modules = set(p.stdout.decode("utf-8", "replace").lower().splitlines())
        report["php_modules"] = sorted(modules & {"pdo", "pdo_mysql", "pdo_pgsql", "openssl", "sodium", "mbstring", "curl", "json", "ctype", "fileinfo", "xml"})
    except (OSError, subprocess.TimeoutExpired):
        pass
    return report


def scope(root=ROOT):
    s = validate(root)
    need(s["status"] == "ACTIVE", "no hay tarea ACTIVE; no implementar")
    t = read(root, ".obi/tasks/" + s["active_task"] + ".json")
    need(Path(git(["rev-parse", "--show-toplevel"], root)).resolve() == root.resolve(), "raíz incorrecta")
    need(origin_ok(git(["remote", "get-url", "origin"], root)), "origin incorrecto")
    need(git(["branch", "--show-current"], root) == t["branch"], "rama distinta de la tarea")
    dispatch = git(["rev-parse", "refs/remotes/origin/main"], root)
    need(git(["rev-parse", dispatch + "^"], root) == t["base"], "main cambió o base no coincide; reconciliar despacho")
    need(git(["merge-base", dispatch, "HEAD"], root) == dispatch, "la rama no parte del despacho")
    need(git(["show", dispatch + ":.obi/tasks/" + t["id"] + ".json"], root) == (root / ".obi/tasks" / (t["id"] + ".json")).read_text().strip(), "paquete local no coincide con despacho")
    control_diff = git(["diff", "--name-only", "--no-renames", t["base"], dispatch], root).splitlines()
    need(set(control_diff) <= {".obi/state.json", ".obi/tasks/" + t["id"] + ".json", ".obi/gates.json"}, "despacho contiene cambios ajenos; ARCH debe reconciliar")
    names = git(["diff", "--name-only", "-z", "--no-renames", dispatch], root, raw=True).split("\0")
    staged = git(["diff", "--cached", "--name-only", "-z", "--no-renames", dispatch], root, raw=True).split("\0")
    untracked = git(["ls-files", "--others", "--exclude-standard", "-z"], root, raw=True).split("\0")
    paths = sorted(set(names + staged + untracked) - {""})
    bad = [x for x in paths if not allowed(x, t["allowed_paths"])]
    need(not bad, "cambios fuera de alcance o sensibles: " + ", ".join(bad))
    for path in paths:
        file = root / path
        need(not file.is_symlink() and all(not parent.is_symlink() for parent in file.parents if parent != root.parent), "enlace simbólico no permitido: " + path)
    return {"task": t["id"], "dispatch": dispatch, "paths": paths, "gates": t["gates"]}


def candidate_fingerprint(root, result):
    digest = hashlib.sha256()
    for command in (["diff", "--binary", result["dispatch"]], ["diff", "--cached", "--binary", result["dispatch"]]):
        digest.update(git(command, root, raw=True).encode())
    for path in result["paths"]:
        file = root / path
        digest.update(path.encode())
        if file.is_file():
            digest.update(file.read_bytes())
            digest.update(str(file.stat().st_mode).encode())
    return digest.hexdigest()


def verify(root=ROOT):
    result = scope(root)
    before = candidate_fingerprint(root, result)
    gates = read(root, ".obi/gates.json")["gates"]
    env = {k: os.environ[k] for k in ("PATH", "HOME", "LANG", "LC_ALL", "TMPDIR", "SYSTEMROOT", "TEMP", "PYTHONPATH") if k in os.environ and k != "PYTHONPATH"}
    receipts = []
    for name in result["gates"]:
        gate = gates[name]
        try:
            p = invoke(gate["argv"], root, gate["timeout_s"], env)
            rc = p.returncode
        except (OSError, subprocess.TimeoutExpired):
            rc = -1
        receipts.append({"gate": name, "status": "PASS" if rc == 0 else "FAIL", "exit": rc})
        if rc:
            raise Block("gate falló: " + name + " (ejecuta el comando aprobado en entorno sintético para diagnóstico sanitizado)")
    after = scope(root)
    need(after["paths"] == result["paths"] and before == candidate_fingerprint(root, after), "los gates cambiaron el candidato")
    return {**result, "receipts": receipts, "status": "GATES_PASS", "note": "Reejecutar sobre el candidato exacto antes de push; CI y revisión ARCH siguen pendientes."}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("status", "validate", "doctor", "scope", "verify"))
    args = parser.parse_args()
    try:
        if args.command == "status":
            out = validate()
        elif args.command == "validate":
            s = validate()
            out = {"status": "HARNESS_VALID", "phase": s["phase"], "product_ready": read(ROOT, ".obi/gates.json")["product_ready"]}
        elif args.command == "doctor":
            out = doctor()
        elif args.command == "scope":
            out = scope()
        else:
            out = verify()
        print(json.dumps(out, ensure_ascii=False, indent=2))
    except (Block, OSError, ValueError, KeyError, TypeError, subprocess.TimeoutExpired) as exc:
        print(json.dumps({"status": "BLOCK", "reason": str(exc)}, ensure_ascii=False), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
