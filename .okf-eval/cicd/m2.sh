#!/usr/bin/env bash
# CI/CD journey — M2 grader (Fast & parallel CI). Run from the project root:  bash .okf-eval/cicd/m2.sh
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0; fail=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; fail=$((fail+1)); }

WF=""
for f in .github/workflows/ci.yml .github/workflows/ci.yaml; do [ -f "$f" ] && WF="$f"; done
BRANCH="${M2_BRANCH:-cicd/m2}"

echo "M2 — Fast & parallel CI"

# 1. actionlint is clean
if [ -n "$WF" ] && out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color "$WF" 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors (or no workflow)"; echo "${out:-}" | sed 's/^/        /'
fi

# 2-8. structure checks
python3 - "${WF:-/dev/null}" > /tmp/okf-m2-struct.txt <<'PY'
import sys, yaml, json
try:
    wf = yaml.safe_load(open(sys.argv[1])) or {}
except Exception:
    wf = {}
on = wf.get("on", wf.get(True)) or {}
if isinstance(on, str): on = {on: None}
if isinstance(on, list): on = {k: None for k in on}
jobs = wf.get("jobs") or {}
def steps(j): return j.get("steps") or []
def runs(j): return " ".join(str(s.get("run", "")) for s in steps(j))
def uses(j): return [str(s.get("uses", "")) for s in steps(j)]
def dump(x): return json.dumps(x)

push = on.get("push") if isinstance(on, dict) else None
push_main = isinstance(push, dict) and "main" in (push.get("branches") or [])
no_dupes = "pull_request" in on and push_main

conc = [wf.get("concurrency")] + [j.get("concurrency") for j in jobs.values()]
has_conc = any(isinstance(c, dict) and c.get("cancel-in-progress") not in (None, False) and c.get("group") for c in conc)

tests = {n: j for n, j in jobs.items() if any(k in runs(j) for k in ("artisan test", "vendor/bin/pest", "vendor/bin/phpunit"))}
def matrix_php(j):
    m = ((j.get("strategy") or {}).get("matrix") or {})
    vals = [str(v) for vs in m.values() if isinstance(vs, list) for v in vs]
    php_in_setup = any("setup-php" in str(s.get("uses", "")) and "matrix." in dump(s.get("with", {})) for s in steps(j))
    return {"8.3", "8.4"} <= set(vals) and php_in_setup
has_matrix = any(matrix_php(j) for j in tests.values())

composer_jobs = [j for j in jobs.values() if "composer install" in runs(j)]
def cached(j):
    for s in steps(j):
        u = str(s.get("uses", ""))
        w = dump(s.get("with", {}))
        if u.startswith("actions/cache") and "composer.lock" in w: return True
    return False
all_cached = bool(composer_jobs) and all(cached(j) for j in composer_jobs)

def env_all(j):
    e = dict(wf.get("env") or {}); e.update(j.get("env") or {})
    for s in steps(j): e.update(s.get("env") or {})
    return e
mysql = any(
    any("mysql" in str((svc or {}).get("image", "")) for svc in (j.get("services") or {}).values())
    and str(env_all(j).get("DB_CONNECTION", "")) in ("mysql", "mariadb")
    for j in tests.values())
health = any(
    any("health" in dump(svc).lower() for svc in (j.get("services") or {}).values() if "mysql" in str((svc or {}).get("image", "")))
    for j in tests.values())

needs = [n for n, j in jobs.items() if j.get("needs")]
roots = [n for n, j in jobs.items() if not j.get("needs")]
has_needs = bool(needs) and bool(roots)

res = [
  ("push only on main + pull_request (no duplicate runs on PR branches)", no_dupes),
  ("concurrency group with cancel-in-progress", has_conc),
  ("tests run in a matrix over PHP 8.3 and 8.4 (setup-php uses matrix value)", has_matrix),
  ("every job that runs composer install restores a cache keyed on composer.lock", all_cached),
  ("tests job has a MySQL service and DB_CONNECTION=mysql", mysql),
  ("MySQL service has a health check (tests wait until it is ready)", health),
  ("at least one job uses `needs` (and at least one job has none)", has_needs),
]
for name, okay in res: print(("PASS " if okay else "FAIL ") + name)
PY
while read -r status name; do
  if [ "$status" = PASS ]; then ok "$name"; else bad "$name"; fi
done < /tmp/okf-m2-struct.txt

# 9-11. GitHub evidence on the M2 branch
if command -v gh >/dev/null && git remote get-url origin >/dev/null 2>&1; then
  runs=$(gh run list --branch "$BRANCH" --limit 50 --json databaseId,conclusion,headSha,event 2>/dev/null || echo "[]")
  read -r green_id dup <<<"$(echo "$runs" | python3 -c '
import sys, json, collections
r = json.load(sys.stdin)
green = r[0]["databaseId"] if r and r[0]["conclusion"] == "success" else ""
latest = r[0]["headSha"] if r else None
n = sum(1 for x in r if x["headSha"] == latest)
print(green or "none", n)')"
  if [ "$green_id" != none ]; then ok "latest run on $BRANCH is green (run $green_id)"; else bad "latest run on $BRANCH is not green"; fi
  if [ "${dup:-0}" -eq 1 ]; then ok "latest commit on $BRANCH started exactly one run"; else bad "latest commit on $BRANCH started ${dup:-0} runs (want 1)"; fi
  if [ "$green_id" != none ] && gh run view "$green_id" --log 2>/dev/null | grep -q "Cache restored from key"; then
    ok "green run restored the Composer cache (warm run)"
  else
    bad "no warm run yet (no 'Cache restored from key' in the latest green run)"
  fi
else
  bad "no GitHub remote / gh"; bad "no run evidence"; bad "no warm-run evidence"
fi

echo; echo "Result: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
