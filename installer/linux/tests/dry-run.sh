#!/usr/bin/env bash
#
# The checks of install.sh that change nothing: run inside a new container of each supported
# distribution (CI: .github/workflows/installer.yml), as root.
#
#   docker run --rm -v "$PWD":/src:ro ubuntu:24.04 bash /src/installer/linux/tests/dry-run.sh
#
set -uo pipefail

SCRIPT="$(cd "$(dirname "$0")/.." && pwd)/install.sh"
FAILED=0
OUT=''

pass() {
    printf 'ok   %s\n' "$1"
}

fail() {
    printf 'FAIL %s\n' "$1"
    printf '%s\n' "$OUT" | sed 's/^/     | /'
    FAILED=1
}

# expect CODE "name" args...: install.sh exits with CODE
expect() {
    local want=$1 name=$2 code
    shift 2
    OUT=$(bash "$SCRIPT" "$@" </dev/null 2>&1)
    code=$?
    if [ "$code" = "$want" ]; then
        pass "$name (exit $code)"
    else
        fail "$name: exit $code, not $want"
    fi
}

# the last output has TEXT
has() {
    if grep -qF -- "$2" <<<"$OUT"; then
        pass "$1"
    else
        fail "$1: no \"$2\""
    fi
}

hasnt() {
    if grep -qF -- "$2" <<<"$OUT"; then
        fail "$1: \"$2\" is there"
    else
        pass "$1"
    fi
}

# shellcheck disable=SC1091
. /etc/os-release
printf '== %s\n' "${PRETTY_NAME:-$ID}"

# what is there before: a dry run must leave it so
snapshot() {
    {
        ls -la /etc/nginx /etc/cron.d /var/www /root /etc/apt/sources.list.d 2>/dev/null
        if command -v rpm >/dev/null 2>&1; then rpm -qa | sort; fi
        if command -v dpkg-query >/dev/null 2>&1; then dpkg-query -W | sort; fi
    } | md5sum
}
BEFORE=$(snapshot)

expect 0 'help' --help
has 'help lists --dry-run' '--dry-run'
has 'help lists --meilisearch' '--meilisearch'
expect 0 'help in Japanese' --help --lang ja
has 'help in Japanese' 'オプション'
expect 0 'version' --version

# 7.4: PHP 8.3 at least, pdftotext for the search of the attachments, Meilisearch only with --lock
expect 1 'meilisearch without --lock' --meilisearch --dry-run --non-interactive
has 'meilisearch goes with --lock' '--lock --meilisearch'

expect 0 'dry run, defaults' --dry-run --non-interactive
has 'plan' 'The plan:'
has 'steps are numbered' '==> [13/13]'
has 'manifest read' 'exment.json'
has 'sha256 checked' 'sha256'
has 'own nginx file' 'exment.conf'
has 'cron entry' 'schedule:run'
has 'poppler-utils for PDF' 'poppler-utils'
has 'password file named' '/root/exment-db.txt'
has 'no HTTPS said' 'no HTTPS'
hasnt 'no password printed' 'DB_PASSWORD=x'
case "$ID" in
    ubuntu)
        if [ "$VERSION_ID" = '22.04' ]; then
            has 'PPA for PHP on 22.04' 'ppa.launchpadcontent.net/ondrej/php'
            has 'MySQL by default on 22.04' 'mysql-server'
        else
            hasnt 'no PPA on 24.04' 'ondrej'
            has 'MariaDB by default' 'mariadb-server'
        fi
        has 'PHP 8.3 packages' 'php8.3-fpm'
        ;;
    *)
        has 'PHP module stream' 'module enable php:'
        has 'MariaDB 10.11 stream' 'mariadb:10.11'
        has 'php-fpm pool' '/etc/php-fpm.d/exment.conf'
        ;;
esac

expect 0 'dry run, Japanese' --dry-run --non-interactive --lang ja
has 'Japanese messages' 'すること:'
has 'Japanese release' 'downloads/ja/exment.json'

expect 0 'dry run, English release' --dry-run --non-interactive --lang en
has 'English release' 'downloads/en/exment.json'

expect 0 'dry run, HTTPS' --dry-run --non-interactive --domain example.com --email admin@example.com
has 'certbot' 'certbot --nginx'
has 'server_name is the domain' 'server_name example.com;'
has 'steps with HTTPS' '==> [14/14]'

expect 0 'dry run, MySQL' --dry-run --non-interactive --db mysql
has 'MySQL server' 'mysql-server'

# 7.4 needs MariaDB 10.11 / MySQL 8.0: Ubuntu 22.04's MariaDB (10.6) stops before anything is done
if [ "$ID" = 'ubuntu' ] && [ "$VERSION_ID" = '22.04' ]; then
    expect 1 'MariaDB of Ubuntu 22.04 is too old' --dry-run --non-interactive --db mariadb
    has 'says what is needed' 'MariaDB 10.11 or later'
    has 'says what to use' '--db mysql'
    hasnt 'stops before the plan' 'The plan:'
fi

expect 0 'dry run, external database' --dry-run --non-interactive --db external --db-host db.example.com --db-name exm --db-user exm_user
has 'external database in the plan' 'exm_user@db.example.com:3306/exm'
hasnt 'no database server installed' 'mariadb-server'
has 'steps without a database' '==> [12/12]'
has 'the client for the backups' 'the client for the backups (mysqldump, mysql): mysql'
has 'external is MySQL by default' 'external (mysql)'

expect 0 'dry run, external MariaDB' --dry-run --non-interactive --db external --db-host db.example.com --db-client mariadb
has 'the MariaDB client' 'the client for the backups (mysqldump, mysql): mariadb'
expect 1 'client without external' --dry-run --non-interactive --db-client mariadb
expect 1 'bad client' --dry-run --non-interactive --db external --db-host db.example.com --db-client postgres

expect 0 'dry run, other folder' --dry-run --non-interactive --dir /srv/exment --address 192.0.2.10
has 'folder' '/srv/exment/public'
has 'address' 'http://192.0.2.10/'

# wrong options: exit 1, nothing done
expect 1 'unknown option' --dry-run --bogus
expect 1 'bad language' --dry-run --lang fr
expect 1 'bad database' --dry-run --db postgres
expect 1 'domain without e-mail' --dry-run --non-interactive --domain example.com
expect 1 'e-mail without domain' --dry-run --non-interactive --email admin@example.com
expect 1 'bad domain' --dry-run --non-interactive --domain 'exa mple' --email admin@example.com
expect 1 'external without host' --dry-run --non-interactive --db external
expect 1 'host without external' --dry-run --non-interactive --db-host db.example.com
expect 1 'system folder' --dry-run --non-interactive --dir /etc/exment
expect 1 'folder on the top' --dry-run --non-interactive --dir /exment
expect 1 'folder with ..' --dry-run --non-interactive --dir /var/www/../etc
expect 1 'bad database name' --dry-run --non-interactive --db-name 'a;b'
expect 1 '--lock without an Exment' --lock --dry-run
has '--lock: no Exment' 'There is no Exment'
expect 1 'no terminal, no --non-interactive' --domain example.com --email admin@example.com
has 'says how to run without a terminal' '--non-interactive'

AFTER=$(snapshot)
if [ "$BEFORE" = "$AFTER" ]; then
    pass 'the dry runs changed nothing'
else
    OUT='(a listing of /etc/nginx, /etc/cron.d, /var/www, /root or the packages changed)'
    fail 'the dry runs changed something'
fi

# an Exment that is there: refused, before anything
mkdir -p /var/www/exment
touch /var/www/exment/artisan
expect 1 'Exment already there' --dry-run --non-interactive
has 'refused: already there' 'already'
rm -rf /var/www/exment

mkdir -p /srv/other
touch /srv/other/index.html
expect 1 'folder not empty' --dry-run --non-interactive --dir /srv/other
rm -rf /srv/other

mkdir -p /etc/cron.d
touch /etc/cron.d/exment
expect 1 'cron entry already there' --dry-run --non-interactive
rm -f /etc/cron.d/exment

# a real run as another user than root: refused
if id nobody >/dev/null 2>&1 && command -v runuser >/dev/null 2>&1; then
    OUT=$(runuser -u nobody -- bash "$SCRIPT" --non-interactive 2>&1 </dev/null)
    code=$?
    if [ "$code" = 1 ] && grep -qF 'root' <<<"$OUT"; then
        pass 'not root: refused'
    else
        fail "not root: exit $code"
    fi
fi

# who holds the lock of apt / dpkg: the locks of the kernel on the lock files, not the names of the
# programs (a program that only waits, as unattended-upgrade-shutdown, holds nothing)
LOCKDIR=$(mktemp -d)
touch "$LOCKDIR/lock-frontend" "$LOCKDIR/other"
INODE=$(stat -c %i "$LOCKDIR/lock-frontend")
OTHER=$(stat -c %i "$LOCKDIR/other")
printf '1: POSIX  ADVISORY  WRITE %s 08:01:%s 0 EOF\n1: -> POSIX  ADVISORY  WRITE 99999 08:01:%s 0 EOF\n2: POSIX  ADVISORY  WRITE %s 08:01:%s 0 EOF\n3: POSIX  ADVISORY  WRITE 1 08:01:%s 0 EOF\n' \
    "$$" "$INODE" "$INODE" "$$" "$INODE" "$OTHER" >"$LOCKDIR/locks"
OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 EXMENT_INSTALL_APT_LOCK_FILES="$LOCKDIR/lock-frontend" EXMENT_INSTALL_PROC_LOCKS="$LOCKDIR/locks" \
    bash -c 'source "$1" && printf "[%s]" "$(apt_lock_holders)"' _ "$SCRIPT" </dev/null 2>&1)
if [ "$OUT" = "[bash($$)]" ]; then
    pass 'apt lock: the holder of the lock file, once; not the one waiting, not another file'
else
    fail "apt lock: $OUT, not [bash($$)]"
fi
printf '1: POSIX  ADVISORY  WRITE 1 08:01:%s 0 EOF\n' "$OTHER" >"$LOCKDIR/locks"
OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 EXMENT_INSTALL_APT_LOCK_FILES="$LOCKDIR/lock-frontend" EXMENT_INSTALL_PROC_LOCKS="$LOCKDIR/locks" \
    bash -c 'source "$1" && printf "[%s]" "$(apt_lock_holders)"' _ "$SCRIPT" </dev/null 2>&1)
if [ "$OUT" = "[]" ]; then
    pass 'apt lock: nobody holds it'
else
    fail "apt lock: $OUT, not []"
fi
rm -rf "$LOCKDIR"

# the version of a database server there before, from its --version
dbv() {
    EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1" && db_version_from "$2"' _ "$SCRIPT" "$1" </dev/null 2>&1
}
for pair in \
    'mariadbd  Ver 10.6.16-MariaDB-0ubuntu0.22.04.1 for debian-linux-gnu on x86_64 (Ubuntu 22.04)=10.6.16' \
    'mariadbd  Ver 10.11.6-MariaDB-0+deb12u1 for debian-linux-gnu on x86_64 (Debian 12)=10.11.6' \
    '/usr/libexec/mysqld  Ver 8.0.36 for Linux on x86_64 (Source distribution)=8.0.36' \
    'mysql  Ver 15.1 Distrib 10.5.22-MariaDB, for Linux (x86_64) using  EditLine wrapper=10.5.22' \
    'something else='; do
    want=${pair##*=}
    got=$(dbv "${pair%=*}")
    if [ "$got" = "$want" ]; then
        pass "database version: \"$want\" from ${pair%%  *}"
    else
        fail "database version: \"$got\", not \"$want\" (${pair%=*})"
    fi
done
if OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1" && check_db_version mariadb 10.6.16' _ "$SCRIPT" </dev/null 2>&1); then
    fail "database version: MariaDB 10.6 did not stop: $OUT"
elif grep -qF 'MariaDB 10.11 or later' <<<"$OUT"; then
    pass 'database version: MariaDB 10.6 stops'
else
    fail "database version: MariaDB 10.6 stopped without saying why: $OUT"
fi
for ok in 'mariadb 10.11.6' 'mysql 8.0.36' 'mysql 8.4.3' 'mariadb 11.4.2' 'mariadb '; do
    OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1" && check_db_version $2 "$3" && echo passed' _ "$SCRIPT" "${ok% *}" "${ok#* }" </dev/null 2>&1)
    if [ "$OUT" = 'passed' ]; then
        pass "database version: $ok goes on"
    else
        fail "database version: $ok stopped: $OUT"
    fi
done
if OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1" && check_db_version mysql 5.7.44' _ "$SCRIPT" </dev/null 2>&1); then
    fail "database version: MySQL 5.7 did not stop: $OUT"
elif grep -qF 'MySQL 8.0 or later' <<<"$OUT"; then
    pass 'database version: MySQL 5.7 stops'
else
    fail "database version: MySQL 5.7 stopped without saying why: $OUT"
fi

# the key of the PPA from a file fetched by hand (a network that reaches no key server)
KEYDIR=$(mktemp -d)
printf 'a key\n' >"$KEYDIR/key.asc"
OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 EXMENT_INSTALL_PPA_KEY_FILE="$KEYDIR/key.asc" \
    bash -c 'source "$1" && fetch_ppa_key "$2/out.asc" >/dev/null && cat "$2/out.asc"' _ "$SCRIPT" "$KEYDIR" </dev/null 2>&1)
if [ "$OUT" = 'a key' ]; then
    pass 'PPA key: a file given by hand is used (no download)'
else
    fail "PPA key: $OUT"
fi
OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 EXMENT_INSTALL_PPA_KEY_FILE="$KEYDIR/missing.asc" \
    bash -c 'source "$1" && fetch_ppa_key "$2/out2.asc"' _ "$SCRIPT" "$KEYDIR" </dev/null 2>&1)
if grep -qF 'EXMENT_INSTALL_PPA_KEY_FILE' <<<"$OUT" && [ ! -e "$KEYDIR/out2.asc" ]; then
    pass 'PPA key: a file that cannot be read is told'
else
    fail "PPA key (missing file): $OUT"
fi
rm -rf "$KEYDIR"

# --lock without --meilisearch asks on a terminal (ISS03032): fd 3 stands for the terminal
ask_meili() {
    EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1"; HAVE_TTY=1; NON_INTERACTIVE=$3; ASSUME_YES=$4; exec 3<<<"$2"; ask_meilisearch >/dev/null; printf "[%s]" "$MEILISEARCH"' _ "$SCRIPT" "$@" </dev/null 2>&1
}
for answer in y yes Y; do
    OUT=$(ask_meili "$answer" 0 0)
    if [ "$OUT" = '[1]' ]; then pass "ask Meilisearch: \"$answer\" installs it"; else fail "ask Meilisearch: \"$answer\""; fi
done
for answer in '' n no; do
    OUT=$(ask_meili "$answer" 0 0)
    if [ "$OUT" = '[0]' ]; then pass "ask Meilisearch: \"$answer\" does not"; else fail "ask Meilisearch: \"$answer\""; fi
done
OUT=$(ask_meili y 1 1)
if [ "$OUT" = '[0]' ]; then pass 'ask Meilisearch: not asked with --non-interactive'; else fail 'ask Meilisearch: --non-interactive'; fi
OUT=$(ask_meili y 0 1)
if [ "$OUT" = '[0]' ]; then pass 'ask Meilisearch: not asked with --yes'; else fail 'ask Meilisearch: --yes'; fi
OUT=$(EXMENT_INSTALL_SOURCE_ONLY=1 bash -c 'source "$1"; ask_meilisearch >/dev/null; printf "[%s]" "$MEILISEARCH"' _ "$SCRIPT" </dev/null 2>&1)
if [ "$OUT" = '[0]' ]; then pass 'ask Meilisearch: not asked without a terminal'; else fail "ask Meilisearch: without a terminal: $OUT"; fi

if [ "$FAILED" = 0 ]; then
    printf '\nall passed\n'
fi
exit "$FAILED"
