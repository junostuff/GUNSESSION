# GUNSESSION LOG

Digitales Schießbuch für Schützenvereine: Standverwaltung, NFC-Anmeldung am Stand, Anzeige im Gastraum und Verwaltung durch Beauftragte und Betreiber. Der Server wird einmal auf Debian 13 eingerichtet. Danach laufen Kern-Updates und Module über die Weboberfläche. Die Android-App und die Weboberfläche nutzen dieselbe API.

> **Mit KI entwickelt:** Dieses Projekt entsteht mit Unterstützung von KI-Werkzeugen (Code, Dokumentation und Entwürfe). Fachliche Entscheidungen, Tests und die Freigabe von Änderungen liegen beim Projektinhaber. Details in [AI_DISCLOSURE.md](AI_DISCLOSURE.md).

## Aufbau

- **Server:** Nginx, PHP-FPM (PHP 8.2 oder neuer) und PostgreSQL. Alles Weitere liegt unter `/var/www/schiessbuch`.
- **API:** `/api/v1`, beschrieben in [docs/api/openapi.yaml](docs/api/openapi.yaml).
- **Web:** statische Oberfläche in `web/public` (ohne Build-Schritt).
- **Module:** eigene Pakete mit `module.php`, `migrations/` und Routen unter `/api/v1/<modul>/`.
- **Tokens:** liegen immer lokal. Die App speichert sie im Android Keystore, die Weboberfläche in HttpOnly-Cookies. Der Server kennt nur SHA-256-Hashes.

## Installation

Als root auf einem frischen Debian 13. Der Installer arbeitet mit Auswahlmenüs und fragt unter anderem den **Update-Kanal** (Beta, Release Candidate, Approved), die Betriebsart (Einzelverein oder Mehrmandanten), Domain, TLS und den Lizenzserver ab:

```bash
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/GUNSESSION-LOG/beta/install/gunsession-install.sh)"
```

Der Zweig im Aufruf bestimmt nur, woher das Skript kommt. Die Zugangsdaten stehen danach in `/root/credentials.txt`. Jede Abfrage lässt sich mit `SB_<NAME>` vorbelegen, zum Beispiel `SB_CHANNEL=beta SB_TENANCY=multi`.

## Update-Kanäle

Der Updater lädt den Code aus dem Zweig, der dem Kanal entspricht. Eine Änderung wandert von `beta` über `rc` nach `approved`.

| Kanal | Zweig | Versionsschema | Zweck |
| --- | --- | --- | --- |
| Beta | `beta` | `1.4.0-beta.2` | Neues, auf dem Testsystem |
| Release Candidate | `rc` | `1.4.0-rc.1` | Fertig, im Praxistest |
| Approved | `approved` | `1.4.0` | Freigegeben für alle Vereine |

Den Kanal stellt ein Betreiber über `PUT /api/v1/system/repo/channel` ein (`{"channel": "beta"}`), mit `gunsession-cli channel <kanal>` oder mit `UPDATE_CHANNEL` in `shared/.env`. Ein Wechsel auf einen stabileren Kanal installiert keine ältere Version; erst wenn dieser Kanal eine höhere Version hat, wird aktualisiert.

## Mandanten und Lizenz (Stand: Beta)

- **Mehrmandanten-Betrieb:** Mit `TENANCY=multi` bekommt jeder Verein ein eigenes Datenbankschema mit eigener Rolle. Der Verein wird am Hostnamen erkannt (`<kuerzel>.<Basisdomain>`). Updates und Modulverwaltung sind nur im Betreiber-Mandanten möglich. Vereine legt man mit `gunsession-cli tenant-create` an.
- **Lizenz:** Eine signierte Lizenzdatei begrenzt die Zahl der Vereine. Ohne Lizenz ist ein Verein erlaubt. Nach Ablauf wird nur die Neuanlage weiterer Vereine gesperrt. Die Installation meldet regelmäßig Installations-ID, Version, Kanal, Betriebsart, Zahl der Vereine und PHP-Version an den Lizenzserver (`LICENSE_SERVER_URL`). Mitglieder- und Schießdaten werden nicht übertragen. Vereinsnamen nur mit `LICENSE_REPORT_NAMES=true`.
- **Lizenzserver:** liegt in `license-server/` und läuft zunächst nur lokal auf `127.0.0.1:8787`. Später ist `https://lizenz.gunsession.de` vorgesehen.
- **Kommerzielle Nutzung:** wird nicht technisch verhindert, sondern im Lizenztext untersagt.

## Betreiberwerkzeug

```bash
gunsession-cli status
gunsession-cli channel [beta|rc|approved]
gunsession-cli tenants
gunsession-cli tenant-create <kuerzel> <host> <verein> <email> <vorname> <nachname>
gunsession-cli reset-admin <kuerzel> <email>
gunsession-cli license
gunsession-cli rollback
gunsession-cli maintenance-off
```

## Repository

| Pfad | Inhalt |
| --- | --- |
| `install/` | Installer für Debian 13 (`gunsession-install.sh`, `control.sql`) |
| `php/` | API-Kern: Router, Login, Rollen, Updater, Mandanten, Lizenz, Modul-Lader |
| `license-server/` | Lizenzserver mit Register der Installationen |
| `web/public/` | Weboberfläche |
| `migrations/` | Datenbank-Migrationen je Modul |
| `modules/` | Module |
| `android/` | Android-App (WebView mit NFC) |
| `tools/` | Schlüsselerzeugung und Paketbau |
| `docs/` | API und Updater |

Die älteren Skripte `install/install.sh` und `create-schiessbuch-lxc.sh` bleiben vorerst erhalten, werden aber nicht mehr gepflegt.

## Stand

Der Code ist bisher nur auf einem Testserver erprobt. Mandantenfähigkeit, Lizenzclient, Lizenzserver und der neue Installer sind neu und noch nicht in der Praxis getestet. Offen: Betreiber-Konsole, neues Logo und Oberfläche, Umbenennung der internen Namen.

## Lizenz

Ein endgültiger Lizenztext folgt nach rechtlicher Prüfung. Bis dahin sind alle Rechte vorbehalten. Vorgesehen ist: Nutzung durch Vereine erlaubt, kommerzielle Nutzung und gewerbliches Hosting untersagt.
