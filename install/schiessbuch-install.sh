#!/usr/bin/env bash
# Schießbuch - Container-Provisionierung (läuft IM LXC-Container).
# Wird vom Host-Script create-schiessbuch-lxc.sh geladen und ausgeführt.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
export LANG=C LC_ALL=C
# shellcheck disable=SC1091
source /root/.provision.env
cd /tmp
BASE=/var/www/schiessbuch

# --- DNS-Robustheit: manche Router vertragen parallele A/AAAA-Anfragen nicht ---
DNS_FALLBACK_DONE=0
dns_fallback() {
  [[ $DNS_FALLBACK_DONE -eq 1 ]] && return 0
  echo "Setze Fallback-DNS 8.8.8.8 / 1.1.1.1 ..."
  printf 'nameserver 8.8.8.8\nnameserver 1.1.1.1\noptions single-request-reopen\n' > /etc/resolv.conf
  DNS_FALLBACK_DONE=1
}
grep -q 'single-request' /etc/resolv.conf 2>/dev/null || echo 'options single-request-reopen' >> /etc/resolv.conf

# --- Wiederholungen bei Netzwerkfehlern (ab dem 2. Fehlversuch Fallback-DNS) ---
retry() {
  local n
  for n in 1 2 3 4 5; do
    "$@" && return 0
    echo "Fehlgeschlagen (Versuch ${n}/5): $* - warte 10 s ..."
    [[ $n -ge 2 ]] && dns_fallback
    sleep 10
  done
  return 1
}
APT=(apt-get -o Acquire::Retries=5 -o Acquire::ForceIPv4=true -o Acquire::http::Timeout=30 -y)

# apt dauerhaft auf IPv4 festlegen (vermeidet Probleme mit AAAA-Abfragen)
mkdir -p /etc/apt/apt.conf.d
echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4

# --- DNS prüfen (A und AAAA wie bei apt), sonst gleich Fallback-DNS setzen ---
dns_test() { getent ahosts deb.debian.org >/dev/null 2>&1; }
echo "Prüfe DNS ..."
dns_ok=0
for _ in {1..15}; do
  if dns_test; then dns_ok=1; break; fi
  sleep 2
done
if [[ $dns_ok -ne 1 ]]; then
  echo "WARNUNG: DNS im Container funktioniert nicht zuverlässig."
  dns_fallback
  for _ in {1..15}; do
    if dns_test; then dns_ok=1; break; fi
    sleep 2
  done
fi
if [[ $dns_ok -ne 1 ]]; then
  echo "FEHLER: DNS funktioniert auch mit Fallback nicht. Netzwerk (Bridge, Gateway, Firewall) prüfen."
  exit 1
fi

# --- Root-Passwort & Zeitzone ---
echo "root:${ROOT_PW}" | chpasswd
ln -sf "/usr/share/zoneinfo/${TZ_NAME}" /etc/localtime
echo "${TZ_NAME}" > /etc/timezone

# --- Pakete (Locale VOR PostgreSQL, sonst SQL_ASCII-Cluster) ---
retry "${APT[@]}" update
retry "${APT[@]}" upgrade
retry "${APT[@]}" install --no-install-recommends locales
sed -i 's/^# *\(de_DE.UTF-8 UTF-8\)/\1/; s/^# *\(en_US.UTF-8 UTF-8\)/\1/' /etc/locale.gen
locale-gen
update-locale LANG=de_DE.UTF-8 LC_ALL=de_DE.UTF-8
export LANG=de_DE.UTF-8 LC_ALL=de_DE.UTF-8
retry "${APT[@]}" install --no-install-recommends \
  nginx postgresql postgresql-contrib python3 python3-venv \
  openssl unzip curl ca-certificates ufw

# --- PostgreSQL ---
systemctl enable --now postgresql
ENC="$(su postgres -c "psql -Atc 'SHOW server_encoding'" 2>/dev/null || true)"
[[ "$ENC" == "UTF8" ]] || { echo "FEHLER: PostgreSQL-Cluster ist nicht UTF8 (ist: ${ENC:-?})"; exit 1; }
su postgres -c "psql -v ON_ERROR_STOP=1" <<SQL
CREATE ROLE "${DB_USER}" LOGIN PASSWORD '${DB_PASS}';
CREATE DATABASE "${DB_NAME}" OWNER "${DB_USER}" ENCODING 'UTF8' TEMPLATE template0;
SQL

# --- Systembenutzer ---
id schiessbuch &>/dev/null || useradd --system --home-dir "$BASE" --shell /usr/sbin/nologin schiessbuch

# --- Code aus GitHub holen ---
TMP="$(mktemp -d)"; mkdir "$TMP/src"
AUTH=(); [[ -n "${GH_TOKEN:-}" ]] && AUTH=(-H "Authorization: Bearer ${GH_TOKEN}")
retry curl -4 -fsSL "${AUTH[@]}" -H "Accept: application/vnd.github+json" \
  "https://api.github.com/repos/${GH_REPO}/tarball/${GH_BRANCH}" -o "$TMP/repo.tgz" \
  || { echo "FEHLER: Download von GitHub fehlgeschlagen (Repo/Branch/Token prüfen)"; exit 1; }
tar xzf "$TMP/repo.tgz" -C "$TMP/src" --strip-components=1
[[ -f "$TMP/src/backend/app/main.py" ]] || { echo "FEHLER: backend/app/main.py fehlt im Repo"; exit 1; }

# --- Release-Struktur ---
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
    [[ -d "$d" ]] && touch "$d/__init__.py"
  done )
rm -rf "$TMP"

# --- Python-venv ---
python3 -m venv "$BASE/shared/venv"
retry "$BASE/shared/venv/bin/pip" install --no-cache-dir -q --retries 5 --upgrade pip
retry "$BASE/shared/venv/bin/pip" install --no-cache-dir -q --retries 5 -r "$REL/backend/requirements.txt"

ln -sfn "$REL" "$BASE/current"
chmod -R a+rX "$BASE/releases"
chown -R schiessbuch:www-data "$BASE/shared/uploads"
chmod 755 "$BASE" "$BASE/shared" "$BASE/shared/uploads"
chmod 750 "$BASE/incoming"; chown schiessbuch:www-data "$BASE/incoming"

# --- Anwendungs-Konfiguration ---
cat > "$BASE/shared/.env" <<EOF
DATABASE_URL=postgresql://${DB_USER}:${DB_PASS}@127.0.0.1:5432/${DB_NAME}
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
UPLOADS_DIR=${BASE}/shared/uploads
ENABLED_MODULES=
EOF
chown root:schiessbuch "$BASE/shared/.env"
chmod 640 "$BASE/shared/.env"

# --- Migrationen + Vereinsname + erster Admin ---
printf '%s' "${ADMIN_PW}" | runuser -u schiessbuch -- \
  env -C "$BASE/current/backend" PYTHONDONTWRITEBYTECODE=1 \
  "$BASE/shared/venv/bin/python" -m app.cli init \
    --club-name "${CLUB_NAME}" --email "${ADMIN_EMAIL}" \
    --first "${ADMIN_FIRST}" --last "${ADMIN_LAST}" --password-stdin

# --- systemd-Dienst ---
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
  curl -fs http://127.0.0.1:8000/api/v1/health >/dev/null && { ok=1; break; }
  sleep 1
done
if [[ $ok -ne 1 ]]; then
  journalctl -u schiessbuch-api --no-pager -n 40 || true
  echo "FEHLER: API startet nicht"; exit 1
fi

# --- TLS (optional selbstsigniert) ---
LISTEN_TLS=""
if [[ "${TLS_MODE}" == "selfsigned" ]]; then
  mkdir -p /etc/nginx/ssl
  CN="${DOMAIN}"; [[ "$CN" == "_" ]] && CN="${CT_HOSTNAME}"
  openssl req -x509 -nodes -newkey rsa:4096 -days 825 \
    -keyout /etc/nginx/ssl/schiessbuch.key -out /etc/nginx/ssl/schiessbuch.crt \
    -subj "/CN=${CN}" 2>/dev/null
  chmod 600 /etc/nginx/ssl/schiessbuch.key
  LISTEN_TLS=$'    listen 443 ssl default_server;\n    listen [::]:443 ssl default_server;\n    ssl_certificate /etc/nginx/ssl/schiessbuch.crt;\n    ssl_certificate_key /etc/nginx/ssl/schiessbuch.key;\n    ssl_protocols TLSv1.2 TLSv1.3;'
fi

# --- Nginx ---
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

# --- Firewall (im LXC ggf. nicht aktivierbar -> kein Abbruch) ---
{
  ufw allow 22/tcp
  ufw allow 80/tcp
  [[ "${TLS_MODE}" == "selfsigned" ]] && ufw allow 443/tcp
  ufw --force enable
} || echo "WARNUNG: ufw konnte nicht aktiviert werden (LXC-Einschränkung). Firewall ggf. am Proxmox-Host regeln."

# --- credentials.txt ---
IP="$(hostname -I | awk '{print $1}')"
cat > /root/credentials.txt <<EOF
# Schießbuch - Zugangsdaten ($(date '+%Y-%m-%d %H:%M'))
# Datei sicher aufbewahren, nicht ins Git-Repo einchecken!

[Container]
CTID=${CTID}
HOSTNAME=${CT_HOSTNAME}
IP=${IP}
ROOT_USER=root
ROOT_PASSWORD=${ROOT_PW}

[Webserver]
URL_HTTP=http://${IP}/
API_DOCS=http://${IP}/api/docs
API_HEALTH=http://${IP}/api/v1/health
SERVER_NAME=${DOMAIN}
TLS_MODE=${TLS_MODE}
MAX_UPLOAD_MB=${UPLOAD_MB}

[Anwendung]
CLUB_NAME=${CLUB_NAME}
ADMIN_EMAIL=${ADMIN_EMAIL}
ADMIN_PASSWORD=${ADMIN_PW}
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
CODE_SOURCE=${GH_REPO}@${GH_BRANCH}
APP_ENV_FILE=${BASE}/shared/.env
SERVICE=schiessbuch-api

[Datenbank]
DB_ENGINE=postgresql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASSWORD=${DB_PASS}
EOF
chmod 600 /root/credentials.txt
rm -f /root/.provision.env
