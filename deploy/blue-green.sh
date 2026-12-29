#!/usr/bin/env bash
# Blue-green deploy of one image to one environment.
#   APP_ENV=staging APP_PORT=8081 APP_KEY=... DB_PASSWORD=... deploy/blue-green.sh <image>
# Exit 0 = the new colour serves all traffic. Non-zero = release rejected, old colour still serves.
set -euo pipefail

IMAGE="${1:?usage: blue-green.sh <image>}"
: "${APP_ENV:?}" "${APP_PORT:?}" "${APP_KEY:?}" "${DB_PASSWORD:?}"
export APP_ENV APP_PORT APP_KEY DB_PASSWORD

DIR="$(cd "$(dirname "$0")" && pwd)"

edge() { docker compose -f "$DIR/compose.yml" "$@"; }
colour() { local c="$1"; shift; COLOR="$c" IMAGE="$IMAGE" docker compose -f "$DIR/app.compose.yml" "$@"; }
log() { echo "[blue-green] $*" >&2; }

# ---------------------------------------------------------------- given

# Colour nginx sends traffic to now, or "none" if that colour isn't running.
active_colour() {
    local c
    c=$(edge exec -T nginx cat /etc/nginx/upstream/active.conf | grep -oE 'app-(blue|green)' | head -n1 | cut -d- -f2) || true
    if [ -n "$c" ] && [ -n "$(COLOR="$c" IMAGE=unused docker compose -f "$DIR/app.compose.yml" ps -q app 2>/dev/null)" ]; then
        echo "$c"
    else
        echo none
    fi
}

idle_colour() { [ "$1" = blue ] && echo green || echo blue; }

# MySQL + nginx up (idempotent; --remove-orphans clears the old single-container M7 app).
start_edge() {
    # One-time move off the M7 single-container stack: it holds the port and the old network.
    docker rm -f "sri-lanka-${APP_ENV}-app-1" >/dev/null 2>&1 || true
    docker network rm "sri-lanka-${APP_ENV}_default" >/dev/null 2>&1 || true
    edge up -d --wait --remove-orphans
}

# Pull, migrate + seed geo data (idempotent upserts; the full DatabaseSeeder needs dev-only Faker), then start the colour and wait for its HEALTHCHECK.
start_colour() {
    local c="$1"
    colour "$c" pull --quiet app 2>/dev/null || log "pull failed, using local image"
    colour "$c" run --rm --no-deps app php artisan migrate --force
    colour "$c" run --rm --no-deps app php artisan db:seed --class=GeoDataSeeder --force
    colour "$c" up -d --wait --force-recreate
}

# Run an HTTP GET from inside nginx's container straight to one colour (bypasses the live upstream).
# Prints the body; fails on a 4xx/5xx or no answer.  e.g. get_from green /up
get_from() { edge exec -T nginx wget -q -T 5 -O - "http://app-$1$2"; }

# ---------------------------------------------------------------- your code

# Return 0 only if the colour really works for users (more than "the process is up").
smoke_test() {
    local c="$1"
    if ! get_from "$c" /api/v1/provinces | grep -q '"data"'; then
        return 1
    fi

    return 0
}

# Send all traffic to the colour without dropping a single request.
switch_traffic() {
    local c="$1"
    edge exec -T nginx sh -c "printf 'server app-%s:80 resolve;\n' '$c'  > /etc/nginx/upstream/active.conf; nginx -t && nginx -s reload" && return 0
    return 1
}

main() {
    start_edge
    local live new
    live=$(active_colour)
    new=$(idle_colour "$live")
    log "live: $live → deploying $IMAGE as $new"


    start_colour "$new"
    if  ! smoke_test "$new"; then 
        colour "$new" down
        return 1
    fi


    switch_traffic "$new"
    local ok=false
    for i in 1 2 3 4 5; do
        if edge exec -T nginx wget -q -T 5 -O - http://127.0.0.1/api/v1/provinces | grep -q '"data"'; then
            ok=true
            break
        fi
        sleep 1
    done

    if [ "$ok" = false ]; then
        log "post-switch check failed → back to $live"
        [ "$live" != none ] && switch_traffic "$live"
        return 1
    fi


    return 0
}

main "$@"
