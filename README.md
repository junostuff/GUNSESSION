# Schießbuch

Modulares digitales Schießbuch für Schützenvereine. Der Server wird einmal auf Debian 13 eingerichtet. Danach laufen Kern-Updates und neue Module als Pakete über die Weboberfläche. Eine Android-App und die Webverwaltung nutzen dieselbe API.

## Aufbau

- **Server:** Nginx, PHP-FPM (PHP 8.2 oder neuer) und PostgreSQL. Alles Weitere liegt unter `/var/www/schiessbuch`.
- **API:** `/api/v1`, beschrieben in [docs/api/openapi.yaml](docs/api/openapi.yaml).
- **Web:** statische Oberfläche in `web/public` (ohne Build-Schritt).
- **Module:** eigene Pakete mit `module.php`, `migrations/` und Routen unter `/api/v1/<modul>/`.
- **Tokens:** liegen immer lokal. Die App speichert sie im Android Keystore, die Weboberfläche in HttpOnly-Cookies. Der Server kennt nur SHA-256-Hashes.

## Installation

Als root auf einem frischen Debian 13:

```bash
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/install/install.sh)"
```

Der Installer fragt Domain, TLS (`none`, `selfsigned`, `letsencrypt`), Datenbank, Backups und Firewall ab. Die Zugangsdaten stehen danach in `/root/credentials.txt`.

## Updates

Pakete werden auf dem eigenen Rechner gebaut und signiert (Ed25519) und im Reiter **System** hochgeladen.

```bash
php tools/keygen.php ~/.schiessbuch/release.key
php tools/make-release.php --type=core --version=0.3.1 --key=~/.schiessbuch/release.key
```

Den öffentlichen Schlüssel legt man in `/var/www/schiessbuch/shared/keys/update.pub` ab. Der Updater legt vorher ein Datenbank-Backup an, prüft die Pakete, schaltet erst nach erfolgreicher Funktionsprüfung um und setzt sonst selbst zurück. Details: [docs/UPDATER.md](docs/UPDATER.md).

Nur für Tests: `UPDATE_REQUIRE_SIGNATURE=false` in `shared/.env` schaltet die Signaturprüfung ab.

## Notfallwerkzeug

```bash
schiessbuch-cli status
schiessbuch-cli rollback
schiessbuch-cli reset-admin-password <email>
schiessbuch-cli maintenance-off
```

## Repository

| Pfad | Inhalt |
| --- | --- |
| `install/` | Installer für Debian 13 |
| `php/` | API-Kern: Router, Login, Rollen, Updater, Modul-Lader |
| `web/public/` | Weboberfläche |
| `migrations/` | Datenbank-Migrationen je Modul |
| `tools/` | Schlüsselerzeugung und Paketbau |
| `docs/` | API und Updater |

## Stand

Umgesetzt: Installer, Login mit Geräte-Tokens, Rollen (Schütze, Beauftragter, Betreiber), Mitgliederverwaltung, Vereinsdaten, Updater und Modulverwaltung. Noch offen: Einrichtungsassistent im Browser (`/setup`), TOTP-Einrichtung, fachliche Module (Termine, Waffen, Schießbücher) und die Android-App. Der Code ist bisher nur auf einem Testserver erprobt.
