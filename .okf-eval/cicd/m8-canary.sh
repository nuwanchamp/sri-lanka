#!/usr/bin/env bash
# CI/CD journey — M8 grader, part 2 (canary + automatic rollback). Run:  bash .okf-eval/cicd/m8-canary.sh
# Needs: docker + compose, curl, openssl, a good app image (M8_IMAGE, default: production's image).
# Throwaway environment "m8canary" on 127.0.0.1:8091, removed after (KEEP=1 keeps it).
# Contract: deploy/canary.sh <image> with APP_ENV/APP_PORT/APP_KEY/DB_PASSWORD set.
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; }
TOTAL=12
echo "M8 — Canary + automatic rollback (part 2)"

export APP_ENV=m8canary APP_PORT=8091
export APP_KEY="base64:$(openssl rand -base64 32)" DB_PASSWORD="$(openssl rand -hex 12)"
SCRIPT=deploy/canary.sh
URL="http://127.0.0.1:$APP_PORT"
LOGDIR=$(mktemp -d)

cleanup() {
  [ "${KEEP:-0}" = 1 ] && { echo "KEEP=1: $APP_ENV left running, logs in $LOGDIR"; return; }
  for c in blue green; do
    COLOR=$c IMAGE=x docker compose -f deploy/app.compose.yml down -v --remove-orphans >/dev/null 2>&1
  done
  docker compose -f deploy/compose.yml down -v --remove-orphans >/dev/null 2>&1
}
trap cleanup EXIT

# --- images: two good tags; a flaky release: 1 in 5 requests to "/" answers 500, /api and /up are fine
GOOD="${M8_IMAGE:-}"
for name in sri-lanka-production-blue-app-1 sri-lanka-production-green-app-1; do
  [ -n "$GOOD" ] && break
  GOOD=$(docker inspect --format '{{.Config.Image}}' "$name" 2>/dev/null)
done
if [ -z "$GOOD" ] || ! docker image inspect "$GOOD" >/dev/null 2>&1; then
  echo "No good image (set M8_IMAGE to a local image of the app)"; exit 1
fi
docker tag "$GOOD" sri-lanka:m8-good-1
docker tag "$GOOD" sri-lanka:m8-good-2
docker build -q -t sri-lanka:m8-flaky - >/dev/null <<'EOF'
FROM sri-lanka:m8-good-1
RUN sed -i "1a if ((\$_SERVER['REQUEST_URI'] ?? '') === '/' && random_int(1, 5) === 1) { http_response_code(500); exit; }" public/index.php
EOF

# --- static checks
if [ -x "$SCRIPT" ] && bash -n "$SCRIPT"; then ok "$SCRIPT exists, is executable, parses"; else bad "$SCRIPT missing, not executable or has syntax errors"; fi
if bash -c 'set -e; f=$(sed -n "/^canary_ok()/,/^}/p" deploy/canary.sh); eval "$f"; MIN_REQUESTS=30 MAX_ERROR_PCT=1;
            canary_ok 100 0 && canary_ok 100 1 && ! canary_ok 100 2 && ! canary_ok 10 0 && ! canary_ok 50 5' 2>/dev/null; then
  ok "canary_ok: 0/100 and 1/100 pass; 2/100, 5/50 and too few requests (10) roll back"
else
  bad "canary_ok decides wrong (expected: 100 0 ok, 100 1 ok, 100 2 fail, 50 5 fail, 10 0 fail)"
fi

active() { docker compose -f deploy/compose.yml exec -T nginx cat /etc/nginx/upstream/active.conf 2>/dev/null | tr -s ' \n' ' '; }

# Load on "/" (not rate-limited) + a watcher that records every active.conf it sees.
load_start() {
  : >"$LOGDIR/$1.codes"; : >"$LOGDIR/$1.confs"
  ( while :; do curl -s -o /dev/null -w '%{http_code}\n' --max-time 5 "$URL/" >>"$LOGDIR/$1.codes"; done ) & LOAD_PID=$!
  ( while :; do active >>"$LOGDIR/$1.confs"; echo >>"$LOGDIR/$1.confs"; sleep 0.5; done ) & WATCH_PID=$!
  sleep 1
}
load_stop() { sleep 2; kill "$LOAD_PID" "$WATCH_PID" 2>/dev/null; wait "$LOAD_PID" "$WATCH_PID" 2>/dev/null; }
failed()    { grep -cv '^200$' "$LOGDIR/$1.codes"; }
sent()      { wc -l <"$LOGDIR/$1.codes" | tr -d ' '; }
weighted()  { grep -q 'weight=' "$LOGDIR/$1.confs"; }

echo "  ...deploy 1 (first release)"
if "$SCRIPT" sri-lanka:m8-good-1 >"$LOGDIR/d1.log" 2>&1; then ok "deploy 1 (empty env) exits 0"; else bad "deploy 1 failed (log: $LOGDIR/d1.log)"; fi
first=$(active)

echo "  ...deploy 2 (good release, under load, ~$((2 * 15))s of canary)"
load_start d2
"$SCRIPT" sri-lanka:m8-good-2 >"$LOGDIR/d2.log" 2>&1; rc=$?
load_stop
if [ $rc -eq 0 ]; then ok "deploy 2 (good image) exits 0"; else bad "deploy 2 failed (log: $LOGDIR/d2.log)"; fi
if weighted d2; then ok "traffic was split with weights during deploy 2"; else bad "no weighted split seen during deploy 2 (active.conf never had weight=)"; fi
second=$(active)
if [ -n "$second" ] && [ "$second" != "$first" ] && ! grep -q weight= <<<"$second"; then ok "new colour ends with 100% ($second)"; else bad "after deploy 2 active.conf is '$second' (expected 100% on the other colour)"; fi
if [ $rc -eq 0 ] && [ "$(sent d2)" -ge 50 ] && [ "$(failed d2)" -eq 0 ]; then ok "0 failed of $(sent d2) requests during the good canary"; else bad "$(failed d2) failed of $(sent d2) requests during deploy 2"; fi

flaky_colour=$(grep -oE 'app-(blue|green)' <<<"$first" | cut -d- -f2)   # the idle colour now = where deploy 3 goes
echo "  ...deploy 3 (flaky release: 20% errors on /, under load)"
load_start d3
"$SCRIPT" sri-lanka:m8-flaky >"$LOGDIR/d3.log" 2>&1; rc=$?
load_stop
if [ $rc -ne 0 ]; then ok "deploy 3 (flaky image) exits non-zero"; else bad "deploy 3 accepted a release that fails 20% of requests (log: $LOGDIR/d3.log)"; fi
if weighted d3; then ok "the flaky release got a canary share first (caught by the canary, not the smoke test)"; else bad "no weighted split during deploy 3"; fi
if weighted d3 && [ "$(active)" = "$second" ]; then ok "rolled back by itself: 100% on the last good colour"; else bad "active.conf after deploy 3: '$(active)' (expected '$second')"; fi
if weighted d3 && [ "$(sent d3)" -ge 50 ] && [ "$(failed d3)" -eq 0 ]; then ok "0 failed of $(sent d3) requests during the bad canary + rollback"; else bad "$(failed d3) failed of $(sent d3) requests during deploy 3"; fi
if [ -z "$(COLOR=$flaky_colour IMAGE=x docker compose -f deploy/app.compose.yml ps -q app 2>/dev/null)" ]; then ok "flaky colour ($flaky_colour) stopped after the rollback"; else bad "flaky colour ($flaky_colour) still running after the rollback"; fi

echo "Score: $pass/$TOTAL"
[ $pass -eq $TOTAL ]
