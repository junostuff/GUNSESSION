#!/usr/bin/env bash
# Schießbuch - Bootstrap für den Web-Installer (Variante 2)
#
# Als root auf dem frisch installierten Debian-13-Server:
#
#   Öffentliches Repo:
#     bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/install/bootstrap.sh)"
#
#   Privates Repo (Token mit Lesezugriff auf Contents):
#     export SB_GH_TOKEN=<token>
#     bash -c "$(curl -fsSL -H "Authorization: Bearer $SB_GH_TOKEN" -H "Accept: application/vnd.github.raw" "https://api.github.com/repos/junostuff/veriens_schiessbuch/contents/install/bootstrap.sh?ref=main")"
#
# Richtet das System ein (Nginx, PostgreSQL, Backend) und gibt am Ende die
# Setup-Adresse und ein einmaliges Setup-Token aus. Verein und Admin werden danach
# im Browser unter /setup eingerichtet. Technisch lädt dieses Script install.sh aus
# dem Repo und startet es mit SB_MODE=web, damit beide Varianten dieselbe Logik nutzen.
set -euo pipefail

GH_REPO="${SB_GH_REPO:-junostuff/veriens_schiessbuch}"
GH_BRANCH="${SB_GH_BRANCH:-main}"
GH_TOKEN="${SB_GH_TOKEN:-}"

[[ $EUID -eq 0 ]] || { echo "Bitte als root ausführen." >&2; exit 1; }

if ! command -v curl >/dev/null 2>&1; then
  apt-get -o Acquire::ForceIPv4=true update
  DEBIAN_FRONTEND=noninteractive apt-get -o Acquire::ForceIPv4=true -y install --no-install-recommends curl ca-certificates
fi

AUTH=(); [[ -n "$GH_TOKEN" ]] && AUTH=(-H "Authorization: Bearer ${GH_TOKEN}")
TMPFILE="$(mktemp)"
trap 'rm -f "$TMPFILE"' EXIT

echo "Lade install/install.sh aus ${GH_REPO}@${GH_BRANCH} ..."
curl -4 -fsSL --retry 5 --retry-delay 3 --retry-all-errors "${AUTH[@]}" \
  -H "Accept: application/vnd.github.raw" \
  "https://api.github.com/repos/${GH_REPO}/contents/install/install.sh?ref=${GH_BRANCH}" \
  -o "$TMPFILE" || { echo "Download fehlgeschlagen. Bei privatem Repo SB_GH_TOKEN setzen." >&2; exit 1; }
head -n1 "$TMPFILE" | grep -q '^#!' || { echo "Heruntergeladene Datei ist kein Script." >&2; exit 1; }

export SB_MODE=web
export SB_GH_REPO="$GH_REPO" SB_GH_BRANCH="$GH_BRANCH"
if [[ -n "$GH_TOKEN" ]]; then export SB_GH_TOKEN="$GH_TOKEN"; fi

rc=0
bash "$TMPFILE" || rc=$?
exit "$rc"
