#!/usr/bin/env bash
# CI/CD journey — M3 grader (Quality gates). Run from the project root:  bash .okf-eval/cicd/m3.sh
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0; fail=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; fail=$((fail+1)); }

WF=.github/workflows/ci.yml
echo "M3 — Quality gates"

if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color "$WF" 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors"; echo "$out" | sed 's/^/        /'
fi

results=$(M3_BRANCH="${M3_BRANCH:-cicd/m3}" python3 - "$WF" <<'PY'
import json, os, re, subprocess, sys, yaml

def gh(*args):
    p = subprocess.run(["gh", *args], capture_output=True, text=True)
    return p.stdout if p.returncode == 0 else None

def gh_json(*args, default=None):
    out = gh(*args)
    try:
        return json.loads(out) if out else default
    except ValueError:
        return default

def report(name, okay):
    print(("PASS " if okay else "FAIL ") + name)

jobs = (yaml.safe_load(open(sys.argv[1])) or {}).get("jobs") or {}
def runs(j): return "\n".join(str(s.get("run", "")) for s in j.get("steps") or [])
def soft(j): return bool(j.get("continue-on-error")) or any(s.get("continue-on-error") for s in j.get("steps") or [])

# Static analysis
report("a job runs PHPStan and can fail the build",
       any("phpstan analyse" in runs(j) and not soft(j) for j in jobs.values()))
neon = open("phpstan.neon").read() if os.path.exists("phpstan.neon") else ""
level = re.search(r"^\s*level:\s*(\d+|max)", neon, re.M)
report("PHPStan level 8+ with Larastan and no baseline",
       bool(level) and (level[1] == "max" or int(level[1]) >= 8)
       and "larastan" in neon and "baseline" not in neon and "ignoreErrors" not in neon)

# Coverage
def coverage_gate(j):
    m = re.search(r"--min[= ](\d+(?:\.\d+)?)", runs(j))
    driver = any("setup-php" in str(s.get("uses", "")) and (s.get("with") or {}).get("coverage") in ("pcov", "xdebug")
                 for s in j.get("steps") or [])
    return bool(m) and 90 <= float(m[1]) <= 97.6 and driver and not soft(j)
report("coverage gate close to the real coverage, with a driver set", any(coverage_gate(j) for j in jobs.values()))

# GitHub state
repo = (gh_json("repo", "view", "--json", "nameWithOwner", default={}) or {}).get("nameWithOwner", "")
latest = gh_json("run", "list", "--branch", os.environ["M3_BRANCH"], "--limit", "1", "--json", "conclusion", default=[])
report("latest run on the M3 branch is green", bool(latest) and latest[0]["conclusion"] == "success")

classic = gh_json("api", f"repos/{repo}/branches/main/protection", default={}) or {}
rules = gh_json("api", f"repos/{repo}/rules/branches/main", default=[]) or []
types = {r.get("type") for r in rules}
checks = {c["context"] for c in (classic.get("required_status_checks") or {}).get("checks", [])}
for r in rules:
    if r.get("type") == "required_status_checks":
        checks |= {c["context"] for c in r["parameters"]["required_status_checks"]}

report("main only accepts changes through a pull request",
       "pull_request" in types or bool(classic.get("required_pull_request_reviews")))
want = {"lint", "analyse", "tests (8.3)", "tests (8.4)"}
report("all four checks are required on main", want <= checks)
report("force pushes to main are blocked",
       "non_fast_forward" in types or (bool(classic) and not classic.get("allow_force_pushes", {}).get("enabled", True)))

no_bypass = bool((classic.get("enforce_admins") or {}).get("enabled"))
ids = {r["ruleset_id"] for r in rules if r.get("type") == "required_status_checks"}
for i in ids:
    rs = gh_json("api", f"repos/{repo}/rulesets/{i}", default={}) or {}
    no_bypass = no_bypass or (rs.get("enforcement") == "active" and rs.get("bypass_actors") == [])
report("nobody can bypass the required checks, admins included", no_bypass)

# Red-path proof: unmerged PRs whose own gate failed
prs = gh_json("pr", "list", "--state", "all", "--base", "main", "--limit", "30",
              "--json", "number,state,statusCheckRollup", default=[]) or []
red_analyse = red_coverage = False
for pr in prs:
    if pr["state"] == "MERGED":
        continue
    for c in pr.get("statusCheckRollup") or []:
        if c.get("conclusion") != "FAILURE":
            continue
        if c.get("name") == "analyse":
            red_analyse = True
        if str(c.get("name", "")).startswith("tests"):
            job = str(c.get("detailsUrl", "")).rsplit("/", 1)[-1]
            log = gh("run", "view", "--job", job, "--log") or ""
            red_coverage = red_coverage or "Code coverage below expected" in log
report("an unmerged PR was stopped by static analysis", red_analyse)
report("an unmerged PR was stopped by the coverage gate", red_coverage)
PY
)
while read -r status name; do
  [ -z "$status" ] && continue
  if [ "$status" = PASS ]; then ok "$name"; else bad "$name"; fi
done <<< "$results"

echo; echo "Result: $pass passed, $fail failed"
[ "$fail" -eq 0 ] && [ "$pass" -eq 11 ]
