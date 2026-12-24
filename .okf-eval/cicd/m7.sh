#!/usr/bin/env bash
# CI/CD journey — M7 grader (Environments & promotion). Run from anywhere:  bash .okf-eval/cicd/m7.sh
# Needs: docker (actionlint, running stacks), gh (logged in), curl, python3 + PyYAML.
# Contract: deploy jobs live in M7_WF (default .github/workflows/ci.yml); staging on 127.0.0.1:8081,
# production on 127.0.0.1:8082 (Compose projects sri-lanka-staging / sri-lanka-production).
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; }

WF="${M7_WF:-.github/workflows/ci.yml}"
REPO="${M7_REPO:-nuwanchamp/sri-lanka}"
TOTAL=16
echo "M7 — Environments & promotion"

if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors"; echo "$out" | sed 's/^/        /'
fi

results=$(python3 - "$WF" "$REPO" <<'PY'
import json, re, subprocess, sys, urllib.request, ssl
import yaml

wf_path, repo = sys.argv[1], sys.argv[2]

def report(name, okay):
    print(("PASS " if okay else "FAIL ") + name)

def gh(path):
    p = subprocess.run(["gh", "api", path], capture_output=True, text=True)
    if p.returncode != 0:
        return None
    try:
        return json.loads(p.stdout)
    except ValueError:
        return None

def docker(*args):
    p = subprocess.run(["docker", *args], capture_output=True, text=True)
    return p.stdout.strip() if p.returncode == 0 else ""

try:
    wf = yaml.safe_load(open(wf_path)) or {}
except Exception:
    wf = {}
jobs = wf.get("jobs") or {}
triggers = wf.get(True, wf.get("on")) or {}
if isinstance(triggers, str):
    triggers = {triggers: None}
elif isinstance(triggers, list):
    triggers = {t: None for t in triggers}

def env_name(job):
    e = job.get("environment")
    return e.get("name") if isinstance(e, dict) else e

def labels(job):
    r = job.get("runs-on")
    return [r] if isinstance(r, str) else list(r or [])

def needs(job):
    n = job.get("needs") or []
    return [n] if isinstance(n, str) else list(n)

def text(job):
    return yaml.safe_dump(job)

staging = {k: j for k, j in jobs.items() if env_name(j) == "staging"}
prod = {k: j for k, j in jobs.items() if env_name(j) == "production"}
deploys = {**staging, **prod}

# 2. image job exposes a digest output
report("a build job exposes the pushed image digest as a job output",
       any("digest" in (j.get("outputs") or {}) for j in jobs.values()))

# 3-4. runner labels
def on_deploy_runner(js):
    return bool(js) and all({"self-hosted", "deploy"} <= set(labels(j)) for j in js.values())
report("a job uses environment: staging on [self-hosted, deploy]", on_deploy_runner(staging))
report("a job uses environment: production on [self-hosted, deploy]", on_deploy_runner(prod))

# 5. prod after staging
report("the production job needs the staging job",
       bool(staging) and bool(prod) and all(set(staging) & set(needs(j)) for j in prod.values()))

# 6. promote by digest, never rebuild, never :latest
def by_digest(j):
    t = text(j)
    return (re.search(r"@\$\{\{\s*needs\.[\w-]+\.outputs\.digest\s*\}\}", t) is not None
            and ":latest" not in t
            and not re.search(r"docker (buildx )?build|build-push-action|docker/bake", t))
report("both deploy jobs use image@${{ needs.<job>.outputs.digest }}, no :latest, no build",
       bool(staging) and bool(prod) and all(by_digest(j) for j in deploys.values()))

# 7. deploy jobs can't start from a PR
def main_only(j):
    cond = str(j.get("if", ""))
    return "refs/heads/main" in cond and "push" in cond
report("deploy jobs run only on push to main (job-level if:)",
       bool(deploys) and all(main_only(j) for j in deploys.values()))

# 8. staging smoke test
report("the staging job smoke-tests /up and fails on a bad response",
       bool(staging) and all(re.search(r"curl[^\n]*(-f|--fail)[^\n]*/up", text(j)) for j in staging.values()))

# 9-10. environments
def branch_main_only(env):
    e = gh(f"repos/{repo}/environments/{env}")
    if not e:
        return e, False
    pol = e.get("deployment_branch_policy")
    if not pol:
        return e, False
    if pol.get("protected_branches"):
        return e, True
    names = [p.get("name") for p in (gh(f"repos/{repo}/environments/{env}/deployment-branch-policies") or {}).get("branch_policies", [])]
    return e, names == ["main"]

e_st, st_ok = branch_main_only("staging")
report("environment staging exists and only main may deploy", bool(e_st) and st_ok)
e_pr, pr_ok = branch_main_only("production")
reviewers = [r for rule in (e_pr or {}).get("protection_rules", []) if rule.get("type") == "required_reviewers"
             for r in rule.get("reviewers", [])]
report("environment production: required reviewer + only main may deploy", bool(e_pr) and pr_ok and bool(reviewers))

# 11. env secrets
def secret_names(env):
    return {s["name"] for s in (gh(f"repos/{repo}/environments/{env}/secrets") or {}).get("secrets", [])}
report("APP_KEY is an environment secret in both staging and production (not a repo secret)",
       "APP_KEY" in secret_names("staging") and "APP_KEY" in secret_names("production")
       and "APP_KEY" not in {s["name"] for s in (gh(f"repos/{repo}/actions/secrets") or {}).get("secrets", [])})

# 12. fork PR approval
pol = (gh(f"repos/{repo}/actions/permissions/fork-pr-contributor-approval") or {}).get("approval_policy")
report("fork PRs need approval for all external contributors", pol == "all_external_contributors")

# 13. runner
runners = (gh(f"repos/{repo}/actions/runners") or {}).get("runners", [])
report("a self-hosted runner with label 'deploy' is registered and online",
       any(r.get("status") == "online" and "deploy" in [l["name"] for l in r.get("labels", [])] for r in runners))

# 14-15. running stacks
ctx = ssl.create_default_context()
def up(port):
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/up", timeout=5) as r:
            return r.status == 200
    except Exception:
        return False
report("staging (:8081) and production (:8082) answer 200 on /up", up(8081) and up(8082))

def image_of(project):
    ids = docker("ps", "-q", "--filter", f"label=com.docker.compose.project={project}").split()
    return {docker("inspect", "--format", "{{.Config.Image}}", i) for i in ids}
st_img, pr_img = image_of("sri-lanka-staging"), image_of("sri-lanka-production")
same = (len(st_img) == 1 and st_img == pr_img
        and re.fullmatch(r"ghcr\.io/nuwanchamp/sri-lanka@sha256:[0-9a-f]{64}", next(iter(st_img))) is not None)
report("staging and production run the same ghcr.io/nuwanchamp/sri-lanka@sha256:<digest>", same)

# 16. last prod deployment was approved
deps = gh(f"repos/{repo}/deployments?environment=production&per_page=1") or []
approved = False
if deps:
    statuses = gh(f"repos/{repo}/deployments/{deps[0]['id']}/statuses") or []
    success = [s for s in statuses if s.get("state") == "success"]
    m = re.search(r"/runs/(\d+)", (success[0].get("log_url") or success[0].get("target_url") or "")) if success else None
    if m:
        approvals = gh(f"repos/{repo}/actions/runs/{m.group(1)}/approvals") or []
        approved = any(a.get("state") == "approved" and any(e.get("name") == "production" for e in a.get("environments", []))
                       for a in approvals)
report("the latest production deployment succeeded after a reviewer approved it", approved)
PY
)
while IFS= read -r line; do
  case "$line" in
    PASS\ *) ok "${line#PASS }" ;;
    FAIL\ *) bad "${line#FAIL }" ;;
  esac
done <<< "$results"

echo "Result: $pass/$TOTAL"
[ "$pass" -eq "$TOTAL" ]
