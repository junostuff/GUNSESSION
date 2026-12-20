# Schießbuch

Digitales Schießbuch mit NFC-Check-in (Android) und Verwaltungsweb.

## Installation (Proxmox-Host, als root)

Start direkt von GitHub, ähnlich wie bei den community-scripts.

Public-Repo:

```bash
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/create-schiessbuch-lxc.sh)"
```

Privates Repo (Fine-grained Token mit Lesezugriff auf "Contents"):

```bash
export SB_GH_TOKEN=<token>
bash -c "$(curl -fsSL -H "Authorization: Bearer $SB_GH_TOKEN" -H "Accept: application/vnd.github.raw" "https://api.github.com/repos/junostuff/veriens_schiessbuch/contents/create-schiessbuch-lxc.sh?ref=main")"
```

Jede Abfrage lässt sich per Umgebungsvariable `SB_<NAME>` vorbelegen, z. B. `SB_CTID=120 SB_DISK_GB=32 SB_BRIDGE=vmbr1`. Vorbelegte Werte werden nicht mehr abgefragt.

Zugangsdaten liegen danach im Container unter `/root/credentials.txt`.

## Struktur

- `create-schiessbuch-lxc.sh` Host-Script: fragt Werte ab, erstellt den LXC-Container
- `install/schiessbuch-install.sh` läuft im Container: Pakete, PostgreSQL, Backend, Nginx, systemd
- `backend/` FastAPI-Backend, modular (`app/modules/*`, je Modul eigene Migrationen)
- `web/public/` Verwaltungsseite (Platzhalter)
