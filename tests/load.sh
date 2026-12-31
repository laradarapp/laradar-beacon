#!/usr/bin/env bash
#
# Measures what recording costs a web server under load. Method, budget and figures: tests/load.md.
#
#     bash tests/load.sh <php-fpm>
#
# Starts its own php-fpm and Apache from a temporary directory, and stops exactly those. Run it as an ordinary user, with `php` on the path and
# the packages of `composer install`.
#
# macOS: its own httpd and ab are used, so only a php-fpm is needed.
# Debian: apache2 (2.4.59 or later), apache2-utils, curl, and of PHP the packages fpm, cli, mbstring, sqlite3 and xml. The apache2 service itself is
# not used and may be stopped.
#
# TMPDIR chooses the disk that is written to. Debian 13 keeps /tmp in memory, so name a directory on a real disk there.

set -euo pipefail

fpm="${1:?Usage: load.sh <php-fpm>}"
tests="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [ "$(uname -s)" = Darwin ]; then
    httpd=/usr/sbin/httpd
    ab=/usr/sbin/ab
    modules=/usr/libexec/apache2
else
    # Debian leaves this directory out of the path of ordinary users.
    PATH="$PATH:/usr/sbin"
    httpd="$(command -v apache2 || command -v httpd)" || { echo 'Apache was not found.' >&2; exit 1; }
    ab="$(command -v ab)" || { echo 'ab was not found.' >&2; exit 1; }
    modules=/usr/lib/apache2/modules
fi

# Without configuration PHP has its defaults, but where extensions are files of their own, as on Debian, it then lacks them.
if grep -qx pdo_sqlite <<<"$("$fpm" -n -m)"; then
    fpm_command=("$fpm" -n)
else
    fpm_command=("$fpm")
fi

temporary="${TMPDIR:-/tmp}"
base="$(mktemp -d "${temporary%/}/laradar-load.XXXXXX")"
port="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1);')"
runs=3
seconds=6
started=()

stop() {
    local status=$? process

    trap - EXIT INT TERM

    for process in ${started[@]+"${started[@]}"}; do
        kill "$process" 2>/dev/null || true
    done

    wait || true

    if [ "$status" -ne 0 ]; then
        tail -n 20 "$base"/*.log >&2 || true
    fi

    rm -rf "$base"
    exit "$status"
}
trap stop EXIT
trap 'exit 1' INT TERM

mkdir -p "$base/bootstrap/cache" "$base/storage/logs" "$base/storage/framework/views" "$base/public"
touch "$base/.metadata_never_index"

cat >"$base/fpm.conf" <<CONF
[global]
daemonize = no
error_log = $base/fpm.log
CONF

# What has no file is built in, as unixd is on Debian.
load_modules=''
for module in mpm_event unixd authz_core env proxy proxy_fcgi; do
    [ ! -f "$modules/mod_$module.so" ] || load_modules+="LoadModule ${module}_module $modules/mod_$module.so"$'\n'
done

cat >"$base/httpd.conf" <<CONF
ServerRoot $base
DefaultRuntimeDir $base
PidFile $base/httpd.pid
ErrorLog $base/httpd.log
ServerName localhost
Listen 127.0.0.1:$port
${load_modules}DocumentRoot $base/public
# Without a length, ab opens a connection for every request, until macOS runs out of ports.
SetEnv ap_trust_cgilike_cl 1
KeepAlive On
MaxKeepAliveRequests 0
CONF

load_average() {
    if [ -r /proc/loadavg ]; then
        cut -d' ' -f1-3 /proc/loadavg
    else
        sysctl -n vm.loadavg
    fi
}

# pool <name> <workers> <recording: true or false> <without writes: 0 or 1>
pool() {
    mkdir "$base/public/$1"
    echo "<?php require '$tests/load-app.php';" >"$base/public/$1/index.php"

    cat >>"$base/fpm.conf" <<CONF
[$1]
listen = $base/$1.sock
pm = static
pm.max_children = $2
env[APP_ENV] = "production"
env[APP_DEBUG] = "false"
env[CACHE_STORE] = "array"
env[DB_CONNECTION] = "sqlite"
env[DB_DATABASE] = ":memory:"
env[LOG_CHANNEL] = "single"
env[LOAD_BASE] = "$base"
env[LARADAR_ENABLED] = "$3"
env[WITHOUT_WRITES] = "$4"
CONF

    cat >>"$base/httpd.conf" <<CONF
<Directory $base/public/$1>
    SetHandler "proxy:unix:$base/$1.sock|fcgi://$1"
</Directory>
CONF
}

pool off 12 false 0
pool on 12 true 0
pool unwritten 12 true 1
pool off-6 6 false 0
pool on-6 6 true 0

"${fpm_command[@]}" -F -y "$base/fpm.conf" 2>>"$base/fpm-output.log" &
started+=($!)
"$httpd" -f "$base/httpd.conf" -DFOREGROUND 2>>"$base/httpd-output.log" &
started+=($!)

# In place of the watcher.
(
    while sleep 2; do
        [ ! -d "$base/storage/laradar/ready" ] || find "$base/storage/laradar/ready" -type f -delete
    done
) &
started+=($!)

# attack <pool> <endpoint> <clients> <seconds>: requests a second and the 99th percentile in ms
attack() {
    local url="http://127.0.0.1:$port/$1/index.php/$2" output

    output="$("$ab" -k -q -t "$4" -n 1000000 -c "$3" -e "$base/ab.csv" "$url" 2>&1)" || { echo "$output" >&2; return 1; }

    if ! grep -q '^Failed requests: *0$' <<<"$output" || grep -q '^Non-2xx\|^Keep-Alive requests: *0$' <<<"$output"; then
        echo "$output" >&2
        return 1
    fi

    echo "$(awk '/^Requests per second/ { print $4 }' <<<"$output") $(awk -F, '$1 == 99 { print $2 }' "$base/ab.csv")"
}

median() {
    sort -n | awk '{ value[NR] = $1 } END { print value[int((NR + 1) / 2)] }'
}

# compare <title> <off> <on> <clients> <allowed loss in percent, or -> <endpoints...>
compare() {
    local title="$1" off="$2" on="$3" clients="$4" allowed="$5" endpoint run
    shift 5

    for endpoint in "$@"; do
        : >"$base/$off.runs"
        : >"$base/$on.runs"

        for ((run = 0; run < runs; run++)); do
            attack "$off" "$endpoint" "$clients" "$seconds" >>"$base/$off.runs"
            attack "$on" "$endpoint" "$clients" "$seconds" >>"$base/$on.runs"
        done

        awk -v title="$title" -v endpoint="$endpoint" -v clients="$clients" -v allowed="$allowed" \
            -v off="$(cut -d' ' -f1 "$base/$off.runs" | median)" -v on="$(cut -d' ' -f1 "$base/$on.runs" | median)" \
            -v slow_off="$(cut -d' ' -f2 "$base/$off.runs" | median)" -v slow_on="$(cut -d' ' -f2 "$base/$on.runs" | median)" \
            -v runs="$(cut -d' ' -f1 "$base/$off.runs" | paste -sd, - ) / $(cut -d' ' -f1 "$base/$on.runs" | paste -sd, -)" \
            'BEGIN {
                loss = 100 * (1 - on / off)
                verdict = ""
                if (allowed != "-") verdict = (loss > allowed + 0) ? ", **over " allowed "%**" : " of " allowed "%"
                printf "| %s | %s | %d | %d → %d | %.1f%%%s | %.1f → %.1f ms | %s |\n", title, endpoint, clients, off, on, loss, verdict, slow_off, slow_on, runs
            }'
    done
}

for ((waited = 0; waited < 50; waited++)); do
    curl -fs "http://127.0.0.1:$port/off/index.php/nothing" >/dev/null && break
    sleep 0.2
done

[ "$waited" -lt 50 ] || { echo 'The servers did not start.' >&2; exit 1; }

# Every worker has compiled everything before it counts.
for pool in off on unwritten off-6 on-6; do
    attack "$pool" events 12 3 >/dev/null
done

[ -n "$(find "$base/storage/laradar/ready" -type f | head -n 1)" ] || { echo 'Nothing was recorded.' >&2; exit 1; }

echo "$("$fpm" -n -v | head -n 1) on $(uname -sm), median of $runs runs of $seconds seconds, load $(load_average)"
echo
echo '| | Endpoint | Clients | Requests/s off → on | Fewer | p99 off → on | Requests/s of each run |'
echo '| --- | --- | --- | --- | --- | --- | --- |'
compare '12 workers' off on 2 15 nothing events
compare '12 workers' off on 12 30 nothing events
compare '12 workers, nothing written' off unwritten 12 - nothing events
compare '6 workers' off-6 on-6 6 - nothing events
echo
echo "Load afterwards: $(load_average)"
