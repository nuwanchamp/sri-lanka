#!/usr/bin/env bash
# CI/CD journey — M1 grader (First pipeline). Run from the project root:  bash .okf-eval/cicd/m1.sh
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0; fail=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; fail=$((fail+1)); }

WF=""
for f in .github/workflows/ci.yml .github/workflows/ci.yaml; do [ -f "$f" ] && WF="$f"; done

echo "M1 — First pipeline"

# 1. workflow file exists
if [ -n "$WF" ]; then ok "workflow file exists ($WF)"; else bad "no .github/workflows/ci.yml"; fi

# 2. actionlint is clean
if [ -n "$WF" ]; then
  if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color "$WF" 2>&1); then
    ok "actionlint: no errors"
  else
    bad "actionlint reports errors:"; echo "$out" | sed 's/^/        /'
  fi
else bad "actionlint: nothing to lint"; fi

# 3-5. structure checks (triggers, lint job, test job, separate jobs)
if [ -n "$WF" ]; then
  python3 - "$WF" <<'PY'
import sys, yaml
wf = yaml.safe_load(open(sys.argv[1]))
on = wf.get("on", wf.get(True))          # YAML 1.1 parses bare `on` as True
if isinstance(on, str): on = [on]
trig = set(on.keys() if isinstance(on, dict) else (on or []))
jobs = wf.get("jobs") or {}
def runs(job): return " ".join(s.get("run", "") for s in (job.get("steps") or []))
lint  = [n for n, j in jobs.items() if "pint" in runs(j) and "--test" in runs(j)]
tests = [n for n, j in jobs.items() if any(k in runs(j) for k in ("artisan test", "vendor/bin/pest", "vendor/bin/phpunit"))]
res = [
  ("triggers on push and pull_request", {"push", "pull_request"} <= trig),
  ("a job checks code style with `pint --test`", bool(lint)),
  ("a job runs the test suite", bool(tests)),
  ("lint and tests are separate jobs", bool(lint) and bool(tests) and set(lint) != set(tests)),
]
for name, okay in res: print(("PASS " if okay else "FAIL ") + name)
PY
else
  echo "FAIL triggers on push and pull_request"; echo "FAIL a job checks code style with \`pint --test\`"
  echo "FAIL a job runs the test suite"; echo "FAIL lint and tests are separate jobs"
fi > /tmp/okf-m1-struct.txt
while read -r status name; do
  if [ "$status" = PASS ]; then ok "$name"; else bad "$name"; fi
done < /tmp/okf-m1-struct.txt

# 6-8. GitHub evidence
if git remote get-url origin >/dev/null 2>&1 && command -v gh >/dev/null; then
  if [ "$(gh repo view --json visibility -q .visibility 2>/dev/null)" = "PRIVATE" ]; then ok "GitHub repo is private"; else bad "GitHub repo is not private"; fi
  pr_json=$(gh pr list --state all --search "head:cicd/" --json number,headRefName,statusCheckRollup --limit 20 2>/dev/null || echo "[]")
  green=$(echo "$pr_json" | python3 -c '
import sys, json
prs = json.load(sys.stdin)
print(any(p["statusCheckRollup"] and all(c.get("conclusion") == "SUCCESS" for c in p["statusCheckRollup"]) for p in prs))')
  if [ "$green" = True ]; then ok "a cicd/* pull request has all checks green"; else bad "no cicd/* pull request with all checks green"; fi
  red=$(gh run list --workflow "$(basename "${WF:-ci.yml}")" --limit 100 --json conclusion -q '[.[] | select(.conclusion=="failure")] | length' 2>/dev/null || echo 0)
  if [ "${red:-0}" -ge 1 ]; then ok "a failing test turned a run red at least once"; else bad "no failed CI run yet (prove a failing test turns it red)"; fi
else
  bad "no GitHub remote 'origin'"; bad "no cicd/* pull request with green checks"; bad "no failed CI run yet"
fi

echo; echo "Result: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
