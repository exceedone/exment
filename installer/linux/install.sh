#!/usr/bin/env bash
#
# Exment installer for Linux servers.
#
#   curl -fsSL https://exment.net/downloads/install.sh | sudo bash
#   curl -fsSL https://exment.net/downloads/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
#
# Safer: download it, read it, then run it:
#
#   curl -fsSLO https://exment.net/downloads/install.sh
#   curl -fsSLO https://exment.net/downloads/install.sh.sha256
#   sha256sum -c install.sh.sha256
#   less install.sh
#   sudo bash install.sh --dry-run      # prints the plan only
#   sudo bash install.sh
#
# On a new Ubuntu 22.04 / 24.04 or RHEL 9 family (Rocky Linux, AlmaLinux) server it sets up:
# PHP with the extensions Exment needs, nginx and php-fpm, MariaDB or MySQL on this server (or a
# database elsewhere), the release of Exment from exment.net (its sha256 checked), the scheduler
# (cron), and HTTPS with Let's Encrypt when a domain is given. The web installer of Exment then
# makes the first administrator: this script does not.
#
# It never writes over an Exment, a database or a site that is there: it stops before it changes
# anything. Only its own files are written (the server block of nginx, the pool of php-fpm, the
# cron entry). Every step is printed; on a failure it stops and tells what was done.
#
# Run it with --help for the options.

set -Eeuo pipefail
umask 022

INSTALLER_VERSION='1.0.0'
MANIFEST_URL_TEMPLATE='https://exment.net/downloads/%s/exment.json'
# the release (the manifest and the zip) comes from this host only
RELEASE_HOST='exment.net'
# the signing key of the PHP packages of Ondřej Surý (Launchpad PPA ondrej/php), used on Ubuntu
# 22.04 only, where the PHP of Ubuntu (8.1) is older than Exment needs
ONDREJ_PPA_FINGERPRINT='B8DC7E53946656EFBCE4C1DD71DAEAAB4AD4CAB6'
# where the key of the PPA is fetched from (its fingerprint and its user ID are checked);
# EXMENT_INSTALL_PPA_KEY_FILE: a key file fetched by hand (a network that does not reach it).
# Not keys.openpgp.org: it gives the key without its user ID, which apt cannot use (NO_PUBKEY)
ONDREJ_PPA_KEY_URLS=("https://keyserver.ubuntu.com/pks/lookup?op=get&options=mr&search=0x${ONDREJ_PPA_FINGERPRINT}")
# the files of the PPA this installer adds (removed again when they do not work)
PPA_KEYRING='/etc/apt/keyrings/exment-ondrej-php.gpg'
PPA_LIST='/etc/apt/sources.list.d/exment-ondrej-php.list'
PPA_KEY_FILE=${EXMENT_INSTALL_PPA_KEY_FILE:-}
# the PHP Exment needs: at least this (and the php_min of the release), below PHP_MAX
PHP_MIN_DEFAULT='8.3'
# the database Exment 7.4 needs (Define::DATABASE_VERSION "min"): exment:install stops below it
MARIADB_MIN='10.11'
MYSQL_MIN='8.0'
PHP_MAX='8.5'
CRON_FILE='/etc/cron.d/exment'
# how long to wait for apt / dpkg used by another program (the first boot of a cloud server)
APT_LOCK_WAIT=${EXMENT_INSTALL_APT_WAIT:-900}
DB_SECRET_FILE='/root/exment-db.txt'
SETUP_TOKEN_FILE='/root/exment-setup-token.txt'
# the file of Exment that tells its web installer has run (InstalledState::MARKER, under storage/)
INSTALLED_MARKER='app/.exment_installed'

# ------------------------------------------------------------------ options (defaults)

UI_LANG=''            # ja | en (the messages and the release)
DB_KIND='auto'        # auto | mariadb | mysql | external
DB_HOST=''
DB_PORT='3306'
DB_NAME='exment'
DB_USER='exment'
DB_CLIENT=''          # mysql | mariadb: the client (mysqldump for the backups) with --db external
APP_DIR='/var/www/exment'
DOMAIN=''
EMAIL=''
ADDRESS=''            # the address in the URL when there is no domain (detected when empty)
ADDRESS_SOURCE=''
DRY_RUN=0
NON_INTERACTIVE=0
ASSUME_YES=0
LOCK=0
MEILISEARCH=0

# ------------------------------------------------------------------ state

STEP_NO=0
STEP_TOTAL=0
CURRENT_STEP=''
DONE_STEPS=()
CHANGES=()
REMOVE_HINTS=()
REPORTED=0
HAVE_TTY=0
TMP_DIR=''

# ------------------------------------------------------------------ output

# m "english" "日本語": the text in the language of the messages
m() {
    if [ "$UI_LANG" = 'ja' ]; then
        printf '%s' "$2"
    else
        printf '%s' "$1"
    fi
}

say() {
    printf '%s\n' "$*"
}

info() {
    printf '    %s\n' "$*"
}

warn() {
    printf '\n%s %s\n\n' "$(m 'WARNING:' '注意:')" "$*"
}

begin_step() {
    STEP_NO=$((STEP_NO + 1))
    CURRENT_STEP="$(m "$1" "$2")"
    printf '\n==> [%d/%d] %s\n' "$STEP_NO" "$STEP_TOTAL" "$CURRENT_STEP"
}

end_step() {
    DONE_STEPS+=("$CURRENT_STEP")
    CURRENT_STEP=''
}

changed() {
    if [ "$DRY_RUN" = 1 ]; then
        return 0
    fi
    CHANGES+=("$1")
}

# what to remove before running this again (printed when it stops)
remove_hint() {
    REMOVE_HINTS+=("$1")
}

report_stop() {
    if [ "$REPORTED" = 1 ]; then
        return
    fi
    REPORTED=1
    say ''
    say '------------------------------------------------------------------'
    if [ -n "$CURRENT_STEP" ]; then
        say "$(m 'Stopped at:' '止まったところ:') $CURRENT_STEP"
    fi
    if [ "${#DONE_STEPS[@]}" -gt 0 ]; then
        say "$(m 'Done before it:' 'それまでに終わったこと:')"
        local s
        for s in "${DONE_STEPS[@]}"; do
            info "- $s"
        done
    else
        say "$(m 'No step was finished.' '終わった手順はありません。')"
    fi
    if [ "${#CHANGES[@]}" -gt 0 ]; then
        say "$(m 'Changed on this server:' 'このサーバーで変えたこと:')"
        local c
        for c in "${CHANGES[@]}"; do
            info "- $c"
        done
    elif [ "$DRY_RUN" = 0 ]; then
        say "$(m 'Nothing was changed on this server.' 'このサーバーは何も変えていません。')"
    fi
    if [ "${#REMOVE_HINTS[@]}" -gt 0 ]; then
        say "$(m 'Nothing was undone. To run the installer again, first remove:' '元に戻したものはありません。もう一度インストーラーを動かすときは、先に次を消してください:')"
        local h
        for h in "${REMOVE_HINTS[@]}"; do
            info "- $h"
        done
    fi
    say '------------------------------------------------------------------'
}

die() {
    printf '\n%s %s\n' "$(m 'ERROR:' 'エラー:')" "$*"
    report_stop
    exit 1
}

on_err() {
    local code=$1 line=$2 cmd=$3
    # in a subshell (a $(...)): only leave it; the shell that waits for it decides
    if [ "$BASH_SUBSHELL" -gt 0 ]; then
        exit "$code"
    fi
    trap - ERR
    printf '\n%s\n' "$(m "ERROR: a command failed (exit code $code, line $line): $cmd" "エラー: コマンドが失敗しました（終了コード $code、$line 行目）: $cmd")"
    report_stop
    exit "$code"
}

on_exit() {
    if [ -n "$TMP_DIR" ] && [ -d "$TMP_DIR" ]; then
        rm -rf -- "$TMP_DIR"
    fi
}

trap 'on_err "$?" "$LINENO" "$BASH_COMMAND"' ERR
trap on_exit EXIT

# run a command: printed, then run (only printed with --dry-run)
run() {
    printf '    $ %s\n' "$*"
    if [ "$DRY_RUN" = 1 ]; then
        return 0
    fi
    "$@"
}

# write a file that holds no secret: printed (its content too with --dry-run), then written
# write_file PATH MODE < content
write_file() {
    local path=$1 mode=$2 content
    content=$(cat)
    printf '    write %s (%s)\n' "$path" "$mode"
    if [ "$DRY_RUN" = 1 ]; then
        printf '%s\n' "$content" | sed 's/^/      | /'
        return 0
    fi
    mkdir -p -- "$(dirname -- "$path")"
    printf '%s\n' "$content" > "$path.exment-tmp"
    chmod "$mode" "$path.exment-tmp"
    mv -f -- "$path.exment-tmp" "$path"
    changed "$(m "wrote $path" "$path を書いた")"
}

# ------------------------------------------------------------------ small helpers

have() {
    command -v "$1" >/dev/null 2>&1
}

# ver_ge A B: A >= B (versions as 8.2, 8.3.1)
ver_ge() {
    [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n 1)" = "$2" ]
}

# a value of a flat JSON object (string or number), "" when it is not there
json_get() {
    local key=$1 json=$2 v
    v=$(printf '%s' "$json" | tr -d '\r\n' | sed -n 's/.*"'"$key"'"[[:space:]]*:[[:space:]]*"\{0,1\}\([^",}]*\)"\{0,1\}.*/\1/p' | head -n 1) || true
    # PHP writes "/" as "\/"
    printf '%s' "${v//\\\//\/}"
}

# 32 random letters and digits
random_token() {
    local t
    t=$(head -c 96 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c 1-32) || true
    if [ "${#t}" -lt 32 ]; then
        die "$(m 'Could not make a random password.' 'ランダムなパスワードを作れませんでした。')"
    fi
    printf '%s' "$t"
}

# set KEY=VALUE in a .env (the line replaced, or added at the end); the value is not printed
env_set() {
    local file=$1 key=$2 value=$3
    if [ "$DRY_RUN" = 1 ]; then
        return 0
    fi
    KEY="$key" VALUE="$value" awk '
        BEGIN { k = ENVIRON["KEY"]; v = ENVIRON["VALUE"]; done = 0 }
        index($0, k "=") == 1 && !done { print k "=" v; done = 1; next }
        { print }
        END { if (!done) print k "=" v }
    ' "$file" > "$file.exment-tmp"
    cat "$file.exment-tmp" > "$file"
    rm -f -- "$file.exment-tmp"
}

# the value of KEY in a .env ("" when it is empty), or $3 when the line is not there
env_get() {
    local file=$1 key=$2 def=$3 line
    line=$(grep -E "^${key}=" "$file" 2>/dev/null | head -n 1) || true
    if [ -z "$line" ]; then
        printf '%s' "$def"
        return
    fi
    line=${line#*=}
    line=${line//\"/}
    line=${line//\'/}
    line=${line%/}
    printf '%s' "${line#/}"
}

ask() {
    local prompt=$1 def=${2:-} ans=''
    if [ -n "$def" ]; then
        printf '%s [%s]: ' "$prompt" "$def"
    else
        printf '%s: ' "$prompt"
    fi
    IFS= read -r ans <&3 || ans=''
    ASKED=${ans:-$def}
}

# ------------------------------------------------------------------ services

have_systemd() {
    # a dry run prints the commands of systemd (what a server runs)
    [ "$DRY_RUN" = 1 ] || [ -d /run/systemd/system ]
}

# the key of the PPA ondrej/php into $1: a file given by hand, else the first source that
# answers (a short wait each: a network that does not reach one does not hold the install)
fetch_ppa_key() {
    local out=$1 url host
    if [ -n "$PPA_KEY_FILE" ]; then
        if [ ! -r "$PPA_KEY_FILE" ]; then
            die "$(m "EXMENT_INSTALL_PPA_KEY_FILE: $PPA_KEY_FILE cannot be read." "EXMENT_INSTALL_PPA_KEY_FILE：$PPA_KEY_FILE を読めません。")"
        fi
        run cp -- "$PPA_KEY_FILE" "$out"
        return 0
    fi
    for url in "${ONDREJ_PPA_KEY_URLS[@]}"; do
        if [ "$DRY_RUN" = 1 ]; then
            printf '    $ curl ... %s\n' "$url"
            return 0
        fi
        printf '    $ curl -fsSL --connect-timeout 15 --max-time 60 -o %s %s\n' "$out" "$url"
        if curl -fsSL --proto '=https' --tlsv1.2 --connect-timeout 15 --max-time 60 -o "$out" "$url"; then
            return 0
        fi
        host=${url#https://}
        host=${host%%/*}
        warn "$(m "The key of the PPA could not be fetched from $host." "PPA の鍵を $host から取れませんでした。")"
    done
    die "$(m "The key of the PPA ondrej/php ($ONDREJ_PPA_FINGERPRINT) could not be fetched (keyserver.ubuntu.com). Fetch it on another computer (e.g. curl -o ondrej.asc 'https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$ONDREJ_PPA_FINGERPRINT'), copy it here and run again with EXMENT_INSTALL_PPA_KEY_FILE=<file> (its fingerprint is checked). Nothing of the PPA was added." "PPA ondrej/php の鍵（$ONDREJ_PPA_FINGERPRINT）を取れませんでした（keyserver.ubuntu.com）。ほかのパソコンで取り（例: curl -o ondrej.asc 'https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$ONDREJ_PPA_FINGERPRINT'）、このサーバーに写してから EXMENT_INSTALL_PPA_KEY_FILE=<ファイル> を付けて、もう一度動かしてください（指紋を確かめます）。PPA はまだ何も足していません。")"
}

# the lock files of apt / dpkg, and the list of the locks of the kernel (both for the tests)
APT_LOCK_FILES=${EXMENT_INSTALL_APT_LOCK_FILES:-/var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock}
PROC_LOCKS=${EXMENT_INSTALL_PROC_LOCKS:-/proc/locks}

# the programs that hold the lock of apt / dpkg now (at the first boot of a cloud server:
# cloud-init, unattended-upgrades): the locks of the kernel on the lock files (dpkg takes fcntl
# locks, which flock cannot see; /proc/locks needs no tool). Not the names of the programs: a
# program that only waits (unattended-upgrade-shutdown --wait-for-signal, packagekitd) runs all
# the time and holds nothing, and /proc/<pid>/comm cuts the names at 15 letters.
apt_lock_holders() {
    local file inode out='' line pid dev name seen=' '
    [ -r "$PROC_LOCKS" ] || return 0
    for file in $APT_LOCK_FILES; do
        [ -e "$file" ] || continue
        inode=$(stat -c %i "$file" 2>/dev/null) || continue
        while IFS= read -r line; do
            # a lock waited for ("->") is not held
            case "$line" in *'->'*) continue ;; esac
            # 1: POSIX  ADVISORY  WRITE 1234 08:01:262401 0 EOF
            set -f
            # shellcheck disable=SC2086 # split into its fields on purpose
            set -- $line
            set +f
            pid=${5:-}
            dev=${6:-}
            case "$dev" in
                *:"$inode") ;;
                *) continue ;;
            esac
            case "$seen" in *" $pid "*) continue ;; esac
            seen="$seen$pid "
            # (the program may have ended meanwhile: no name, never a stop of the script)
            name=$( (tr '\0' ' ' <"/proc/$pid/cmdline") 2>/dev/null | cut -d' ' -f1) || name=''
            out="$out ${name##*/}($pid)"
        done <"$PROC_LOCKS"
    done
    printf '%s' "${out# }"
}

# wait until apt / dpkg is free (at most APT_LOCK_WAIT seconds), then go on
wait_for_apt() {
    if [ "$DRY_RUN" = 1 ] || [ "$OS_FAMILY" != 'debian' ]; then
        return 0
    fi
    local waited=0 holders
    holders=$(apt_lock_holders)
    while [ -n "$holders" ]; do
        if [ "$waited" -ge "$APT_LOCK_WAIT" ]; then
            die "$(m "apt / dpkg is still locked after $APT_LOCK_WAIT seconds by: $holders. See what it does (ps -fp <pid>): let it finish, or stop it if it hangs, then run this again (EXMENT_INSTALL_APT_WAIT=<seconds> waits longer)." "$APT_LOCK_WAIT 秒待っても、apt / dpkg のロックを次のプログラムが持っています：$holders。何をしているかを確かめ（ps -fp <番号>）、終わるのを待つか、止まっていれば止めてから、もう一度動かしてください（EXMENT_INSTALL_APT_WAIT=<秒> で長く待てます）。")"
        fi
        if [ $((waited % 30)) = 0 ]; then
            info "$(m "waiting for apt / dpkg ($holders): the updates of the system at the first boot... ($waited s)" "apt / dpkg の終わりを待っています（$holders）。最初の起動のシステムの更新です…（$waited 秒）")"
        fi
        sleep 5
        waited=$((waited + 5))
        holders=$(apt_lock_holders)
    done
}

# apt-get, after the lock is free, and waiting for it (DPkg::Lock::Timeout) if another one takes it
apt_get() {
    wait_for_apt
    run apt-get -o "DPkg::Lock::Timeout=$APT_LOCK_WAIT" "$@"
}

# start a service now and at boot (without systemd, as in a container: start it now only)
svc_start() {
    local name=$1
    if have_systemd; then
        run systemctl enable --now "$name"
    elif have service; then
        run service "$name" start
    else
        die "$(m "Cannot start $name: systemd (or the service command) is needed." "$name を起動できません。systemd（か service コマンド）が要ります。")"
    fi
}

svc_restart() {
    local name=$1
    if have_systemd; then
        run systemctl enable "$name"
        run systemctl restart "$name"
    elif have service; then
        run service "$name" restart
    else
        die "$(m "Cannot start $name: systemd (or the service command) is needed." "$name を起動できません。systemd（か service コマンド）が要ります。")"
    fi
}

svc_reload() {
    local name=$1
    if have_systemd; then
        run systemctl reload "$name"
    else
        run service "$name" reload
    fi
}

# ------------------------------------------------------------------ help and options

usage() {
    if [ "$UI_LANG" = 'ja' ]; then
        cat <<'EOF'
Exment のインストーラー（Linux サーバー用）

使い方:
  curl -fsSL https://exment.net/downloads/install.sh | sudo bash -s -- [オプション]
  sudo bash install.sh [オプション]

オプション:
  --domain NAME          このサーバーのドメイン。Let's Encrypt で HTTPS にします（--email も要ります）
  --email ADDRESS        Let's Encrypt に知らせるメールアドレス
  --address ADDRESS      ドメインがないときに URL に使うアドレス（ふだんは自動で見つけます）
  --lang ja|en           メッセージとリリースの言語（ふだんは LANG から）
  --db mariadb|mysql|external
                         データベース。mariadb / mysql はこのサーバーに入れます。
                         external は、ほかのサーバーのデータベースを使います（作ってあること）
  --db-host HOST         external のときのホスト
  --db-client mysql|mariadb
                         external のとき、入れるクライアント（バックアップの mysqldump。mysql が標準）。
                         データベースのサーバーの種類に合わせてください
  --db-port PORT         ポート（3306）
  --db-name NAME         データベースの名前（exment）
  --db-user USER         データベースのユーザー（exment）
  --dir PATH             Exment を置くフォルダー（/var/www/exment）
  --dry-run              何をするかを出すだけで、何も変えません
  --non-interactive      何も聞きません（足りないオプションはエラーにします）
  --yes                  「続けますか」を聞きません
  --lock                 Web インストーラーのあとに: .env を 640 に、コードを php-fpm から書けないようにし、
                         セットアップ用のトークンを消します
  --meilisearch          --lock といっしょに: 全文検索の Meilisearch（v1.10.3、sha256 を確かめる）を
                         このサーバーに入れ、Exment をそれに合わせます（キューのワーカーも）。
                         付けないときは、端末で入れるかを聞きます
  --help                 この説明
  --version              インストーラーの版
EOF
    else
        cat <<'EOF'
Exment installer for Linux servers

Usage:
  curl -fsSL https://exment.net/downloads/install.sh | sudo bash -s -- [options]
  sudo bash install.sh [options]

Options:
  --domain NAME          the domain of this server: HTTPS with Let's Encrypt (needs --email)
  --email ADDRESS        the e-mail address for Let's Encrypt
  --address ADDRESS      without a domain, the address in the URL (detected when not given)
  --lang ja|en           the language of the messages and of the release (from LANG when not given)
  --db mariadb|mysql|external
                         the database: mariadb / mysql are installed on this server;
                         external uses a database on another server (made beforehand)
  --db-host HOST         the host, with --db external
  --db-client mysql|mariadb
                         with --db external, the client installed (mysqldump for the backups;
                         mysql by default): the kind of the database server
  --db-port PORT         the port (3306)
  --db-name NAME         the name of the database (exment)
  --db-user USER         the user of the database (exment)
  --dir PATH             the folder of Exment (/var/www/exment)
  --dry-run              print the plan only; change nothing
  --non-interactive      ask nothing (a missing option is an error)
  --yes                  do not ask "continue?"
  --lock                 after the web installer: .env 640, the code not writable by php-fpm,
                         the setup token deleted
  --meilisearch          with --lock: install Meilisearch for the full-text search on this server
                         (v1.10.3, its sha256 checked) and set Exment up for it (with the queue worker);
                         without it, --lock asks on a terminal
  --help                 this text
  --version              the version of the installer
EOF
    fi
}

need_value() {
    if [ $# -lt 2 ] || [ -z "$2" ] || [ "${2#--}" != "$2" ]; then
        die "$(m "$1 needs a value." "$1 には値が要ります。")"
    fi
}

parse_args() {
    while [ $# -gt 0 ]; do
        local opt=$1 val=''
        case "$opt" in
            --*=*)
                val=${opt#*=}
                opt=${opt%%=*}
                set -- "$opt" "$val" "${@:2}"
                ;;
        esac
        case "$1" in
            --domain) need_value "$@"; DOMAIN=$2; shift 2 ;;
            --email) need_value "$@"; EMAIL=$2; shift 2 ;;
            --address) need_value "$@"; ADDRESS=$2; shift 2 ;;
            --lang) need_value "$@"; UI_LANG=$2; shift 2 ;;
            --db) need_value "$@"; DB_KIND=$2; shift 2 ;;
            --db-host) need_value "$@"; DB_HOST=$2; shift 2 ;;
            --db-port) need_value "$@"; DB_PORT=$2; shift 2 ;;
            --db-name) need_value "$@"; DB_NAME=$2; shift 2 ;;
            --db-user) need_value "$@"; DB_USER=$2; shift 2 ;;
            --db-client) need_value "$@"; DB_CLIENT=$2; shift 2 ;;
            --dir) need_value "$@"; APP_DIR=$2; shift 2 ;;
            --dry-run) DRY_RUN=1; shift ;;
            --non-interactive) NON_INTERACTIVE=1; ASSUME_YES=1; shift ;;
            --yes|-y) ASSUME_YES=1; shift ;;
            --lock) LOCK=1; shift ;;
            --meilisearch) MEILISEARCH=1; shift ;;
            --help|-h) SHOW_HELP=1; shift ;;
            --version) SHOW_VERSION=1; shift ;;
            *) die "$(m "Unknown option: $1 (see --help)" "知らないオプションです: $1（--help をご覧ください）")" ;;
        esac
    done
}

# ------------------------------------------------------------------ the server

OS_FAMILY=''     # debian | rhel
OS_ID=''
OS_VERSION=''
OS_NAME=''
OS_CODENAME=''

detect_os() {
    if [ ! -r /etc/os-release ]; then
        die "$(m 'This is not a supported Linux (/etc/os-release is missing).' '対応している Linux ではありません（/etc/os-release がありません）。')"
    fi
    local ID='' VERSION_ID='' PRETTY_NAME='' VERSION_CODENAME='' ID_LIKE=''
    # shellcheck disable=SC1091
    . /etc/os-release
    OS_ID=$ID
    OS_VERSION=$VERSION_ID
    OS_NAME=${PRETTY_NAME:-$ID $VERSION_ID}
    OS_CODENAME=${VERSION_CODENAME:-}
    case "$ID" in
        ubuntu)
            case "$VERSION_ID" in
                22.04|24.04) OS_FAMILY='debian' ;;
            esac
            ;;
        rocky|almalinux|rhel|centos|ol)
            case "$VERSION_ID" in
                9|9.*) OS_FAMILY='rhel' ;;
            esac
            ;;
        *)
            case " $ID_LIKE " in
                *' rhel '*)
                    case "$VERSION_ID" in
                        9|9.*) OS_FAMILY='rhel' ;;
                    esac
                    ;;
            esac
            ;;
    esac
    if [ -z "$OS_FAMILY" ]; then
        die "$(m "$OS_NAME is not supported. Supported: Ubuntu 22.04 / 24.04, Rocky Linux 9, AlmaLinux 9, RHEL 9." "$OS_NAME には対応していません。対応しているのは Ubuntu 22.04 / 24.04、Rocky Linux 9、AlmaLinux 9、RHEL 9 です。")"
    fi
}

# the names that differ between the two families
PHP_VER=''
PHP_BIN=''
FPM_SERVICE=''
FPM_POOL=''
FPM_SOCK=''
WEB_USER=''
WEB_GROUP=''
NGINX_GROUP=''
NGINX_CONF=''
NGINX_LINK=''
CRON_SERVICE=''
DB_SERVICE=''
NEED_PHP_REPO=0

set_names() {
    if [ "$OS_FAMILY" = 'debian' ]; then
        PHP_VER='8.3'
        if [ "$OS_VERSION" = '22.04' ]; then
            NEED_PHP_REPO=1
        fi
        PHP_BIN="/usr/bin/php$PHP_VER"
        FPM_SERVICE="php$PHP_VER-fpm"
        FPM_POOL="/etc/php/$PHP_VER/fpm/pool.d/exment.conf"
        FPM_SOCK='/run/php/exment.sock'
        WEB_USER='www-data'
        WEB_GROUP='www-data'
        NGINX_GROUP='www-data'
        NGINX_CONF='/etc/nginx/sites-available/exment.conf'
        NGINX_LINK='/etc/nginx/sites-enabled/exment.conf'
        CRON_SERVICE='cron'
    else
        # the version comes from the module streams of the server (8.3 or 8.2)
        PHP_VER=''
        PHP_BIN='/usr/bin/php'
        FPM_SERVICE='php-fpm'
        FPM_POOL='/etc/php-fpm.d/exment.conf'
        FPM_SOCK='/run/php-fpm/exment.sock'
        WEB_USER='apache'
        WEB_GROUP='apache'
        NGINX_GROUP='nginx'
        NGINX_CONF='/etc/nginx/conf.d/exment.conf'
        NGINX_LINK=''
        CRON_SERVICE='crond'
    fi
}

pkg_installed() {
    if [ "$OS_FAMILY" = 'debian' ]; then
        [ "$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)" = 'install ok installed' ]
    else
        rpm -q "$1" >/dev/null 2>&1
    fi
}

# the database server there before this run: mariadb | mysql | ""
existing_db_server() {
    if pkg_installed mariadb-server; then
        printf 'mariadb'
    elif pkg_installed mysql-server; then
        printf 'mysql'
    elif have mariadbd || have mysqld || [ -x /usr/sbin/mysqld ] || [ -x /usr/sbin/mariadbd ] || [ -x /usr/libexec/mysqld ]; then
        printf 'other'
    fi
}

# the version in the output of "mariadbd --version" / "mysqld --version" / "mysql --version"
# ("mariadbd  Ver 10.6.16-MariaDB-0ubuntu0.22.04.1 for ...", "mysqld  Ver 8.0.36-0ubuntu0.22.04.1
# for ..."; the client: "mysql  Ver 15.1 Distrib 10.5.22-MariaDB, ..."): "" when none is found
db_version_from() {
    local text=$1
    if [[ "$text" =~ Distrib[[:space:]]+([0-9]+\.[0-9]+(\.[0-9]+)?) ]]; then
        printf '%s' "${BASH_REMATCH[1]}"
    elif [[ "$text" =~ Ver[[:space:]]+([0-9]+\.[0-9]+(\.[0-9]+)?) ]]; then
        printf '%s' "${BASH_REMATCH[1]}"
    fi
}

# the version of the database server there before this run: "" when it cannot be read
existing_db_version() {
    local bin out
    for bin in mariadbd /usr/sbin/mariadbd mysqld /usr/sbin/mysqld /usr/libexec/mysqld; do
        if have "$bin" || [ -x "$bin" ]; then
            out=$("$bin" --version 2>/dev/null) || out=''
            if [ -n "$out" ]; then
                db_version_from "$out"
                return 0
            fi
        fi
    done
}

# stops when the version of the database is older than Exment needs (before anything is changed)
check_db_version() {
    local kind=$1 version=$2 min name
    if [ "$kind" = 'mariadb' ]; then
        min=$MARIADB_MIN
        name='MariaDB'
    else
        min=$MYSQL_MIN
        name='MySQL'
    fi
    if [ -n "$version" ] && ! ver_ge "$version" "$min"; then
        die "$(m "This server has $name $version: Exment 7.4 needs $name $min or later. Nothing was changed. Update the database server, or use --db external with a database of a supported version." "このサーバーの $name は $version です。Exment 7.4 には $name $min 以上が要ります。何も変えていません。データベースのサーバーを新しくするか、対応する版のデータベースを --db external で使ってください。")"
    fi
}

# the public IPv4 of this server from the metadata of the cloud (only the link-local address of
# the metadata service is asked, with a short timeout): EC2 (IMDSv2), then Azure; "" when none
cloud_public_ip() {
    if ! have curl; then
        return 0
    fi
    local imds='http://169.254.169.254' token ip=''
    token=$(curl -s --noproxy '*' --max-time 2 -X PUT -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' "$imds/latest/api/token" 2>/dev/null) || token=''
    if [ -n "$token" ] && [[ "$token" != *'<'* ]]; then
        ip=$(curl -s -f --noproxy '*' --max-time 2 -H "X-aws-ec2-metadata-token: $token" "$imds/latest/meta-data/public-ipv4" 2>/dev/null) || ip=''
        if [[ "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
            ADDRESS_SOURCE='EC2'
            printf '%s' "$ip"
            return 0
        fi
    fi
    ip=$(curl -s -f --noproxy '*' --max-time 2 -H 'Metadata: true' "$imds/metadata/instance/network/interface/0/ipv4/ipAddress/0/publicIpAddress?api-version=2021-02-01&format=text" 2>/dev/null) || ip=''
    if [[ "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
        ADDRESS_SOURCE='Azure'
        printf '%s' "$ip"
    fi
    return 0
}

is_private_ipv4() {
    [[ "$1" =~ ^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|127\.|169\.254\.) ]]
}

# the address in the URL without --address: the public IP of the cloud, else the local one
choose_address() {
    ADDRESS_SOURCE=''
    local tmp
    tmp=$(mktemp)
    # ADDRESS_SOURCE is set in a subshell: it comes back through the file
    ( cloud_public_ip > "$tmp.ip"; printf '%s' "$ADDRESS_SOURCE" > "$tmp" ) || true
    ADDRESS=$(cat "$tmp.ip" 2>/dev/null || true)
    ADDRESS_SOURCE=$(cat "$tmp" 2>/dev/null || true)
    rm -f -- "$tmp" "$tmp.ip"
    if [ -n "$ADDRESS" ]; then
        info "$(m "Address: $ADDRESS, the public IP from the metadata of $ADDRESS_SOURCE (--address to choose another)." "アドレス: $ADDRESS（$ADDRESS_SOURCE のメタデータの公開 IP。ほかにするときは --address）。")"
        return 0
    fi
    ADDRESS=$(detect_address)
    if is_private_ipv4 "$ADDRESS"; then
        warn "$(m "No public IP was found: the private address $ADDRESS of this server is used in the URL. When Exment is opened from outside (through NAT, a load balancer), give that address with --address." "公開 IP が見つかりませんでした。URL には、このサーバーのプライベートなアドレス $ADDRESS を使います。外から（NAT やロードバランサーごしに）開くときは、そのアドレスを --address で指定してください。")"
    else
        info "$(m "Address: $ADDRESS (of this server; --address to choose another)." "アドレス: $ADDRESS（このサーバーのもの。ほかにするときは --address）。")"
    fi
}

detect_address() {
    local a=''
    if have ip; then
        # no packet is sent: only the route is looked up
        a=$(ip -4 route get 192.0.2.1 2>/dev/null | awk '{ for (i = 1; i < NF; i++) if ($i == "src") { print $(i + 1); exit } }') || a=''
    fi
    if [ -z "$a" ] && have hostname; then
        a=$(hostname -I 2>/dev/null | awk '{ print $1 }') || a=''
    fi
    printf '%s' "${a:-127.0.0.1}"
}

# ------------------------------------------------------------------ checks of the options

validate_options() {
    case "$UI_LANG" in
        ja|en) ;;
        *) UI_LANG='en'; die "--lang: ja | en" ;;
    esac
    case "$DB_KIND" in
        auto|mariadb|mysql|external) ;;
        *) die "$(m '--db: mariadb | mysql | external' '--db には mariadb / mysql / external を指定してください。')" ;;
    esac
    # a folder of its own, not a folder of the system
    case "$APP_DIR" in
        *[!A-Za-z0-9._/-]*|*/../*|*/..|*/./*|*//*) die "$(m "--dir: use letters, digits and . _ - / only: $APP_DIR" "--dir には英数字と . _ - / だけを使ってください: $APP_DIR")" ;;
    esac
    APP_DIR=${APP_DIR%/}
    case "$APP_DIR" in
        /*/*) ;;
        *) die "$(m "--dir must be a folder of its own, two levels or more under /: $APP_DIR" "--dir は / の下 2 段以上の、専用のフォルダーにしてください: $APP_DIR")" ;;
    esac
    case "$APP_DIR" in
        /bin/*|/boot/*|/dev/*|/etc/*|/lib/*|/lib64/*|/proc/*|/run/*|/sbin/*|/sys/*|/tmp/*|/usr/bin/*|/usr/lib/*|/usr/sbin/*|/var/lib/*|/var/log/*|/var/tmp/*|/root/*)
            die "$(m "--dir is inside a folder of the system: $APP_DIR" "--dir がシステムのフォルダーの中です: $APP_DIR")" ;;
    esac
    if [ -n "$DOMAIN" ]; then
        DOMAIN=$(printf '%s' "$DOMAIN" | tr '[:upper:]' '[:lower:]')
        if ! [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then
            die "$(m "--domain is not a domain name: $DOMAIN" "--domain がドメイン名ではありません: $DOMAIN")"
        fi
    fi
    if [ -n "$EMAIL" ] && ! [[ "$EMAIL" =~ ^[A-Za-z0-9._%+-]+@([A-Za-z0-9-]+\.)+[A-Za-z]{2,63}$ ]]; then
        die "$(m "--email is not an e-mail address: $EMAIL" "--email がメールアドレスではありません: $EMAIL")"
    fi
    if [ -n "$ADDRESS" ] && ! [[ "$ADDRESS" =~ ^[A-Za-z0-9.:-]+$ ]]; then
        die "$(m "--address is not an address: $ADDRESS" "--address がアドレスではありません: $ADDRESS")"
    fi
    if ! [[ "$DB_NAME" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then
        die "$(m '--db-name: letters, digits and _ only' '--db-name には英数字と _ だけを使ってください。')"
    fi
    if ! [[ "$DB_USER" =~ ^[A-Za-z0-9_]{1,32}$ ]]; then
        die "$(m '--db-user: letters, digits and _ only (32 at most)' '--db-user には英数字と _ だけを使ってください（32 文字まで）。')"
    fi
    if ! [[ "$DB_PORT" =~ ^[0-9]{1,5}$ ]] || [ "$DB_PORT" -lt 1 ] || [ "$DB_PORT" -gt 65535 ]; then
        die "$(m "--db-port is not a port: $DB_PORT" "--db-port がポート番号ではありません: $DB_PORT")"
    fi
    if [ -n "$DB_HOST" ] && ! [[ "$DB_HOST" =~ ^[A-Za-z0-9.:_-]+$ ]]; then
        die "$(m "--db-host is not a host: $DB_HOST" "--db-host がホスト名ではありません: $DB_HOST")"
    fi
}

# the database: the one asked, or on its own the one of the server (MariaDB 10.11 or later where
# the distribution has it; Ubuntu 22.04 has 10.6, so MySQL 8.0 there). Exment 7.4 needs MariaDB
# 10.11 / MySQL 8.0: an older one stops the run here, before anything is changed.
choose_db() {
    local existing
    existing=$(existing_db_server) || existing=''
    if [ "$DB_KIND" = 'auto' ]; then
        case "$existing" in
            mariadb|mysql) DB_KIND=$existing ;;
            other) die "$(m 'A database server is there, but not from the packages of the distribution. Use --db external with a database made beforehand.' 'データベースのサーバーがありますが、ディストリビューションのパッケージではありません。データベースを作ってから --db external を使ってください。')" ;;
            *)
                if [ "$OS_FAMILY" = 'debian' ] && [ "$OS_VERSION" = '22.04' ]; then
                    DB_KIND='mysql'
                else
                    DB_KIND='mariadb'
                fi
                ;;
        esac
    elif [ "$DB_KIND" != 'external' ] && [ -n "$existing" ] && [ "$existing" != "$DB_KIND" ]; then
        die "$(m "--db $DB_KIND was given, but this server has $existing. Use --db $existing, or --db external." "--db $DB_KIND が指定されましたが、このサーバーには $existing があります。--db $existing か --db external を使ってください。")"
    fi
    DB_SERVER_WAS_THERE=0
    if [ "$DB_KIND" != 'external' ] && [ -n "$existing" ]; then
        DB_SERVER_WAS_THERE=1
    fi
    if [ "$DB_SERVER_WAS_THERE" = 1 ]; then
        check_db_version "$DB_KIND" "$(existing_db_version)"
    elif [ "$DB_KIND" = 'mariadb' ] && [ "$OS_FAMILY" = 'debian' ] && [ "$OS_VERSION" = '22.04' ]; then
        die "$(m "Ubuntu 22.04 has MariaDB 10.6: Exment 7.4 needs MariaDB $MARIADB_MIN or later. Nothing was changed. Use --db mysql (MySQL 8.0, the default here), or --db external." "Ubuntu 22.04 の MariaDB は 10.6 です。Exment 7.4 には MariaDB $MARIADB_MIN 以上が要ります。何も変えていません。--db mysql（MySQL 8.0。ここでの標準）か --db external を使ってください。")"
    fi
    if [ "$DB_KIND" = 'mariadb' ]; then
        DB_SERVICE='mariadb'
    elif [ "$DB_KIND" = 'mysql' ]; then
        if [ "$OS_FAMILY" = 'debian' ]; then
            DB_SERVICE='mysql'
        else
            DB_SERVICE='mysqld'
        fi
    fi
    if [ "$DB_KIND" = 'external' ]; then
        DB_CLIENT=${DB_CLIENT:-mysql}
        DB_CONNECTION=$DB_CLIENT
    else
        DB_CONNECTION=$DB_KIND
        DB_HOST='127.0.0.1'
        DB_PORT='3306'
    fi
}

ask_missing() {
    if [ "$HAVE_TTY" = 1 ] && [ "$NON_INTERACTIVE" = 0 ]; then
        if [ -z "$DOMAIN" ]; then
            ask "$(m 'Domain of this server, for HTTPS (empty: http on the IP address)' 'このサーバーのドメイン（HTTPS にします。空のときは IP アドレスで http）')" ''
            DOMAIN=$ASKED
        fi
        if [ -n "$DOMAIN" ] && [ -z "$EMAIL" ]; then
            ask "$(m "E-mail address for Let's Encrypt" "Let's Encrypt に知らせるメールアドレス")" ''
            EMAIL=$ASKED
        fi
        if [ "$DB_KIND" = 'external' ]; then
            if [ -z "$DB_HOST" ]; then
                ask "$(m 'Host of the database' 'データベースのホスト')" ''
                DB_HOST=$ASKED
            fi
            ask "$(m 'Port of the database' 'データベースのポート')" "$DB_PORT"
            DB_PORT=$ASKED
            ask "$(m 'Name of the database' 'データベースの名前')" "$DB_NAME"
            DB_NAME=$ASKED
            ask "$(m 'User of the database' 'データベースのユーザー')" "$DB_USER"
            DB_USER=$ASKED
        fi
    fi
    if [ -n "$DOMAIN" ] && [ -z "$EMAIL" ]; then
        die "$(m "--domain needs --email (Let's Encrypt sends the notices of the certificate there)." "--domain には --email も要ります（Let's Encrypt が証明書の知らせを送ります）。")"
    fi
    if [ -n "$EMAIL" ] && [ -z "$DOMAIN" ]; then
        die "$(m '--email is for --domain.' '--email は --domain といっしょに使います。')"
    fi
    if [ "$DB_KIND" = 'external' ] && [ -z "$DB_HOST" ]; then
        die "$(m '--db external needs --db-host.' '--db external には --db-host が要ります。')"
    fi
    # the answers are checked like the options
    validate_options
}

# ------------------------------------------------------------------ checks before any change

# RHEL: whether the module stream mariadb:10.11 is offered (reads the list; changes nothing)
mariadb_stream_offered() {
    local mstreams
    mstreams=$(dnf -q module list mariadb 2>/dev/null | awk '$1 == "mariadb" { print $2 }' | tr '\n' ' ') || mstreams=''
    [[ " $mstreams " == *" $MARIADB_MIN "* ]]
}

preflight() {
    begin_step 'Check this server (nothing is changed)' 'このサーバーを確かめる（何も変えません）'
    info "$(m 'Server:' 'サーバー:') $OS_NAME"
    if [ "$(id -u)" != 0 ]; then
        if [ "$DRY_RUN" = 1 ]; then
            info "$(m '(not root: fine for --dry-run; the real run needs sudo)' '（root ではありません。--dry-run はこのままで動きます。本番は sudo が要ります）')"
        else
            die "$(m 'Run it as root: sudo bash install.sh' 'root で動かしてください: sudo bash install.sh')"
        fi
    fi
    local problems=()
    if [ -e "$APP_DIR" ] && [ ! -d "$APP_DIR" ]; then
        problems+=("$(m "$APP_DIR is there and is not a folder." "$APP_DIR がありますが、フォルダーではありません。")")
    elif [ -d "$APP_DIR" ] && [ -n "$(ls -A -- "$APP_DIR" 2>/dev/null || true)" ]; then
        if [ -e "$APP_DIR/artisan" ] || [ -e "$APP_DIR/.env" ]; then
            problems+=("$(m "Exment (or another Laravel app) is already in $APP_DIR. Update it with the update of Exment instead; this installer does not write over it." "$APP_DIR には、もう Exment（かほかの Laravel のアプリ）があります。Exment のアップデートを使ってください。このインストーラーは上書きしません。")")
        else
            problems+=("$(m "$APP_DIR is not empty. Choose another folder with --dir." "$APP_DIR が空ではありません。--dir でほかのフォルダーを選んでください。")")
        fi
    fi
    local f
    for f in "$NGINX_CONF" "$NGINX_LINK" "$CRON_FILE"; do
        if [ -n "$f" ] && { [ -e "$f" ] || [ -L "$f" ]; }; then
            problems+=("$(m "$f is already there (from an Exment installed before?)." "$f がもうあります（前に入れた Exment のもの？）。")")
        fi
    done
    if [ -e "$FPM_POOL" ]; then
        problems+=("$(m "$FPM_POOL is already there (from an Exment installed before?)." "$FPM_POOL がもうあります（前に入れた Exment のもの？）。")")
    fi
    if [ -e "$SETUP_TOKEN_FILE" ]; then
        problems+=("$(m "$SETUP_TOKEN_FILE is already there (from an Exment installed before?)." "$SETUP_TOKEN_FILE がもうあります（前に入れた Exment のもの？）。")")
    fi
    if [ "$DB_KIND" != 'external' ] && [ -e "$DB_SECRET_FILE" ]; then
        problems+=("$(m "$DB_SECRET_FILE is already there (from an Exment installed before?)." "$DB_SECRET_FILE がもうあります（前に入れた Exment のもの？）。")")
    fi
    # RHEL 9: MariaDB 10.11 is a module stream (9.4 or later); the default stream (10.5) is too old
    if [ "$DRY_RUN" = 0 ] && [ "$OS_FAMILY" = 'rhel' ] && [ "$DB_KIND" = 'mariadb' ] && [ "$DB_SERVER_WAS_THERE" = 0 ] && ! mariadb_stream_offered; then
        problems+=("$(m "MariaDB $MARIADB_MIN is not offered here (dnf module list mariadb), and Exment 7.4 needs it. Use --db mysql (MySQL 8.0), or --db external." "ここには MariaDB $MARIADB_MIN がありません（dnf module list mariadb）。Exment 7.4 には必要です。--db mysql（MySQL 8.0）か --db external を使ってください。")")
    fi
    # port 80: another web server (as Apache) would stop nginx from starting
    if have ss; then
        local listeners
        listeners=$(ss -Hltnp 'sport = :80' 2>/dev/null || true)
        if [ -n "$listeners" ] && ! grep -q 'nginx' <<<"$listeners"; then
            problems+=("$(m "Another program than nginx listens on port 80: $(printf '%s' "$listeners" | head -n 1)" "nginx でないプログラムがポート 80 を使っています: $(printf '%s' "$listeners" | head -n 1)")")
        fi
    fi
    if [ "${#problems[@]}" -gt 0 ]; then
        local p
        for p in "${problems[@]}"; do
            info "- $p"
        done
        die "$(m 'Nothing was changed. Solve the above, then run it again.' '何も変えていません。上のことを直してから、もう一度動かしてください。')"
    fi
    # memory and disk: only warnings
    local mem_kb disk_kb parent
    mem_kb=$(awk '/^MemTotal:/ { print $2 }' /proc/meminfo 2>/dev/null || true)
    if [ -n "$mem_kb" ] && [ "$mem_kb" -lt 1500000 ]; then
        warn "$(m "This server has $((mem_kb / 1024)) MB of memory. Exment with a database on the same server needs 2 GB or more." "このサーバーのメモリーは $((mem_kb / 1024)) MB です。データベースも同じサーバーに置くときは、2 GB 以上がおすすめです。")"
    fi
    parent=$(dirname -- "$APP_DIR")
    while [ ! -d "$parent" ]; do
        parent=$(dirname -- "$parent")
    done
    disk_kb=$(df -Pk -- "$parent" 2>/dev/null | awk 'NR == 2 { print $4 }' || true)
    if [ -n "$disk_kb" ] && [ "$disk_kb" -lt 3000000 ]; then
        warn "$(m "Only $((disk_kb / 1024)) MB are free in $parent. 3 GB or more are needed." "$parent の空きは $((disk_kb / 1024)) MB です。3 GB 以上が要ります。")"
    fi
    if [ -n "$DOMAIN" ]; then
        local resolved
        resolved=$(getent ahosts "$DOMAIN" 2>/dev/null | awk '{ print $1 }' | sort -u | tr '\n' ' ' || true)
        if [ -z "$resolved" ]; then
            warn "$(m "$DOMAIN does not resolve yet. Let's Encrypt needs it to point to this server." "$DOMAIN がまだ名前解決できません。Let's Encrypt には、このサーバーを指している必要があります。")"
        else
            info "$DOMAIN -> $resolved"
        fi
    fi
    if [ -z "$DOMAIN" ] && [ -z "$ADDRESS" ]; then
        choose_address
    fi
    info "$(m 'Fine: nothing of Exment is there yet.' '大丈夫です。Exment のものは、まだありません。')"
    end_step
}

# ------------------------------------------------------------------ the release

MANIFEST_URL=''
REL_VERSION=''
REL_URL=''
REL_SHA256=''
REL_SIZE=''
REL_PHP_MIN=''

fetch_manifest() {
    begin_step 'Read the release information from exment.net' 'exment.net からリリースの情報を読む'
    MANIFEST_URL=${MANIFEST_URL_TEMPLATE//%s/$UI_LANG}
    info "$MANIFEST_URL"
    if ! have curl; then
        if [ "$DRY_RUN" = 1 ]; then
            info "$(m '(curl is not there yet: it is installed in the real run, then the release is read)' '（curl がまだありません。本番では curl を入れてから読みます）')"
            REL_VERSION='(latest)'
            REL_PHP_MIN=$PHP_MIN_DEFAULT
            end_step
            return
        fi
        die "$(m 'curl is needed.' 'curl が要ります。')"
    fi
    local json
    if ! json=$(curl -fsSL --proto '=https' --tlsv1.2 --max-time 60 --max-filesize 65536 "$MANIFEST_URL"); then
        if [ "$DRY_RUN" = 1 ]; then
            warn "$(m "Could not read $MANIFEST_URL (the real run stops here)." "$MANIFEST_URL を読めませんでした（本番ではここで止まります）。")"
            REL_VERSION='(latest)'
            REL_PHP_MIN=$PHP_MIN_DEFAULT
            end_step
            return
        fi
        die "$(m "Could not read $MANIFEST_URL. Is the network to exment.net open?" "$MANIFEST_URL を読めませんでした。exment.net へつながりますか。")"
    fi
    REL_VERSION=$(json_get version "$json")
    REL_URL=$(json_get url "$json")
    REL_SHA256=$(json_get sha256 "$json")
    REL_SIZE=$(json_get size "$json")
    REL_PHP_MIN=$(json_get php_min "$json")
    local bad=''
    [[ "$REL_VERSION" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]] || bad='version'
    [[ "$REL_SHA256" =~ ^[0-9a-f]{64}$ ]] || bad='sha256'
    [[ "$REL_URL" =~ ^https://${RELEASE_HOST//./\\.}/[A-Za-z0-9._/-]+\.zip$ ]] || bad='url'
    if ! [[ "$REL_SIZE" =~ ^[0-9]+$ ]] || [ "$REL_SIZE" -lt 1048576 ] || [ "$REL_SIZE" -gt 1073741824 ]; then
        bad='size'
    fi
    if [ -z "$REL_PHP_MIN" ]; then
        REL_PHP_MIN=$PHP_MIN_DEFAULT
    fi
    [[ "$REL_PHP_MIN" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || bad='php_min'
    if [ -n "$bad" ]; then
        die "$(m "The release information cannot be used ($bad)." "リリースの情報が使えません（$bad）。")"
    fi
    if ver_ge "$PHP_MIN_DEFAULT" "$REL_PHP_MIN"; then
        REL_PHP_MIN=$PHP_MIN_DEFAULT
    fi
    if [ -n "$PHP_VER" ] && ! ver_ge "$PHP_VER" "$REL_PHP_MIN"; then
        die "$(m "Exment $REL_VERSION needs PHP $REL_PHP_MIN; this installer would install PHP $PHP_VER. Use a newer version of this installer." "Exment $REL_VERSION には PHP $REL_PHP_MIN が要りますが、このインストーラーが入れるのは PHP $PHP_VER です。新しいインストーラーを使ってください。")"
    fi
    info "Exment $REL_VERSION (PHP $REL_PHP_MIN+, $((REL_SIZE / 1048576)) MB, sha256 $REL_SHA256)"
    end_step
}

# ------------------------------------------------------------------ the plan

print_plan() {
    local web url db
    if [ -n "$DOMAIN" ]; then
        url="https://$DOMAIN/"
        web="nginx + php-fpm, HTTPS (Let's Encrypt, $EMAIL)"
    else
        url="http://$ADDRESS/"
        web="nginx + php-fpm, http $(m '(no HTTPS)' '（HTTPS なし）')"
    fi
    case "$DB_KIND" in
        external) db="$(m 'external' '外部') ($DB_CLIENT): $DB_USER@$DB_HOST:$DB_PORT/$DB_NAME $(m '(made beforehand; not changed; only its client is installed here)' '（作ってあること。変えません。ここにはクライアントだけ入れます）')" ;;
        *) db="$DB_KIND $(m 'on this server' '（このサーバー）'): $(m 'database' 'データベース') $DB_NAME, $(m 'user' 'ユーザー') $DB_USER $(m "(password into $DB_SECRET_FILE, root only)" "（パスワードは $DB_SECRET_FILE に。root だけが読めます）")" ;;
    esac
    say ''
    say "$(m 'The plan:' 'すること:')"
    info "Exment:     $REL_VERSION ($UI_LANG) -> $APP_DIR"
    info "PHP:        ${PHP_VER:-8.4 / 8.3} $(if [ "$NEED_PHP_REPO" = 1 ]; then m '(from the PPA ondrej/php: the PHP of Ubuntu 22.04 is too old)' '（PPA ondrej/php から。Ubuntu 22.04 の PHP は古いため）'; fi)"
    info "Web:        $web"
    info "$(m 'Database' 'データベース'):   $db"
    info "nginx:      $NGINX_CONF $(m '(its own file; other sites are not touched)' '（専用のファイル。ほかのサイトは触りません）')"
    info "php-fpm:    $FPM_POOL"
    info "cron:       $CRON_FILE (schedule:run)"
    info "URL:        $url"
    if [ "$DRY_RUN" = 1 ]; then
        say ''
        say "$(m '--dry-run: the steps below are printed only; nothing is changed.' '--dry-run: 下の手順は表示するだけで、何も変えません。')"
    fi
}

confirm() {
    if [ "$DRY_RUN" = 1 ] || [ "$ASSUME_YES" = 1 ]; then
        return
    fi
    if [ "$HAVE_TTY" = 0 ]; then
        die "$(m 'There is no terminal to ask. Add --non-interactive (or --yes) to run without questions.' '質問できる端末がありません。質問なしで動かすときは --non-interactive（か --yes）を付けてください。')"
    fi
    ask "$(m 'Continue? [y/N]' '続けますか？ [y/N]')" ''
    case "$ASKED" in
        y|Y|yes|YES|Yes) ;;
        *) say "$(m 'Stopped. Nothing was changed.' '止めました。何も変えていません。')"; exit 0 ;;
    esac
}

# ------------------------------------------------------------------ the steps that change the server

NGINX_WAS_THERE=0

step_tools() {
    begin_step 'Install the tools of the installer (curl, unzip, cron)' 'インストーラーの道具を入れる（curl、unzip、cron）'
    if [ "$OS_FAMILY" = 'debian' ]; then
        export DEBIAN_FRONTEND=noninteractive
        # the PPA added by an earlier run of this installer that stopped (a key apt cannot use
        # would stop apt-get update here): removed, the step of the sources adds it again
        if [ -f "$PPA_LIST" ] && grep -q 'added by the Exment installer' "$PPA_LIST"; then
            info "$(m "The PPA added by an earlier run of the installer is removed first; it is added again below." "前に動かしたインストーラーが足した PPA を、先に取り除きます（あとで足しなおします）。")"
            run rm -f -- "$PPA_LIST" "$PPA_KEYRING"
            changed "$(m "removed $PPA_LIST and $PPA_KEYRING (left by an earlier run)" "$PPA_LIST と $PPA_KEYRING を消した（前に動かしたときのもの）")"
        fi
        apt_get -o APT::Update::Error-Mode=any update -q
        local tools=(ca-certificates unzip cron)
        if ! have curl; then
            tools+=(curl)
        fi
        if [ "$NEED_PHP_REPO" = 1 ]; then
            tools+=(gnupg)
        fi
        apt_get install -y -q --no-install-recommends "${tools[@]}"
    else
        # RHEL has curl-minimal (it conflicts with the package curl)
        local tools=(ca-certificates unzip tar cronie)
        if ! have curl; then
            tools+=(curl-minimal)
        fi
        run dnf install -y -q "${tools[@]}"
    fi
    changed "$(m 'installed the tools (curl, unzip, cron)' '道具を入れた（curl、unzip、cron）')"
    end_step
}

step_repos() {
    if [ "$OS_FAMILY" = 'debian' ]; then
        begin_step 'Set up the package sources' 'パッケージの入手先を用意する'
        if [ "$NEED_PHP_REPO" = 0 ]; then
            info "$(m "PHP $PHP_VER of Ubuntu $OS_VERSION is used: nothing to add." "Ubuntu $OS_VERSION の PHP $PHP_VER を使います。足すものはありません。")"
            end_step
            return
        fi
        local listed=''
        listed=$(grep -rlsE 'ppa\.launchpad(content)?\.net/ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null || true)
        if [ -n "$listed" ]; then
            info "$(m "The PPA ondrej/php is already set up ($listed): it is used as it is." "PPA ondrej/php は、もう設定されています（$listed）。そのまま使います。")"
            end_step
            return
        fi
        info "$(m "Ubuntu $OS_VERSION has PHP 8.1; Exment needs $REL_PHP_MIN or later. PHP $PHP_VER comes from the PPA ondrej/php (signed; key $ONDREJ_PPA_FINGERPRINT)." "Ubuntu $OS_VERSION の PHP は 8.1 で、Exment には $REL_PHP_MIN 以上が要ります。PHP $PHP_VER を PPA ondrej/php から入れます（署名あり。鍵 $ONDREJ_PPA_FINGERPRINT）。")"
        local keyring=$PPA_KEYRING list=$PPA_LIST
        fetch_ppa_key "$TMP_DIR/ondrej-php.asc"
        if [ "$DRY_RUN" = 0 ]; then
            mkdir -m 0700 "$TMP_DIR/gnupg"
            # the key must be the one of the PPA, and only it
            local fprs
            fprs=$(GNUPGHOME="$TMP_DIR/gnupg" gpg --batch --show-keys --with-colons "$TMP_DIR/ondrej-php.asc" 2>/dev/null | awk -F: '$1 == "pub" { want = 1; next } $1 == "fpr" && want { print $10; want = 0 }') || fprs=''
            if [ "$fprs" != "$ONDREJ_PPA_FINGERPRINT" ]; then
                die "$(m "The downloaded key is not the key of the PPA ($ONDREJ_PPA_FINGERPRINT). Nothing was added." "ダウンロードした鍵が PPA の鍵（$ONDREJ_PPA_FINGERPRINT）ではありません。何も足していません。")"
            fi
            # apt needs the user ID of the key too (keys.openpgp.org gives the key without it)
            local shown
            shown=$(GNUPGHOME="$TMP_DIR/gnupg" gpg --batch --show-keys --with-colons "$TMP_DIR/ondrej-php.asc" 2>/dev/null) || shown=''
            if ! grep -q '^uid:' <<<"$shown"; then
                die "$(m "The key of the PPA has no user ID, so apt cannot use it (a key from keys.openpgp.org is so). Fetch it from keyserver.ubuntu.com (e.g. curl -o ondrej.asc 'https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$ONDREJ_PPA_FINGERPRINT'). Nothing was added." "PPA の鍵にユーザー ID がないので、apt で使えません（keys.openpgp.org の鍵はこうなります）。keyserver.ubuntu.com から取ってください（例: curl -o ondrej.asc 'https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$ONDREJ_PPA_FINGERPRINT'）。何も足していません。")"
            fi
            info "$(m 'The key is the one of the PPA.' '鍵は PPA のものでした。')"
        fi
        run install -d -m 0755 /etc/apt/keyrings
        printf '    $ gpg --dearmor -o %s\n' "$keyring"
        if [ "$DRY_RUN" = 0 ]; then
            GNUPGHOME="$TMP_DIR/gnupg" gpg --batch --yes --dearmor -o "$keyring" "$TMP_DIR/ondrej-php.asc"
            chmod 0644 "$keyring"
            changed "$(m "added the key $keyring" "鍵 $keyring を足した")"
        fi
        write_file "$list" 0644 <<EOF
# PHP for Exment (added by the Exment installer): https://launchpad.net/~ondrej/+archive/ubuntu/php
deb [signed-by=$keyring] https://ppa.launchpadcontent.net/ondrej/php/ubuntu ${OS_CODENAME:-jammy} main
EOF
        if ! apt_get -o APT::Update::Error-Mode=any update -q; then
            run rm -f -- "$list" "$keyring"
            die "$(m "apt could not read the PPA ondrej/php with its key (see above): the PPA was removed again ($list, $keyring)." "apt が PPA ondrej/php をその鍵で読めませんでした（上をご覧ください）。PPA は取り除きました（$list、$keyring）。")"
        fi
        end_step
        return
    fi

    begin_step 'Choose the versions of PHP and of the database (module streams)' 'PHP とデータベースの版を選ぶ（モジュール）'
    local streams=''
    if [ "$DRY_RUN" = 0 ]; then
        streams=$(dnf -q module list php 2>/dev/null | awk '$1 == "php" { print $2 }' | sort -uV | tr '\n' ' ') || streams=''
    fi
    if [ "$DRY_RUN" = 1 ]; then
        PHP_VER='8.3'
        info "$(m 'the highest of php:8.4 / php:8.3' 'php:8.4 か php:8.3 の新しいほう')"
    elif [[ " $streams " == *' 8.4 '* ]]; then
        PHP_VER='8.4'
    elif [[ " $streams " == *' 8.3 '* ]]; then
        PHP_VER='8.3'
    else
        die "$(m "This server has no PHP 8.3 or 8.4 (module streams: ${streams:-none}). Exment 7.4 needs PHP 8.3 or later (RHEL 9.4 or later offers it)." "このサーバーには PHP 8.3 も 8.4 もありません（モジュール: ${streams:-なし}）。Exment 7.4 には PHP 8.3 以上が要ります（RHEL 9.4 以降にあります）。")"
    fi
    if ! ver_ge "$PHP_VER" "$REL_PHP_MIN"; then
        die "$(m "Exment $REL_VERSION needs PHP $REL_PHP_MIN; this server has PHP $PHP_VER at most." "Exment $REL_VERSION には PHP $REL_PHP_MIN が要りますが、このサーバーの PHP は $PHP_VER までです。")"
    fi
    run dnf -y -q module reset php
    run dnf -y -q module enable "php:$PHP_VER"
    changed "$(m "enabled the module stream php:$PHP_VER" "モジュール php:$PHP_VER を有効にした")"
    if [ "$DB_KIND" = 'mariadb' ] && [ "$DB_SERVER_WAS_THERE" = 0 ]; then
        # checked before anything was changed (preflight); checked again here
        if [ "$DRY_RUN" = 0 ] && ! mariadb_stream_offered; then
            die "$(m "MariaDB $MARIADB_MIN is not offered here (dnf module list mariadb), and Exment 7.4 needs it. Use --db mysql (MySQL 8.0), or --db external." "ここには MariaDB $MARIADB_MIN がありません（dnf module list mariadb）。Exment 7.4 には必要です。--db mysql（MySQL 8.0）か --db external を使ってください。")"
        fi
        run dnf -y -q module reset mariadb
        run dnf -y -q module enable "mariadb:$MARIADB_MIN"
        changed "$(m "enabled the module stream mariadb:$MARIADB_MIN" "モジュール mariadb:$MARIADB_MIN を有効にした")"
    fi
    if [ -n "$DOMAIN" ]; then
        # certbot is in EPEL: on Rocky Linux and AlmaLinux its release package is in the
        # repositories of the distribution (signed); on RHEL, EPEL must be set up beforehand
        if [ "$OS_ID" = 'rhel' ]; then
            if ! pkg_installed epel-release; then
                die "$(m 'HTTPS needs certbot from EPEL. Set up EPEL on RHEL first (https://docs.fedoraproject.org/en-US/epel/), then run this again.' 'HTTPS には EPEL の certbot が要ります。RHEL では先に EPEL を設定してから（https://docs.fedoraproject.org/en-US/epel/）、もう一度動かしてください。')"
            fi
        else
            run dnf install -y -q epel-release dnf-plugins-core
            run dnf config-manager --set-enabled crb
            changed "$(m 'installed epel-release, enabled the repository crb' 'epel-release を入れ、リポジトリ crb を有効にした')"
        fi
    fi
    end_step
}

php_packages() {
    if [ "$OS_FAMILY" = 'debian' ]; then
        local e
        for e in fpm cli common mysql mbstring xml gd zip curl bcmath intl opcache readline; do
            printf '%s ' "php$PHP_VER-$e"
        done
    else
        printf '%s ' php-fpm php-cli php-common php-mysqlnd php-mbstring php-xml php-gd php-pecl-zip php-bcmath php-intl php-opcache php-process
    fi
}

step_packages() {
    begin_step 'Install nginx, PHP and the database server' 'nginx、PHP、データベースのサーバーを入れる'
    NGINX_WAS_THERE=0
    if pkg_installed nginx; then
        NGINX_WAS_THERE=1
        info "$(m 'nginx is already there: only a file of its own is added to it.' 'nginx は、もうあります。専用のファイルを 1 つ足すだけです。')"
    fi
    local pkgs=(nginx)
    # shellcheck disable=SC2207
    pkgs+=($(php_packages))
    case "$DB_KIND" in
        mariadb) pkgs+=(mariadb-server) ;;
        mysql) pkgs+=(mysql-server) ;;
        external)
            # the backups of Exment run mysqldump / mysql: the client of the kind of the server
            local client
            if [ "$OS_FAMILY" = 'debian' ]; then
                client="$DB_CLIENT-client"
            else
                client=$DB_CLIENT
            fi
            info "$(m "the client for the backups (mysqldump, mysql): $client" "バックアップ用のクライアント（mysqldump、mysql）: $client")"
            pkgs+=("$client")
            ;;
    esac
    if [ -n "$DOMAIN" ]; then
        pkgs+=(certbot python3-certbot-nginx)
    fi
    # pdftotext: the search of the attachments reads the text of PDF files with it
    pkgs+=(poppler-utils)
    if [ "$OS_FAMILY" = 'debian' ]; then
        apt_get install -y -q --no-install-recommends "${pkgs[@]}"
    else
        if have selinuxenabled && selinuxenabled; then
            pkgs+=(policycoreutils-python-utils)
        fi
        run dnf install -y -q "${pkgs[@]}"
    fi
    changed "$(m "installed the packages: ${pkgs[*]}" "パッケージを入れた: ${pkgs[*]}")"
    if [ "$DRY_RUN" = 0 ]; then
        # PHP and its extensions, as Exment needs them
        local v missing=() e mods
        v=$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;') || v=''
        if [ -z "$v" ] || ! ver_ge "$v" "$REL_PHP_MIN" || ver_ge "$v" "$PHP_MAX"; then
            die "$(m "PHP $v is there; Exment needs $REL_PHP_MIN or later and before $PHP_MAX." "PHP $v が入っています。Exment には $REL_PHP_MIN 以上、$PHP_MAX 未満が要ります。")"
        fi
        mods=$("$PHP_BIN" -m | tr '[:upper:]' '[:lower:]') || mods=''
        for e in pdo_mysql mbstring openssl zip gd fileinfo dom xml tokenizer ctype json curl bcmath intl; do
            if ! grep -qx "$e" <<<"$mods"; then
                missing+=("$e")
            fi
        done
        if [ "${#missing[@]}" -gt 0 ]; then
            die "$(m "PHP lacks the extensions: ${missing[*]}" "PHP の拡張が足りません: ${missing[*]}")"
        fi
        info "$(m "PHP $v with the extensions Exment needs." "PHP $v と、Exment に要る拡張がそろいました。")"
        if ! have mysqldump; then
            die "$(m 'mysqldump is not there (the backups of Exment need it).' 'mysqldump がありません（Exment のバックアップに要ります）。')"
        fi
    fi
    end_step
}

step_phpfpm() {
    begin_step 'Set up php-fpm (a pool of its own for Exment)' 'php-fpm を用意する（Exment 専用のプール）'
    write_file "$FPM_POOL" 0644 <<EOF
; Exment (written by the Exment installer). Only this pool runs Exment.
[exment]
user = $WEB_USER
group = $WEB_USER
listen = $FPM_SOCK
listen.owner = $WEB_USER
listen.group = $NGINX_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 50M
php_admin_value[max_execution_time] = 300
php_admin_value[max_input_vars] = 10000
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
EOF
    remove_hint "$FPM_POOL"
    svc_restart "$FPM_SERVICE"
    end_step
}

wait_for_db() {
    if [ "$DRY_RUN" = 1 ]; then
        return 0
    fi
    local _
    for _ in $(seq 1 30); do
        if mysql -u root -e 'SELECT 1' >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    return 1
}

step_database() {
    begin_step "Set up the database ($DB_KIND)" "データベースを用意する（$DB_KIND）"
    if [ "$DB_SERVER_WAS_THERE" = 0 ] && [ "$OS_FAMILY" = 'rhel' ]; then
        # on RHEL the server listens on every address: only this server needs it
        write_file /etc/my.cnf.d/exment-local.cnf 0644 <<'EOF'
# Exment (written by the Exment installer): the database is used by this server only
[mysqld]
bind-address = 127.0.0.1
EOF
    fi
    svc_start "$DB_SERVICE"
    if ! wait_for_db; then
        die "$(m "Cannot connect to the database server as root (mysql -u root). When it has a root password, make the database yourself and use --db external." "root でデータベースのサーバーにつながりません（mysql -u root）。root にパスワードがあるときは、データベースを自分で作って --db external を使ってください。")"
    fi
    if [ "$DRY_RUN" = 0 ]; then
        local found
        if ! found=$(mysql -u root -N -B -e "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$DB_NAME'"); then
            die "$(m 'Could not look at the databases of the server.' 'サーバーのデータベースを見られませんでした。')"
        fi
        if [ -n "$found" ]; then
            die "$(m "The database $DB_NAME is already there. Choose another with --db-name (this installer does not use a database there)." "データベース $DB_NAME はもうあります。--db-name でほかの名前を選んでください（あるデータベースは使いません）。")"
        fi
        if ! found=$(mysql -u root -N -B -e "SELECT User FROM mysql.user WHERE User = '$DB_USER'"); then
            die "$(m 'Could not look at the users of the database server.' 'データベースのサーバーのユーザーを見られませんでした。')"
        fi
        if [ -n "$found" ]; then
            die "$(m "The database user $DB_USER is already there. Choose another with --db-user." "データベースのユーザー $DB_USER はもうあります。--db-user でほかの名前を選んでください。")"
        fi
    fi
    if [ "$DB_SERVER_WAS_THERE" = 0 ]; then
        info "$(m 'The server is new: its anonymous users and its test database are removed.' '新しく入れたサーバーです。名前のないユーザーと test データベースを消します。')"
        local host_name
        host_name=$(hostname 2>/dev/null || true)
        if ! [[ "$host_name" =~ ^[A-Za-z0-9.-]+$ ]]; then
            host_name='localhost'
        fi
        run mysql -u root -e "DROP USER IF EXISTS ''@'localhost'; DROP USER IF EXISTS ''@'${host_name:-localhost}'; DROP DATABASE IF EXISTS test; FLUSH PRIVILEGES;"
    fi
    # the password: into a file only root reads, never on the screen
    printf '    %s\n' "$(m "make a password, write it to $DB_SECRET_FILE (600, root only)" "パスワードを作り、$DB_SECRET_FILE に書く（600。root だけが読めます）")"
    local password=''
    if [ "$DRY_RUN" = 0 ]; then
        password=$(random_token)
        (
            umask 077
            {
                printf '# Exment: the database made by the Exment installer. Only root can read this file.\n'
                printf '# The web installer of Exment asks for these; afterwards they are in %s/.env.\n' "$APP_DIR"
                printf 'DB_CONNECTION=%s\nDB_HOST=%s\nDB_PORT=%s\nDB_DATABASE=%s\nDB_USERNAME=%s\nDB_PASSWORD=%s\n' \
                    "$DB_CONNECTION" "$DB_HOST" "$DB_PORT" "$DB_NAME" "$DB_USER" "$password"
            } > "$DB_SECRET_FILE"
        )
        chown root:root "$DB_SECRET_FILE"
        chmod 0600 "$DB_SECRET_FILE"
        changed "$(m "wrote $DB_SECRET_FILE" "$DB_SECRET_FILE を書いた")"
        remove_hint "$DB_SECRET_FILE"
    fi
    printf '    %s\n' "$(m "create the database $DB_NAME (utf8mb4) and the user $DB_USER@localhost / $DB_USER@127.0.0.1 with all rights on it only" "データベース $DB_NAME（utf8mb4）と、それだけを使えるユーザー $DB_USER@localhost / $DB_USER@127.0.0.1 を作る")"
    if [ "$DRY_RUN" = 0 ]; then
        # the SQL goes in on stdin (printf is a builtin: the password is not in the list of processes)
        printf "CREATE DATABASE \`%s\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '%s'@'localhost' IDENTIFIED BY '%s';
CREATE USER '%s'@'127.0.0.1' IDENTIFIED BY '%s';
GRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'localhost';
GRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'127.0.0.1';
FLUSH PRIVILEGES;
" "$DB_NAME" "$DB_USER" "$password" "$DB_USER" "$password" "$DB_NAME" "$DB_USER" "$DB_NAME" "$DB_USER" | mysql -u root
        changed "$(m "created the database $DB_NAME and the user $DB_USER" "データベース $DB_NAME とユーザー $DB_USER を作った")"
        remove_hint "$(m "the database $DB_NAME and the users $DB_USER@localhost, $DB_USER@127.0.0.1 (DROP DATABASE, DROP USER)" "データベース $DB_NAME と、ユーザー $DB_USER@localhost・$DB_USER@127.0.0.1（DROP DATABASE、DROP USER）")"
    fi
    password=''
    end_step
}

step_release() {
    begin_step "Download Exment $REL_VERSION, check it (sha256) and unpack it" "Exment $REL_VERSION をダウンロードし、確かめて（sha256）、展開する"
    local zip="$TMP_DIR/exment.zip"
    run curl -fL --proto '=https' --proto-redir '=https' --tlsv1.2 --retry 3 --max-time 1800 -o "$zip" "$REL_URL"
    printf '    %s\n' "$(m "check the size ($REL_SIZE bytes) and the sha256 ($REL_SHA256)" "大きさ（$REL_SIZE バイト）と sha256（$REL_SHA256）を確かめる")"
    if [ "$DRY_RUN" = 0 ]; then
        local size sum
        size=$(stat -c %s "$zip")
        if [ "$size" != "$REL_SIZE" ]; then
            die "$(m "The download has $size bytes, not $REL_SIZE. It was deleted." "ダウンロードしたファイルは $size バイトで、$REL_SIZE ではありません。消しました。")"
        fi
        sum=$(sha256sum "$zip" | awk '{ print $1 }')
        if [ "$sum" != "$REL_SHA256" ]; then
            die "$(m 'The download is not the release (sha256). It was deleted.' 'ダウンロードしたファイルがリリースと違います（sha256）。消しました。')"
        fi
        info "$(m 'The download is the release.' 'ダウンロードしたファイルは、リリースのとおりでした。')"
        # every entry inside exment/, no "..", no absolute path, no link
        local names bad links
        names=$(unzip -Z1 "$zip")
        bad=$(grep -vE '^exment/' <<<"$names" || true)
        bad+=$(grep -E '(^|/)\.\.(/|$)|[[:cntrl:]]' <<<"$names" || true)
        # shellcheck disable=SC1003
        bad+=$(grep -F -e '\' <<<"$names" || true)
        links=$(unzip -Z "$zip" | awk 'substr($1, 1, 1) == "l"' || true)
        if [ -n "$bad" ] || [ -n "$links" ]; then
            die "$(m 'The zip has entries outside the folder exment/ (or links). It is not used.' 'zip に exment/ の外のもの（かリンク）があります。使いません。')"
        fi
        if ! grep -qx 'exment/artisan' <<<"$names" || ! grep -qx 'exment/public/index.php' <<<"$names"; then
            die "$(m 'The zip is not an Exment (artisan, public/index.php).' 'zip が Exment ではありません（artisan、public/index.php）。')"
        fi
    fi
    run unzip -q "$zip" -d "$TMP_DIR/unpacked"
    if [ "$DRY_RUN" = 0 ] && [ -d "$APP_DIR" ]; then
        # it is empty (checked before)
        rmdir -- "$APP_DIR"
    fi
    run mv -- "$TMP_DIR/unpacked/exment" "$APP_DIR"
    changed "$(m "put Exment into $APP_DIR" "Exment を $APP_DIR に置いた")"
    remove_hint "$APP_DIR"
    run rm -f -- "$zip"
    end_step
}

APP_URL=''
ADMIN_PREFIX='admin'

step_settings() {
    begin_step 'Write the settings (.env) and set the owner and the permissions' '設定（.env）を書き、持ち主と権限をそろえる'
    local env="$APP_DIR/.env"
    if [ -n "$DOMAIN" ]; then
        APP_URL="http://$DOMAIN"
    else
        APP_URL="http://$ADDRESS"
    fi
    if [ "$DRY_RUN" = 0 ] && [ ! -f "$env" ]; then
        if [ -f "$APP_DIR/.env.example" ]; then
            cp -- "$APP_DIR/.env.example" "$env"
        else
            : > "$env"
        fi
    fi
    # a key of its own (the zip's key is the same in every download), production, no debug; the
    # database without its password (the web installer shows these in its form and writes the
    # password when it is given there)
    printf '    %s\n' "$(m "set in .env: APP_KEY (new, not shown), APP_ENV=production, APP_DEBUG=false, APP_URL=$APP_URL, DB_CONNECTION=$DB_CONNECTION, DB_HOST=$DB_HOST, DB_PORT=$DB_PORT, DB_DATABASE=$DB_NAME, DB_USERNAME=$DB_USER, DB_PASSWORD= (empty)" ".env に書く: APP_KEY（新しく作る。表示しません）、APP_ENV=production、APP_DEBUG=false、APP_URL=$APP_URL、DB_CONNECTION=$DB_CONNECTION、DB_HOST=$DB_HOST、DB_PORT=$DB_PORT、DB_DATABASE=$DB_NAME、DB_USERNAME=$DB_USER、DB_PASSWORD=（空）")"
    if [ "$DRY_RUN" = 0 ]; then
        local key
        key="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
        env_set "$env" APP_KEY "$key"
        key=''
        env_set "$env" APP_ENV production
        env_set "$env" APP_DEBUG false
        env_set "$env" APP_URL "$APP_URL"
        env_set "$env" DB_CONNECTION "$DB_CONNECTION"
        env_set "$env" DB_HOST "$DB_HOST"
        env_set "$env" DB_PORT "$DB_PORT"
        env_set "$env" DB_DATABASE "$DB_NAME"
        env_set "$env" DB_USERNAME "$DB_USER"
        env_set "$env" DB_PASSWORD ''
        ADMIN_PREFIX=$(env_get "$env" ADMIN_ROUTE_PREFIX admin)
    fi
    # the one-time setup token: the token into a file only root reads, its sha256 into .env (the
    # web installer asks for it before the database, on the versions of Exment that know it)
    printf '    %s\n' "$(m "make a setup token, write it to $SETUP_TOKEN_FILE (600, root only), its sha256 to .env (EXMENT_SETUP_TOKEN_SHA256)" "セットアップ用のトークンを作り、$SETUP_TOKEN_FILE（600。root だけ）に、その sha256 を .env（EXMENT_SETUP_TOKEN_SHA256）に書く")"
    if [ "$DRY_RUN" = 0 ]; then
        local token hash
        token=$(random_token)
        (
            umask 077
            printf '%s\n' "$token" > "$SETUP_TOKEN_FILE"
        )
        chown root:root "$SETUP_TOKEN_FILE"
        chmod 0600 "$SETUP_TOKEN_FILE"
        hash=$(printf '%s' "$token" | sha256sum | awk '{ print $1 }')
        token=''
        env_set "$env" EXMENT_SETUP_TOKEN_SHA256 "$hash"
        changed "$(m "wrote $SETUP_TOKEN_FILE" "$SETUP_TOKEN_FILE を書いた")"
        remove_hint "$SETUP_TOKEN_FILE"
    fi
    # the code belongs to root (php-fpm cannot change it), its group is the one of php-fpm;
    # php-fpm writes storage and bootstrap/cache only, and .env while the web installer runs
    run chown -R "root:$WEB_GROUP" "$APP_DIR"
    run find "$APP_DIR" -type d -exec chmod 0755 {} +
    run find "$APP_DIR" -type f -exec chmod 0644 {} +
    run chown -R "$WEB_USER:$WEB_GROUP" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
    run find "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" -type d -exec chmod 0775 {} +
    run find "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" -type f -exec chmod 0664 {} +
    # until the web installer is done: .env, and the folders it publishes its files to, writable
    # by the group of php-fpm (closed again with --lock)
    run chmod 0660 "$env"
    setup_paths_writable
    if have selinuxenabled && selinuxenabled; then
        info "$(m 'SELinux is on: the files are labeled for the web server; storage, bootstrap/cache and .env writable.' 'SELinux が有効です。Web サーバー用のラベルを付けます（storage、bootstrap/cache、.env は書き込みできるように）。')"
        local spec
        for spec in "$APP_DIR(/.*)?:httpd_sys_content_t" "$APP_DIR/storage(/.*)?:httpd_sys_rw_content_t" "$APP_DIR/bootstrap/cache(/.*)?:httpd_sys_rw_content_t" "$APP_DIR/\\.env:httpd_sys_rw_content_t"; do
            local path=${spec%:*} type=${spec##*:}
            if ! run semanage fcontext -a -t "$type" "$path" 2>/dev/null; then
                run semanage fcontext -m -t "$type" "$path"
            fi
        done
        run restorecon -R "$APP_DIR"
        # the folders of the setup, writable until --lock (a label that restorecon takes back)
        local p
        for p in "${SETUP_PATHS[@]}"; do
            run chcon -R -t httpd_sys_rw_content_t "$APP_DIR/$p"
        done
        for p in "${SETUP_TOP_DIRS[@]}"; do
            if [ -d "$APP_DIR/$p" ]; then
                run chcon -t httpd_sys_rw_content_t "$APP_DIR/$p"
            fi
        done
        # Exment connects out: exment.net (plugins, updates), mail, an external database
        run setsebool -P httpd_can_network_connect 1
        changed "$(m 'labeled the files for SELinux, set httpd_can_network_connect' 'SELinux のラベルを付け、httpd_can_network_connect を有効にした')"
    fi
    changed "$(m "wrote $env; the code belongs to root (group $WEB_GROUP); storage and bootstrap/cache to $WEB_USER; .env and the folders of the setup writable by the group until --lock" "$env を書いた。コードの持ち主は root（グループ $WEB_GROUP）、storage と bootstrap/cache は $WEB_USER。.env とセットアップのフォルダーは --lock までグループが書ける")"
    end_step
}

# the folders the web installer of Exment publishes its files to (vendor:publish, the bootstrap
# of Exment, the folder of laravel-admin), under the app
SETUP_PATHS=(public resources/lang resources/views/vendor app/Exment app/Admin)
# the folders themselves (not what is in them) the requirements of the web installer check for
# writing (its "file permission" row)
SETUP_TOP_DIRS=(app config resources)

setup_paths_writable() {
    local p
    for p in "${SETUP_PATHS[@]}"; do
        run mkdir -p "$APP_DIR/$p"
        run chown -R "root:$WEB_GROUP" "$APP_DIR/$p"
        run chmod -R g+w "$APP_DIR/$p"
        run find "$APP_DIR/$p" -type d -exec chmod g+s {} +
    done
    for p in "${SETUP_TOP_DIRS[@]}"; do
        if [ -d "$APP_DIR/$p" ]; then
            run chown "root:$WEB_GROUP" "$APP_DIR/$p"
            run chmod g+ws "$APP_DIR/$p"
        fi
    done
}

# --lock: after the web installer, nothing of the code is writable by php-fpm any more
lock_mode() {
    STEP_TOTAL=1
    begin_step "Close the setup of $APP_DIR (after the web installer)" "$APP_DIR のセットアップを閉じる（Web インストーラーのあと）"
    if [ "$(id -u)" != 0 ] && [ "$DRY_RUN" = 0 ]; then
        die "$(m 'Run it as root: sudo bash install.sh --lock' 'root で動かしてください: sudo bash install.sh --lock')"
    fi
    if [ ! -f "$APP_DIR/artisan" ] || [ ! -f "$APP_DIR/.env" ]; then
        die "$(m "There is no Exment in $APP_DIR (see --dir)." "$APP_DIR に Exment がありません（--dir をご覧ください）。")"
    fi
    if [ "$DRY_RUN" = 0 ] && [ ! -f "$APP_DIR/storage/$INSTALLED_MARKER" ] && ! grep -q '^EXMENT_INITIALIZE=' "$APP_DIR/.env"; then
        die "$(m 'The web installer of Exment is not done yet: finish it first.' 'Exment の Web インストーラーが、まだ終わっていません。先に終えてください。')"
    fi
    if [ "$MEILISEARCH" = 0 ]; then
        ask_meilisearch
    fi
    if [ "$MEILISEARCH" = 1 ]; then
        step_meilisearch_in_lock
    else
        info "$(m 'Meilisearch (the full-text search) is not installed. To add it later: sudo bash install.sh --lock --meilisearch. Meilisearch Cloud: paste its URL and key on the settings page of the full-text search.' 'Meilisearch（全文検索）は入れていません。あとで入れるとき: sudo bash install.sh --lock --meilisearch。Meilisearch Cloud は、全文検索の設定の画面に URL と鍵を貼ります。')"
    fi
    local p
    for p in "${SETUP_PATHS[@]}"; do
        if [ -e "$APP_DIR/$p" ]; then
            run chown -R "root:$WEB_GROUP" "$APP_DIR/$p"
            run chmod -R g-w "$APP_DIR/$p"
            run find "$APP_DIR/$p" -type d -exec chmod g-s {} +
        fi
    done
    for p in "${SETUP_TOP_DIRS[@]}"; do
        if [ -d "$APP_DIR/$p" ]; then
            run chmod g-ws "$APP_DIR/$p"
        fi
    done
    run chown "root:$WEB_GROUP" "$APP_DIR/.env"
    run chmod 0640 "$APP_DIR/.env"
    if have selinuxenabled && selinuxenabled; then
        run restorecon -R "$APP_DIR"
    fi
    if [ -f "$SETUP_TOKEN_FILE" ]; then
        run rm -f -- "$SETUP_TOKEN_FILE"
    fi
    info "$(m "Done: .env is 640, the code is not writable by $WEB_USER. To change .env later (or restore a backup from the web), make it writable for that time: chmod 0660 $APP_DIR/.env" "終わりました。.env は 640、コードは $WEB_USER から書けません。あとで .env を変えるとき（Web からのバックアップの復元など）は、そのあいだだけ chmod 0660 $APP_DIR/.env にしてください。")"
    end_step
}

# --lock without --meilisearch: asked on a terminal, "y" installs it (ISS03032). Not asked with
# --non-interactive or --yes, nor without a terminal: then nothing is added, as before.
ask_meilisearch() {
    if [ "$NON_INTERACTIVE" = 1 ] || [ "$ASSUME_YES" = 1 ]; then
        return 0
    fi
    if [ "$HAVE_TTY" = 0 ]; then
        if [ -c /dev/tty ] && (exec </dev/tty) 2>/dev/null; then
            exec 3</dev/tty
            HAVE_TTY=1
        else
            return 0
        fi
    fi
    info "$(m 'Meilisearch makes the full-text search fast and searches the text of the attachments. It runs on this server (127.0.0.1:7700) with a queue worker.' 'Meilisearch を入れると、全文検索が速くなり、添付ファイルの中身も探せます。このサーバー（127.0.0.1:7700）で、キューのワーカーといっしょに動きます。')"
    ask "$(m 'Install Meilisearch too? [y/N]' 'Meilisearch も入れますか？ [y/N]')" ''
    case "$ASKED" in
        y|Y|yes|Yes|YES) MEILISEARCH=1 ;;
    esac
}

# Meilisearch, with --lock --meilisearch: the script of Exment (resources/meilisearch), which
# installs the binary (its sha256 checked), the service, exment:meili-setup (.env, tables,
# settings, index) and the queue worker; run before .env is closed (it writes .env)
step_meilisearch_in_lock() {
    local script="$APP_DIR/vendor/exceedone/exment/resources/meilisearch/install-meilisearch.sh"
    if [ "$DRY_RUN" = 0 ] && [ ! -f "$script" ]; then
        die "$(m "This Exment has no script for Meilisearch ($script): it needs Exment 7.3.3 or later." "この Exment には Meilisearch のスクリプトがありません（$script）。Exment 7.3.3 以降が要ります。")"
    fi
    if [ "$DRY_RUN" = 0 ] && ! grep -q 'MEILI_SHA256_' "$script"; then
        die "$(m "The script for Meilisearch of this Exment does not check the download: update Exment first." "この Exment の Meilisearch のスクリプトは、取ってきたものを確かめません。先に Exment を新しくしてください。")"
    fi
    # .env writable by the web user while exment:meili-setup writes it
    run chmod 0660 "$APP_DIR/.env"
    # the script changes the server as it goes: told before it runs, so that a failure half way
    # does not say "nothing was changed"
    changed "$(m 'ran the script for Meilisearch: it may have put /usr/local/bin/meilisearch, /etc/meilisearch.conf (a new master key), the user meilisearch and the services meilisearch and exment-meili-worker' 'Meilisearch のスクリプトを動かした：/usr/local/bin/meilisearch、/etc/meilisearch.conf（新しいマスターキー）、ユーザー meilisearch、サービス meilisearch と exment-meili-worker ができているかもしれない')"
    run sh "$script" "--exment-dir=$APP_DIR" "--user=$WEB_USER" "--php=$PHP_BIN" --no-cron
    changed "$(m 'installed Meilisearch (service meilisearch, 127.0.0.1:7700) and the queue worker (exment-meili-worker); Exment set up for it' 'Meilisearch（サービス meilisearch、127.0.0.1:7700）とキューのワーカー（exment-meili-worker）を入れ、Exment をそれに合わせた')"
}

step_nginx() {
    begin_step 'Set up nginx (a server block of its own)' 'nginx を用意する（専用の server ブロック）'
    local names default='' v6=0
    if [ -n "$DOMAIN" ]; then
        names=$DOMAIN
    else
        names=$ADDRESS
    fi
    if [ -s /proc/net/if_inet6 ]; then
        v6=1
    fi
    # the welcome page of nginx installed just now (Ubuntu): its link is removed so that Exment
    # answers on the address; the welcome page of an nginx that was there is not touched
    if [ "$OS_FAMILY" = 'debian' ] && [ "$NGINX_WAS_THERE" = 0 ]; then
        if [ "$DRY_RUN" = 1 ] || [ -L /etc/nginx/sites-enabled/default ]; then
            info "$(m 'nginx is new: its welcome page is turned off (the link sites-enabled/default; the file in sites-available stays).' 'nginx は新しく入れたものです。ようこその画面を止めます（sites-enabled/default のリンクだけ。sites-available のファイルは残ります）。')"
            run rm -f /etc/nginx/sites-enabled/default
        fi
    fi
    if [ "$DRY_RUN" = 1 ]; then
        info "$(m '(default_server below: only when no other site of nginx is the default for port 80)' '（下の default_server は、nginx のほかのサイトがポート 80 の既定でないときだけ）')"
        default=' default_server'
    else
        local conf
        conf=$(nginx -T 2>/dev/null) || conf=''
        if ! grep -Eq '^[[:space:]]*listen[[:space:]]+([^;]*:)?80([[:space:]][^;]*)?[[:space:]]default_server' <<<"$conf"; then
            default=' default_server'
        elif [ -z "$DOMAIN" ]; then
            warn "$(m "Another site of nginx is the default for port 80: Exment answers for $names only." "nginx のほかのサイトが、ポート 80 の既定です。Exment は $names で開いたときだけ表示されます。")"
        fi
    fi
    local listen6=''
    if [ "$v6" = 1 ]; then
        listen6="    listen [::]:80$default;"
    fi
    write_file "$NGINX_CONF" 0644 <<EOF
# Exment (written by the Exment installer). Only this file is the site of Exment.
server {
    listen 80$default;
$listen6
    server_name $names;

    root $APP_DIR/public;
    index index.php;
    charset utf-8;
    client_max_body_size 50m;
    server_tokens off;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt { access_log off; log_not_found off; }

    # hidden files (.env, .git and others), but Let's Encrypt
    location ~ /\.(?!well-known/) {
        deny all;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_read_timeout 300;
        fastcgi_buffers 16 16k;
        fastcgi_buffer_size 32k;
    }

    # no other PHP file is run
    location ~ \.php\$ {
        return 404;
    }
}
EOF
    remove_hint "$NGINX_CONF"
    if [ -n "$NGINX_LINK" ]; then
        run ln -s "$NGINX_CONF" "$NGINX_LINK"
        changed "$(m "linked $NGINX_LINK" "$NGINX_LINK にリンクした")"
        remove_hint "$NGINX_LINK"
    fi
    if ! run nginx -t; then
        die "$(m "nginx does not accept the settings (nginx -t above). Remove $NGINX_CONF to leave nginx as it was." "nginx が設定を受け付けません（上の nginx -t）。$NGINX_CONF を消すと元に戻ります。")"
    fi
    if [ "$NGINX_WAS_THERE" = 1 ] && { have_systemd && systemctl is-active --quiet nginx; }; then
        svc_reload nginx
    else
        svc_restart nginx
    fi
    end_step
}

step_firewall() {
    begin_step 'Open the firewall for the web (when it is on)' 'ファイアウォールで Web を通す（有効なとき）'
    local opened=0
    if have firewall-cmd && firewall-cmd --state >/dev/null 2>&1; then
        run firewall-cmd --permanent --add-service=http
        if [ -n "$DOMAIN" ]; then
            run firewall-cmd --permanent --add-service=https
        fi
        run firewall-cmd --reload
        opened=1
    fi
    if have ufw && grep -q 'Status: active' <<<"$(ufw status 2>/dev/null | head -n 1)"; then
        run ufw allow 80/tcp
        if [ -n "$DOMAIN" ]; then
            run ufw allow 443/tcp
        fi
        opened=1
    fi
    if [ "$opened" = 1 ]; then
        changed "$(m 'opened the firewall for http / https' 'ファイアウォールで http / https を通した')"
    else
        info "$(m 'No firewall is on in this server (firewalld, ufw). A firewall of the cloud (security group) must let 80 (and 443) in.' 'このサーバーのファイアウォール（firewalld、ufw）は動いていません。クラウドのファイアウォール（セキュリティグループなど）で 80（と 443）を通してください。')"
    fi
    end_step
}

step_cron() {
    begin_step 'Set up the scheduler (cron, every minute)' 'スケジューラーを用意する（cron、毎分）'
    write_file "$CRON_FILE" 0644 <<EOF
# Exment (written by the Exment installer): the scheduler of Exment, every minute
* * * * * $WEB_USER cd $APP_DIR && $PHP_BIN artisan schedule:run >> /dev/null 2>&1
EOF
    remove_hint "$CRON_FILE"
    svc_start "$CRON_SERVICE"
    end_step
}

step_check() {
    begin_step 'Check that Exment answers' 'Exment が応えるか確かめる'
    local host=${DOMAIN:-$ADDRESS}
    run runuser -u "$WEB_USER" -- "$PHP_BIN" "$APP_DIR/artisan" --version
    # the pages of Exment (the installer until it is set up), under the prefix of the .env
    local path="/${ADMIN_PREFIX:+$ADMIN_PREFIX/}install"
    printf '    $ curl -s -o /dev/null -w %%{http_code} -H "Host: %s" http://127.0.0.1%s\n' "$host" "$path"
    if [ "$DRY_RUN" = 0 ]; then
        local code=''
        for _ in 1 2 3 4 5; do
            code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 -H "Host: $host" "http://127.0.0.1$path" || true)
            case "$code" in
                200|301|302|303) break ;;
            esac
            sleep 2
        done
        case "$code" in
            200|301|302|303) info "$(m "Exment answers (HTTP $code)." "Exment が応えました（HTTP $code）。")" ;;
            *) die "$(m "Exment does not answer (HTTP $code). See the logs: /var/log/nginx/error.log, $APP_DIR/storage/logs/." "Exment が応えません（HTTP $code）。ログをご覧ください: /var/log/nginx/error.log、$APP_DIR/storage/logs/。")" ;;
        esac
    fi
    end_step
}

step_https() {
    begin_step "Get the certificate of $DOMAIN (Let's Encrypt) and turn on HTTPS" "$DOMAIN の証明書を Let's Encrypt から取り、HTTPS にする"
    if ! run certbot --nginx --non-interactive --agree-tos --no-eff-email -m "$EMAIL" -d "$DOMAIN" --redirect; then
        die "$(m "certbot could not get the certificate. Exment works on http://$DOMAIN/ now. When $DOMAIN points to this server and the ports 80 and 443 are open, run: certbot --nginx -d $DOMAIN --redirect, then set APP_URL=https://$DOMAIN and ADMIN_HTTPS=true in $APP_DIR/.env." "certbot が証明書を取れませんでした。いまは http://$DOMAIN/ で動きます。$DOMAIN がこのサーバーを指し、ポート 80 と 443 が通るようになってから、certbot --nginx -d $DOMAIN --redirect を動かし、$APP_DIR/.env の APP_URL=https://$DOMAIN と ADMIN_HTTPS=true を書いてください。")"
    fi
    changed "$(m "got a certificate for $DOMAIN (certbot added HTTPS to $NGINX_CONF)" "$DOMAIN の証明書を取った（certbot が $NGINX_CONF に HTTPS を足した）")"
    APP_URL="https://$DOMAIN"
    printf '    %s\n' "$(m "set in .env: APP_URL=$APP_URL, ADMIN_HTTPS=true" ".env に書く: APP_URL=$APP_URL、ADMIN_HTTPS=true")"
    env_set "$APP_DIR/.env" APP_URL "$APP_URL"
    env_set "$APP_DIR/.env" ADMIN_HTTPS true
    # the renewal: the timer of the package (Ubuntu: on already; EPEL: turned on here)
    if have_systemd && systemctl list-unit-files certbot-renew.timer >/dev/null 2>&1; then
        run systemctl enable --now certbot-renew.timer
    fi
    end_step
}

# ------------------------------------------------------------------ the end

print_done() {
    local base install_url
    if [ -n "$DOMAIN" ]; then
        base=${APP_URL:-https://$DOMAIN}
    else
        base="http://$ADDRESS"
    fi
    if [ -n "$ADMIN_PREFIX" ]; then
        install_url="$base/$ADMIN_PREFIX/install"
    else
        install_url="$base/install"
    fi
    say ''
    say '=================================================================='
    if [ "$DRY_RUN" = 1 ]; then
        say "$(m 'Dry run: nothing was changed. Without --dry-run, the steps above are done.' 'ドライランです。何も変えていません。--dry-run なしで動かすと、上の手順を行います。')"
        say '=================================================================='
        return
    fi
    say "$(m 'Exment is in place. The web installer of Exment continues the setup:' 'Exment を置きました。このあとは Exment の Web インストーラーで設定を続けます:')"
    say ''
    info "$(m 'Open:' '開く:')      $install_url"
    info "$(m '(it asks for the database, installs, and makes the first administrator)' '（データベースを聞き、インストールして、最初の管理者を作ります）')"
    info "$(m "Setup token: in $SETUP_TOKEN_FILE (root only): sudo cat $SETUP_TOKEN_FILE (asked on the first page by the versions of Exment that know it)" "セットアップ用のトークン: $SETUP_TOKEN_FILE にあります（root だけ）: sudo cat $SETUP_TOKEN_FILE（対応している版の Exment が、最初の画面で聞きます）")"
    info "$(m "After the web installer: sudo bash install.sh --lock$( [ "$APP_DIR" != /var/www/exment ] && printf ' --dir %s' "$APP_DIR") (.env 640, the code closed, the token deleted)" "Web インストーラーのあとに: sudo bash install.sh --lock$( [ "$APP_DIR" != /var/www/exment ] && printf ' --dir %s' "$APP_DIR")（.env を 640 に、コードを閉じ、トークンを消します）")"
    say ''
    info "URL:        $base/${ADMIN_PREFIX:+$ADMIN_PREFIX/}"
    info "$(m 'Folder' 'フォルダー'):     $APP_DIR ($(m "code: root, group $WEB_GROUP; writable by $WEB_USER: storage, bootstrap/cache, and until --lock .env (660) and the folders of the setup" "コード: root、グループ $WEB_GROUP。$WEB_USER が書けるのは storage、bootstrap/cache と、--lock までの .env（660）とセットアップのフォルダー"))"
    if [ "$DB_KIND" = 'external' ]; then
        info "$(m 'Database' 'データベース'):   $DB_USER@$DB_HOST:$DB_PORT/$DB_NAME ($(m 'enter its password in the web installer' 'パスワードは Web インストーラーで入れます'))"
    else
        info "$(m 'Database' 'データベース'):   $DB_KIND, $DB_NAME, $(m 'user' 'ユーザー') $DB_USER, $DB_HOST:$DB_PORT"
        info "$(m "            the password is in $DB_SECRET_FILE (root only): sudo cat $DB_SECRET_FILE" "            パスワードは $DB_SECRET_FILE にあります（root だけ）: sudo cat $DB_SECRET_FILE")"
        info "$(m '            the web installer shows the host, the name and the user; enter the password there' '            Web インストーラーにホスト・名前・ユーザーが出ます。パスワードはそこで入れてください')"
    fi
    info "nginx:      $NGINX_CONF"
    info "php-fpm:    $FPM_POOL"
    info "cron:       $CRON_FILE"
    if [ -z "$DOMAIN" ]; then
        warn "$(m "No HTTPS: passwords and data go over the network unencrypted. Use it like this only for a test or inside a closed network. For HTTPS, run this installer on a new server with --domain and --email, or set up a certificate for $NGINX_CONF yourself." "HTTPS ではありません。パスワードやデータが暗号化されずにネットワークを流れます。試しや閉じたネットワークの中だけで使ってください。HTTPS にするときは、新しいサーバーで --domain と --email を付けて動かすか、$NGINX_CONF に証明書を設定してください。")"
    fi
    if ! have_systemd; then
        warn "$(m 'This system has no systemd (a container?): the services were started now, but they do not start again at boot.' 'この環境には systemd がありません（コンテナ？）。サービスはいま起動しましたが、再起動のあとは自動で起動しません。')"
    fi
    say "$(m 'Finish the web installer now: until it is done, anyone who opens the URL can set up this Exment.' 'Web インストーラーは、すぐに終えてください。終わるまでは、URL を開いただれでも、この Exment を設定できます。')"
    say '=================================================================='
}

main() {
    SHOW_HELP=0
    SHOW_VERSION=0
    DB_SERVER_WAS_THERE=0
    DB_CONNECTION='mysql'
    ASKED=''
    parse_args "$@"
    if [ -z "$UI_LANG" ]; then
        case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in
            ja*) UI_LANG='ja' ;;
            *) UI_LANG='en' ;;
        esac
    fi
    if [ "$SHOW_HELP" = 1 ]; then
        usage
        exit 0
    fi
    if [ "$SHOW_VERSION" = 1 ]; then
        say "Exment installer $INSTALLER_VERSION"
        exit 0
    fi
    validate_options
    if [ -n "$DB_HOST" ] && [ "$DB_KIND" != 'external' ]; then
        die "$(m '--db-host is for --db external.' '--db-host は --db external のときに使います。')"
    fi
    case "$DB_CLIENT" in
        ''|mysql|mariadb) ;;
        *) die "$(m '--db-client: mysql | mariadb' '--db-client には mysql か mariadb を指定してください。')" ;;
    esac
    if [ -n "$DB_CLIENT" ] && [ "$DB_KIND" != 'external' ]; then
        die "$(m '--db-client is for --db external (a database on this server comes with its client).' '--db-client は --db external のときに使います（このサーバーのデータベースには、クライアントも入ります）。')"
    fi
    if [ "$MEILISEARCH" = 1 ] && [ "$LOCK" = 0 ]; then
        die "$(m '--meilisearch goes with --lock, after the web installer of Exment: sudo bash install.sh --lock --meilisearch' '--meilisearch は、Exment の Web インストーラーのあとに --lock といっしょに使います: sudo bash install.sh --lock --meilisearch')"
    fi
    say "Exment installer $INSTALLER_VERSION$(if [ "$DRY_RUN" = 1 ]; then printf ' (--dry-run)'; fi)"
    detect_os
    set_names
    if [ "$LOCK" = 1 ]; then
        lock_mode
        exit 0
    fi
    choose_db
    if [ "$NON_INTERACTIVE" = 0 ] && [ -c /dev/tty ] && (exec </dev/tty) 2>/dev/null; then
        exec 3</dev/tty
        HAVE_TTY=1
    fi
    ask_missing

    STEP_TOTAL=12
    if [ "$DB_KIND" != 'external' ]; then
        STEP_TOTAL=$((STEP_TOTAL + 1))
    fi
    if [ -n "$DOMAIN" ]; then
        STEP_TOTAL=$((STEP_TOTAL + 1))
    fi

    preflight
    # the release is read before anything is changed (when curl is not there yet: after the tools)
    local manifest_later=0
    if have curl || [ "$DRY_RUN" = 1 ]; then
        fetch_manifest
    else
        manifest_later=1
        REL_VERSION="(latest)"
        REL_PHP_MIN=$PHP_MIN_DEFAULT
    fi
    print_plan
    confirm

    # the work folder (the key of the PPA, the zip), next to the folder of the app
    local parent
    parent=$(dirname -- "$APP_DIR")
    if [ "$DRY_RUN" = 0 ]; then
        mkdir -p -- "$parent"
        TMP_DIR=$(mktemp -d "$parent/.exment-install.XXXXXX")
    else
        TMP_DIR="$parent/.exment-install.XXXXXX"
    fi

    step_tools
    if [ "$manifest_later" = 1 ]; then
        fetch_manifest
    fi
    step_repos
    step_packages
    step_phpfpm
    if [ "$DB_KIND" != 'external' ]; then
        step_database
    fi
    step_release
    step_settings
    step_nginx
    step_firewall
    step_cron
    step_check
    if [ -n "$DOMAIN" ]; then
        step_https
    fi
    print_done
}

# EXMENT_INSTALL_SOURCE_ONLY=1: only the functions (the tests source this file)
if [ "${EXMENT_INSTALL_SOURCE_ONLY:-}" != 1 ]; then
    main "$@"
fi
