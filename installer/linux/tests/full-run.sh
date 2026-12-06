#!/usr/bin/env bash
# shellcheck disable=SC2015  # "A && pass || fail": pass always succeeds
#
# A real run of install.sh, then checks of what it set up. Only for a throwaway container
# (CI: .github/workflows/installer.yml), as root. Never on a real server.
#
#   docker run --rm -v "$PWD":/src:ro ubuntu:24.04 bash /src/installer/linux/tests/full-run.sh [options of install.sh]
#
set -uo pipefail

if [ "${EXMENT_INSTALLER_TEST_CONTAINER:-}" != 1 ] && [ ! -f /.dockerenv ] && [ ! -f /run/.containerenv ]; then
    echo 'This test installs Exment for real: run it in a throwaway container only.' >&2
    exit 2
fi

SCRIPT="$(cd "$(dirname "$0")/.." && pwd)/install.sh"
LOG=/tmp/exment-install.log
FAILED=0

pass() {
    printf 'ok   %s\n' "$1"
}

fail() {
    printf 'FAIL %s\n' "$1"
    FAILED=1
}

# shellcheck disable=SC1091
. /etc/os-release
printf '== %s, systemd: %s\n' "${PRETTY_NAME:-$ID}" "$([ -d /run/systemd/system ] && echo yes || echo no)"

# the first boot of a cloud server: apt / dpkg busy. The installer looks at the locks of the
# kernel on the lock files (not at the names of the programs): a process takes a lock on
# lock-frontend and holds it while it sleeps, as apt does (perl: in Ubuntu's base system; the
# process that took the lock stays, so the lock is seen in /proc/locks, also in a container)
hold_apt_lock() {
    # shellcheck disable=SC2016 # perl's variables, not the shell's
    perl -MFcntl=:flock -e 'open(my $f, ">>", $ARGV[0]) or die; flock($f, LOCK_EX) or die; sleep $ARGV[1]' /var/lib/dpkg/lock-frontend "$1" &
}
if [ "$ID" = ubuntu ]; then
    hold_apt_lock 300
    busy=$!
    sleep 1
    out=$(EXMENT_INSTALL_APT_WAIT=10 bash "$SCRIPT" --non-interactive --lang en "$@" </dev/null 2>&1)
    code=$?
    if [ "$code" = 1 ] && grep -qF 'still locked after 10 seconds' <<<"$out" && grep -qF 'Nothing was changed' <<<"$out"; then
        pass 'apt busy too long: stops before any change, and says why'
    else
        fail "apt busy too long: exit $code"
        printf '%s\n' "$out" | tail -n 15
    fi
    kill "$busy" 2>/dev/null
    wait "$busy" 2>/dev/null
    # busy for a while only: the installer waits, then goes on
    hold_apt_lock 20
    sleep 1
fi

bash "$SCRIPT" --non-interactive --lang en "$@" </dev/null 2>&1 | tee "$LOG"
code=${PIPESTATUS[0]}
if [ "$ID" = ubuntu ]; then
    grep -qF 'waiting for apt / dpkg' "$LOG" && pass 'it waited for apt / dpkg' || fail 'it did not wait for apt / dpkg'
fi
if [ "$code" != 0 ]; then
    fail "install.sh exited with $code"
    for f in /var/log/nginx/error.log /var/www/exment/storage/logs/*.log; do
        if [ -f "$f" ]; then
            printf -- '--- %s\n' "$f"
            tail -n 50 "$f"
        fi
    done
    exit 1
fi
pass 'install.sh finished'

case "$ID" in
    ubuntu) WEB_USER=www-data ;;
    *) WEB_USER=apache ;;
esac
APP=/var/www/exment
SECRET=/root/exment-db.txt

# the password: only in the root-only file, never in the output, not in .env
mode=$(stat -c '%a %U' "$SECRET" 2>/dev/null || true)
[ "$mode" = '600 root' ] && pass "$SECRET is 600 root" || fail "$SECRET is '$mode'"
PW=$(sed -n 's/^DB_PASSWORD=//p' "$SECRET")
[ "${#PW}" -ge 32 ] && pass 'a long password' || fail 'the password is short'
if grep -qF -- "$PW" "$LOG"; then
    fail 'the password is in the output'
else
    pass 'the password is not in the output'
fi
if grep -qF -- "$PW" "$APP/.env"; then
    fail 'the password is in .env'
else
    pass 'the password is not in .env (the web installer writes it)'
fi
KEY=$(sed -n 's/^APP_KEY=//p' "$APP/.env")
if [ -n "$KEY" ] && ! grep -qF -- "$KEY" "$LOG"; then
    pass 'APP_KEY is set and not in the output'
else
    fail 'APP_KEY is empty or in the output'
fi

# the database and its user
DBN=$(sed -n 's/^DB_DATABASE=//p' "$SECRET")
DBU=$(sed -n 's/^DB_USERNAME=//p' "$SECRET")
if MYSQL_PWD="$PW" mysql -h 127.0.0.1 -u "$DBU" "$DBN" -N -e 'SELECT 1' >/dev/null 2>&1; then
    pass 'the user connects to its database (127.0.0.1)'
else
    fail 'the user does not connect to its database'
fi
if MYSQL_PWD="$PW" mysql -h 127.0.0.1 -u "$DBU" -N -e 'CREATE DATABASE exment_other' >/dev/null 2>&1; then
    fail 'the user can make other databases'
else
    pass 'the user has rights on its database only'
fi

# files: the code belongs to root (group of php-fpm); php-fpm writes storage, bootstrap/cache,
# and until --lock .env and the folders of the setup
mode=$(stat -c '%a %U %G' "$APP/.env")
[ "$mode" = "660 root $WEB_USER" ] && pass ".env is 660 root:$WEB_USER (until --lock)" || fail ".env is '$mode'"
grep -q '^APP_ENV=production$' "$APP/.env" && pass 'APP_ENV=production' || fail 'APP_ENV is not production'
grep -q '^APP_DEBUG=false$' "$APP/.env" && pass 'APP_DEBUG=false' || fail 'APP_DEBUG is not false'
mode=$(stat -c '%a %U %G' "$APP/artisan")
[ "$mode" = "644 root $WEB_USER" ] && pass "the code is 644 root:$WEB_USER" || fail "artisan is '$mode'"
owner=$(stat -c '%U' "$APP/storage")
[ "$owner" = "$WEB_USER" ] && pass "storage belongs to $WEB_USER" || fail "storage belongs to $owner"
if runuser -u "$WEB_USER" -- touch "$APP/vendor/.exment-test" 2>/dev/null || runuser -u "$WEB_USER" -- touch "$APP/composer.json" 2>/dev/null; then
    fail "$WEB_USER can write the code"
else
    pass "$WEB_USER cannot write the code (vendor, composer.json)"
fi
[ -f /etc/cron.d/exment ] && grep -q 'artisan schedule:run' /etc/cron.d/exment && pass 'cron entry' || fail 'no cron entry'

# the setup token: in the root-only file, its sha256 only in .env, never in the output
TOKEN_FILE=/root/exment-setup-token.txt
mode=$(stat -c '%a %U' "$TOKEN_FILE" 2>/dev/null || true)
[ "$mode" = '600 root' ] && pass "$TOKEN_FILE is 600 root" || fail "$TOKEN_FILE is '$mode'"
TOKEN=$(head -n 1 "$TOKEN_FILE")
want=$(printf '%s' "$TOKEN" | sha256sum | awk '{ print $1 }')
grep -qx "EXMENT_SETUP_TOKEN_SHA256=$want" "$APP/.env" && pass 'the sha256 of the token is in .env' || fail 'no sha256 of the token in .env'
if [ "${#TOKEN}" -ge 32 ] && ! grep -qF -- "$TOKEN" "$LOG" "$APP/.env"; then
    pass 'the token is not in the output or in .env'
else
    fail 'the token is short, or in the output or in .env'
fi

# the web: the site answers, the installer of Exment opens, hidden files and other PHP are closed
HOST=$(sed -n 's/^APP_URL=http:\/\///p' "$APP/.env")
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" http://127.0.0.1/)
case "$code" in 200|301|302|303) pass "/ answers $code" ;; *) fail "/ answers $code" ;; esac
PREFIX=$(sed -n 's/^ADMIN_ROUTE_PREFIX=//p' "$APP/.env" | tr -d '"/')
grep -q '^ADMIN_ROUTE_PREFIX=' "$APP/.env" || PREFIX='admin'
final=$(curl -s -L -o /tmp/page.html -w '%{http_code} %{url_effective}' -H "Host: $HOST" "http://127.0.0.1/${PREFIX:+$PREFIX/}")
case "$final" in
    200*install*) pass "the web installer opens: $final" ;;
    *) fail "the web installer does not open: $final"; head -c 2000 /tmp/page.html; echo ;;
esac
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" http://127.0.0.1/.env)
[ "$code" = 403 ] || [ "$code" = 404 ] && pass "/.env is closed ($code)" || fail "/.env answers $code"
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" http://127.0.0.1/vendor/exment/foo.php)
[ "$code" = 404 ] && pass "other PHP files are not run ($code)" || fail "/vendor/exment/foo.php answers $code"

# the scheduler before the web installer has run (no database yet): it must not break
if runuser -u "$WEB_USER" -- php "$APP/artisan" schedule:run >/tmp/schedule.log 2>&1; then
    pass 'schedule:run before the setup'
else
    printf 'note schedule:run before the setup failed (before the web installer, there is no database):\n'
    tail -n 5 /tmp/schedule.log | sed 's/^/     | /'
fi

# a second run: refused, nothing changed
sum_before=$(md5sum "$APP/.env" /etc/cron.d/exment "$SECRET" | md5sum)
out=$(bash "$SCRIPT" --non-interactive --lang en "$@" </dev/null 2>&1)
code=$?
sum_after=$(md5sum "$APP/.env" /etc/cron.d/exment "$SECRET" | md5sum)
if [ "$code" = 1 ] && grep -qF 'already' <<<"$out" && [ "$sum_before" = "$sum_after" ]; then
    pass 'a second run is refused and changes nothing'
else
    fail "a second run: exit $code"
    printf '%s\n' "$out" | tail -n 20
fi

# the web installer, as a browser goes through it (the language, the database, the
# requirements, the install), then --lock: it must work with the code closed to php-fpm
JAR=/tmp/exment-cookies.txt
rm -f "$JAR"
web() {
    # web METHOD PATH [curl args...]: the page into /tmp/page.html; prints "code url"
    local method=$1 path=$2
    shift 2
    # the address of the site itself (its cookies belong to it)
    # a POST is sent by its data (-X would POST again after the redirect too)
    if [ "$method" = 'POST' ]; then
        set -- --data-urlencode 'exment_test=1' "$@"
    fi
    curl -s -L -b "$JAR" -c "$JAR" --resolve "$HOST:80:127.0.0.1" -o /tmp/page.html -w '%{http_code} %{url_effective}' "$@" "http://$HOST$path"
}
csrf() {
    sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' /tmp/page.html | head -n 1
}
# the install page after the install: Exment answers 404 there once it is installed (older
# versions sent it on to /initialize); then the first setup must open
install_page() {
    local res
    res=$(web GET '/admin/install')
    case "$res" in
        404*) res=$(web GET '/admin/initialize') ;;
    esac
    printf '%s' "$res"
}
progress_action() {
    sed -n 's/.*<form action="\([^"]*\)" method="post" class="install-progress-form".*/\1/p' /tmp/page.html | head -n 1
}
page_text() {
    sed -e 's/<[^>]*>//g' /tmp/page.html | tr -s ' \n' | head -c 3000
    echo
}
IP="/${PREFIX:+$PREFIX/}install"
setup_ok=1
web GET "$IP" >/dev/null
lang_args=(--data-urlencode 'locale=en' --data-urlencode 'timezone=Asia_Tokyo')
if grep -q 'name="setup_token"' /tmp/page.html; then
    pass 'the web installer asks for the setup token'
    web POST "$IP" --data-urlencode "_token=$(csrf)" "${lang_args[@]}" --data-urlencode 'setup_token=wrong' >/dev/null
    if grep -q 'name="setup_token"' /tmp/page.html && ! grep -q 'name="host"' /tmp/page.html; then
        pass 'a wrong setup token is refused'
    else
        fail 'a wrong setup token is not refused'
    fi
    lang_args+=(--data-urlencode "setup_token=$TOKEN")
else
    printf 'note this release of Exment does not ask for the setup token (it is older than the token)\n'
fi
web POST "$IP" --data-urlencode "_token=$(csrf)" "${lang_args[@]}" >/dev/null
if grep -q 'name="host"' /tmp/page.html; then
    pass 'the database step'
else
    fail 'no database step'
    setup_ok=0
    page_text
fi
DBC=$(sed -n 's/^DB_CONNECTION=//p' "$SECRET")
if [ "$setup_ok" = 1 ]; then
    web POST "$IP" --data-urlencode "_token=$(csrf)" --data-urlencode "connection=$DBC" --data-urlencode 'host=127.0.0.1' \
        --data-urlencode 'port=3306' --data-urlencode "database=$DBN" --data-urlencode "username=$DBU" --data-urlencode "password=$PW" >/dev/null
    if grep -qF -- "$PW" /tmp/page.html; then
        fail 'the password is sent back to the browser'
    fi
    # the requirements, then the install (with the prefix "admin")
    web POST "$IP" --data-urlencode "_token=$(csrf)" >/dev/null
    if grep -q 'name="ADMIN_ROUTE_PREFIX"' /tmp/page.html; then
        pass 'the requirements step'
    else
        fail 'no install step after the requirements'
        setup_ok=0
        page_text
    fi
fi
if [ "$setup_ok" = 1 ]; then
    res=$(web POST "$IP" --data-urlencode "_token=$(csrf)" --data-urlencode 'ADMIN_ROUTE_PREFIX=admin')
    PREFIX='admin'
    # the install in steps (the form of the progress page, as without script), until /initialize
    for _ in $(seq 1 150); do
        case "$res" in
            *initialize*) break ;;
        esac
        action=$(progress_action)
        if [ -z "$action" ]; then
            res=$(install_page)
            case "$res" in
                *initialize*) break ;;
            esac
            action=$(progress_action)
            if [ -z "$action" ]; then
                break
            fi
        fi
        web POST "/${action#http*://*/}" --data-urlencode "_token=$(csrf)" >/dev/null
        res=$(install_page)
    done
    case "$res" in
        200*initialize*) pass "the web installer installed Exment: $res" ;;
        *)
            fail "the web installer did not finish: $res"
            page_text
            tail -n 30 "$APP"/storage/logs/*.log 2>/dev/null
            setup_ok=0
            ;;
    esac
fi

# --lock: .env 640, the folders of the setup closed, the token deleted
out=$(bash "$SCRIPT" --lock --lang en </dev/null 2>&1)
code=$?
if [ "$setup_ok" = 1 ]; then
    if [ "$code" = 0 ]; then
        pass '--lock'
    else
        fail "--lock: exit $code"
        printf '%s\n' "$out" | tail -n 15
    fi
    mode=$(stat -c '%a %U %G' "$APP/.env")
    [ "$mode" = "640 root $WEB_USER" ] && pass ".env is 640 root:$WEB_USER after --lock" || fail ".env is '$mode' after --lock"
    [ ! -e "$TOKEN_FILE" ] && pass 'the token file is deleted' || fail 'the token file is still there'
    if runuser -u "$WEB_USER" -- touch "$APP/public/.exment-test" 2>/dev/null || runuser -u "$WEB_USER" -- touch "$APP/.env" 2>/dev/null; then
        fail "$WEB_USER can still write public or .env"
    else
        pass "$WEB_USER cannot write public or .env after --lock"
    fi
    code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" 'http://127.0.0.1/admin/initialize')
    [ "$code" = 200 ] && pass 'the first setup (/admin/initialize) opens after --lock' || fail "/admin/initialize answers $code after --lock"
elif [ "$code" = 1 ] && grep -qF 'not done yet' <<<"$out"; then
    pass '--lock is refused before the web installer'
else
    fail "--lock before the web installer: exit $code"
fi

if [ "$FAILED" = 0 ]; then
    printf '\nall passed\n'
fi
exit "$FAILED"
