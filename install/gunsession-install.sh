#!/usr/bin/env bash
# GUNSESSION LOG - Installer für Debian 13 (Nginx + PHP-FPM + PostgreSQL)
# Wahlweise Einzelverein oder Mehrmandanten-Betrieb mit lokalem Lizenzserver. Bedienung über Auswahlmenüs (whiptail).
#
# Als root auf einem frischen Debian 13 (der Zweig im Aufruf bestimmt nur, woher dieses Skript kommt;
# den Update-Kanal wählst du im Menü):
#   export SB_GH_REPO=junostuff/GUNSESSION-LOG
#   bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/GUNSESSION-LOG/beta/install/gunsession-install.sh)"
#
# Jede Abfrage lässt sich per Umgebungsvariable SB_<NAME> vorbelegen und wird dann nicht angezeigt
# (z.B. SB_CHANNEL=beta, SB_TENANCY=multi, SB_TLS_MODE=none).
set -euo pipefail

C_B=$(printf '\033[1m'); C_G=$(printf '\033[32m'); C_Y=$(printf '\033[33m'); C_R=$(printf '\033[31m'); C_0=$(printf '\033[0m')
info() { echo "${C_G}[+]${C_0} $*"; }
warn() { echo "${C_Y}[!]${C_0} $*"; }
die()  { echo "${C_R}[x]${C_0} $*" >&2; exit 1; }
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

# ---------- Auswahlmenüs (whiptail) ----------
WT_T="GUNSESSION LOG - Installer"
ui_msg() { whiptail --title "$WT_T" --msgbox "$1" 16 74; }

ui_input() {       # ui_input VAR "Text" [Vorgabe] [Regex] [Fehlertext]
  local var=$1 text=$2 def=${3:-} re=${4:-} err=${5:-Ungültige Eingabe.} preset="SB_$1" val
  if [[ -n "${!preset:-}" ]]; then
    val="${!preset}"
    if [[ -n "$re" && ! "$val" =~ $re ]]; then die "${preset}: ${err}"; fi
    printf -v "$var" '%s' "$val"
    return
  fi
  while true; do
    val=$(whiptail --title "$WT_T" --inputbox "$text" 12 74 "$def" 3>&1 1>&2 2>&3) || die "Abbruch durch Benutzer."
    if [[ -z "$re" || "$val" =~ $re ]]; then break; fi
    ui_msg "$err"
    def="$val"
  done
  printf -v "$var" '%s' "$val"
}

ui_pass() {        # ui_pass VAR "Text"
  local var=$1 text=$2 preset="SB_$1" val
  if [[ -n "${!preset:-}" ]]; then printf -v "$var" '%s' "${!preset}"; return; fi
  val=$(whiptail --title "$WT_T" --passwordbox "$text" 10 74 3>&1 1>&2 2>&3) || die "Abbruch durch Benutzer."
  printf -v "$var" '%s' "$val"
}

ui_yesno() {       # ui_yesno VAR "Frage" j|n   -> VAR = j oder n
  local var=$1 text=$2 def=${3:-j} preset="SB_$1" rc=0
  if [[ -n "${!preset:-}" ]]; then printf -v "$var" '%s' "${!preset}"; return; fi
  if [[ "$def" == "n" ]]; then
    whiptail --title "$WT_T" --defaultno --yesno "$text" 12 74 || rc=$?
  else
    whiptail --title "$WT_T" --yesno "$text" 12 74 || rc=$?
  fi
  case "$rc" in
    0) printf -v "$var" '%s' "j";;
    1) printf -v "$var" '%s' "n";;
    *) die "Abbruch durch Benutzer.";;
  esac
}

ui_menu() {        # ui_menu VAR "Text" Vorgabe tag "Beschreibung" [tag "Beschreibung" ...]
  local var=$1 text=$2 def=$3 preset="SB_$1" val
  shift 3
  if [[ -n "${!preset:-}" ]]; then printf -v "$var" '%s' "${!preset}"; return; fi
  val=$(whiptail --title "$WT_T" --default-item "$def" --menu "$text" 18 78 $(( $# / 2 )) "$@" 3>&1 1>&2 2>&3) || die "Abbruch durch Benutzer."
  printf -v "$var" '%s' "$val"
}

MODE_RE_HOST='^[a-z0-9]([a-z0-9.-]*[a-z0-9])?[.][a-z]{2,}$'
RE_EMAIL='^[^@[:space:]]+@[^@[:space:]]+[.][^@[:space:]]+$'
BASE=/var/www/schiessbuch
LIC_DIR=/opt/gunsession-lizenz
LIC_ETC=/etc/gunsession-lizenz
LIC_VAR=/var/lib/gunsession-lizenz
LIC_PORT=8787
export DEBIAN_FRONTEND=noninteractive

# ---------- Vorprüfungen ----------
[[ $EUID -eq 0 ]] || die "Bitte als root ausführen."
# shellcheck disable=SC1091
. /etc/os-release
[[ "${ID:-}" == "debian" ]] || die "Nur Debian wird unterstützt (gefunden: ${ID:-unbekannt})."
[[ ! -e "$BASE" ]] || die "$BASE existiert bereits - GUNSESSION LOG scheint schon installiert zu sein."
APT=(apt-get -o Acquire::Retries=5 -o Acquire::ForceIPv4=true -o Acquire::http::Timeout=30 -y)
info "Installiere Grundpakete für den Installer ..."
retry "${APT[@]}" update
retry "${APT[@]}" install --no-install-recommends whiptail curl ca-certificates openssl
if [[ "${VERSION_ID:-}" != "13" ]]; then
  ui_yesno CONT "Getestet ist Debian 13, gefunden: ${VERSION_ID:-?}.\n\nTrotzdem fortfahren?" n
  [[ "$CONT" == "j" ]] || die "Abbruch."
fi
ui_msg "Willkommen beim Installer von GUNSESSION LOG.\n\nIn den nächsten Schritten wählst du Update-Kanal, Betriebsart, Domain und Verschlüsselung. Mit Esc brichst du ab."

# ---------- Code-Quelle und Update-Kanal ----------
ui_input GH_REPO "GitHub-Repository (Besitzer/Name):" "junostuff/GUNSESSION-LOG" '^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$' "Format: besitzer/name"
ui_pass GH_TOKEN "GitHub-Token (leer lassen bei öffentlichem Repository):"
AUTH=(); if [[ -n "$GH_TOKEN" ]]; then AUTH=(-H "Authorization: Bearer ${GH_TOKEN}"); fi
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
chmod 755 "$TMP"
mkdir "$TMP/src"
while true; do
  ui_menu CHANNEL "Update-Kanal wählen. Der Kanal bestimmt den Zweig, aus dem jetzt installiert wird und aus dem später die Updates kommen." beta \
    beta "Beta - neueste Entwicklung, nur zum Testen" \
    rc "Release Candidate - fertig, im Praxistest" \
    approved "Approved - freigegeben, für den Echtbetrieb"
  info "Lade Code aus ${GH_REPO} (Zweig ${CHANNEL}) ..."
  if curl -4 -fsSL "${AUTH[@]}" -H "Accept: application/vnd.github+json" \
      "https://api.github.com/repos/${GH_REPO}/tarball/${CHANNEL}" -o "$TMP/repo.tgz"; then
    break
  fi
  if [[ -n "${SB_CHANNEL:-}" ]]; then die "Zweig ${CHANNEL} in ${GH_REPO} nicht ladbar (Repository, Zweig oder Token prüfen)."; fi
  ui_msg "Der Zweig '${CHANNEL}' wurde in ${GH_REPO} nicht gefunden oder ist nicht lesbar.\n\nBitte einen anderen Kanal wählen."
done
tar xzf "$TMP/repo.tgz" -C "$TMP/src" --strip-components=1
for f in php/public/index.php php/src/Updater.php php/src/Tenancy.php php/bin/tenant.php install/control.sql; do
  [[ -f "$TMP/src/$f" ]] || { ui_msg "Im Zweig '${CHANNEL}' fehlt ${f}.\n\nDieser Zweig ist für dieses Installationsskript zu alt. Bitte einen neueren Kanal wählen."; die "${f} fehlt im Zweig ${CHANNEL}."; }
done
APP_VERSION="$(tr -d '[:space:]' < "$TMP/src/VERSION" 2>/dev/null || true)"
[[ "$APP_VERSION" =~ ^[0-9]+[.][0-9]+[.][0-9]+(-[0-9A-Za-z.]+)?$ ]] || die "Ungültige VERSION-Datei: ${APP_VERSION}"

# ---------- Betriebsart und Domains ----------
ui_menu TENANCY "Betriebsart:" multi \
  multi "Mehrmandanten - mehrere Vereine auf einem Server" \
  single "Einzelverein - ein Verein auf diesem Server"
[[ "$TENANCY" =~ ^(multi|single)$ ]] || die "SB_TENANCY muss multi oder single sein."
PLATFORM_HOST=""; TENANT_DOMAIN=""
if [[ "$TENANCY" == "multi" ]]; then
  ui_input PLATFORM_HOST "Hostname des Betreiber-Bereichs (z.B. admin.gunsession.de):" "" "$MODE_RE_HOST" "Bitte einen gültigen Hostnamen eingeben."
  ui_input TENANT_DOMAIN "Basisdomain für die Vereine. Jeder Verein erreicht seinen Bereich unter <kuerzel>.<Basisdomain> (z.B. gunsession.de):" "" "$MODE_RE_HOST" "Bitte eine gültige Domain eingeben."
  DOMAIN="$PLATFORM_HOST"
  SERVER_NAMES="${PLATFORM_HOST} *.${TENANT_DOMAIN}"
else
  ui_input DOMAIN "Domain/Servername (_ = beliebig):" "_" '^(_|[A-Za-z0-9.-]+)$' "Bitte eine Domain oder _ eingeben."
  SERVER_NAMES="$DOMAIN"
fi

TLS_ITEMS=(none "Kein TLS (Reverse Proxy davor)" selfsigned "Selbstsigniertes Zertifikat (Test)" custom "Eigenes Zertifikat, z.B. Wildcard-Zertifikat")
if [[ "$TENANCY" == "single" ]]; then TLS_ITEMS+=(letsencrypt "Let's Encrypt (öffentliche Domain)"); fi
ui_menu TLS_MODE "TLS-Verschlüsselung:" none "${TLS_ITEMS[@]}"
[[ "$TLS_MODE" =~ ^(none|selfsigned|custom|letsencrypt)$ ]] || die "Ungültiger TLS-Modus."
if [[ "$TENANCY" == "multi" && "$TLS_MODE" == "letsencrypt" ]]; then die "Let's Encrypt ist im Mehrmandanten-Betrieb nicht vorgesehen (Wildcard-Zertifikat als 'custom' nutzen)."; fi
CERT_FILE=""; KEY_FILE=""; LE_EMAIL=""
if [[ "$TLS_MODE" == "custom" ]]; then
  ui_input CERT_FILE "Pfad zur Zertifikatsdatei (fullchain.pem):" ""
  ui_input KEY_FILE "Pfad zum privaten Schlüssel (privkey.pem):" ""
  [[ -r "$CERT_FILE" && -r "$KEY_FILE" ]] || die "Zertifikat oder Schlüssel nicht lesbar."
fi
if [[ "$TLS_MODE" == "letsencrypt" ]]; then
  [[ "$DOMAIN" != "_" && "$DOMAIN" == *.* ]] || die "Let's Encrypt braucht eine echte Domain, die auf diesen Server zeigt."
  ui_input LE_EMAIL "E-Mail für Let's Encrypt (Ablaufwarnungen):" "" "$RE_EMAIL" "Ungültige E-Mail."
fi

# ---------- Weitere Einstellungen ----------
ui_input UPLOAD_MB "Maximale Upload-Größe für Updates und Module in MB:" "256" '^[0-9]+$' "Bitte eine Zahl eingeben."
[[ "$UPLOAD_MB" -ge 10 ]] || die "Upload-Größe: Zahl ab 10."
CUR_TZ="$(timedatectl show -p Timezone --value 2>/dev/null || true)"
ui_input TZ_NAME "Zeitzone:" "${CUR_TZ:-Europe/Berlin}"
[[ -e "/usr/share/zoneinfo/${TZ_NAME}" ]] || die "Unbekannte Zeitzone: ${TZ_NAME}"
ui_input DB_NAME "Name der Datenbank:" "gunsession" '^[a-z_][a-z0-9_]*$' "Nur a-z, 0-9 und _, nicht mit einer Ziffer beginnen."
ui_input DB_USER "Datenbank-Benutzer:" "gunsession" '^[a-z_][a-z0-9_]*$' "Nur a-z, 0-9 und _, nicht mit einer Ziffer beginnen."
ui_input BACKUP_DAYS "Wie viele Tage sollen die täglichen Datenbank-Backups aufbewahrt werden?" "14" '^[0-9]+$' "Bitte eine Zahl eingeben."
[[ "$BACKUP_DAYS" -ge 1 ]] || die "Backup-Tage: Zahl ab 1."
ui_input UPDATE_PUBKEY "Öffentlicher Update-Schlüssel (Base64, leer lassen und später in shared/keys/update.pub ablegen):" "" '^([A-Za-z0-9+/]{43}=)?$' "Erwartet: Base64 von 32 Bytes (44 Zeichen)."
ui_yesno FIREWALL "Firewall (ufw) aktivieren? SSH und Web werden freigegeben." j

LICENSE_SERVER=n; LICENSE_MAX=50
if [[ "$TENANCY" == "multi" ]]; then
  ui_yesno LICENSE_SERVER "Lizenzserver auf diesem Server einrichten?\n\nEr ist nur lokal erreichbar (127.0.0.1:${LIC_PORT}) und führt das Register der Installationen. Später kann er unter lizenz.gunsession.de laufen." j
  if [[ "$LICENSE_SERVER" == "j" ]]; then
    [[ -f "$TMP/src/license-server/bin/lizenz.php" ]] || die "license-server fehlt im Zweig ${CHANNEL}."
    ui_input LICENSE_MAX "Wie viele Vereine darf diese Installation anlegen?" "50" '^[0-9]+$' "Bitte eine Zahl eingeben."
  fi
fi

DEF_CLUB="Mein Verein"; if [[ "$TENANCY" == "multi" ]]; then DEF_CLUB="GUNSESSION Betreiber"; fi
ui_input CLUB_NAME "Name des Vereins bzw. des Betreiber-Bereichs:" "$DEF_CLUB"
ui_input ADMIN_EMAIL "E-Mail des ersten Administrators:" "" "$RE_EMAIL" "Ungültige E-Mail."
ui_input ADMIN_FIRST "Vorname des Administrators:" "Admin"
ui_input ADMIN_LAST "Nachname des Administrators:" "Admin"

# ---------- Zufallswerte ----------
DB_PASS="$(gen_pw 32)"
ADMIN_PW="$(gen_pw 20)"
APP_SECRET="$(gen_hex 32)"
UPLOAD_SECRET="$(gen_hex 32)"

# ---------- Zusammenfassung ----------
SUMMARY="Code           : ${GH_REPO}, Kanal ${CHANNEL} (Version ${APP_VERSION})
Betriebsart    : ${TENANCY}
Domain         : ${SERVER_NAMES}
TLS            : ${TLS_MODE}
Datenbank      : ${DB_NAME} (Benutzer ${DB_USER})
Upload-Limit   : ${UPLOAD_MB} MB
Zeitzone       : ${TZ_NAME}
Firewall       : ${FIREWALL}
Backups        : täglich, ${BACKUP_DAYS} Tage
Lizenzserver   : ${LICENSE_SERVER}
Administrator  : ${ADMIN_FIRST} ${ADMIN_LAST} <${ADMIN_EMAIL}>

Passwörter werden zufällig erzeugt und in /root/credentials.txt abgelegt."
whiptail --title "$WT_T - Zusammenfassung" --scrolltext --msgbox "$SUMMARY" 22 78
ui_yesno GO "Installation jetzt starten?" j
[[ "$GO" == "j" ]] || die "Abbruch durch Benutzer."

# ---------- Pakete ----------
info "Installiere Pakete ..."
PKGS=(locales nginx postgresql postgresql-client php-fpm php-cli php-pgsql php-zip php-mbstring openssl unzip curl ca-certificates logrotate)
if [[ "$FIREWALL" == "j" ]]; then PKGS+=(ufw); fi
if [[ "$TLS_MODE" == "letsencrypt" ]]; then PKGS+=(certbot); fi
if [[ "$LICENSE_SERVER" == "j" ]]; then PKGS+=(php-sqlite3); fi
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
[[ "$(psql_admin -c "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'")" != "1" ]] || die "Datenbank-Benutzer ${DB_USER} existiert bereits."
[[ "$(psql_admin -c "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'")" != "1" ]] || die "Datenbank ${DB_NAME} existiert bereits."
psql_admin <<SQL
CREATE ROLE "${DB_USER}" LOGIN PASSWORD '${DB_PASS}';
CREATE DATABASE "${DB_NAME}" OWNER "${DB_USER}" ENCODING 'UTF8' LC_COLLATE 'de_DE.UTF-8' LC_CTYPE 'de_DE.UTF-8' TEMPLATE template0;
SQL
[[ "$(psql_admin -c "SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname='${DB_NAME}'")" == "UTF8" ]] || die "Datenbank ist nicht UTF8."
if [[ "$TENANCY" == "multi" ]]; then
  psql_admin -d "$DB_NAME" -c "CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public"
  psql_admin -d "$DB_NAME" -v app="$DB_USER" -f "$TMP/src/install/control.sql"
fi

# ---------- Verzeichnisse, Benutzer, Release ----------
info "Lege Verzeichnisse an ..."
id schiessbuch >/dev/null 2>&1 || useradd --system --home-dir "$BASE" --shell /usr/sbin/nologin schiessbuch
mkdir -p "$BASE"/{releases,shared/{updates,backups,modules,keys,uploads}} /var/log/schiessbuch /var/www/letsencrypt
cat /proc/sys/kernel/random/uuid > "$BASE/shared/install_id"
REL="${BASE}/releases/r$(date +%Y%m%d%H%M%S)-${APP_VERSION}"
mkdir -p "$REL"
cp -a "$TMP/src/php" "$REL/php"
if [[ -d "$TMP/src/web/public" ]]; then
  mkdir -p "$REL/web" && cp -a "$TMP/src/web/public" "$REL/web/public"
else
  mkdir -p "$REL/web/public"
  echo '<!doctype html><meta charset="utf-8"><title>GUNSESSION LOG</title><h1>GUNSESSION LOG - Server läuft</h1>' > "$REL/web/public/index.html"
fi
[[ -d "$TMP/src/migrations" ]] || die "migrations fehlt im Zweig ${CHANNEL}."
cp -a "$TMP/src/migrations" "$REL/migrations"
echo "$APP_VERSION" > "$REL/VERSION"
ln -sfn "$REL" "$BASE/current"
if [[ -n "$UPDATE_PUBKEY" ]]; then echo "$UPDATE_PUBKEY" > "$BASE/shared/keys/update.pub"; fi

COOKIE_SECURE=false
if [[ "$TLS_MODE" != "none" ]]; then COOKIE_SECURE=true; fi
LIC_URL="https://lizenz.gunsession.de"
if [[ "$LICENSE_SERVER" == "j" ]]; then LIC_URL="http://127.0.0.1:${LIC_PORT}"; fi
cat > "$BASE/shared/.env" <<EOF
DATABASE_URL=postgresql://${DB_USER}:${DB_PASS}@127.0.0.1:5432/${DB_NAME}
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
UPLOADS_DIR=${BASE}/shared/uploads
APP_BASE=${BASE}
APP_HOST=localhost
COOKIE_SECURE=${COOKIE_SECURE}
INSTALL_MODE=done
TENANCY=${TENANCY}
PLATFORM_HOST=${PLATFORM_HOST}
UPDATE_GITHUB_REPO=${GH_REPO}
UPDATE_CHANNEL=${CHANNEL}
UPDATE_GITHUB_BRANCH=${CHANNEL}
LICENSE_SERVER_URL=${LIC_URL}
LICENSE_REPORT=true
EOF
chown -R schiessbuch:schiessbuch "$BASE" /var/log/schiessbuch
chmod 755 "$BASE" "$BASE/releases" "$BASE/shared/uploads"
chmod 751 "$BASE/shared"
chmod 750 "$BASE/shared/updates" "$BASE/shared/backups" "$BASE/shared/modules" "$BASE/shared/keys"
chmod 600 "$BASE/shared/.env"
chmod -R a+rX "$BASE/releases"

# ---------- Lizenzserver (Dateien, Schlüssel, Konfiguration) ----------
INSTALL_ID="$(tr -d '[:space:]' < "$BASE/shared/install_id")"
LIC_ADMIN_TOKEN=""
if [[ "$LICENSE_SERVER" == "j" ]]; then
  info "Richte den Lizenzserver ein ..."
  id gslizenz >/dev/null 2>&1 || useradd --system --home-dir "$LIC_VAR" --shell /usr/sbin/nologin gslizenz
  mkdir -p "$LIC_DIR" "$LIC_ETC" "$LIC_VAR" /var/log/gunsession-lizenz
  cp -a "$TMP/src/license-server/." "$LIC_DIR/"
  cat > "$LIC_ETC/config.php" <<EOF
<?php
return [
    'db' => '${LIC_VAR}/lizenz.sqlite',
    'key' => '${LIC_ETC}/signing.key',
    'admin_token' => '${LIC_ETC}/admin.token',
    'default_max_tenants' => 1,
    'license_days' => 90,
    'grace_days' => 30,
];
EOF
  LIC_ADMIN_TOKEN="$(gen_hex 24)"
  echo "$LIC_ADMIN_TOKEN" > "$LIC_ETC/admin.token"
  LIC_PUB="$(GS_LICENSE_CONF="$LIC_ETC/config.php" php "$LIC_DIR/bin/lizenz.php" keygen)"
  chown -R root:gslizenz "$LIC_ETC"
  chmod 750 "$LIC_ETC"
  chmod 640 "$LIC_ETC"/*
  chown -R gslizenz:gslizenz "$LIC_VAR" /var/log/gunsession-lizenz
  chmod 750 "$LIC_VAR"
  chmod -R a+rX "$LIC_DIR"
  echo "$LIC_PUB" > "$BASE/shared/keys/license.pub"
  chown schiessbuch:schiessbuch "$BASE/shared/keys/license.pub"
  chmod 640 "$BASE/shared/keys/license.pub"
fi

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
if [[ "$LICENSE_SERVER" == "j" ]]; then
  cat > "$POOLDIR/gunsession-lizenz.conf" <<EOF
[gunsession-lizenz]
user = gslizenz
group = gslizenz
listen = /run/php/gunsession-lizenz.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 30s
env[GS_LICENSE_CONF] = ${LIC_ETC}/config.php
security.limit_extensions = .php
php_admin_value[display_errors] = off
php_admin_value[log_errors] = on
php_admin_value[error_log] = /var/log/gunsession-lizenz/php-error.log
EOF
fi
php-fpm"${PHPV}" -t >/dev/null 2>&1 || { php-fpm"${PHPV}" -t; die "PHP-FPM-Konfiguration fehlerhaft."; }
systemctl enable "php${PHPV}-fpm"
systemctl restart "php${PHPV}-fpm"

# ---------- Betreiberwerkzeug gunsession-cli ----------
cat > /usr/local/sbin/gunsession-cli <<'CLI'
#!/usr/bin/env bash
# gunsession-cli status | rollback | channel [beta|rc|approved] | tenants | tenant-create [--platform] <kuerzel> <host> <verein> <email> <vorname> <nachname>
#                tenant-suspend <kuerzel> | tenant-activate <kuerzel> | reset-admin <kuerzel> <email> | license | license-report | maintenance-off
set -euo pipefail
BASE=/var/www/schiessbuch
[[ $EUID -eq 0 ]] || { echo "Bitte als root ausführen." >&2; exit 1; }
PHPV="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
envval() { sed -n "s/^$1=//p" "$BASE/shared/.env" | head -n1; }
URL="$(envval DATABASE_URL)"
DBNAME="${URL##*/}"
TMPU="${URL#postgresql://}"
DBUSER="${TMPU%%:*}"
psql_db() { runuser -u postgres -- psql -d "$DBNAME" -v ON_ERROR_STOP=1 "$@"; }
tenant_php() { runuser -u schiessbuch -- php "$BASE/current/php/bin/tenant.php" "$@"; }
usage() { sed -n '2,4p' "$0" >&2; exit 1; }
case "${1:-help}" in
  status)
    echo "Aktive Version: $(cat "$BASE/current/VERSION" 2>/dev/null || echo unbekannt) ($(readlink -f "$BASE/current"))"
    echo "Kanal: $(envval UPDATE_CHANNEL)   Betriebsart: $(envval TENANCY)"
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
  channel)
    if [[ -z "${2:-}" ]]; then echo "Kanal: $(envval UPDATE_CHANNEL)"; exit 0; fi
    [[ "$2" =~ ^(beta|rc|approved)$ ]] || { echo "Kanal: beta, rc oder approved" >&2; exit 1; }
    for k in UPDATE_CHANNEL UPDATE_GITHUB_BRANCH; do
      if grep -q "^$k=" "$BASE/shared/.env"; then sed -i "s/^$k=.*/$k=$2/" "$BASE/shared/.env"; else echo "$k=$2" >> "$BASE/shared/.env"; fi
    done
    echo "Kanal gesetzt: $2"
    ;;
  tenants) tenant_php list ;;
  tenant-create)
    platform=false
    if [[ "${2:-}" == "--platform" ]]; then platform=true; shift; fi
    slug="${2:-}"; host="${3:-}"; club="${4:-}"; email="${5:-}"; first="${6:-}"; last="${7:-}"
    [[ -n "$slug" && -n "$host" && -n "$club" && -n "$email" && -n "$first" && -n "$last" ]] || usage
    [[ "$slug" =~ ^[a-z][a-z0-9]{1,30}$ ]] || { echo "Kürzel: a-z und 0-9, 2 bis 31 Zeichen, mit Buchstabe beginnen." >&2; exit 1; }
    [[ "$host" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || { echo "Hostname ungültig." >&2; exit 1; }
    [[ "$(envval TENANCY)" == "multi" ]] || { echo "Nur im Mehrmandanten-Betrieb." >&2; exit 1; }
    if [[ "$platform" == "false" ]]; then
      tenant_php can-create || { echo "Die Lizenz erlaubt keine weiteren Vereine." >&2; exit 1; }
    fi
    psql_db -Atq -v role="t_${slug}" -v schema="t_${slug}" -v app="$DBUSER" -v slug="$slug" -v host="$host" -v plat="$platform" <<'SQL'
SELECT format('CREATE ROLE %I NOLOGIN', :'role') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'role')
\gexec
GRANT :"role" TO :"app";
CREATE SCHEMA :"schema" AUTHORIZATION :"role";
INSERT INTO control.tenants(slug, host, schema_name, role_name, is_platform) VALUES (:'slug', :'host', :'schema', :'role', (:'plat')::boolean);
SQL
    p="$(openssl rand -base64 64 | tr -dc 'A-Za-z0-9')"
    pw="${SB_TENANT_PW:-${p:0:20}}"
    printf '%s' "$pw" | tenant_php init "$slug" "$club" "$email" "$first" "$last"
    echo "Verein ${slug}: https://${host}/  Admin: ${email}  Passwort: ${pw}"
    ;;
  tenant-suspend|tenant-activate)
    [[ -n "${2:-}" ]] || usage
    st=suspended; [[ "$1" == "tenant-activate" ]] && st=active
    n="$(psql_db -At -v slug="$2" -v st="$st" <<'SQL'
UPDATE control.tenants SET status = :'st' WHERE slug = :'slug' AND NOT is_platform RETURNING 1;
SQL
)"
    [[ "$n" == "1" ]] && echo "Status: $st" || { echo "Verein nicht gefunden." >&2; exit 1; }
    ;;
  reset-admin)
    [[ -n "${2:-}" && -n "${3:-}" ]] || usage
    echo "Neues Passwort für ${3}: $(tenant_php reset-admin "$2" "$3")"
    ;;
  license) tenant_php license ;;
  license-report) tenant_php report ;;
  maintenance-off)
    rm -f "$BASE/shared/maintenance.flag"
    echo "Wartungsmodus aus."
    ;;
  *) sed -n '2,4p' "$0" ;;
esac
CLI
chmod 755 /usr/local/sbin/gunsession-cli

# ---------- Migrationen und erster Administrator ----------
info "Führe Migrationen aus und lege den ersten Administrator an ..."
if [[ "$TENANCY" == "multi" ]]; then
  SB_TENANT_PW="$ADMIN_PW" /usr/local/sbin/gunsession-cli tenant-create --platform platform "$PLATFORM_HOST" "$CLUB_NAME" "$ADMIN_EMAIL" "$ADMIN_FIRST" "$ADMIN_LAST" >/dev/null
else
  printf '%s' "$ADMIN_PW" | runuser -u schiessbuch -- php "$BASE/current/php/bin/tenant.php" init - "$CLUB_NAME" "$ADMIN_EMAIL" "$ADMIN_FIRST" "$ADMIN_LAST" >/dev/null
fi

# ---------- Nginx ----------
info "Konfiguriere Nginx ..."
rm -f /etc/nginx/sites-enabled/default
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

location ~ /[.] {
    deny all;
}
SNIP

TLS_ON=0; REDIRECT=0; CERT=""; KEY=""
write_nginx() {
  local http_body https_block="" ds=""
  if [[ "$TENANCY" == "multi" ]]; then ds=" default_server"; fi
  if [[ "$REDIRECT" == 1 ]]; then
    http_body='    location / { return 301 https://$host$request_uri; }'
  else
    http_body='    include /etc/nginx/snippets/schiessbuch-app.conf;'
  fi
  if [[ "$TLS_ON" == 1 ]]; then
    https_block="server {
    listen 443 ssl${ds};
    listen [::]:443 ssl${ds};
    http2 on;
    server_name ${SERVER_NAMES};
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
    server_name ${SERVER_NAMES};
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
  ADD=()
  if [[ "$TENANCY" == "multi" ]]; then ADD=(-addext "subjectAltName=DNS:${PLATFORM_HOST},DNS:*.${TENANT_DOMAIN}"); fi
  openssl req -x509 -nodes -newkey rsa:4096 -days 825 -keyout /etc/nginx/ssl/schiessbuch.key -out /etc/nginx/ssl/schiessbuch.crt -subj "/CN=${CN}" "${ADD[@]}" 2>/dev/null
  chmod 600 /etc/nginx/ssl/schiessbuch.key
  TLS_ON=1; CERT=/etc/nginx/ssl/schiessbuch.crt; KEY=/etc/nginx/ssl/schiessbuch.key
fi
if [[ "$TLS_MODE" == "custom" ]]; then
  TLS_ON=1; REDIRECT=1; CERT="$CERT_FILE"; KEY="$KEY_FILE"
fi
write_nginx

if [[ "$LICENSE_SERVER" == "j" ]]; then
  echo 'limit_req_zone $binary_remote_addr zone=gslizenz:1m rate=30r/m;' > /etc/nginx/conf.d/gunsession-lizenz-limit.conf
  cat > /etc/nginx/sites-available/gunsession-lizenz <<NGX
# Lizenzserver: nur über die lokale Adresse erreichbar
server {
    listen 127.0.0.1:${LIC_PORT};
    server_name _;
    root ${LIC_DIR}/public;
    location / {
        limit_req zone=gslizenz burst=20 nodelay;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME ${LIC_DIR}/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:/run/php/gunsession-lizenz.sock;
    }
}
NGX
  ln -sf /etc/nginx/sites-available/gunsession-lizenz /etc/nginx/sites-enabled/gunsession-lizenz
  nginx -t
  systemctl reload nginx
fi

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

# ---------- Let's Encrypt (nur Einzelverein) ----------
LE_OK="-"
if [[ "$TLS_MODE" == "letsencrypt" ]]; then
  info "Fordere Zertifikat bei Let's Encrypt an ..."
  if certbot certonly --webroot -w /var/www/letsencrypt -d "$DOMAIN" -m "$LE_EMAIL" --agree-tos --no-eff-email --non-interactive; then
    mkdir -p /etc/letsencrypt/renewal-hooks/deploy
    echo '#!/bin/sh' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    echo 'systemctl reload nginx' >> /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
    TLS_ON=1; REDIRECT=1
    CERT="/etc/letsencrypt/live/${DOMAIN}/fullchain.pem"; KEY="/etc/letsencrypt/live/${DOMAIN}/privkey.pem"
    write_nginx
    LE_OK="ok"
  else
    LE_OK="fehlgeschlagen"
    warn "Zertifikat nicht ausgestellt (zeigt die Domain auf diesen Server, sind Port 80/443 offen?)."
  fi
fi

# ---------- Lizenz: Freischaltung dieser Installation und regelmäßige Meldung ----------
if [[ "$LICENSE_SERVER" == "j" ]]; then
  runuser -u gslizenz -- env GS_LICENSE_CONF="$LIC_ETC/config.php" php "$LIC_DIR/bin/lizenz.php" approve "$INSTALL_ID" "$LICENSE_MAX" 365 >/dev/null
fi
cat > /etc/systemd/system/gunsession-report.service <<EOF
[Unit]
Description=GUNSESSION LOG Lizenzmeldung

[Service]
Type=oneshot
User=schiessbuch
ExecStart=/usr/bin/php ${BASE}/current/php/bin/tenant.php report
EOF
cat > /etc/systemd/system/gunsession-report.timer <<'EOF'
[Unit]
Description=Tägliche Lizenzmeldung

[Timer]
OnCalendar=daily
RandomizedDelaySec=1h
Persistent=true

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now gunsession-report.timer
if [[ "$LICENSE_SERVER" == "j" ]]; then
  runuser -u schiessbuch -- php "$BASE/current/php/bin/tenant.php" report || warn "Erste Lizenzmeldung fehlgeschlagen (später: gunsession-cli license-report)."
fi

# ---------- Backups, Logrotate ----------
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
Description=GUNSESSION LOG Datenbank-Backup

[Service]
Type=oneshot
User=schiessbuch
ExecStart=/usr/local/sbin/schiessbuch-backup ${BACKUP_DAYS}
EOF
cat > /etc/systemd/system/schiessbuch-backup.timer <<'EOF'
[Unit]
Description=Tägliches Backup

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
/var/log/schiessbuch/*.log /var/log/gunsession-lizenz/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
}
EOF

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
  echo "# GUNSESSION LOG - Zugangsdaten ($(date '+%Y-%m-%d %H:%M'))"
  echo "# Datei sicher aufbewahren, nicht ins Git-Repo einchecken!"
  echo
  echo "[Server]"
  echo "MODE=${TENANCY}"
  echo "IP=${IP}"
  echo "URL=${SCHEME}://${HOSTLABEL}/"
  echo "API_HEALTH=${SCHEME}://${HOSTLABEL}/api/v1/health"
  echo "SERVER_NAMES=${SERVER_NAMES}"
  echo "TLS_MODE=${TLS_MODE}"
  echo "LETSENCRYPT=${LE_OK}"
  echo "MAX_UPLOAD_MB=${UPLOAD_MB}"
  echo "PHP_VERSION=${PHPV}"
  echo "CORE_VERSION=${APP_VERSION}"
  echo "UPDATE_CHANNEL=${CHANNEL}"
  echo "CODE_SOURCE=${GH_REPO}@${CHANNEL}"
  echo
  echo "[Anwendung]"
  echo "CLUB_NAME=${CLUB_NAME}"
  echo "ADMIN_EMAIL=${ADMIN_EMAIL}"
  echo "ADMIN_PASSWORD=${ADMIN_PW}"
  if [[ "$TENANCY" == "multi" ]]; then echo "VEREINE=https://<kuerzel>.${TENANT_DOMAIN}/  (anlegen: gunsession-cli tenant-create)"; fi
  echo "APP_SECRET=${APP_SECRET}"
  echo "UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}"
  echo "APP_ENV_FILE=${BASE}/shared/.env"
  echo "UPDATE_PUBKEY_FILE=${BASE}/shared/keys/update.pub"
  echo
  echo "[Lizenz]"
  echo "INSTALL_ID=${INSTALL_ID}"
  echo "LICENSE_SERVER_URL=${LIC_URL}"
  if [[ "$LICENSE_SERVER" == "j" ]]; then
    echo "LICENSE_ADMIN_TOKEN=${LIC_ADMIN_TOKEN}"
    echo "LICENSE_MAX_CLUBS=${LICENSE_MAX}"
    echo "STATISTIK=curl -H 'Authorization: Bearer <LICENSE_ADMIN_TOKEN>' http://127.0.0.1:${LIC_PORT}/v1/stats"
  fi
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
  echo "WERKZEUG=gunsession-cli status | channel | tenants | tenant-create | reset-admin | license | rollback | maintenance-off"
} > /root/credentials.txt
chmod 600 /root/credentials.txt

ui_msg "Fertig!\n\nKanal: ${CHANNEL}, Version ${APP_VERSION}\nAdresse: ${SCHEME}://${HOSTLABEL}/\nAdministrator: ${ADMIN_EMAIL}\n\nAlle Zugangsdaten stehen in /root/credentials.txt.\nBetreiberwerkzeug: gunsession-cli"
echo
echo "${C_G}==============================================${C_0}"
echo " Fertig!  Kanal: ${CHANNEL}, Kern ${APP_VERSION}, PHP ${PHPV}, Betriebsart ${TENANCY}"
echo " Adresse      : ${SCHEME}://${HOSTLABEL}/"
echo " Zugangsdaten : /root/credentials.txt"
echo " Werkzeug     : gunsession-cli status"
echo "${C_G}==============================================${C_0}"
