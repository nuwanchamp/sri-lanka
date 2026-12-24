#!/usr/bin/env bash
# CI/CD journey — M6 grader (Release automation). Run from the project root:  bash .okf-eval/cicd/m6.sh
# Needs: docker (actionlint), gh (logged in), git with origin fetched, php + vendor/.
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; }

TOTAL=15
echo "M6 — Release automation"
git fetch --quiet --tags origin 2>/dev/null

if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors"; echo "$out" | sed 's/^/        /'
fi

if out=$(vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M6FeatureFlagTest.php 2>&1); then
  ok "feature flag tests: off by default, 404 while off, stats when on"
else
  bad "feature flag tests fail"; echo "$out" | grep -E "FAIL|✘|Error|failed|Tests:" | head -8 | sed 's/^/        /'
fi

results=$(python3 - <<'PY'
import glob, json, re, subprocess, yaml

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

def load_json(path):
    try:
        return json.load(open(path))
    except Exception:
        return {}

wfs = {p: load(p) for p in glob.glob(".github/workflows/*.y*ml")}
def on(w):
    return w.get("on", w.get(True)) or {}
def steps(w):
    return [(j, s) for j in (w.get("jobs") or {}).values() for s in j.get("steps") or []]

# --- release-please workflow -----------------------------------------------
rp = [(p, w) for p, w in wfs.items() if any("googleapis/release-please-action" in str(s.get("uses", "")) for _, s in steps(w))]
def push_main(w):
    o = on(w)
    push = o.get("push") if isinstance(o, dict) else None
    return isinstance(push, dict) and "main" in (push.get("branches") or [])
report("a release-please workflow runs on push to main, action pinned to a SHA",
       bool(rp) and all(push_main(w) for _, w in rp)
       and all(re.search(r"@[0-9a-f]{40}$", str(s.get("uses"))) for _, w in rp for _, s in steps(w) if "release-please" in str(s.get("uses", ""))))

rp_steps = [s for _, w in rp for _, s in steps(w) if "release-please-action" in str(s.get("uses", ""))]
report("release-please uses secrets.RELEASE_PLEASE_TOKEN (so CI runs on its PRs)",
       bool(rp_steps) and all("secrets.RELEASE_PLEASE_TOKEN" in str((s.get("with") or {}).get("token", "")) for s in rp_steps))

def writes(w):
    top = w.get("permissions", "missing")
    scopes = [top] + [j.get("permissions", top) for j in (w.get("jobs") or {}).values()]
    out = set()
    for p in scopes:
        if not isinstance(p, dict):
            return None
        out |= {k for k, v in p.items() if str(v) == "write"}
    return out
report("release workflow permissions: explicit, writes only contents / pull-requests / issues",
       bool(rp) and all(writes(w) is not None and writes(w) <= {"contents", "pull-requests", "issues"} for _, w in rp))

cfg, man = load_json("release-please-config.json"), load_json(".release-please-manifest.json")
pkg = (cfg.get("packages") or {}).get(".", {})
# 2026-12-23: Nuwan kept v1.0.0 (default initial-version), so version checks accept any semver; manifest must match a tag.
semver_tags = [t for t in (run("git", "tag", "--list", "v*") or "").split() if re.fullmatch(r"v\d+\.\d+\.\d+", t)]
report("config: bump-minor-pre-major on, manifest version matches a release tag",
       (cfg.get("bump-minor-pre-major") is True or pkg.get("bump-minor-pre-major") is True)
       and f"v{man.get('.', '')}" in semver_tags)

# --- PR title gate ---------------------------------------------------------
def pr_title_job(w):
    o = on(w)
    pr = (o.get("pull_request") or o.get("pull_request_target")) if isinstance(o, dict) else None
    types = set((pr or {}).get("types") or []) if isinstance(pr, dict) else set()
    return pr is not None and "edited" in types and \
        any("semantic-pull-request" in str(s.get("uses", "")) or "commitlint" in yaml.safe_dump(s) for _, s in steps(w))
title_wfs = [w for w in wfs.values() if pr_title_job(w)]
report("a workflow checks PR titles against Conventional Commits (incl. on `edited`)", bool(title_wfs))

repo = (run_json("gh", "repo", "view", "--json", "nameWithOwner", default={}) or {}).get("nameWithOwner", "")
info = run_json("gh", "api", f"repos/{repo}", default={}) or {}
report("repo merges: squash only, commit title = PR title",
       info.get("allow_squash_merge") is True and info.get("allow_merge_commit") is False
       and info.get("allow_rebase_merge") is False and info.get("squash_merge_commit_title") == "PR_TITLE")

prot = run_json("gh", "api", f"repos/{repo}/branches/main/protection/required_status_checks", default={}) or {}
required = {c.get("context") for c in prot.get("checks") or []} | set(prot.get("contexts") or [])
for rule in run_json("gh", "api", f"repos/{repo}/rules/branches/main", default=[]) or []:
    if rule.get("type") == "required_status_checks":
        required |= {c.get("context") for c in (rule.get("parameters") or {}).get("required_status_checks") or []}
title_names = {j.get("name") or k for w in title_wfs for k, j in (w.get("jobs") or {}).items()}
report("the PR-title check is required on main", bool(title_names & required))

secrets = run_json("gh", "secret", "list", "--json", "name", default=[]) or []
report("secret RELEASE_PLEASE_TOKEN exists", any(s["name"] == "RELEASE_PLEASE_TOKEN" for s in secrets))

# --- the release itself ----------------------------------------------------
prs = run_json("gh", "pr", "list", "--state", "merged", "--label", "autorelease: tagged",
               "--json", "number,headRefOid,author", "--limit", "5", default=[]) or []
ci_ran = False
for pr in prs:
    runs = run_json("gh", "api", f"repos/{repo}/commits/{pr['headRefOid']}/check-runs", default={}) or {}
    names = [c["name"] for c in runs.get("check_runs", []) if c.get("conclusion") == "success"]
    ci_ran = ci_ran or any(n not in title_names for n in names)
report("a release PR was merged and CI ran green on it", bool(prs) and ci_ran)

rels = {r["tagName"] for r in run_json("gh", "release", "list", "--json", "tagName", default=[]) or []}
report("a vX.Y.Z tag exists with a matching GitHub release", bool(set(semver_tags) & rels))

log = run("git", "show", "origin/main:CHANGELOG.md") or ""
report("CHANGELOG.md on main has a release section with a Features entry",
       bool(re.search(r"^## \[?\d+\.\d+\.\d+", log, re.M)) and "### Features" in log)

first = (run("git", "log", "origin/main", "--format=%H", "--diff-filter=A", "--", *[p for p, _ in rp]) or "").split()
subjects = (run("git", "log", f"{first[-1]}..origin/main", "--first-parent", "--format=%s") or "").splitlines() if first and rp else []
conv = re.compile(r"^(feat|fix|perf|refactor|docs|test|build|ci|chore|style|revert)(\([\w./-]+\))?!?: .+")
bad_subj = [s for s in subjects if not conv.match(s)]
report("every commit on main since release-please landed is conventional", bool(subjects) and not bad_subj)
for s in bad_subj[:5]:
    print("INFO         not conventional: " + s)

env_ex = open(".env.example").read() if glob.glob(".env.example") else ""
report(".env.example documents FEATURE_DISTRICT_STATS=false",
       bool(re.search(r"^FEATURE_DISTRICT_STATS=false\s*$", env_ex, re.M)))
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
