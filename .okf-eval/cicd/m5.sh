#!/usr/bin/env bash
# CI/CD journey — M5 grader (Pipeline security). Run from the project root:  bash .okf-eval/cicd/m5.sh
# Needs: docker (actionlint), gh (logged in), aws CLI with read access to IAM + Budgets (profile: M5_AWS_PROFILE, default "okf").
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; }

WF="${M5_WF:-.github/workflows/ci.yml}"
TOTAL=14
echo "M5 — Pipeline security"

if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors"; echo "$out" | sed 's/^/        /'
fi

results=$(AWS_PROFILE="${M5_AWS_PROFILE:-okf}" python3 - "$WF" <<'PY'
import glob, json, os, re, subprocess, sys, yaml

def report(name, okay):
    print(("PASS " if okay else "FAIL ") + name)

def run(*args):
    p = subprocess.run(list(args), capture_output=True, text=True)
    return p.stdout if p.returncode == 0 else None

def run_json(*args, default=None):
    out = run(*args)
    try:
        return json.loads(out) if out else default
    except ValueError:
        return default

def load(path):
    try:
        return yaml.safe_load(open(path)) or {}
    except Exception:
        return {}

wf = load(sys.argv[1])
jobs = wf.get("jobs") or {}
all_wfs = {p: load(p) for p in glob.glob(".github/workflows/*.y*ml")}

# --- workflow file -------------------------------------------------------
READ_ONLY = {"read", "none"}
top = wf.get("permissions", "missing")
report("workflow-level permissions are read-only or empty",
       isinstance(top, dict) and all(str(v) in READ_ONLY for v in top.values()))

def perms(job):
    p = job.get("permissions", top)
    return p if isinstance(p, dict) else {"*": str(p)}

def is_aws_job(job):
    return any("aws-actions/configure-aws-credentials" in str(s.get("uses", "")) for s in job.get("steps") or [])
def is_image_job(job):
    return any("docker/build-push-action" in str(s.get("uses", "")) for s in job.get("steps") or [])

def writes_ok(job):
    p = perms(job)
    if "*" in p:
        return False
    allowed = {k for k, v in p.items() if str(v) == "write"}
    want = set()
    if is_image_job(job): want.add("packages")
    if is_aws_job(job): want.add("id-token")
    return allowed <= want
report("no job has a write scope it doesn't need (packages only for the image, id-token only for AWS)",
       bool(jobs) and all(writes_ok(j) for j in jobs.values()))

uses = [str(s.get("uses")) for w in all_wfs.values() for j in (w.get("jobs") or {}).values()
        for s in j.get("steps") or [] if s.get("uses")]
unpinned = [u for u in uses if not u.startswith("./") and not u.startswith("docker://") and not re.fullmatch(r"[\w.-]+/[\w./-]+@[0-9a-f]{40}", u)]
report("every action is pinned to a full commit SHA", bool(uses) and not unpinned)
for u in unpinned[:5]:
    print("INFO         not pinned: " + u)

dep = load(".github/dependabot.yml") or load(".github/dependabot.yaml")
eco = {str(u.get("package-ecosystem")) for u in dep.get("updates") or []}
report("Dependabot watches github-actions and composer", {"github-actions", "composer"} <= eco)

aws_jobs = [(k, j) for k, j in jobs.items() if is_aws_job(j)]
def cfg_step(j):
    return next(s for s in j.get("steps") or [] if "aws-actions/configure-aws-credentials" in str(s.get("uses", "")))
def keyless(j):
    w = {str(k): str(v) for k, v in (cfg_step(j).get("with") or {}).items()}
    return "role-to-assume" in w and not any(k in w for k in ("aws-access-key-id", "aws-secret-access-key")) \
        and "secrets." not in yaml.safe_dump(j) and perms(j).get("id-token") == "write"
report("a job assumes an IAM role via OIDC (role-to-assume, id-token: write, no keys)",
       bool(aws_jobs) and all(keyless(j) for _, j in aws_jobs))

def main_only(j):
    cond = str(j.get("if", "")) + " " + " ".join(str(s.get("if", "")) for s in j.get("steps") or [] if "configure-aws" in str(s.get("uses", "")))
    return "refs/heads/main" in cond or "github.ref_name == 'main'" in cond
report("the AWS job runs `aws sts get-caller-identity`, only for main",
       bool(aws_jobs) and all("sts get-caller-identity" in yaml.safe_dump(j, width=10000) and main_only(j) for _, j in aws_jobs))

# --- GitHub state --------------------------------------------------------
repo = (run_json("gh", "repo", "view", "--json", "nameWithOwner", default={}) or {}).get("nameWithOwner", "")
sa = (run_json("gh", "api", f"repos/{repo}", default={}) or {}).get("security_and_analysis") or {}
report("secret scanning and push protection are on",
       (sa.get("secret_scanning") or {}).get("status") == "enabled"
       and (sa.get("secret_scanning_push_protection") or {}).get("status") == "enabled")

secrets = run_json("gh", "secret", "list", "--json", "name", default=None)
report("no AWS keys stored as GitHub secrets",
       secrets is not None and not any("AWS" in s["name"].upper() for s in secrets))

assumed = False
if aws_jobs:
    names = {(j.get("name") or k) for k, j in aws_jobs}
    for r in run_json("gh", "run", "list", "--branch", "main", "--event", "push", "--limit", "3", "--json", "databaseId", default=[]) or []:
        data = run_json("gh", "api", f"repos/{repo}/actions/runs/{r['databaseId']}/jobs", default={}) or {}
        for j in data.get("jobs", []):
            if j["name"] in names and j["conclusion"] == "success":
                log = run("gh", "api", f"repos/{repo}/actions/jobs/{j['id']}/logs") or ""
                assumed = assumed or bool(re.search(r"arn:aws:sts::\d{12}:assumed-role/", log))
        if assumed:
            break
report("a main run printed an assumed-role ARN from get-caller-identity", assumed)

# --- AWS state -----------------------------------------------------------
host = "token.actions.githubusercontent.com"
providers = (run_json("aws", "iam", "list-open-id-connect-providers", default={}) or {}).get("OpenIDConnectProviderList", [])
prov_arn = next((p["Arn"] for p in providers if p["Arn"].endswith(host)), None)
prov = run_json("aws", "iam", "get-open-id-connect-provider", "--open-id-connect-provider-arn", prov_arn, default={}) if prov_arn else {}
report("IAM has the GitHub OIDC provider with audience sts.amazonaws.com",
       bool(prov_arn) and "sts.amazonaws.com" in (prov or {}).get("ClientIDList", []))

oidc = run_json("gh", "api", f"repos/{repo}/actions/oidc/customization/sub", default={}) or {}
prefix = oidc.get("sub_claim_prefix") if oidc.get("use_immutable_subject") else None
want_sub = f"{prefix or 'repo:' + repo}:ref:refs/heads/main"
role = None
for r in (run_json("aws", "iam", "list-roles", default={}) or {}).get("Roles", []):
    doc = r.get("AssumeRolePolicyDocument") or {}
    stmts = doc.get("Statement") or []
    stmts = [stmts] if isinstance(stmts, dict) else stmts
    for s in stmts:
        fed = (s.get("Principal") or {}).get("Federated", "")
        if host in str(fed) and s.get("Effect") == "Allow":
            role = role or r
            cond = s.get("Condition") or {}
            eq = cond.get("StringEquals") or {}
            loose = {k: v for op, kv in cond.items() if op != "StringEquals" for k, v in (kv or {}).items()}
            if eq.get(f"{host}:sub") == want_sub and eq.get(f"{host}:aud") == "sts.amazonaws.com" \
                    and f"{host}:sub" not in loose and "AssumeRoleWithWebIdentity" in str(s.get("Action")):
                role = dict(r, _tight=True)
report(f"a role trusts only {want_sub} (StringEquals sub + aud)", bool(role and role.get("_tight")))

attached = inline = None
if role:
    attached = (run_json("aws", "iam", "list-attached-role-policies", "--role-name", role["RoleName"], default={}) or {}).get("AttachedPolicies")
    inline = (run_json("aws", "iam", "list-role-policies", "--role-name", role["RoleName"], default={}) or {}).get("PolicyNames")
report("the role has no permission policies (get-caller-identity needs none)", attached == [] and inline == [])

acct = (run_json("aws", "sts", "get-caller-identity", default={}) or {}).get("Account")
amounts = set()
if acct:
    for b in (run_json("aws", "budgets", "describe-budgets", "--account-id", acct, "--region", "us-east-1", default={}) or {}).get("Budgets", []):
        if b.get("BudgetType") != "COST":
            continue
        limit = float((b.get("BudgetLimit") or {}).get("Amount", 0))
        notes = (run_json("aws", "budgets", "describe-notifications-for-budget", "--account-id", acct,
                          "--budget-name", b["BudgetName"], "--region", "us-east-1", default={}) or {}).get("Notifications", [])
        for n in notes:
            subs = (run_json("aws", "budgets", "describe-subscribers-for-notification", "--account-id", acct,
                             "--budget-name", b["BudgetName"], "--notification", json.dumps(n), "--region", "us-east-1",
                             default={}) or {}).get("Subscribers", [])
            if not subs:
                continue
            t = float(n["Threshold"])
            amounts.add(round(t if n.get("ThresholdType") == "ABSOLUTE_VALUE" else limit * t / 100, 2))
report("budget alerts with a subscriber fire at $5 and $15", {5.0, 15.0} <= amounts)
PY
)
while read -r status name; do
  case "$status" in
    PASS) ok "$name" ;;
    FAIL) bad "$name" ;;
    INFO) echo "  $name" ;;
  esac
done <<< "$results"

echo; echo "Result: $pass passed, $((TOTAL-pass)) failed (of $TOTAL)"
[ "$pass" -eq "$TOTAL" ]
