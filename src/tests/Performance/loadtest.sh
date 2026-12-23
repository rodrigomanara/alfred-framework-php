#!/usr/bin/env bash
# Local load test + bottleneck finder for the docker-compose stack.
#
#   usage: tests/Performance/loadtest.sh [options]        (run from src/, or via `composer loadtest`)
#
#   -t SECONDS    duration of each load step                      (default 8)
#   -c "LIST"     concurrency levels to sweep                     (default "1 10 50 100 250 500")
#   -w "LIST"     PHP-FPM worker counts to compare (pm.max_children, pm=static)
#                 (default: the image's own pool setting only)
#   -p "LIST"     paths to hit                                    (default "/")
#   -g            keep the brute-force guard ON over HTTP. Off by default: every request
#                 comes from one IP, so the guard would lock it out and you'd measure 429s.
#   -P            skip the in-process PHP profile
#   -H            skip the HTTP load test
#   -h            help
#
# What it does:
#   1. Runs tests/Performance/profile.php in the PHP container: per-layer cost of one request.
#   2. For each worker count: starts the stack with a temporary FPM override, then sweeps
#      concurrency with ApacheBench (httpd:alpine container on the compose network, so the
#      Docker Desktop port forward isn't measured) while sampling CPU of nginx/php/ab.
#   3. Reads FPM worker memory and "max_children reached" warnings, then prints a diagnosis.
#   4. Restores the stack to its original config (or stops it if it wasn't running).
#
# Only run against your own machine. Nothing in the repo is modified.
set -uo pipefail

DURATION=8
CONCURRENCY="1 10 50 100 250 500"
WORKERS=""
PATHS="/"
GUARD=false
DO_PROFILE=true
DO_HTTP=true

usage() { sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }
while getopts "t:c:w:p:gPHh" opt; do
  case $opt in
    t) DURATION=$OPTARG ;;
    c) CONCURRENCY=$OPTARG ;;
    w) WORKERS=$OPTARG ;;
    p) PATHS=$OPTARG ;;
    g) GUARD=true ;;
    P) DO_PROFILE=false ;;
    H) DO_HTTP=false ;;
    h) usage 0 ;;
    *) usage 1 ;;
  esac
done

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../../.." && pwd)"   # repo root, where docker-compose.yml lives
cd "$ROOT" || exit 1
[ -f docker-compose.yml ] || { echo "docker-compose.yml not found in $ROOT" >&2; exit 1; }
command -v docker >/dev/null || { echo "docker is required" >&2; exit 1; }

bold()   { printf '\n\033[1m%s\033[0m\n' "$*"; }
warn()   { printf '\033[33m  ! %s\033[0m\n' "$*"; }
ok()     { printf '\033[32m  ✓ %s\033[0m\n' "$*"; }

TMP="$(mktemp -d "${TMPDIR:-/tmp}/albert-loadtest.XXXXXX")"
RESULTS="$TMP/results.tsv"   # workers path conc rps p50 p99 non2xx failed phpcpu nginxcpu abcpu maxchildren_warnings
: > "$RESULTS"

WAS_RUNNING=false
[ -n "$(docker compose ps -q --status running nginx 2>/dev/null)" ] && WAS_RUNNING=true

SAMPLER_PID=""
cleanup() {
  [ -n "$SAMPLER_PID" ] && kill "$SAMPLER_PID" 2>/dev/null
  if $DO_HTTP; then
    bold "== Restoring the stack"
    if $WAS_RUNNING; then
      docker compose up -d --force-recreate >/dev/null 2>&1 && ok "stack restored to its original config"
    else
      docker compose down >/dev/null 2>&1 && ok "stack stopped (it wasn't running before)"
    fi
  fi
  rm -rf "$TMP"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# ---------------------------------------------------------------------------------------------
if $DO_PROFILE; then
  bold "== 1. In-process profile (per-layer cost, no nginx/FPM/network)"
  docker compose run --rm --no-deps -T php_backend \
    php -d opcache.enable_cli=1 tests/Performance/profile.php 1000 || warn "profile failed"
fi

$DO_HTTP || exit 0

# ---------------------------------------------------------------------------------------------
OVERRIDE="$TMP/override.yml"
FPM_CONF="$TMP/zz-loadtest.conf"
cat > "$OVERRIDE" <<EOF
services:
  php_backend:
    volumes:
      - $FPM_CONF:/usr/local/etc/php-fpm.d/zz-loadtest.conf:ro
EOF

start_stack() { # $1 = worker count or "" for the image default
  {
    echo '[www]'
    $GUARD || echo 'env[BRUTALFORCE_ENABLED] = "false"'   # quoted: bare false parses as empty
    if [ -n "$1" ]; then
      echo 'pm = static'
      echo "pm.max_children = $1"
    fi
  } > "$FPM_CONF"
  # Recreate both: nginx resolves php_backend's IP once at startup.
  docker compose -f docker-compose.yml -f "$OVERRIDE" up -d --build --force-recreate >/dev/null 2>&1 \
    || { echo "failed to start the stack" >&2; exit 1; }
  local i code
  for i in $(seq 1 30); do
    code=$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8080/ 2>/dev/null)
    [ "$code" = "200" ] && return 0
    sleep 1
  done
  echo "stack did not answer 200 on http://localhost:8080/ (last: $code)" >&2
  docker compose logs --tail 20 php_backend nginx >&2
  exit 1
}

NETWORK=""
fpm_setting() { docker compose exec -T php_backend php-fpm -tt 2>&1 | grep -E "[[:space:]]$1 = " | tail -1 | sed 's/.*= //'; }

# Samples CPU% of every container once per `docker stats` round (~1-2 s).
start_sampler() {
  : > "$TMP/stats"
  ( while :; do docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' >> "$TMP/stats" 2>/dev/null; done ) &
  SAMPLER_PID=$!
}
stop_sampler() { kill "$SAMPLER_PID" 2>/dev/null; wait "$SAMPLER_PID" 2>/dev/null; SAMPLER_PID=""; }
max_cpu() { awk -v pat="$1" '$1 ~ pat { gsub("%","",$2); if ($2+0 > m) m = $2+0 } END { printf "%.0f", m }' "$TMP/stats"; }

run_step() { # workers path conc
  local w=$1 path=$2 c=$3 since out
  since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
  start_sampler
  out=$(docker run --rm --name "albert-ab-$$" --ulimit nofile=65536:65536 --network "$NETWORK" httpd:alpine \
        ab -q -l -k -t "$DURATION" -n 2000000 -c "$c" -s 30 "http://nginx$path" 2>&1)
  stop_sampler

  local rps p50 p99 non2xx failed warns
  rps=$(echo "$out"    | awk '/Requests per second/ {print $4}')
  p50=$(echo "$out"    | awk '$1=="50%" {print $2}')
  p99=$(echo "$out"    | awk '$1=="99%" {print $2}')
  non2xx=$(echo "$out" | awk '/Non-2xx responses/ {print $3}')
  failed=$(echo "$out" | awk '/Failed requests/ {print $3}')
  warns=$(docker compose logs --since "$since" php_backend 2>/dev/null | grep -c "max_children" || true)
  [ -z "$rps" ] && { warn "ab failed at c=$c: $(echo "$out" | tail -1)"; rps=0; }

  printf "%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n" \
    "$w" "$path" "$c" "${rps:-0}" "${p50:--}" "${p99:--}" "${non2xx:-0}" "${failed:-0}" \
    "$(max_cpu php_backend)" "$(max_cpu nginx)" "$(max_cpu albert-ab)" "$warns" >> "$RESULTS"
  printf "  %8s %-18s %6s %10.0f %8s %8s %8s %8s %7s%% %7s%% %7s%% %6s\n" \
    "${w}" "$path" "$c" "${rps:-0}" "${p50:--}" "${p99:--}" "${non2xx:-0}" "${failed:-0}" \
    "$(max_cpu php_backend)" "$(max_cpu nginx)" "$(max_cpu albert-ab)" "$warns"
}

bold "== 2. HTTP load test (${DURATION}s per step, guard $($GUARD && echo ON || echo off))"
docker pull -q httpd:alpine >/dev/null 2>&1 || true

[ -z "$WORKERS" ] && WORKERS="default"
CORES=""
for w in $WORKERS; do
  [ "$w" = "default" ] && start_stack "" || start_stack "$w"
  NETWORK=$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}}{{end}}' "$(docker compose ps -q nginx)")
  CORES=$(docker compose exec -T php_backend nproc)
  label="$w"
  if [ "$w" = "default" ]; then label="$(fpm_setting pm.max_children)"; fi
  echo
  echo "  pool: pm=$(fpm_setting 'pm') max_children=$label | container CPUs: $CORES"
  printf "  %8s %-18s %6s %10s %8s %8s %8s %8s %8s %8s %8s %6s\n" \
    workers path conc req/s p50ms p99ms non2xx failed php-cpu nginx-cpu ab-cpu warns
  # warm-up so opcache/Twig cache are hot before measuring
  docker run --rm --network "$NETWORK" httpd:alpine ab -q -n 500 -c 10 http://nginx/ >/dev/null 2>&1
  for path in $PATHS; do
    for c in $CONCURRENCY; do
      run_step "$label" "$path" "$c"
    done
  done

  # Worker memory (from /proc, the image has no ps).
  docker compose exec -T php_backend sh -c '
    for p in /proc/[0-9]*; do
      grep -q "php-fpm: pool" "$p/cmdline" 2>/dev/null && awk "/VmRSS/ {print \$2}" "$p/status"
    done' 2>/dev/null | awk '{s+=$1; n++; if ($1>m) m=$1} END { if (n) printf "%d %.1f %.1f\n", n, s/n/1024, m/1024 }' \
    > "$TMP/rss-$label"
  read -r n avg max < "$TMP/rss-$label" 2>/dev/null && echo "  FPM workers: $n, RSS avg ${avg} MB, max ${max} MB"
done

# ---------------------------------------------------------------------------------------------
bold "== 3. Diagnosis"
CPU_CAP=$(( ${CORES:-1} * 100 ))
HOST_MEM_MB=$(docker info --format '{{.MemTotal}}' 2>/dev/null | awk '{printf "%d", $1/1048576}')

awk -F'\t' -v cap="$CPU_CAP" -v cores="${CORES:-1}" -v mem="${HOST_MEM_MB:-0}" -v tmp="$TMP" -v guard="$GUARD" '
  { key = $1 SUBSEP $2
    if (!(key in best) || $4+0 > best[key]) { best[key] = $4+0; bestc[key] = $3 }
    rows[NR] = $0; n = NR
    if ($12+0 > 0) warns[$1] += $12
    if ($9+0  > php[$1])   php[$1]   = $9+0
    if ($10+0 > ngx[$1])   ngx[$1]   = $10+0
    if ($11+0 > ab[$1])    ab[$1]    = $11+0
    if ($8+0 > 0) failed[$1] += $8
    if ($7+0 > 0 && $2 !~ /does-not-exist|404/) non2xx[$1] += $7
    workers[$1] = 1
  }
  END {
    for (k in best) {
      split(k, kk, SUBSEP); w = kk[1]; p = kk[2]
      # saturation point: lowest concurrency reaching 90% of the peak
      sat = ""
      for (i = 1; i <= n; i++) { split(rows[i], f, "\t")
        if (f[1] == w && f[2] == p && f[4]+0 >= 0.9 * best[k] && (sat == "" || f[3]+0 < sat+0)) sat = f[3] }
      printf "  workers=%s %s: peak %.0f req/s, saturates at ~%s concurrent; beyond that latency only grows (queueing)\n", w, p, best[k], sat
      peak[w] += best[k]
    }
    print ""
    for (w in workers) {
      found = 0
      if (failed[w] > 0) { printf "  [workers=%s] %d failed requests: check `docker compose logs nginx php_backend` for 502/504 or socket errors.\n", w, failed[w]; found = 1 }
      if (non2xx[w] > 0) { printf "  [workers=%s] %d non-2xx responses%s.\n", w, non2xx[w], (guard == "true" ? " (guard is ON: 429 lockouts of the single load IP)" : ""); found = 1 }
      if (ab[w] >= 0.8 * 100) { printf "  [workers=%s] the load generator hit %d%% CPU: ab may be the limit, so real capacity can be higher.\n", w, ab[w]; found = 1 }
      # A worker is single-threaded: the pool can use at most min(workers, cores) CPUs.
      wcap = (w + 0 > 0 && w + 0 < cores) ? w * 100 : cap
      if (php[w] >= 0.75 * cap) {
        printf "  [workers=%s] PHP IS CPU-BOUND (%d%% of %d%%): more workers will not help. Cut per-request cost (see the profile: largest row first) or add CPUs/servers.\n", w, php[w], cap; found = 1
      } else if (php[w] >= 0.6 * cap) {
        printf "  [workers=%s] PHP IS NEAR THE CPU LIMIT (%d%% of %d%%)%s: more workers will add little. Cut per-request cost (see the profile) or add CPUs/servers.\n", w, php[w], cap, (warns[w] > 0 ? " and the pool is full" : ""); found = 1
      } else if (warns[w] > 0 || (wcap < cap && php[w] >= 0.5 * wcap)) {
        printf "  [workers=%s] WORKER POOL IS THE BOTTLENECK: %d workers kept PHP at %d%% of the %d%% they can use (%d%% available on %d CPUs)%s. Raise pm.max_children.\n", w, w, php[w], wcap, cap, cores, (warns[w] > 0 ? ", FPM logged \"max_children reached\"" : ""); found = 1
      }
      if (ngx[w] >= 0.5 * cap) { printf "  [workers=%s] nginx used %d%% CPU: tune worker_processes/keepalive to php_backend.\n", w, ngx[w]; found = 1 }
      if (!found) printf "  [workers=%s] no single resource saturated (php %d%%, nginx %d%% of %d%%): the limit is latency in FPM/FastCGI/Docker networking. Try more workers.\n", w, php[w], ngx[w], cap

      rssfile = tmp "/rss-" w
      if ((getline line < rssfile) > 0) { split(line, r, " ")
        if (mem > 0 && r[3] > 0) printf "  [workers=%s] worker RSS max %.1f MB -> ~%d workers fit in half of Docker'"'"'s %d MB RAM.\n", w, r[3], (mem / 2) / r[3], mem }
      close(rssfile)
    }
    nw = 0; for (w in peak) nw++
    if (nw > 1) {
      print ""; print "  Scaling across worker counts (sum of path peaks):"
      for (w in peak) printf "    workers=%-6s %8.0f req/s\n", w, peak[w]
      print "  If more workers gave <10% more throughput, the pool is not the limit: look at CPU and the profile."
    }
  }' "$RESULTS"

echo
echo "  Note: Docker Desktop on macOS adds VM + bind-mount overhead; numbers on Linux will be higher."
echo "  Compare the profile's 'req/s per worker (CPU only)' with HTTP req/s ÷ workers: a large gap"
echo "  means time is spent outside framework code (FPM process handling, FastCGI, networking)."
