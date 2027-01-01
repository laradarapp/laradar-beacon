#!/usr/bin/env bash
#
# Shares one spool between real system users, which the test suite cannot do.
# Needs Docker and the image php:8.3-cli. Everything happens in one container, which is removed.

set -euo pipefail

repository="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

docker run --rm --interactive \
    --volume "$repository":/package:ro \
    --tmpfs /small:size=100m,mode=1777 \
    php:8.3-cli bash -s <<'CONTAINER'
set -euo pipefail

spool=/srv/app/laradar

pass() { echo "ok: $1"; }

fail() {
    echo "FAILED: $1" >&2
    exit 1
}

# as <user> <command...>
as() {
    local user="$1"
    shift
    setpriv --reuid="$user" --regid="$user" --init-groups "$@"
}

# beacon <user> <arguments of two-users.php...>
beacon() {
    local user="$1"
    shift
    as "$user" php /package/tests/two-users.php "$@"
}

# refused <text in the message> <user> <arguments of two-users.php...>
refused() {
    local text="$1" output
    shift
    if output="$(beacon "$@")"; then
        return 1
    fi
    [[ "$output" == *"$text"* ]]
}

chunks() { find "$spool/ready" -name '*.ndjson' | wc -l; }

age_usage() { touch --date='2 minutes ago' "$spool/usage"; }

groupadd spool
for user in web worker watcher; do
    useradd --groups spool "$user"
done
mkdir /srv/app
chown root:spool /srv/app
chmod 2775 /srv/app

check='two users with different umasks fill the spool to its limit, and neither can pass it'
beacon web write "$spool" 022 2 4 || fail "$check"
beacon worker write "$spool" 077 2 4 || fail "$check"
[ "$(chunks)" -eq 4 ] || fail "$check"
age_usage
refused 'limit of 4 files' web write "$spool" 022 1 4 || fail "$check"
refused 'limit of 4 files' worker write "$spool" 077 1 4 || fail "$check"
[ "$(chunks)" -eq 4 ] || fail "$check"
pass "$check"

check='the watcher can read and delete every chunk'
for chunk in "$spool"/ready/*.ndjson; do
    [ "$(as watcher cat "$chunk")" = '{}' ] || fail "$check"
    as watcher rm --force "$chunk" || fail "$check"
done
[ "$(chunks)" -eq 0 ] || fail "$check"
pass "$check"

check='one user replaces the usage file of another, and records again'
age_usage
[ "$(stat --format=%U "$spool/usage")" = web ] || fail "$check"
beacon worker write "$spool" 077 1 4 || fail "$check"
[ "$(stat --format=%U "$spool/usage")" = worker ] || fail "$check"
[ "$(cat "$spool/usage")" = ok ] || fail "$check"
[ "$(chunks)" -eq 1 ] || fail "$check"
pass "$check"

check='each user logs a problem once in the same minute, whatever the other has done'
now="$(date +%s)"
for user in web worker; do
    [ -n "$(beacon "$user" log "$spool" "$now")" ] || fail "$check"
    [ -z "$(beacon "$user" log "$spool" "$now")" ] || fail "$check"
done
pass "$check"

check='a user outside the group cannot look into the spool'
useradd stranger
[ "$(stat --format=%a "$spool")" = 2770 ] || fail "$check"
if as stranger ls "$spool" 2>/dev/null; then
    fail "$check"
fi
pass "$check"

check='a user outside the group goes on writing to directories that everybody can write to'
open=/srv/app/open
beacon web write "$open" 022 1 || fail "$check"
chmod 2755 "$open"
chmod 2777 "$open/tmp" "$open/ready"
beacon stranger write "$open" 022 1 || fail "$check"
[ "$(beacon web close "$open")" = 'left open' ] || fail "$check"
[ "$(stat --format=%a "$open" "$open/tmp" "$open/ready" | xargs)" = '2755 2777 2777' ] || fail "$check"
beacon stranger write "$open" 022 1 || fail "$check"
[ "$(find "$open/ready" -name '*.ndjson' | wc -l)" -eq 3 ] || fail "$check"
pass "$check"

check='the owner closes a spool that other users can only read'
chmod 2775 "$open" "$open/tmp" "$open/ready"
[ "$(beacon web close "$open")" = closed ] || fail "$check"
[ "$(stat --format=%a "$open" "$open/tmp" "$open/ready" | xargs)" = '2770 2770 2770' ] || fail "$check"
beacon worker write "$open" 077 1 || fail "$check"
pass "$check"

check='nothing is written to a disk with less than 1 GB free'
refused 'less than 1073741824 bytes free' web write /small/laradar 022 1 || fail "$check"
[ -z "$(ls /small/laradar/ready)" ] || fail "$check"
pass "$check"
CONTAINER
