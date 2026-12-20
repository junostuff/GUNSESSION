#!/usr/bin/env bash
# Schießbuch - Proxmox LXC Installer (Debian 12 + Nginx + PostgreSQL)
# Auf dem Proxmox-Host als root ausführen.
set -euo pipefail

# ---------- Hilfsfunktionen ----------
C_B=$'\e[1m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_R=$'\e[31m'; C_0=$'\e[0m'
info() { echo "${C_G}[+]${C_0} $*"; }
warn() { echo "${C_Y}[!]${C_0} $*"; }
die()  { echo "${C_R}[x]${C_0} $*" >&2; exit 1; }

ask() {            # ask VAR "Frage" "Default"
  local var=$1 prompt=$2 def=${3:-} val
  read -r -p "${C_B}${prompt}${C_0} [${def}]: " val </dev/tty || true
  printf -v "$var" '%s' "${val:-$def}"
}
ask_yn() {         # ask_yn VAR "Frage" "j|n"
  local var=$1 prompt=$2 def=${3:-j} val
  while true; do
    read -r -p "${C_B}${prompt}${C_0} (j/n) [${def}]: " val </dev/tty || true
    val="${val:-$def}"
    case "${val,,}" in
      j|ja|y|yes) printf -v "$var" '%s' "j"; return;;
      n|nein|no)  printf -v "$var" '%s' "n"; return;;
    esac
  done
}
gen_pw() {         # alphanumerisch, Länge als Argument
  local p; p="$(openssl rand -base64 64 | tr -dc 'A-Za-z0-9')"; echo "${p:0:${1:-24}}"
}
gen_hex() { openssl rand -hex "${1:-32}"; }

# ---------- Vorprüfungen ----------
[[ $EUID -eq 0 ]] || die "Bitte als root ausführen."
for c in pct pveam pvesm pvesh openssl; do
  command -v "$c" >/dev/null || die "'$c' nicht gefunden - das ist kein Proxmox-Host."
done

echo "${C_B}=== Schießbuch LXC Installer ===${C_0}"
echo

# ---------- Abfragen: Container ----------
NEXT_ID="$(pvesh get /cluster/nextid)"
while true; do
  ask CTID "Container-ID" "$NEXT_ID"
  [[ "$CTID" =~ ^[0-9]+$ ]] || { warn "Nur Zahlen."; continue; }
  if pct status "$CTID" &>/dev/null || qm status "$CTID" &>/dev/null; then
    warn "ID $CTID ist bereits vergeben."; continue
  fi
  break
done
ask CT_HOSTNAME "Hostname" "schiessbuch"
ask CORES       "CPU-Kerne" "2"
ask RAM         "RAM in MB" "2048"
ask SWAP        "Swap in MB" "512"
ask DISK_GB     "Festplatte in GB" "16"

echo; echo "Verfügbare Storages für Container-Disk:"
pvesm status --content rootdir | awk 'NR>1 {printf "  - %s\n",$1}'
ask STORAGE "Storage für Rootfs" "local-lvm"

echo; echo "Verfügbare Storages für Templates:"
pvesm status --content vztmpl | awk 'NR>1 {printf "  - %s\n",$1}'
ask TEMPLATE_STORAGE "Storage für Templates" "local"

# ---------- Abfragen: Netzwerk ----------
echo
ask BRIDGE "Netzwerk-Bridge" "vmbr0"
ask VLAN   "VLAN-Tag (leer = keins)" ""
ask NET_MODE "IP-Konfiguration (dhcp/static)" "dhcp"
IP_CIDR=""; GATEWAY=""
if [[ "${NET_MODE,,}" == "static" ]]; then
  ask IP_CIDR "IP-Adresse mit Prefix (z.B. 192.168.1.50/24)" ""
  ask GATEWAY "Gateway" ""
  [[ -n "$IP_CIDR" && -n "$GATEWAY" ]] || die "IP und Gateway sind bei static Pflicht."
fi
ask DNS_SERVER "DNS-Server (leer = Host-Einstellung)" ""
ask DOMAIN "Domain/Servername für Nginx (z.B. schiessbuch.example.de, _ = beliebig)" "_"

# ---------- Abfragen: Anwendung ----------
echo
ask DB_NAME   "Datenbankname" "schiessbuch"
ask DB_USER   "Datenbank-Benutzer" "schiessbuch"
ask UPLOAD_MB "Max. Upload-Größe für Web-Updates in MB" "100"
ask TZ_NAME   "Zeitzone" "Europe/Berlin"
ask TLS_MODE  "TLS (none = Reverse Proxy davor / selfsigned)" "none"
[[ "${TLS_MODE,,}" =~ ^(none|selfsigned)$ ]] || die "TLS-Modus muss 'none' oder 'selfsigned' sein."
ask SSH_KEY_FILE "Pfad zu öffentlichem SSH-Key für root (leer = keiner)" ""
[[ -z "$SSH_KEY_FILE" || -f "$SSH_KEY_FILE" ]] || die "SSH-Key-Datei nicht gefunden."
ask_yn START_ONBOOT "Container beim Hostboot automatisch starten?" "j"

# ---------- Zufallswerte ----------
ROOT_PW="$(gen_pw 24)"
DB_PASS="$(gen_pw 32)"
APP_SECRET="$(gen_hex 32)"
UPLOAD_SECRET="$(gen_hex 32)"

# ---------- Zusammenfassung ----------
echo
echo "${C_B}--- Zusammenfassung ---${C_0}"
cat <<EOF
 CTID/Hostname : $CTID / $CT_HOSTNAME
 Ressourcen    : ${CORES} Kerne, ${RAM} MB RAM, ${SWAP} MB Swap, ${DISK_GB} GB auf $STORAGE
 Netzwerk      : $BRIDGE ${VLAN:+(VLAN $VLAN) }- ${NET_MODE}${IP_CIDR:+ $IP_CIDR gw $GATEWAY}
 Domain        : $DOMAIN
 Datenbank     : PostgreSQL, DB=$DB_NAME, User=$DB_USER
 Upload-Limit  : ${UPLOAD_MB} MB
 TLS           : $TLS_MODE
 Zeitzone      : $TZ_NAME
 Passwörter    : werden zufällig erzeugt -> /root/credentials.txt im Container
EOF
echo
ask_yn GO "Container jetzt erstellen?" "j"
[[ "$GO" == "j" ]] || die "Abbruch durch Benutzer."

# ---------- Template ----------
info "Aktualisiere Template-Liste ..."
pveam update >/dev/null
TEMPLATE="$(pveam available --section system | awk '/debian-12-standard/ {print $2}' | sort -V | tail -1)"
[[ -n "$TEMPLATE" ]] || die "Kein Debian-12-Template gefunden."
if ! pveam list "$TEMPLATE_STORAGE" | grep -q "$TEMPLATE"; then
  info "Lade Template $TEMPLATE ..."
  pveam download "$TEMPLATE_STORAGE" "$TEMPLATE"
fi

# ---------- Container erstellen ----------
NET="name=eth0,bridge=${BRIDGE}"
[[ -n "$VLAN" ]] && NET+=",tag=${VLAN}"
if [[ "${NET_MODE,,}" == "static" ]]; then NET+=",ip=${IP_CIDR},gw=${GATEWAY}"; else NET+=",ip=dhcp"; fi

ARGS=(
  "$CTID" "${TEMPLATE_STORAGE}:vztmpl/${TEMPLATE}"
  --hostname "$CT_HOSTNAME"
  --cores "$CORES" --memory "$RAM" --swap "$SWAP"
  --rootfs "${STORAGE}:${DISK_GB}"
  --net0 "$NET"
  --unprivileged 1 --features nesting=1
  --onboot "$([[ $START_ONBOOT == j ]] && echo 1 || echo 0)"
)
[[ -n "$DNS_SERVER"   ]] && ARGS+=(--nameserver "$DNS_SERVER")
[[ -n "$SSH_KEY_FILE" ]] && ARGS+=(--ssh-public-keys "$SSH_KEY_FILE")

info "Erstelle Container $CTID ..."
pct create "${ARGS[@]}"
pct start "$CTID"

info "Warte auf Netzwerk ..."
ok=0
for _ in {1..40}; do
  if pct exec "$CTID" -- getent hosts deb.debian.org >/dev/null 2>&1; then ok=1; break; fi
  sleep 2
done
[[ $ok -eq 1 ]] || die "Container hat kein Netzwerk/DNS. Prüfe Bridge, IP, Gateway, DNS."

# ---------- Provisionierung vorbereiten ----------
umask 077
ENV_FILE="$(mktemp)"; PROV_FILE="$(mktemp)"
cleanup() {
  rm -f "$ENV_FILE" "$PROV_FILE"
  pct exec "$CTID" -- rm -f /root/.provision.env /root/provision.sh >/dev/null 2>&1 || true
}
trap cleanup EXIT

cat > "$ENV_FILE" <<EOF
CTID='${CTID}'
CT_HOSTNAME='${CT_HOSTNAME}'
DOMAIN='${DOMAIN}'
DB_NAME='${DB_NAME}'
DB_USER='${DB_USER}'
DB_PASS='${DB_PASS}'
ROOT_PW='${ROOT_PW}'
APP_SECRET='${APP_SECRET}'
UPLOAD_SECRET='${UPLOAD_SECRET}'
UPLOAD_MB='${UPLOAD_MB}'
TZ_NAME='${TZ_NAME}'
TLS_MODE='${TLS_MODE,,}'
EOF

cat > "$PROV_FILE" <<'INNER'
#!/usr/bin/env bash
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
export LANG=C LC_ALL=C          # keine Perl-Locale-Warnungen während der Installation
# shellcheck disable=SC1091
source /root/.provision.env
cd /tmp

# Root-Passwort & Zeitzone
echo "root:${ROOT_PW}" | chpasswd
ln -sf "/usr/share/zoneinfo/${TZ_NAME}" /etc/localtime
echo "${TZ_NAME}" > /etc/timezone

apt-get update
apt-get -y upgrade
apt-get -y install locales

# Locale VOR PostgreSQL erzeugen, sonst entsteht ein SQL_ASCII-Cluster
sed -i 's/^# *\(de_DE.UTF-8 UTF-8\)/\1/; s/^# *\(en_US.UTF-8 UTF-8\)/\1/' /etc/locale.gen
locale-gen
update-locale LANG=de_DE.UTF-8 LC_ALL=de_DE.UTF-8
export LANG=de_DE.UTF-8 LC_ALL=de_DE.UTF-8

apt-get -y install nginx postgresql postgresql-contrib openssl unzip curl ca-certificates ufw

# --- PostgreSQL ---
systemctl enable --now postgresql
ENC="$(su postgres -c "psql -Atc 'SHOW server_encoding'" 2>/dev/null || true)"
[[ "$ENC" == "UTF8" ]] || { echo "FEHLER: PostgreSQL-Cluster ist nicht UTF8 (ist: ${ENC:-?})"; exit 1; }

su postgres -c "psql -v ON_ERROR_STOP=1" <<SQL
CREATE ROLE "${DB_USER}" LOGIN PASSWORD '${DB_PASS}';
CREATE DATABASE "${DB_NAME}" OWNER "${DB_USER}" ENCODING 'UTF8' TEMPLATE template0;
SQL

# --- Verzeichnisse (Release-basiert, Update nur per Web-Upload) ---
mkdir -p /var/www/schiessbuch/{releases,shared,incoming}
mkdir -p /var/www/schiessbuch/releases/initial/public
cat > /var/www/schiessbuch/releases/initial/public/index.html <<'HTML'
<!doctype html><meta charset="utf-8"><title>Schießbuch</title>
<h1>Schießbuch - Server läuft</h1>
HTML
ln -sfn /var/www/schiessbuch/releases/initial /var/www/schiessbuch/current
chown -R www-data:www-data /var/www/schiessbuch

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

    root /var/www/schiessbuch/current/public;
    index index.html;

    client_max_body_size ${UPLOAD_MB}m;

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;

    location / {
        try_files \$uri \$uri/ =404;
    }

    # Backend-API (Modul folgt, Port anpassen)
    # location /api/ {
    #     proxy_pass http://127.0.0.1:3000;
    #     proxy_set_header Host \$host;
    #     proxy_set_header X-Real-IP \$remote_addr;
    #     proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    #     proxy_set_header X-Forwarded-Proto \$scheme;
    # }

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
SERVER_NAME=${DOMAIN}
TLS_MODE=${TLS_MODE}
MAX_UPLOAD_MB=${UPLOAD_MB}

[Datenbank]
DB_ENGINE=postgresql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASSWORD=${DB_PASS}

[Anwendung]
APP_SECRET=${APP_SECRET}
UPLOAD_SIGNING_SECRET=${UPLOAD_SECRET}
EOF
chmod 600 /root/credentials.txt
rm -f /root/.provision.env
INNER

pct push "$CTID" "$ENV_FILE"  /root/.provision.env --perms 0600
pct push "$CTID" "$PROV_FILE" /root/provision.sh   --perms 0700
info "Installiere Pakete und konfiguriere (dauert einige Minuten) ..."
pct exec "$CTID" -- bash /root/provision.sh

IP="$(pct exec "$CTID" -- hostname -I | awk '{print $1}')"
echo
echo "${C_G}==============================================${C_0}"
echo " Fertig!  Container $CTID ($CT_HOSTNAME)"
echo " IP          : $IP"
echo " Webserver   : http://$IP/"
echo " Zugangsdaten: im Container unter /root/credentials.txt"
echo "   anzeigen mit: pct exec $CTID -- cat /root/credentials.txt"
echo "${C_G}==============================================${C_0}"
