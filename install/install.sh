#!/usr/bin/env bash
# Schießbuch - Installer für Debian 13 (Fundament: Nginx + PHP-FPM + PostgreSQL)
#
# Als root auf dem frisch installierten Debian-13-Server starten:
#
#   Öffentliches Repo:
#     bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/install/install.sh)"
#
#   Privates Repo (Token mit Lesezugriff auf Contents):
#     export SB_GH_TOKEN=<token>
#     bash -c "$(curl -fsSL -H "Authorization: Bearer $SB_GH_TOKEN" -H "Accept: application/vnd.github.raw" "https://api.github.com/repos/junostuff/veriens_schiessbuch/contents/install/install.sh?ref=main")"
#
# Der Server wird einmal aufgesetzt. Alles Weitere (Kern-Updates, Module) kommt als signiertes Paket
# über die Weboberfläche; dazu muss am Server nie wieder etwas geändert werden.
#
# SB_MODE=script (Standard): fragt alles ab und legt den ersten Admin an.
# SB_MODE=web (setzt bootstrap.sh): richtet nur das System ein; Verein und Admin folgen im Browser unter /setup.
# Jede Abfrage lässt sich per Umgebungsvariable SB_<NAME> vorbelegen (z.B. SB_DOMAIN=schiessbuch.example.de).
set -euo pipefail

# ---------- Hilfsfunktionen ----------
C_B=$'\e[1m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_R=$'\e[31m'; C_0=$'\e[0m'
info() { echo "${C_G}[+]${C_0} $*"; }
warn() { echo "${C_Y}[!]${C_0} $*"; }
die()  { echo "${C_R}[x]${C_0} $*" >&2; exit 1; }

ask() {            # ask VAR "Frage" "Default"   (Vorbelegung: SB_VAR)
  local var=$1 prompt=$2 def=${3:-} val preset="SB_$1"
  if [[ -n "${!preset:-}" ]]; then
    printf -v "$var" '%s' "${!preset}"
    echo "${C_G}[env]${C_0} ${prompt}: ${!preset}"
    return
  fi
  read -r -p "${C_B}${prompt}${C_0} [${def}]: " val </dev/tty || true
  printf -v "$var" '%s' "${val:-$def}"
}
ask_secret() {     # ask_secret VAR "Frage"
  local var=$1 prompt=$2 val preset="SB_$1"
  if [[ -n "${!preset:-}" ]]; then
    printf -v "$var" '%s' "${!preset}"
    echo "${C_G}[env]${C_0} ${prompt}: ***"
    return
  fi
  read -r -s -p "${C_B}${prompt}${C_0}: " val </dev/tty || true; echo
  printf -v "$var" '%s' "$val"
}
ask_yn() {         # ask_yn VAR "Frage" "j|n"
  local var=$1 prompt=$2 def=${3:-j} val preset="SB_$1"
  if [[ -n "${!preset:-}" ]]; then
    printf -v "$var" '%s' "${!preset}"
    echo "${C_G}[env]${C_0} ${prompt}: ${!preset}"
    return
  fi
  while true; do
    read -r -p "${C_B}${prompt}${C_0} (j/n) [${def}]: " val </dev/tty || true
    val="${val:-$def}"
    case "${val,,}" in
      j|ja|y|yes) printf -v "$var" '%s' "j"; return;;
      n|nein|no)  printf -v "$var" '%s' "n"; return;;
    esac
  done
}
gen_pw()  { local p; p="$(openssl rand -base64 64 | tr -dc 'A-Za-z0-9')"; echo "${p:0:${1:-24}}"; }
gen_hex() { openssl rand -hex "${1:-32}"; }
retry() {
  local n
  for n in 1 2 3 4 5; do
    "$@" && return 0
    warn "Fehlgeschlagen (Versuch ${n}/5): $* - warte 10 s ..."
    sleep 10
  done
  return 1
}

MODE="${SB_MODE:-script}"
[[ "$MODE" =~ ^(script|web)$ ]] || die "SB_MODE muss 'script' oder 'web' sein."
export DEBIAN_FRONTEND=noninteractive
BASE=/var/www/schiessbuch

# ---------- Vorprüfungen ----------
[[ $EUID -eq 0 ]] || die "Bitte als root ausführen."
# shellcheck disable=SC1091
. /etc/os-release
[[ "${ID:-}" == "debian" ]] || die "Nur Debian wird unterstützt (gefunden: ${ID:-unbekannt})."
if [[ "${VERSION_ID:-}" != "13" ]]; then
  warn "Getestet ist Debian 13, gefunden: ${VERSION_ID:-?}."
  ask_yn CONT "Trotzdem fortfahren?" "n"
  [[ "$CONT" == "j" ]] || die "Abbruch."
fi
[[ ! -e "$BASE" ]] || die "$BASE existiert bereits - das Schießbuch scheint schon installiert zu sein."
if ! command -v curl >/dev/null 2>&1; then
  retry apt-get -o Acquire::ForceIPv4=true update
  retry apt-get -o Acquire::ForceIPv4=true -y install --no-install-recommends curl ca-certificates
fi
if ! command -v openssl >/dev/null 2>&1; then
  retry apt-get -o Acquire::ForceIPv4=true -y install --no-install-recommends openssl
fi

echo "${C_B}=== Schießbuch Installer (Debian 13, Modus: ${MODE}) ===${C_0}"
echo

# ---------- Code-Quelle ----------
ask GH_REPO   "GitHub-Repo (owner/name)" "junostuff/veriens_schiessbuch"
ask GH_BRANCH "Branch" "main"
ask_secret GH_TOKEN "GitHub-Token (leer = öffentliches Repo)"
AUTH=(); [[ -n "$GH_TOKEN" ]] && AUTH=(-H "Authorization: Bearer ${GH_TOKEN}")

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
chmod 755 "$TMP"
mkdir "$TMP/src"
info "Lade Code aus ${GH_REPO}@${GH_BRANCH} ..."
retry curl -4 -fsSL "${AUTH[@]}" -H "Accept: application/vnd.github+json" \
  "https://api.github.com/repos/${GH_REPO}/tarball/${GH_BRANCH}" -o "$TMP/repo.tgz" \
  || die "Download von GitHub fehlgeschlagen (Repo, Branch oder Token prüfen)."
tar xzf "$TMP/repo.tgz" -C "$TMP/src" --strip-components=1
[[ -f "$TMP/src/php/public/index.php" ]] || die "php/public/index.php fehlt im Repo."
[[ -f "$TMP/src/php/src/Updater.php" ]] || die "php/src/Updater.php fehlt im Repo."
APP_VERSION="0.2.0"
if [[ -f "$TMP/src/VERSION" ]]; then APP_VERSION="$(tr -d '[:space:]' < "$TMP/src/VERSION")"; fi
[[ "$APP_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "Ungültige VERSION-Datei: ${APP_VERSION}"

# ---------- Abfragen ----------
echo
ask DOMAIN    "Domain/Servername (z.B. schiessbuch.example.de, _ = beliebig)" "_"
ask UPLOAD_MB "Max. Upload-Größe für Updates und Module in MB" "256"
[[ "$UPLOAD_MB" =~ ^[0-9]+$ && "$UPLOAD_MB" -ge 10 ]] || die "Upload-Größe: Zahl ab 10."
CUR_TZ="$(timedatectl show -p Timezone --value 2>/dev/null || true)"
ask TZ_NAME   "Zeitzone" "${CUR_TZ:-Europe/Berlin}"
[[ -e "/usr/share/zoneinfo/${TZ_NAME}" ]] || die "Unbekannte Zeitzone: ${TZ_NAME}"
ask TLS_MODE  "TLS (none = Reverse Proxy davor / selfsigned / letsencrypt)" "none"
TLS_MODE="${TLS_MODE,,}"
[[ "$TLS_MODE" =~ ^(none|selfsigned|letsencrypt)$ ]] || die "TLS-Modus: none, selfsigned oder letsencrypt."
LE_EMAIL=""
if [[ "$TLS_MODE" == "letsencrypt" ]]; then
  [[ "$DOMAIN" != "_" && "$DOMAIN" == *.* ]] || die "Let's Encrypt braucht eine echte Domain, die auf diesen Server zeigt."
  ask LE_EMAIL "E-Mail für Let's Encrypt (Ablaufwarnungen)" ""
  [[ "$LE_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || die "Ungültige E-Mail."
fi
ask DB_NAME   "Datenbankname" "schiessbuch"
ask DB_USER   "Datenbank-Benutzer" "schiessbuch"
[[ "$DB_NAME" =~ ^[a-z_][a-z0-9_]*$ && "$DB_USER" =~ ^[a-z_][a-z0-9_]*$ ]] \
  || die "Datenbank- und Benutzername: nur a-z, 0-9 und _, nicht mit Ziffer beginnen."
ask BACKUP_DAYS "Tägliche Datenbank-Backups aufbewahren (Tage)" "14"
[[ "$BACKUP_DAYS" =~ ^[0-9]+$ && "$BACKUP_DAYS" -ge 1 ]] || die "Backup-Tage: Zahl ab 1."
ask UPDATE_PUBKEY "Öffentlicher Update-Schlüssel (base64, leer = später in shared/keys/update.pub ablegen)" ""
if [[ -n "$UPDATE_PUBKEY" ]]; then
  [[ "$(printf '%s' "$UPDATE_PUBKEY" | base64 -d 2>/dev/null | wc -c)" -eq 32 ]] || die "Update-Schlüssel ungültig (erwartet: base64 von 32 Bytes)."
fi
ask_yn FIREWALL "Firewall (ufw) aktivieren? (SSH und Web werden freigegeben)" "j"

CLUB_NAME=""; ADMIN_EMAIL=""; ADMIN_FIRST=""; ADMIN_LAST=""
if [[ "$MODE" == "script" ]]; then
  echo
  ask CLUB_NAME   "Vereinsname" "Mein Verein"
  ask ADMIN_EMAIL "Admin E-Mail" ""
  [[ "$ADMIN_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || die "Ungültige Admin-E-Mail."
  ask ADMIN_FIRST "Admin Vorname" "Admin"
  ask ADMIN_LAST  "Admin Nachname" "Admin"
fi

# ---------- Zufallswerte ----------
DB_PASS="$(gen_pw 32)"
ADMIN_PW="$(gen_pw 20)"
APP_SECRET="$(gen_hex 32)"
UPLOAD_SECRET="$(gen_hex 32)"
SETUP_TOKEN="$(gen_hex 16)"

# ---------- Zusammenfassung ----------
echo
echo "${C_B}--- Zusammenfassung ---${C_0}"
cat <<EOF
 Modus         : ${MODE}
 Code          : ${GH_REPO} @ ${GH_BRANCH} (Version ${APP_VERSION})
 Domain        : ${DOMAIN}
 Datenbank     : PostgreSQL, DB=${DB_NAME}, User=${DB_USER}
 Upload-Limit  : ${UPLOAD_MB} MB
 TLS           : ${TLS_MODE}
 Zeitzone      : ${TZ_NAME}
 Firewall      : $([[ $FIREWALL == j ]] && echo ufw || echo aus)
 Backups       : täglich, ${BACKUP_DAYS} Tage
 Update-Schl.  : $([[ -n $UPDATE_PUBKEY ]] && echo hinterlegt || echo "später ablegen")
$([[ $MODE == script ]] && echo " Verein/Admin  : ${CLUB_NAME} / ${ADMIN_FIRST} ${ADMIN_LAST} <${ADMIN_EMAIL}>" || echo " Einrichtung   : später im Browser unter /setup (Token folgt)")
 Passwörter    : werden zufällig erzeugt -> /root/credentials.txt
EOF
echo
ask_yn GO "Installation jetzt starten?" "j"
[[ "$GO" == "j" ]] || die "Abbruch durch Benutzer."

# ---------- Pakete ----------
APT=(apt-get -o Acquire::Retries=5 -o Acquire::ForceIPv4=true -o Acquire::http::Timeout=30 -y)
info "Installiere Pakete ..."
retry "${APT[@]}" update
PKGS=(locales nginx postgresql postgresql-client php-fpm php-cli php-pgsql php-zip php-mbstring openssl unzip curl ca-certificates logrotate)
if [[ "$FIREWALL" == "j" ]]; then PKGS+=(ufw); fi
if [[ "$TLS_MODE" == "letsencrypt" ]]; then PKGS+=(certbot); fi
retry "${APT[@]}" install --no-install-recommends "${PKGS[@]}"

PHPV="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
for ext in pdo_pgsql zip sodium mbstring; do
  php -m | grep -qix "$ext" || die "PHP-Erweiterung fehlt: ${ext}"
done
info "PHP ${PHPV} mit allen benötigten Erweiterungen"

if ! timedatectl set-timezone "$TZ_NAME" 2>/dev/null; then
  ln -sf "/usr/share/zoneinfo/${TZ_NAME}" /etc/localtime
  echo "$TZ_NAME" > /etc/timezone
fi
sed -i 's/^# *\(de_DE.UTF-8 UTF-8\)/\1/' /etc/locale.gen
locale-gen >/dev/null

# ---------- PostgreSQL ----------
info "Richte PostgreSQL ein ..."
systemctl enable --now postgresql
cd /tmp
psql_admin() { runuser -u postgres -- psql -v ON_ERROR_STOP=1 -Atq "$@"; }
[[ "$(psql_admin -c "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'")" != "1" ]] \
  || die "Datenbank-Benutzer ${DB_USER} existiert bereits."
[[ "$(psql_admin -c "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'")" != "1" ]] \
  || die "Datenbank ${DB_NAME} existiert bereits."
psql_admin <<SQL
CREATE ROLE "${DB_USER}" LOGIN PASSWORD '${DB_PASS}';
CREATE DATABASE "${DB_NAME}" OWNER "${DB_USER}" ENCODING 'UTF8' LC_COLLATE 'de_DE.UTF-8' LC_CTYPE 'de_DE.UTF-8' TEMPLATE template0;
SQL
[[ "$(psql_admin -c "SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname='${DB_NAME}'")" == "UTF8" ]] \
  || die "Datenbank ist nicht UTF8."

# ---------- Verzeichnisse und Benutzer ----------
info "Lege Verzeichnisse an ..."
id schiessbuch >/dev/null 2>&1 || useradd --system --home-dir "$BASE" --shell /usr/sbin/nologin schiessbuch
mkdir -p "$BASE"/{releases,shared/{updates,backups,modules,keys,uploads}} /var/log/schiessbuch /var/www/letsencrypt

REL="${BASE}/releases/r$(date +%Y%m%d%H%M%S)-${APP_VERSION}"
mkdir -p "$REL"
cp -a "$TMP/src/php" "$REL/php"
if [[ -d "$TMP/src/web/public" ]]; then
  mkdir -p "$REL/web" && cp -a "$TMP/src/web/public" "$REL/web/public"
else
  mkdir -p "$REL/web/public"
  cat > "$REL/web/public/index.html" <<'HTML'
<!doctype html><meta charset="utf-8"><title>Schießbuch</title>
<h1>Schießbuch - Server läuft</h1>
HTML
fi
# Migrationen: neues Layout migrations/<key>/*.sql, sonst aus dem bisherigen Layout übernehmen
if [[ -d "$TMP/src/migrations" ]]; then
  cp -a "$TMP/src/migrations" "$REL/migrations"
else
  mkdir -p "$REL/migrations"
  for d in "$TMP"/src/backend/app/modules/*/migrations; do
    [[ -d "$d" ]] || continue
    key="$(basename "$(dirname "$d")")"
    mkdir -p "$REL/migrations/$key"
    cp -a "$d"/. "$REL/migrations/$key/"
  done
fi
printf '%s\n' "$APP_VERSION" > "$REL/VERSION"
ln -sfn "$REL" "$BASE/current"

if [[ -n "$UPDATE_PUBKEY" ]]; then printf '%s\n' "$UPDATE_PUBKEY" > "$BASE/shared/keys/update.pub"; fi

COOKIE_SECURE=false
if [[ "$TLS_MODE" != "none" ]]; then COOKIE_SECURE=true; fi
cat > "$BASE/shared/.env" <<EOF
DATABASE_URL=postgresql://${DB_USER}:${DB_PASS}@127.0.0.1:5432/${DB_NAME}
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
UPLOADS_DIR=${BASE}/shared/uploads
APP_BASE=${BASE}
APP_HOST=localhost
COOKIE_SECURE=${COOKIE_SECURE}
INSTALL_MODE=${MODE}
EOF
if [[ "$MODE" == "web" ]]; then echo "SETUP_TOKEN=${SETUP_TOKEN}" >> "$BASE/shared/.env"; fi

chown -R schiessbuch:schiessbuch "$BASE" /var/log/schiessbuch
chmod 755 "$BASE" "$BASE/releases" "$BASE/shared/uploads"
chmod 751 "$BASE/shared"
chmod 750 "$BASE/shared/updates" "$BASE/shared/backups" "$BASE/shared/modules" "$BASE/shared/keys"
chmod 600 "$BASE/shared/.env"
chmod -R a+rX "$BASE/releases"

# ---------- PHP-FPM ----------
info "Konfiguriere PHP-FPM ..."
POOLDIR="/etc/php/${PHPV}/fpm/pool.d"
if [[ -f "$POOLDIR/www.conf" ]]; then mv "$POOLDIR/www.conf" "$POOLDIR/www.conf.disabled"; fi
cat > "$POOLDIR/schiessbuch.conf" <<EOF
[schiessbuch]
user = schiessbuch
group = schiessbuch
listen = /run/php/schiessbuch.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
request_terminate_timeout = 900s
catch_workers_output = yes
security.limit_extensions = .php
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = ${UPLOAD_MB}M
php_admin_value[post_max_size] = $((UPLOAD_MB + 2))M
php_admin_value[max_file_uploads] = 5
php_admin_value[max_execution_time] = 900
php_admin_value[realpath_cache_ttl] = 2
php_admin_value[error_log] = /var/log/schiessbuch/php-error.log
php_admin_value[display_errors] = off
php_admin_value[log_errors] = on
php_admin_flag[expose_php] = off
EOF
php-fpm"${PHPV}" -t >/dev/null 2>&1 || { php-fpm"${PHPV}" -t; die "PHP-FPM-Konfiguration fehlerhaft."; }
systemctl enable "php${PHPV}-fpm"
systemctl restart "php${PHPV}-fpm"

# ---------- Migrationen und erster Admin ----------
cat > "$TMP/init.php" <<'PHP'
<?php
declare(strict_types=1);

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Env;
use Schiessbuch\Migrations;

$rel = $argv[1] ?? '';
$mode = $argv[2] ?? 'web';
foreach (['Support', 'Packages', 'Updater', 'Modules'] as $f) {
    require $rel . '/php/src/' . $f . '.php';
}
Env::load();
fwrite(STDERR, 'Migrationen angewendet: ' . Migrations::run($rel . '/migrations') . PHP_EOL);
if ($mode !== 'script') {
    exit(0);
}
$pw = trim((string)stream_get_contents(STDIN));
$email = strtolower((string)getenv('SB_ADMIN_EMAIL'));
if (strlen($pw) < 12 || $email === '') {
    fwrite(STDERR, 'Admin-Daten unvollstaendig' . PHP_EOL);
    exit(1);
}
$pdo = Db::pdo();
$pdo->prepare('UPDATE club_settings SET club_name = :n WHERE id = 1')->execute([':n' => (string)getenv('SB_CLUB_NAME')]);
$pdo->prepare("INSERT INTO users(email, password_hash, first_name, last_name, role, status, approved_at) "
    . "VALUES (:e, :h, :f, :l, 'admin', 'active', now()) ON CONFLICT (email) DO NOTHING")
    ->execute([
        ':e' => $email,
        ':h' => password_hash($pw, PASSWORD_ARGON2ID),
        ':f' => (string)getenv('SB_ADMIN_FIRST'),
        ':l' => (string)getenv('SB_ADMIN_LAST'),
    ]);
Audit::log(null, 'init', 'system', null, ['admin' => $email]);
PHP
chmod 644 "$TMP/init.php"
info "Führe Migrationen aus ..."
if [[ "$MODE" == "script" ]]; then
  printf '%s' "$ADMIN_PW" | runuser -u schiessbuch -- env SB_ADMIN_EMAIL="$ADMIN_EMAIL" SB_ADMIN_FIRST="$ADMIN_FIRST" \
    SB_ADMIN_LAST="$ADMIN_LAST" SB_CLUB_NAME="$CLUB_NAME" php "$TMP/init.php" "$REL" script
else
  runuser -u schiessbuch -- php "$TMP/init.php" "$REL" web </dev/null
fi

# ---------- Nginx ----------
info "Konfiguriere Nginx ..."
rm -f /etc/nginx/sites-enabled/default
# server_tokens nur setzen, wenn die Direktive nicht schon anderswo in /etc/nginx aktiv ist
# (nginx erlaubt sie im http-Block nur einmal; Debian setzt sie je nach Version bereits).
{
  if ! grep -rqE '^[[:space:]]*server_tokens[[:space:]]' --exclude=schiessbuch-limits.conf /etc/nginx; then
    echo "server_tokens off;"
  fi
  echo "client_max_body_size ${UPLOAD_MB}m;"
} > /etc/nginx/conf.d/schiessbuch-limits.conf

cat > /etc/nginx/snippets/schiessbuch-app.conf <<'SNIP'
root /var/www/schiessbuch/current/web/public;
index index.html;

add_header X-Content-Type-Options nosniff always;
add_header X-Frame-Options SAMEORIGIN always;
add_header Referrer-Policy strict-origin-when-cross-origin always;

location / {
    try_files $uri $uri/ =404;
}

location ~ ^/(api|setup)(/|$) {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/schiessbuch/current/php/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param HTTP_PROXY "";
    fastcgi_pass unix:/run/php/schiessbuch.sock;
    fastcgi_read_timeout 120s;
}

location /uploads/ {
    alias /var/www/schiessbuch/shared/uploads/;
    expires 1h;
}

location ~ /\. {
    deny all;
}
SNIP

TLS_ON=0; REDIRECT=0; CERT=""; KEY=""
write_nginx() {
  local http_body https_block=""
  if [[ "$REDIRECT" == 1 ]]; then
    http_body='    location / { return 301 https://$host$request_uri; }'
  else
    http_body='    include /etc/nginx/snippets/schiessbuch-app.conf;'
  fi
  if [[ "$TLS_ON" == 1 ]]; then
    https_block="server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name ${DOMAIN};
    ssl_certificate ${CERT};
    ssl_certificate_key ${KEY};
    ssl_protocols TLSv1.2 TLSv1.3;
    include /etc/nginx/snippets/schiessbuch-app.conf;
}"
  fi
  cat > /etc/nginx/sites-available/schiessbuch <<NGX
# Nur lokal erreichbar: Funktionsprüfung des Updaters (kein Redirect, kein TLS)
server {
    listen 80;
    server_name localhost;
    allow 127.0.0.1;
    allow ::1;
    deny all;
    include /etc/nginx/snippets/schiessbuch-app.conf;
}

server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name ${DOMAIN};
    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
${http_body}
}

${https_block}
NGX
  ln -sf /etc/nginx/sites-available/schiessbuch /etc/nginx/sites-enabled/schiessbuch
  nginx -t
  systemctl enable nginx
  systemctl reload nginx 2>/dev/null || systemctl restart nginx
}

if [[ "$TLS_MODE" == "selfsigned" ]]; then
  mkdir -p /etc/nginx/ssl
  CN="$DOMAIN"; if [[ "$CN" == "_" ]]; then CN="$(hostname -f 2>/dev/null || hostname)"; fi
  openssl req -x509 -nodes -newkey rsa:4096 -days 825 \
    -keyout /etc/nginx/ssl/schiessbuch.key -out /etc/nginx/ssl/schiessbuch.crt \
    -subj "/CN=${CN}" 2>/dev/null
  chmod 600 /etc/nginx/ssl/schiessbuch.key
  TLS_ON=1; CERT=/etc/nginx/ssl/schiessbuch.crt; KEY=/etc/nginx/ssl/schiessbuch.key
fi
write_nginx

# ---------- Firewall ----------
if [[ "$FIREWALL" == "j" ]]; then
  info "Aktiviere Firewall ..."
  SSH_PORT="$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}')"
  SSH_PORT="${SSH_PORT:-22}"
  ufw allow "${SSH_PORT}/tcp"
  ufw allow 80/tcp
  if [[ "$TLS_MODE" != "none" ]]; then ufw allow 443/tcp; fi
  ufw --force enable
fi

# ---------- Let's Encrypt ----------
LE_OK="-"
if [[ "$TLS_MODE" == "letsencrypt" ]]; then
  info "Fordere Zertifikat bei Let's Encrypt an ..."
  if certbot certonly --webroot -w /var/www/letsencrypt -d "$DOMAIN" -m "$LE_EMAIL" \
       --agree-tos --no-eff-email --non-interactive; then
    mkdir -p /etc/letsencrypt/renewal-hooks/deploy
    printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    TLS_ON=1; REDIRECT=1
    CERT="/etc/letsencrypt/live/${DOMAIN}/fullchain.pem"; KEY="/etc/letsencrypt/live/${DOMAIN}/privkey.pem"
    write_nginx
    LE_OK="ok"
  else
    LE_OK="fehlgeschlagen"
    warn "Zertifikat nicht ausgestellt (zeigt die Domain auf diesen Server, sind Port 80/443 offen?)."
    warn "Später nachholen: certbot certonly --webroot -w /var/www/letsencrypt -d ${DOMAIN} -m ${LE_EMAIL} --agree-tos"
  fi
fi

# ---------- Backups, Logrotate, Notfallwerkzeug ----------
cat > /usr/local/sbin/schiessbuch-backup <<'BAK'
#!/usr/bin/env bash
set -euo pipefail
BASE=/var/www/schiessbuch
DAYS="${1:-14}"
url="$(sed -n 's/^DATABASE_URL=//p' "$BASE/shared/.env" | head -n1)"
re='^postgresql://([^:]+):([^@]+)@([^:/]+):([0-9]+)/(.+)$'
[[ "$url" =~ $re ]] || { echo "DATABASE_URL nicht lesbar" >&2; exit 1; }
u="${BASH_REMATCH[1]}"; p="${BASH_REMATCH[2]}"; h="${BASH_REMATCH[3]}"; port="${BASH_REMATCH[4]}"; db="${BASH_REMATCH[5]}"
mkdir -p "$BASE/shared/backups"
f="$BASE/shared/backups/daily-$(date +%F).dump"
PGPASSWORD="$p" pg_dump -Fc -h "$h" -p "$port" -U "$u" -f "$f.tmp" "$db"
mv "$f.tmp" "$f"
chmod 600 "$f"
find "$BASE/shared/backups" -name 'daily-*.dump' -mtime +"$DAYS" -delete
BAK
chmod 755 /usr/local/sbin/schiessbuch-backup

cat > /etc/systemd/system/schiessbuch-backup.service <<EOF
[Unit]
Description=Schiessbuch Datenbank-Backup

[Service]
Type=oneshot
User=schiessbuch
ExecStart=/usr/local/sbin/schiessbuch-backup ${BACKUP_DAYS}
EOF
cat > /etc/systemd/system/schiessbuch-backup.timer <<'EOF'
[Unit]
Description=Taegliches Schiessbuch-Backup

[Timer]
OnCalendar=*-*-* 02:30:00
RandomizedDelaySec=15min
Persistent=true

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now schiessbuch-backup.timer

cat > /etc/logrotate.d/schiessbuch <<'EOF'
/var/log/schiessbuch/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
}
EOF

cat > /usr/local/sbin/schiessbuch-cli <<'CLI'
#!/usr/bin/env bash
# Notfallwerkzeug: schiessbuch-cli status | rollback | reset-admin-password <email> | maintenance-off
set -euo pipefail
BASE=/var/www/schiessbuch
[[ $EUID -eq 0 ]] || { echo "Bitte als root ausführen." >&2; exit 1; }
PHPV="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
envval() { sed -n "s/^$1=//p" "$BASE/shared/.env" | head -n1; }
case "${1:-help}" in
  status)
    echo "Aktive Version: $(cat "$BASE/current/VERSION" 2>/dev/null || echo unbekannt) ($(readlink -f "$BASE/current"))"
    for s in nginx postgresql "php${PHPV}-fpm"; do printf '%-18s %s\n' "$s" "$(systemctl is-active "$s" || true)"; done
    [[ -f "$BASE/shared/maintenance.flag" ]] && echo "Wartungsmodus: AN" || echo "Wartungsmodus: aus"
    echo "Letzte Backups:"; ls -1t "$BASE/shared/backups" 2>/dev/null | head -n 5 || true
    ;;
  rollback)
    cur="$(readlink -f "$BASE/current")"
    prev=""
    while IFS= read -r r; do
      [[ "$(readlink -f "$r")" == "$cur" ]] && break
      prev="$r"
    done < <(ls -1d "$BASE"/releases/r* | sort)
    [[ -n "$prev" ]] || { echo "Kein älterer Release vorhanden." >&2; exit 1; }
    ln -sfn "$prev" "$BASE/current.tmp"
    mv -T "$BASE/current.tmp" "$BASE/current"
    chown -h schiessbuch:schiessbuch "$BASE/current"
    systemctl reload "php${PHPV}-fpm"
    echo "Zurückgesetzt auf: $prev"
    ;;
  reset-admin-password)
    email="${2:-}"
    [[ -n "$email" ]] || { echo "Aufruf: schiessbuch-cli reset-admin-password <email>" >&2; exit 1; }
    url="$(envval DATABASE_URL)"
    db="${url##*/}"
    pw="$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 20)"
    hash="$(PW="$pw" php -r 'echo password_hash(getenv("PW"), PASSWORD_ARGON2ID);')"
    n="$(runuser -u postgres -- psql -d "$db" -v ON_ERROR_STOP=1 -At -v h="$hash" -v e="${email,,}" <<'SQL'
UPDATE users SET password_hash = :'h', status = 'active' WHERE email = :'e' AND role = 'admin' RETURNING 1;
SQL
)"
    [[ "$n" == "1" ]] || { echo "Kein Admin mit dieser E-Mail gefunden." >&2; exit 1; }
    echo "Neues Passwort für ${email}: ${pw}"
    ;;
  maintenance-off)
    rm -f "$BASE/shared/maintenance.flag"
    echo "Wartungsmodus aus."
    ;;
  *)
    echo "Aufruf: schiessbuch-cli status | rollback | reset-admin-password <email> | maintenance-off"
    ;;
esac
CLI
chmod 755 /usr/local/sbin/schiessbuch-cli

# ---------- Funktionsprüfung ----------
ok=0
for _ in {1..20}; do
  if curl -fs -H 'Host: localhost' http://127.0.0.1/api/v1/health >/dev/null; then ok=1; break; fi
  sleep 1
done
if [[ $ok -ne 1 ]]; then
  warn "/api/v1/health antwortet nicht. Log: /var/log/schiessbuch/php-error.log und journalctl -u nginx -u php${PHPV}-fpm"
fi

# ---------- credentials.txt ----------
IP="$(hostname -I | awk '{print $1}')"
HOSTLABEL="$DOMAIN"; if [[ "$HOSTLABEL" == "_" ]]; then HOSTLABEL="$IP"; fi
SCHEME=http; if [[ "$TLS_ON" == 1 ]]; then SCHEME=https; fi
{
  echo "# Schießbuch - Zugangsdaten ($(date '+%Y-%m-%d %H:%M'))"
  echo "# Datei sicher aufbewahren, nicht ins Git-Repo einchecken!"
  echo
  echo "[Server]"
  echo "MODE=${MODE}"
  echo "IP=${IP}"
  echo "URL=${SCHEME}://${HOSTLABEL}/"
  echo "API_HEALTH=${SCHEME}://${HOSTLABEL}/api/v1/health"
  echo "SERVER_NAME=${DOMAIN}"
  echo "TLS_MODE=${TLS_MODE}"
  echo "LETSENCRYPT=${LE_OK}"
  echo "MAX_UPLOAD_MB=${UPLOAD_MB}"
  echo "PHP_VERSION=${PHPV}"
  echo "CORE_VERSION=${APP_VERSION}"
  echo
  echo "[Anwendung]"
  if [[ "$MODE" == "script" ]]; then
    echo "CLUB_NAME=${CLUB_NAME}"
    echo "ADMIN_EMAIL=${ADMIN_EMAIL}"
    echo "ADMIN_PASSWORD=${ADMIN_PW}"
  else
    echo "SETUP_URL=${SCHEME}://${HOSTLABEL}/setup"
    echo "SETUP_TOKEN=${SETUP_TOKEN}"
  fi
  echo "APP_SECRET=${APP_SECRET}"
  echo "UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}"
  echo "CODE_SOURCE=${GH_REPO}@${GH_BRANCH}"
  echo "APP_ENV_FILE=${BASE}/shared/.env"
  echo "UPDATE_PUBKEY_FILE=${BASE}/shared/keys/update.pub"
  echo
  echo "[Datenbank]"
  echo "DB_ENGINE=postgresql"
  echo "DB_HOST=127.0.0.1"
  echo "DB_PORT=5432"
  echo "DB_NAME=${DB_NAME}"
  echo "DB_USER=${DB_USER}"
  echo "DB_PASSWORD=${DB_PASS}"
  echo
  echo "[Betrieb]"
  echo "BACKUPS=${BASE}/shared/backups (täglich, ${BACKUP_DAYS} Tage)"
  echo "NOTFALL=schiessbuch-cli status | rollback | reset-admin-password <email> | maintenance-off"
} > /root/credentials.txt
chmod 600 /root/credentials.txt

echo
echo "${C_G}==============================================${C_0}"
echo " Fertig!  Modus: ${MODE}, Kern ${APP_VERSION}, PHP ${PHPV}"
echo " Webserver    : ${SCHEME}://${HOSTLABEL}/"
if [[ "$MODE" == "web" ]]; then
  echo " Einrichtung  : ${SCHEME}://${HOSTLABEL}/setup"
  echo " Setup-Token  : ${SETUP_TOKEN}"
fi
if [[ -z "$UPDATE_PUBKEY" ]]; then
  echo " Update-Schl. : fehlt noch -> ${BASE}/shared/keys/update.pub"
fi
echo " Zugangsdaten : /root/credentials.txt"
echo " Notfall      : schiessbuch-cli status"
echo "${C_G}==============================================${C_0}"
