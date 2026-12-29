#!/usr/bin/env bash
# CI/CD journey — M8 grader, part 1 (blue-green). Run from anywhere:  bash .okf-eval/cicd/m8.sh
# Needs: docker + compose, curl, jq, openssl, a good app image (M8_IMAGE, default: production's image).
# Runs a throwaway environment "m8test" on 127.0.0.1:8090 and removes it after (KEEP=1 keeps it).
# Contract: deploy/blue-green.sh <image> with APP_ENV/APP_PORT/APP_KEY/DB_PASSWORD set.
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; }
TOTAL=12
echo "M8 — Blue-green (part 1)"

export APP_ENV=m8test APP_PORT=8090
export APP_KEY="base64:$(openssl rand -base64 32)" DB_PASSWORD="$(openssl rand -hex 12)"
SCRIPT=deploy/blue-green.sh
URL="http://127.0.0.1:$APP_PORT"
LOGDIR=$(mktemp -d)

cleanup() {
  [ "${KEEP:-0}" = 1 ] && { echo "KEEP=1: m8test left running, logs in $LOGDIR"; return; }
  for c in blue green; do
    COLOR=$c IMAGE=x docker compose -f deploy/app.compose.yml down -v --remove-orphans >/dev/null 2>&1
  done
  docker compose -f deploy/compose.yml down -v --remove-orphans >/dev/null 2>&1
}
trap cleanup EXIT

# --- images: two good tags of the same build, one broken release (/up fine, /api/v1/provinces 500)
GOOD="${M8_IMAGE:-}"
for name in sri-lanka-production-blue-app-1 sri-lanka-production-green-app-1 sri-lanka-production-app-1; do
  [ -n "$GOOD" ] && break
  GOOD=$(docker inspect --format '{{.Config.Image}}' "$name" 2>/dev/null)
done
if [ -z "$GOOD" ] || ! docker image inspect "$GOOD" >/dev/null 2>&1; then
  echo "No good image (set M8_IMAGE to a local image of the app)"; exit 1
fi
docker tag "$GOOD" sri-lanka:m8-good-1
docker tag "$GOOD" sri-lanka:m8-good-2
docker build -q -t sri-lanka:m8-broken - >/dev/null <<'EOF'
FROM sri-lanka:m8-good-1
RUN sed -i 's/ProvinceController::class/MissingProvinceController::class/' routes/api.php
EOF

# --- static checks
if [ -x "$SCRIPT" ] && bash -n "$SCRIPT"; then ok "$SCRIPT exists, is executable, parses"; else bad "$SCRIPT missing, not executable or has syntax errors"; fi

if docker compose -f deploy/compose.yml config -q && COLOR=blue IMAGE=x docker compose -f deploy/app.compose.yml config -q; then
  ok "compose files are valid"
else
  bad "compose files invalid"
fi

smoke_body=$(sed -n '/^smoke_test()/,/^}/p' "$SCRIPT")
if grep -q '/api/v1/' <<<"$smoke_body" && ! grep -q '# TODO' <<<"$smoke_body"; then
  ok "smoke_test calls a real API endpoint"
else
  bad "smoke_test must check a real /api/v1/ endpoint (not only /up)"
fi

active() { docker compose -f deploy/compose.yml exec -T nginx cat /etc/nginx/upstream/active.conf 2>/dev/null | tr -s ' \n' ' '; }

# Load: one request after another through nginx; every non-200 counts as a failed request.
load_start() { : >"$LOGDIR/$1.codes"; ( while :; do curl -s -o /dev/null -w '%{http_code}\n' --max-time 5 "$URL/up" >>"$LOGDIR/$1.codes"; done ) & LOAD_PID=$!; sleep 1; }
load_stop()  { sleep 2; kill "$LOAD_PID" 2>/dev/null; wait "$LOAD_PID" 2>/dev/null; }
failed()     { grep -cv '^200$' "$LOGDIR/$1.codes"; }
sent()       { wc -l <"$LOGDIR/$1.codes" | tr -d ' '; }

# --- deploy 1: empty environment → first colour
echo "  ...deploy 1 (first release)"
if "$SCRIPT" sri-lanka:m8-good-1 >"$LOGDIR/d1.log" 2>&1; then ok "deploy 1 (good image, empty env) exits 0"; else bad "deploy 1 failed (log: $LOGDIR/d1.log)"; fi
body=$(curl -s --max-time 5 "$URL/api/v1/provinces")
if [ "$(jq -r '.data | length' <<<"$body" 2>/dev/null)" -gt 0 ] 2>/dev/null; then ok "nginx :$APP_PORT serves seeded provinces from MySQL"; else bad "GET /api/v1/provinces through nginx has no data"; fi
first=$(active)

# --- deploy 2: good release under load → switch with zero failed requests
echo "  ...deploy 2 (good release, under load)"
load_start d2
"$SCRIPT" sri-lanka:m8-good-2 >"$LOGDIR/d2.log" 2>&1; rc=$?
load_stop
if [ $rc -eq 0 ]; then ok "deploy 2 (good image) exits 0"; else bad "deploy 2 failed (log: $LOGDIR/d2.log)"; fi
second=$(active)
if [ -n "$second" ] && [ "$second" != "$first" ]; then ok "traffic switched colour ($first→ $second)"; else bad "active colour did not change ($first→ $second)"; fi
if [ "$(sent d2)" -ge 20 ] && [ "$(failed d2)" -eq 0 ]; then ok "0 failed of $(sent d2) requests during the switch"; else bad "$(failed d2) failed of $(sent d2) requests during deploy 2"; fi

# --- deploy 3: broken release under load → rejected, old colour keeps serving
echo "  ...deploy 3 (broken release, under load)"
load_start d3
"$SCRIPT" sri-lanka:m8-broken >"$LOGDIR/d3.log" 2>&1; rc=$?
load_stop
if [ $rc -ne 0 ]; then ok "deploy 3 (broken image) exits non-zero"; else bad "deploy 3 accepted a broken release (log: $LOGDIR/d3.log)"; fi
if [ "$(active)" = "$second" ]; then ok "traffic stayed on the last good colour"; else bad "active colour changed to the broken release ($(active))"; fi
if [ "$(sent d3)" -ge 20 ] && [ "$(failed d3)" -eq 0 ]; then ok "0 failed of $(sent d3) requests during the broken deploy"; else bad "$(failed d3) failed of $(sent d3) requests during deploy 3"; fi
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$URL/api/v1/provinces")
if [ "$code" = 200 ]; then ok "provinces still 200 after the rejected release"; else bad "provinces returns $code after deploy 3"; fi

echo "Score: $pass/$TOTAL"
[ $pass -eq $TOTAL ]
