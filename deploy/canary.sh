#!/usr/bin/env bash
# Canary deploy: the new colour gets a small share of real traffic first, then more, then all of it.
# If it fails too many requests at any step, traffic goes back to the old colour by itself.
#   APP_ENV=staging APP_PORT=8081 APP_KEY=... DB_PASSWORD=... deploy/canary.sh <image>
# Exit 0 = new colour serves 100%. Non-zero = rolled back, old colour serves 100%.
set -euo pipefail

# Reuse the blue-green functions: edge, colour, log, start_edge, start_colour, active_colour,
# idle_colour, smoke_test, switch_traffic, and main (the plain blue-green flow).
source "$(dirname "$0")/blue-green.sh"

STEPS=(10 50)       # canary share in % per step; after the last step: 100% via switch_traffic
WATCH=15            # seconds to watch each step
MIN_REQUESTS=30     # don't judge a step on fewer requests to the new colour than this
MAX_ERROR_PCT=1     # more than this % of 5xx from the new colour → roll back

# ---------------------------------------------------------------- given

# IP of a colour's container on the env network (nginx logs IPs, not names).
colour_ip() {
    docker inspect -f "{{(index .NetworkSettings.Networks \"sri-lanka-$APP_ENV\").IPAddress}}" \
        "sri-lanka-$APP_ENV-$1-app-1"
}

# Empty nginx's upstream log, so the next stats only cover this step.
reset_stats() { edge exec -T nginx sh -c ': > /var/log/nginx/upstream.log'; }

# Prints "<requests> <errors>": how many requests reached this colour since reset_stats,
# and how many of those it answered with a 5xx (even if nginx then retried them elsewhere).
stats_for() {
    local ip
    ip="$(colour_ip "$1"):80"
    edge exec -T nginx cat /var/log/nginx/upstream.log | awk -F'|' -v ip="$ip" '
        { n = split($1, a, ", "); split($2, s, ", ")
          for (i = 1; i <= n; i++) if (a[i] == ip) { req++; if (s[i] >= 500) err++ } }
        END { print req + 0, err + 0 }'
}

# ---------------------------------------------------------------- your code

# Send <pct>% of traffic to <new>, the rest to <live>. Same idea as switch_traffic,
# but two server lines with weights, e.g.  server app-blue:80 resolve weight=90;
set_weights() {
    local live="$1" new="$2" pct="$3"
    local rest=$((100 - pct))
    # Both lines in ONE write: a second `>` would overwrite the first.
    edge exec -T nginx sh -c "printf 'server app-%s:80 resolve weight=%s;\nserver app-%s:80 resolve weight=%s;\n' \
        '$live' '$rest' '$new' '$pct' > /etc/nginx/upstream/active.conf && nginx -t -q && nginx -s reload"
}

# Given "<requests> <errors>" for the new colour: 0 = good enough to go on, 1 = roll back.
# Use MIN_REQUESTS and MAX_ERROR_PCT. Bash only does whole numbers: compare errors*100 with ...
canary_ok() {
    local requests="$1" errors="$2"
    
    case "$requests" in ''|*[!0-9]*) return 1 ;; esac
    case "$errors"    in ''|*[!0-9]*) return 1 ;; esac
    [ "$requests" -ge "$MIN_REQUESTS" ] || return 1

    if [ "$(( errors * 100 ))" -le "$(( requests * MAX_ERROR_PCT ))" ]; then
        return 0
    fi
    return 1
}

canary_main() {
    start_edge
    local live new
    live=$(active_colour)
    if [ "$live" = none ]; then
        log "first release: nothing to compare against, plain blue-green"
        main
        return
    fi
    new=$(idle_colour "$live")
    log "live: $live → canary $IMAGE as $new"

    # TODO: the canary flow.
    #  1. start the new colour; smoke test it (fail → stop it, return 1)
    #  2. for each pct in "${STEPS[@]}": set_weights, reset_stats, sleep "$WATCH",
    #     read stats_for "$new", and if not canary_ok → roll back (how? and what about the new colour?)
    #  3. all steps passed → 100% to the new colour
    start_colour "$new"
    if ! smoke_test "$new"; then
        log "smoke test failed, $new stopped"
        colour "$new" down
        return 1
    fi

    local pct req err
    for pct in "${STEPS[@]}"; do
        set_weights "$live" "$new" "$pct"
        reset_stats
        sleep "$WATCH"
        read -r req err < <(stats_for "$new")
        log "$pct% on $new: $req requests, $err errors"
        if ! canary_ok "$req" "$err"; then
            log "canary failed → rolling back to $live"
            switch_traffic "$live"
            sleep 2                 # let in-flight requests on $new finish (graceful reload)
            colour "$new" down
            return 1
        fi
    done

    switch_traffic "$new"
    log "canary passed: 100% on $new"
}

canary_main "$@"
