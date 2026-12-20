# Schießbuch

Digitales Schießbuch mit NFC-Check-in (Android) und Verwaltungsweb.

## Installation (Proxmox-Host, als root)

Script auf den Host laden (bei privatem Repo per scp oder mit Token), prüfen und starten:

```bash
bash create-schiessbuch-lxc.sh
```

Zugangsdaten liegen danach im Container unter `/root/credentials.txt`.

## Struktur

- `backend/` FastAPI-Backend, modular (`app/modules/*`, je Modul eigene Migrationen)
- `web/public/` Verwaltungsseite (Platzhalter)
- `create-schiessbuch-lxc.sh` LXC-Installer
