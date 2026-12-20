#!/usr/bin/env bash
# Schießbuch - Installer für Debian 13 (Variante 1: Script-Installer)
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
# SB_MODE=script (Standard): fragt alles ab und legt den ersten Admin an.
# SB_MODE=web (setzt bootstrap.sh): richtet nur das System ein; Verein und Admin
#   werden danach im Browser unter /setup mit einem einmaligen Token eingerichtet.
# Jede Abfrage lässt sich per Umgebungsvariable SB_<NAME> vorbelegen
# (z.B. SB_DOMAIN=schiessbuch.example.de). Vorbelegte Werte werden nicht abgefragt.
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
mkdir "$TMP/src"
info "Lade Code aus ${GH_REPO}@${GH_BRANCH} ..."
retry curl -4 -fsSL "${AUTH[@]}" -H "Accept: application/vnd.github+json" \
  "https://api.github.com/repos/${GH_REPO}/tarball/${GH_BRANCH}" -o "$TMP/repo.tgz" \
  || die "Download von GitHub fehlgeschlagen (Repo, Branch oder Token prüfen)."
tar xzf "$TMP/repo.tgz" -C "$TMP/src" --strip-components=1
[[ -f "$TMP/src/backend/app/main.py" ]] || die "backend/app/main.py fehlt im Repo."

# ---------- Abfragen ----------
echo
ask DOMAIN    "Domain/Servername für Nginx (z.B. schiessbuch.example.de, _ = beliebig)" "_"
ask UPLOAD_MB "Max. Upload-Größe für Web-Updates in MB" "100"
CUR_TZ="$(timedatectl show -p Timezone --value 2>/dev/null || true)"
ask TZ_NAME   "Zeitzone" "${CUR_TZ:-Europe/Berlin}"
[[ -e "/usr/share/zoneinfo/${TZ_NAME}" ]] || die "Unbekannte Zeitzone: ${TZ_NAME}"
ask TLS_MODE  "TLS (none = Reverse Proxy davor / selfsigned)" "none"
TLS_MODE="${TLS_MODE,,}"
[[ "$TLS_MODE" =~ ^(none|selfsigned)$ ]] || die "TLS-Modus muss 'none' oder 'selfsigned' sein."
ask DB_NAME   "Datenbankname" "schiessbuch"
ask DB_USER   "Datenbank-Benutzer" "schiessbuch"
[[ "$DB_NAME" =~ ^[a-z_][a-z0-9_]*$ && "$DB_USER" =~ ^[a-z_][a-z0-9_]*$ ]] \
  || die "Datenbank- und Benutzername: nur a-z, 0-9 und _, nicht mit Ziffer beginnen."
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
 Code          : ${GH_REPO} @ ${GH_BRANCH} $([[ -n $GH_TOKEN ]] && echo "(mit Token)" || echo "(öffentlich)")
 Domain        : ${DOMAIN}
 Datenbank     : PostgreSQL, DB=${DB_NAME}, User=${DB_USER}
 Upload-Limit  : ${UPLOAD_MB} MB
 TLS           : ${TLS_MODE}
 Zeitzone      : ${TZ_NAME}
 Firewall      : $([[ $FIREWALL == j ]] && echo ufw || echo aus)
$([[ $MODE == script ]] && echo " Verein/Admin  : ${CLUB_NAME} / ${ADMIN_FIRST} ${ADMIN_LAST} <${ADMIN_EMAIL}>" || echo " Einrichtung   : später im Browser unter /setup (Token folgt)")
 Passwörter    : werden zufällig erzeugt -> /root/credentials.txt
EOF
echo
ask_yn GO "Installation jetzt starten?" "j"
[[ "$GO" == "j" ]] || die "Abbruch durch Benutzer."

# ---------- Pakete ----------
APT=(apt-get -o Acquire::Retries=5 -o Acquire::ForceIPv4=true -o Acquire::http::Timeout=30 -y)
info "Installiere Pakete ..."
mkdir -p /etc/apt/apt.conf.d
echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4
retry "${APT[@]}" update
PKGS=(locales nginx postgresql python3 python3-venv openssl unzip curl ca-certificates)
if [[ "$FIREWALL" == "j" ]]; then PKGS+=(ufw); fi
retry "${APT[@]}" install --no-install-recommends "${PKGS[@]}"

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

# ---------- Anwendung ----------
info "Installiere Anwendung ..."
id schiessbuch >/dev/null 2>&1 || useradd --system --home-dir "$BASE" --shell /usr/sbin/nologin schiessbuch

REL="${BASE}/releases/r$(date +%Y%m%d%H%M%S)"
mkdir -p "$BASE"/{releases,shared/uploads,incoming} "$REL/web"
cp -a "$TMP/src/backend" "$REL/backend"
if [[ -d "$TMP/src/web/public" ]]; then
  cp -a "$TMP/src/web/public" "$REL/web/public"
else
  mkdir -p "$REL/web/public"
  cat > "$REL/web/public/index.html" <<'HTML'
<!doctype html><meta charset="utf-8"><title>Schießbuch</title>
<h1>Schießbuch - Server läuft</h1><p><a href="/api/docs">API-Dokumentation</a></p>
HTML
fi
( cd "$REL/backend"
  for d in app app/core app/modules app/modules/*; do
    if [[ -d "$d" ]]; then touch "$d/__init__.py"; fi
  done )

python3 -m venv "$BASE/shared/venv"
retry "$BASE/shared/venv/bin/pip" install --no-cache-dir -q --retries 5 --upgrade pip
retry "$BASE/shared/venv/bin/pip" install --no-cache-dir -q --retries 5 -r "$REL/backend/requirements.txt"

ln -sfn "$REL" "$BASE/current"
chmod -R a+rX "$BASE/releases"
chown -R schiessbuch:www-data "$BASE/shared/uploads"
chmod 755 "$BASE" "$BASE/shared" "$BASE/shared/uploads"
chmod 750 "$BASE/incoming"; chown schiessbuch:www-data "$BASE/incoming"

cat > "$BASE/shared/.env" <<EOF
DATABASE_URL=postgresql://${DB_USER}:${DB_PASS}@127.0.0.1:5432/${DB_NAME}
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
UPLOADS_DIR=${BASE}/shared/uploads
ENABLED_MODULES=
INSTALL_MODE=${MODE}
EOF
if [[ "$MODE" == "web" ]]; then echo "SETUP_TOKEN=${SETUP_TOKEN}" >> "$BASE/shared/.env"; fi
chown root:schiessbuch "$BASE/shared/.env"
chmod 640 "$BASE/shared/.env"

if [[ "$MODE" == "script" ]]; then
  info "Führe Migrationen aus und lege den Admin an ..."
  printf '%s' "${ADMIN_PW}" | runuser -u schiessbuch -- \
    env -C "$BASE/current/backend" PYTHONDONTWRITEBYTECODE=1 \
    "$BASE/shared/venv/bin/python" -m app.cli init \
      --club-name "${CLUB_NAME}" --email "${ADMIN_EMAIL}" \
      --first "${ADMIN_FIRST}" --last "${ADMIN_LAST}" --password-stdin
  touch "$BASE/shared/installed.lock"
fi

# ---------- systemd-Dienst ----------
cat > /etc/systemd/system/schiessbuch-api.service <<'UNIT'
[Unit]
Description=Schiessbuch API
After=network.target postgresql.service

[Service]
User=schiessbuch
Group=schiessbuch
WorkingDirectory=/var/www/schiessbuch/current/backend
EnvironmentFile=/var/www/schiessbuch/shared/.env
Environment=PYTHONDONTWRITEBYTECODE=1
ExecStart=/var/www/schiessbuch/shared/venv/bin/uvicorn app.main:app --host 127.0.0.1 --port 8000 --proxy-headers
Restart=on-failure
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now schiessbuch-api

ok=0
for _ in {1..30}; do
  if curl -fs http://127.0.0.1:8000/api/v1/health >/dev/null; then ok=1; break; fi
  sleep 1
done
if [[ $ok -ne 1 ]]; then
  journalctl -u schiessbuch-api --no-pager -n 40 || true
  die "Die API startet nicht (siehe Log oben)."
fi

# ---------- TLS (optional selbstsigniert) ----------
LISTEN_TLS=""
if [[ "$TLS_MODE" == "selfsigned" ]]; then
  mkdir -p /etc/nginx/ssl
  CN="$DOMAIN"; if [[ "$CN" == "_" ]]; then CN="$(hostname -f 2>/dev/null || hostname)"; fi
  openssl req -x509 -nodes -newkey rsa:4096 -days 825 \
    -keyout /etc/nginx/ssl/schiessbuch.key -out /etc/nginx/ssl/schiessbuch.crt \
    -subj "/CN=${CN}" 2>/dev/null
  chmod 600 /etc/nginx/ssl/schiessbuch.key
  LISTEN_TLS=$'    listen 443 ssl default_server;\n    listen [::]:443 ssl default_server;\n    ssl_certificate /etc/nginx/ssl/schiessbuch.crt;\n    ssl_certificate_key /etc/nginx/ssl/schiessbuch.key;\n    ssl_protocols TLSv1.2 TLSv1.3;'
fi

# ---------- Nginx ----------
info "Konfiguriere Nginx ..."
rm -f /etc/nginx/sites-enabled/default
grep -q 'server_tokens off' /etc/nginx/nginx.conf || sed -i '/http {/a \    server_tokens off;' /etc/nginx/nginx.conf

cat > /etc/nginx/sites-available/schiessbuch <<NGX
server {
    listen 80 default_server;
    listen [::]:80 default_server;
${LISTEN_TLS}
    server_name ${DOMAIN};

    root /var/www/schiessbuch/current/web/public;
    index index.html;

    client_max_body_size ${UPLOAD_MB}m;

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;

    location / {
        try_files \$uri \$uri/ =404;
    }

    location /api/ {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 60s;
    }

    location /setup {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }

    location /uploads/ {
        alias /var/www/schiessbuch/shared/uploads/;
        expires 1h;
    }

    location ~ /\. { deny all; }
}
NGX
ln -sf /etc/nginx/sites-available/schiessbuch /etc/nginx/sites-enabled/schiessbuch
nginx -t
systemctl enable --now nginx
systemctl reload nginx

# ---------- Firewall ----------
if [[ "$FIREWALL" == "j" ]]; then
  info "Aktiviere Firewall ..."
  SSH_PORT="$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}')"
  SSH_PORT="${SSH_PORT:-22}"
  ufw allow "${SSH_PORT}/tcp"
  ufw allow 80/tcp
  if [[ "$TLS_MODE" == "selfsigned" ]]; then ufw allow 443/tcp; fi
  ufw --force enable
fi

# ---------- credentials.txt ----------
IP="$(hostname -I | awk '{print $1}')"
HOSTLABEL="$DOMAIN"; if [[ "$HOSTLABEL" == "_" ]]; then HOSTLABEL="$IP"; fi
{
  echo "# Schießbuch - Zugangsdaten ($(date '+%Y-%m-%d %H:%M'))"
  echo "# Datei sicher aufbewahren, nicht ins Git-Repo einchecken!"
  echo
  echo "[Server]"
  echo "MODE=${MODE}"
  echo "IP=${IP}"
  echo "URL_HTTP=http://${HOSTLABEL}/"
  echo "API_DOCS=http://${HOSTLABEL}/api/docs"
  echo "API_HEALTH=http://${HOSTLABEL}/api/v1/health"
  echo "SERVER_NAME=${DOMAIN}"
  echo "TLS_MODE=${TLS_MODE}"
  echo "MAX_UPLOAD_MB=${UPLOAD_MB}"
  echo
  echo "[Anwendung]"
  if [[ "$MODE" == "script" ]]; then
    echo "CLUB_NAME=${CLUB_NAME}"
    echo "ADMIN_EMAIL=${ADMIN_EMAIL}"
    echo "ADMIN_PASSWORD=${ADMIN_PW}"
  else
    echo "SETUP_URL=http://${HOSTLABEL}/setup"
    echo "SETUP_TOKEN=${SETUP_TOKEN}"
  fi
  echo "APP_SECRET=${APP_SECRET}"
  echo "UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}"
  echo "CODE_SOURCE=${GH_REPO}@${GH_BRANCH}"
  echo "APP_ENV_FILE=${BASE}/shared/.env"
  echo "SERVICE=schiessbuch-api"
  echo
  echo "[Datenbank]"
  echo "DB_ENGINE=postgresql"
  echo "DB_HOST=127.0.0.1"
  echo "DB_PORT=5432"
  echo "DB_NAME=${DB_NAME}"
  echo "DB_USER=${DB_USER}"
  echo "DB_PASSWORD=${DB_PASS}"
} > /root/credentials.txt
chmod 600 /root/credentials.txt

echo
echo "${C_G}==============================================${C_0}"
echo " Fertig!  Modus: ${MODE}"
echo " Webserver   : http://${HOSTLABEL}/"
echo " API-Docs    : http://${HOSTLABEL}/api/docs"
if [[ "$MODE" == "web" ]]; then
  echo " Einrichtung : http://${HOSTLABEL}/setup"
  echo " Setup-Token : ${SETUP_TOKEN}"
fi
echo " Zugangsdaten: /root/credentials.txt"
echo "${C_G}==============================================${C_0}"
