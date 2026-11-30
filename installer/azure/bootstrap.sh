# The rest of the custom data of the VM: main.bicep puts "#!/bin/bash" and the settings
# (INSTALLER_URL, DOMAIN, DB_MODE, ...) before it. It sets up Exment with the Exment installer
# for Linux servers. The log is /var/log/exment-bootstrap.log; when it stopped, fix the cause and
# run it again as root: sudo bash /root/exment-bootstrap.sh
# shellcheck shell=bash
set -euo pipefail
umask 022

APP_DIR=/var/www/exment
WORK=/root/exment-installer
DB_FILE=/root/exment-db.txt
LOG=/var/log/exment-bootstrap.log
CA_BUNDLE=/etc/ssl/certs/ca-certificates.crt

if [ "$0" != /root/exment-bootstrap.sh ]; then
    install -m 700 "$0" /root/exment-bootstrap.sh
fi
touch "$LOG"
chmod 600 "$LOG"
exec > >(tee -a "$LOG") 2>&1

log() { printf '[exment] %s\n' "$*"; }
fail() { log "ERROR: $*"; log 'Fix it, then run again: sudo bash /root/exment-bootstrap.sh'; exit 1; }

# the same as env_set of install.sh: one line KEY=value, the owner and the mode kept
env_set() {
    local file=$1 key=$2 value=$3 tmp
    tmp=$(mktemp)
    grep -v "^$key=" "$file" > "$tmp" || true
    printf '%s=%s\n' "$key" "$value" >> "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

wait_apt() {
    local i
    for i in $(seq 1 120); do
        if ! fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock >/dev/null 2>&1; then
            return 0
        fi
        sleep 5
    done
    fail 'apt is still busy after 10 minutes.'
}

if [ -e "$APP_DIR/artisan" ]; then
    log "Exment is already in $APP_DIR: nothing to do."
    exit 0
fi
install -d -m 700 "$WORK"

# 1. the installer, checked against its sha256
for i in $(seq 1 60); do
    if curl -fsS -o /dev/null --max-time 15 "$INSTALLER_URL"; then break; fi
    if [ "$i" = 60 ]; then fail "cannot reach $INSTALLER_URL"; fi
    sleep 10
done
curl -fsSL --proto '=https' --tlsv1.2 --retry 5 -o "$WORK/install.sh" "$INSTALLER_URL"
if [ -z "$INSTALLER_SHA256" ]; then
    curl -fsSL --proto '=https' --tlsv1.2 --retry 5 -o "$WORK/install.sh.sha256" "$INSTALLER_SHA256_URL"
    INSTALLER_SHA256=$(awk 'NR == 1 { print tolower($1) }' "$WORK/install.sh.sha256")
fi
INSTALLER_SHA256=$(printf '%s' "$INSTALLER_SHA256" | tr 'A-F' 'a-f')
if ! printf '%s' "$INSTALLER_SHA256" | grep -Eqx '[0-9a-f]{64}'; then
    fail 'no valid sha256 for install.sh.'
fi
actual=$(sha256sum "$WORK/install.sh" | awk '{ print $1 }')
if [ "$actual" != "$INSTALLER_SHA256" ]; then
    fail "install.sh does not match its sha256 (expected $INSTALLER_SHA256, got $actual)."
fi
install -m 700 "$WORK/install.sh" /root/install.sh
log "install.sh: sha256 OK ($actual)"

# 2. with a domain: wait until it points to this VM (Let's Encrypt checks it)
if [ -n "$DOMAIN" ]; then
    for i in $(seq 1 120); do
        ips=$(getent ahostsv4 "$DOMAIN" | awk '{ print $1 }' | sort -u | tr '\n' ' ' || true)
        case " $ips " in *" $ADDRESS "*) break ;; esac
        if [ "$i" = 120 ]; then fail "$DOMAIN does not point to $ADDRESS after 60 minutes."; fi
        log "waiting until $DOMAIN points to $ADDRESS (an A record in its DNS)"
        sleep 30
    done
fi

# 3. with Azure Database for MySQL: a user of its own for Exment, made with the admin password
#    (read from Key Vault with the managed identity of the VM, never written to disk or printed)
if [ "$DB_MODE" = external ]; then
    wait_apt
    apt-get -o DPkg::Lock::Timeout=600 update -q
    DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=600 install -y -q --no-install-recommends mysql-client ca-certificates curl python3
    if [ -f "$DB_FILE" ]; then
        DB_PASS=$(sed -n 's/^DB_PASSWORD=//p' "$DB_FILE")
    else
        DB_PASS=$(openssl rand -base64 36 | tr -dc 'A-Za-z0-9')
    fi
    admin_cnf=$(mktemp)
    trap 'rm -f "$admin_cnf"' EXIT
    # the role on the secret can take some minutes to apply: retried for 15 minutes
    python3 - "$KEY_VAULT_RESOURCE" "$KEY_VAULT_SECRET_URL" "$DB_HOST" "$DB_ADMIN_USER" > "$admin_cnf" <<'PY'
import json, sys, time, urllib.parse, urllib.request
resource, secret_url, host, user = sys.argv[1:5]
token_url = 'http://169.254.169.254/metadata/identity/oauth2/token?api-version=2018-02-01&resource=' + urllib.parse.quote(resource, safe='')
error = None
for _ in range(90):
    try:
        with urllib.request.urlopen(urllib.request.Request(token_url, headers={'Metadata': 'true'}), timeout=10) as r:
            token = json.load(r)['access_token']
        with urllib.request.urlopen(urllib.request.Request(secret_url + '?api-version=7.4', headers={'Authorization': 'Bearer ' + token}), timeout=10) as r:
            password = json.load(r)['value']
        break
    except Exception as e:  # not yet allowed, or the network is not ready
        error = e
        time.sleep(10)
else:
    sys.exit('cannot read the admin password of MySQL from Key Vault: %s' % error)
def quote(v):
    return '"' + v.replace('\\', '\\\\').replace('"', '\\"') + '"'
print('[client]')
print('host=' + host)
print('user=' + quote(user))
print('password=' + quote(password))
PY
    for i in $(seq 1 30); do
        if mysql --defaults-extra-file="$admin_cnf" --ssl-mode=VERIFY_IDENTITY --ssl-ca="$CA_BUNDLE" -e 'SELECT 1' >/dev/null; then break; fi
        if [ "$i" = 30 ]; then fail "cannot connect to MySQL on $DB_HOST"; fi
        sleep 10
    done
    mysql --defaults-extra-file="$admin_cnf" --ssl-mode=VERIFY_IDENTITY --ssl-ca="$CA_BUNDLE" <<SQL
CREATE DATABASE IF NOT EXISTS exment CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'exment'@'%' IDENTIFIED BY '$DB_PASS';
ALTER USER 'exment'@'%' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON exment.* TO 'exment'@'%';
SQL
    rm -f "$admin_cnf"
    (
        umask 077
        {
            printf '# Exment: the database user made for Exment on Azure Database for MySQL. Only root can read this file.\n'
            printf '# The web installer of Exment asks for these; afterwards they are in %s/.env.\n' "$APP_DIR"
            printf 'DB_CONNECTION=mysql\nDB_HOST=%s\nDB_PORT=3306\nDB_DATABASE=exment\nDB_USERNAME=exment\nDB_PASSWORD=%s\n' "$DB_HOST" "$DB_PASS"
        } > "$DB_FILE.tmp"
    )
    mv "$DB_FILE.tmp" "$DB_FILE"
    DB_PASS=''
    log "database user exment on $DB_HOST: OK (password in $DB_FILE, root only)"
fi

# 4. the installer, without questions
set -- --non-interactive --lang "$LANGUAGE"
if [ -n "$DOMAIN" ]; then
    set -- "$@" --domain "$DOMAIN" --email "$EMAIL"
else
    set -- "$@" --address "$ADDRESS"
fi
if [ "$DB_MODE" = external ]; then
    set -- "$@" --db external --db-host "$DB_HOST" --db-port 3306 --db-name exment --db-user exment
else
    set -- "$@" --db "$DB_MODE"
fi
wait_apt
bash /root/install.sh "$@"

# 5. a setting the installer does not know: TLS to the managed database (it requires it)
if [ "$DB_MODE" = external ]; then
    env_set "$APP_DIR/.env" MYSQL_ATTR_SSL_CA "$CA_BUNDLE"
fi
log 'Done. Open the URL above, then run: sudo bash /root/install.sh --lock'
