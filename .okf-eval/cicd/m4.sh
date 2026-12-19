#!/usr/bin/env bash
# CI/CD journey — M4 grader, part 1 (Container image, local). Run from the project root:  bash .okf-eval/cicd/m4.sh
# Please don't open this before you submit.
set -u
cd "$(dirname "$0")/../.." || exit 1

pass=0; fail=0
ok()  { echo "  PASS  $1"; pass=$((pass+1)); }
bad() { echo "  FAIL  $1"; fail=$((fail+1)); }
check() { if [ "$2" = 0 ]; then ok "$1"; else bad "$1"; fi; }

TOTAL=12
IMG=okf-m4-grader:local
NAME=okf-m4-grader-$$
TMP=$(mktemp -d)
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1; rm -rf "$TMP"; }
trap cleanup EXIT
finish() { echo; echo "Result: $pass passed, $((TOTAL-pass)) failed or not reached (of $TOTAL)"; [ "$pass" -eq "$TOTAL" ]; exit $?; }

echo "M4 — Container image (local)"

if [ ! -f Dockerfile ]; then bad "Dockerfile exists"; finish; fi

python3 - <<'PY'
import re, sys
text = re.sub(r"\\\s*\n", " ", open("Dockerfile").read())
froms = re.findall(r"^\s*FROM\s+(?:--\S+\s+)?(\S+)(?:\s+AS\s+(\S+))?", text, re.M | re.I)
names = {n.lower() for _, n in froms if n}
bases = [i for i, _ in froms if i.lower() not in names]
pinned = all("@" in b or (":" in b.rsplit("/", 1)[-1] and not b.endswith(":latest")) for b in bases)
sys.exit(0 if len(froms) >= 2 and pinned else 1)
PY
check "multi-stage, and no base image is untagged or :latest" $?

# Build from a copy that has a planted .env, so a leak is always detectable
mkdir "$TMP/ctx"
tar --exclude=./vendor --exclude=./node_modules --exclude=./.git -cf - . | tar -xf - -C "$TMP/ctx"
mkdir -p "$TMP/ctx/.git" "$TMP/ctx/vendor"
echo "canary" > "$TMP/ctx/.git/okf-canary"
echo "canary" > "$TMP/ctx/vendor/okf-canary"
echo "APP_KEY=okf-canary" > "$TMP/ctx/.env"

if docker build --progress=plain -t "$IMG" "$TMP/ctx" >"$TMP/build1.log" 2>&1; then
  ok "docker build succeeds"
else
  bad "docker build succeeds"; tail -n 15 "$TMP/build1.log" | sed 's/^/        /'; finish
fi

# Change application code only, then rebuild
echo "// okf cache probe" >> "$TMP/ctx/routes/api.php"
docker build --progress=plain -t "$IMG-rebuild" "$TMP/ctx" >"$TMP/build2.log" 2>&1
python3 - "$TMP/build2.log" <<'PY'
import re, sys
log = open(sys.argv[1]).read()
ids = re.findall(r"^#(\d+) \[[^\]]*\] RUN .*composer (?:install|i)\b", log, re.M)
sys.exit(0 if ids and all(re.search(rf"^#{i} CACHED", log, re.M) for i in ids) else 1)
PY
check "a code change does not rerun composer install" $?
docker image rm "$IMG-rebuild" >/dev/null 2>&1

# Look in every layer, so files removed later still count
docker save "$IMG" -o "$TMP/image.tar"
python3 -I - "$TMP/image.tar" <<'PY'
import json, re, sys, tarfile
leak = re.compile(r"^app/(\.env|\.git/.*|tests/.*|vendor/okf-canary|bootstrap/cache/config\.php)$")
found = set()
with tarfile.open(sys.argv[1]) as image:
    manifest = json.load(image.extractfile("manifest.json"))
    for layer in manifest[0]["Layers"]:
        with tarfile.open(fileobj=image.extractfile(layer)) as t:
            for m in t:
                name = m.name.removeprefix("./")
                if m.isfile() and leak.match(name):
                    found.add(name)
for f in sorted(found)[:5]:
    print("        in a layer: " + f)
sys.exit(1 if found else 0)
PY
check "no .env, .git, tests, host vendor/ or cached config in any layer" $?

in_image() { docker run --rm --entrypoint sh "$IMG" -c "$1" >/dev/null 2>&1; }
in_image '! command -v composer'
check "Composer is not in the final image" $?
in_image 'test -f /app/vendor/autoload.php && test ! -d /app/vendor/phpunit && test ! -d /app/vendor/larastan'
check "vendor/ has production packages only" $?
in_image 'php -m | grep -qix pdo_mysql'
check "PHP can talk to MySQL" $?
in_image 'php -i | grep -q "^display_errors => Off"'
check "PHP uses production settings (errors are not shown to clients)" $?

docker image inspect "$IMG" --format '{{range .Config.Env}}{{println .}}{{end}}' | grep -qE '^(APP_KEY|DB_PASSWORD)=.+'
[ $? -ne 0 ]; check "no secrets in the image's ENV" $?

docker image inspect "$IMG" --format '{{json .Config.Healthcheck}}' | grep -q '/up'
check "the image has a HEALTHCHECK on /up" $?

# Runtime
KEY="base64:$(head -c 32 /dev/urandom | base64)"
docker run -d --name "$NAME" -p 127.0.0.1::80 -e APP_KEY="$KEY" -e APP_NAME=okf-runtime-name "$IMG" >/dev/null 2>&1
PORT=$(docker port "$NAME" 80/tcp 2>/dev/null | head -n1 | sed 's/.*://')
code=000
for _ in $(seq 1 30); do
  code=$(curl -s -o "$TMP/up.html" -w '%{http_code}' "http://127.0.0.1:${PORT:-1}/up")
  [ "$code" = 200 ] && break
  sleep 1
done
[ "$code" = 200 ] && ! grep -qi "fatal error" "$TMP/up.html"; s=$?
check "http://…:80/up answers 200 without a PHP error in the body" $s
[ $s -ne 0 ] && docker logs "$NAME" 2>&1 | tail -n 10 | sed 's/^/        /'

docker exec "$NAME" sh -c 'grep -q okf-runtime-name /app/bootstrap/cache/config.php' >/dev/null 2>&1
check "config is cached at start, with the runtime values" $?

finish
