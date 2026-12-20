#!/usr/bin/env bash
# Schießbuch - Proxmox LXC Installer (Host-Teil)
#
# Start direkt von GitHub, als root auf dem Proxmox-Host:
#
#   Public-Repo:
#     bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/create-schiessbuch-lxc.sh)"
#
#   Privates Repo (Token mit Lesezugriff auf Contents):
#     export SB_GH_TOKEN=<token>
#     bash -c "$(curl -fsSL -H "Authorization: Bearer $SB_GH_TOKEN" -H "Accept: application/vnd.github.raw" "https://api.github.com/repos/junostuff/veriens_schiessbuch/contents/create-schiessbuch-lxc.sh?ref=main")"
#
# Jede Abfrage lässt sich per Umgebungsvariable SB_<NAME> vorbelegen
# (z.B. SB_CTID=120 SB_DISK_GB=32 SB_BRIDGE=vmbr1). Vorbelegte Werte werden nicht abgefragt.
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

# ---------- Vorprüfungen ----------
[[ $EUID -eq 0 ]] || die "Bitte als root ausführen."
for c in pct pveam pvesm pvesh openssl curl; do
  command -v "$c" >/dev/null || die "'$c' nicht gefunden - das ist kein Proxmox-Host."
done

echo "${C_B}=== Schießbuch LXC Installer ===${C_0}"
echo

# ---------- Code-Quelle & Container-Installscript laden ----------
umask 077
ENV_FILE="$(mktemp)"; PROV_FILE="$(mktemp)"
cleanup() {
  rm -f "$ENV_FILE" "$PROV_FILE"
  if [[ -n "${CTID:-}" ]]; then
    pct exec "$CTID" -- rm -f /root/.provision.env /root/provision.sh >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

ask GH_REPO   "GitHub-Repo (owner/name)" "junostuff/veriens_schiessbuch"
ask GH_BRANCH "Branch" "main"
ask_secret GH_TOKEN "GitHub-Token (leer = öffentliches Repo)"

AUTH=(); [[ -n "$GH_TOKEN" ]] && AUTH=(-H "Authorization: Bearer ${GH_TOKEN}")
info "Lade install/schiessbuch-install.sh aus ${GH_REPO}@${GH_BRANCH} ..."
curl -fsSL "${AUTH[@]}" -H "Accept: application/vnd.github.raw" \
  "https://api.github.com/repos/${GH_REPO}/contents/install/schiessbuch-install.sh?ref=${GH_BRANCH}" \
  -o "$PROV_FILE" || die "Download fehlgeschlagen (Repo, Branch oder Token prüfen)."
head -n1 "$PROV_FILE" | grep -q '^#!' || die "Heruntergeladene Datei ist kein Script."

# ---------- Abfragen: Container ----------
echo
NEXT_ID="$(pvesh get /cluster/nextid)"
while true; do
  ask CTID "Container-ID" "$NEXT_ID"
  [[ "$CTID" =~ ^[0-9]+$ ]] || { warn "Nur Zahlen."; [[ -n "${SB_CTID:-}" ]] && die "SB_CTID ungültig."; continue; }
  if pct status "$CTID" &>/dev/null || qm status "$CTID" &>/dev/null; then
    warn "ID $CTID ist bereits vergeben."
    [[ -n "${SB_CTID:-}" ]] && die "SB_CTID ist bereits vergeben."
    continue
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
ask NET_MODE "IPv4-Konfiguration (dhcp/static)" "dhcp"
IP_CIDR=""; GATEWAY=""
if [[ "${NET_MODE,,}" == "static" ]]; then
  ask IP_CIDR "IPv4-Adresse mit Prefix (z.B. 192.168.1.50/24)" ""
  ask GATEWAY "IPv4-Gateway" ""
  [[ -n "$IP_CIDR" && -n "$GATEWAY" ]] || die "IP und Gateway sind bei static Pflicht."
fi
ask IP6_MODE "IPv6 (auto = SLAAC, dhcp, static, off)" "auto"
IP6_CIDR=""; GATEWAY6=""
case "${IP6_MODE,,}" in
  auto|dhcp|off) ;;
  static)
    ask IP6_CIDR "IPv6-Adresse mit Prefix (z.B. 2001:db8::50/64)" ""
    ask GATEWAY6 "IPv6-Gateway" ""
    [[ -n "$IP6_CIDR" && -n "$GATEWAY6" ]] || die "IPv6-Adresse und Gateway sind bei static Pflicht." ;;
  *) die "IPv6-Modus muss auto, dhcp, static oder off sein." ;;
esac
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

# ---------- Abfragen: Verein & erster Admin ----------
echo
ask CLUB_NAME "Vereinsname" "Mein Verein"
ask ADMIN_EMAIL "Admin E-Mail" ""
[[ "$ADMIN_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || die "Ungültige Admin-E-Mail."
ask ADMIN_FIRST "Admin Vorname" "Admin"
ask ADMIN_LAST  "Admin Nachname" "Admin"

# ---------- Zufallswerte ----------
ROOT_PW="$(gen_pw 24)"
DB_PASS="$(gen_pw 32)"
ADMIN_PW="$(gen_pw 20)"
APP_SECRET="$(gen_hex 32)"
UPLOAD_SECRET="$(gen_hex 32)"

# ---------- Zusammenfassung ----------
echo
echo "${C_B}--- Zusammenfassung ---${C_0}"
cat <<EOF
 CTID/Hostname : $CTID / $CT_HOSTNAME
 Ressourcen    : ${CORES} Kerne, ${RAM} MB RAM, ${SWAP} MB Swap, ${DISK_GB} GB auf $STORAGE
 Netzwerk      : $BRIDGE ${VLAN:+(VLAN $VLAN) }- IPv4 ${NET_MODE}${IP_CIDR:+ $IP_CIDR gw $GATEWAY}, IPv6 ${IP6_MODE}${IP6_CIDR:+ $IP6_CIDR gw $GATEWAY6}
 Domain        : $DOMAIN
 Datenbank     : PostgreSQL, DB=$DB_NAME, User=$DB_USER
 Code          : $GH_REPO @ $GH_BRANCH $([[ -n $GH_TOKEN ]] && echo "(mit Token)" || echo "(öffentlich)")
 Verein/Admin  : $CLUB_NAME / $ADMIN_FIRST $ADMIN_LAST <$ADMIN_EMAIL>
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
case "${IP6_MODE,,}" in
  auto)   NET+=",ip6=auto" ;;
  dhcp)   NET+=",ip6=dhcp" ;;
  static) NET+=",ip6=${IP6_CIDR},gw6=${GATEWAY6}" ;;
  off)    ;;
esac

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

# ---------- Provisionierung ----------
TLS_MODE="${TLS_MODE,,}"
for v in CTID CT_HOSTNAME DOMAIN DB_NAME DB_USER DB_PASS ROOT_PW APP_SECRET UPLOAD_SECRET \
         UPLOAD_MB TZ_NAME TLS_MODE GH_REPO GH_BRANCH GH_TOKEN CLUB_NAME \
         ADMIN_EMAIL ADMIN_FIRST ADMIN_LAST ADMIN_PW; do
  printf '%s=%q\n' "$v" "${!v}"
done > "$ENV_FILE"

pct push "$CTID" "$ENV_FILE"  /root/.provision.env --perms 0600
pct push "$CTID" "$PROV_FILE" /root/provision.sh   --perms 0700
info "Installiere Pakete, lade Code und konfiguriere (dauert einige Minuten) ..."
pct exec "$CTID" -- bash /root/provision.sh

IP="$(pct exec "$CTID" -- hostname -I | awk '{print $1}')"
echo
echo "${C_G}==============================================${C_0}"
echo " Fertig!  Container $CTID ($CT_HOSTNAME)"
echo " IP          : $IP"
echo " Webserver   : http://$IP/"
echo " API-Docs    : http://$IP/api/docs"
echo " Zugangsdaten: im Container unter /root/credentials.txt"
echo "   anzeigen mit: pct exec $CTID -- cat /root/credentials.txt"
echo "${C_G}==============================================${C_0}"
