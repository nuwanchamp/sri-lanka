#!/usr/bin/env bash
# CI/CD journey — M4 grader, part 2 (Container image in CI). Run from the project root:  bash .okf-eval/cicd/m4-ci.sh
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0; fail=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; fail=$((fail+1)); }

WF="${M4_WF:-.github/workflows/ci.yml}"
TOTAL=12
echo "M4 — Container image (CI)"

if out=$(docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -no-color "$WF" 2>&1); then
  ok "actionlint: no errors"
else
  bad "actionlint reports errors"; echo "$out" | sed 's/^/        /'
fi

results=$(M4_BRANCH="${M4_BRANCH:-cicd/m4}" python3 - "$WF" <<'PY'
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

wf = yaml.safe_load(open(sys.argv[1])) or {}
jobs = wf.get("jobs") or {}

def is_build(s):
    return "docker/build-push-action" in str(s.get("uses", "")) or bool(re.search(r"docker (buildx )?build\b", str(s.get("run", ""))))
def is_scan(s):
    run = str(s.get("run", ""))
    return "trivy-action" in str(s.get("uses", "")) or bool(re.search(r"trivy\S*\s+(.*\s)?image\b", run, re.S))
def is_push(s):
    w = s.get("with") or {}
    return bool(re.search(r"docker (image )?push\b", str(s.get("run", "")))) or \
        (is_build(s) and str(w.get("push", "false")).lower() not in ("false", ""))

jid, job = next(((k, j) for k, j in jobs.items() if any(is_build(s) for s in j.get("steps") or [])), (None, {}))
steps = job.get("steps") or []
builds = [i for i, s in enumerate(steps) if is_build(s)]
scans = [i for i, s in enumerate(steps) if is_scan(s)]
pushes = [i for i, s in enumerate(steps) if is_push(s)]
text = yaml.safe_dump(job, width=10000)

needs = job.get("needs") or []
needs = [needs] if isinstance(needs, str) else needs
report("a job builds the image, only after the tests pass", bool(builds) and "tests" in needs)

report("layer cache covers every stage",
       bool(re.search(r"cache-from.*type=gha", text, re.S)) and bool(re.search(r"cache-to.*type=gha[^\n]*mode=max", text, re.S)))

def scan_blocks(s):
    w = {str(k): str(v) for k, v in (s.get("with") or {}).items()}
    run = str(s.get("run", ""))
    if "trivy-action" in str(s.get("uses", "")):
        sev, code, unfixed = w.get("severity", ""), w.get("exit-code", "0"), w.get("ignore-unfixed", "false") == "true"
    else:
        m = re.search(r"--severity[= ](\S+)", run); sev = m[1] if m else ""
        m = re.search(r"--exit-code[= ](\d+)", run); code = m[1] if m else "0"
        unfixed = "--ignore-unfixed" in run
    soft = bool(s.get("continue-on-error")) or bool(job.get("continue-on-error")) or "|| true" in run
    return {"HIGH", "CRITICAL"} <= set(sev.strip("\"'").split(",")) and code not in ("0", "") and not unfixed and not soft
report("the scan fails the job on every HIGH or CRITICAL CVE", bool(scans) and all(scan_blocks(steps[i]) for i in scans))

def scan_pinned(s):
    ref = str(s.get("uses", "")) if "trivy-action" in str(s.get("uses", "")) else " ".join(re.findall(r"\S*trivy[:@]\S+", str(s.get("run", ""))))
    return bool(re.search(r"[:@]v?\d+\.\d+\.\d+|@sha256:|@[0-9a-f]{40}", ref))
report("the scanner runs at a fixed version", bool(scans) and all(scan_pinned(steps[i]) for i in scans))

report("order is build, scan, push", bool(builds and scans and pushes) and max(builds) < min(scans) and max(scans) < min(pushes))
report("the image is built exactly once", len(builds) == 1 and len([1 for j in jobs.values() for s in j.get("steps") or [] if is_build(s)]) == 1)
report("the image is tagged with the commit SHA on ghcr.io",
       "ghcr.io/" in yaml.safe_dump(wf, width=10000) and "github.sha" in text)

def main_only(i):
    cond = str(steps[i].get("if", "")) + " " + str(job.get("if", "") if not scans else "")
    return "refs/heads/main" in cond or "github.ref_name == 'main'" in cond or "github.event_name == 'push'" in cond or "github.event_name != 'pull_request'" in cond
perms = job.get("permissions") or {}
report("only main pushes, and only this job may write packages",
       bool(pushes) and all(main_only(i) for i in pushes)
       and isinstance(perms, dict) and perms.get("packages") == "write" and perms.get("contents") == "read"
       and (wf.get("permissions") or {}) != "write-all")

# GitHub state
repo = (gh_json("repo", "view", "--json", "nameWithOwner", default={}) or {}).get("nameWithOwner", "")
def image_jobs(branch, limit):
    runs = gh_json("run", "list", "--branch", branch, "--limit", str(limit), "--json", "databaseId", default=[]) or []
    for r in runs:
        data = gh_json("api", f"repos/{repo}/actions/runs/{r['databaseId']}/jobs", default={}) or {}
        for j in data.get("jobs", []):
            if jid and j["name"] == (job.get("name") or jid):
                yield j

scan_names = [str(steps[i].get("name") or "").lower() for i in scans if steps[i].get("name")]
def is_scan_step(name):
    return "trivy" in name.lower() or name.lower() in scan_names
branch_jobs = list(image_jobs(os.environ["M4_BRANCH"], 20)) if jid else []
report("a run was stopped by the scan",
       any(s["conclusion"] == "failure" and is_scan_step(s["name"]) for j in branch_jobs for s in j.get("steps") or []))

cached = False
for j in [j for j in branch_jobs if j["conclusion"] in ("success", "failure")][:3]:
    log = gh("api", f"repos/{repo}/actions/jobs/{j['id']}/logs") or ""
    ids = re.findall(r"#(\d+) \[[^\]]*\] RUN [^\n]*composer install", log)
    # a hit shows as "#N CACHED" (local) or as layers extracted from the remote cache, with no install output
    cached = cached or (bool(ids) and any(re.search(rf"#{i} CACHED", log) or not re.search(rf"#{i} [\d.]+ Installing dependencies", log)
                                          for i in ids))
report("a CI run reused composer install from the layer cache", cached)

main_job = next(iter(image_jobs("main", 1)), None) if jid else None
push_names = [str(steps[i].get("name") or "").lower() for i in pushes if steps[i].get("name")]
report("the latest run on main pushed the image",
       bool(main_job) and main_job["conclusion"] == "success"
       and any(s["conclusion"] == "success" and ("docker push" in s["name"].lower() or s["name"].lower() in push_names)
               for s in main_job.get("steps") or []))
PY
)
while read -r status name; do
  [ -z "$status" ] && continue
  if [ "$status" = PASS ]; then ok "$name"; else bad "$name"; fi
done <<< "$results"

echo; echo "Result: $pass passed, $((TOTAL-pass)) failed (of $TOTAL)"
[ "$pass" -eq "$TOTAL" ]
