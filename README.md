# GUNSESSION LOG

Digitales Schießbuch für Schützenvereine: Standverwaltung, NFC-Anmeldung am Stand, Anzeige im Gastraum und Verwaltung durch Beauftragte und Betreiber. Der Server wird einmal auf Debian 13 eingerichtet. Danach laufen Kern-Updates und Module über die Weboberfläche. Die Android-App und die Weboberfläche nutzen dieselbe API.

> **Mit KI entwickelt:** Dieses Projekt entsteht mit Unterstützung von KI-Werkzeugen (Code, Dokumentation und Entwürfe). Fachliche Entscheidungen, Tests und die Freigabe von Änderungen liegen beim Projektinhaber. Die KI-Beteiligung ist in den Commits vermerkt.

## Aufbau

- **Server:** Nginx, PHP-FPM (PHP 8.2 oder neuer) und PostgreSQL. Alles Weitere liegt unter `/var/www/schiessbuch`.
- **API:** `/api/v1`, beschrieben in [docs/api/openapi.yaml](docs/api/openapi.yaml).
- **Web:** statische Oberfläche in `web/public` (ohne Build-Schritt).
- **Module:** eigene Pakete mit `module.php`, `migrations/` und Routen unter `/api/v1/<modul>/`.
- **Tokens:** liegen immer lokal. Die App speichert sie im Android Keystore, die Weboberfläche in HttpOnly-Cookies. Der Server kennt nur SHA-256-Hashes.

## Installation (Beta)

Als root auf einem frischen Debian 13. Der Code liegt im Zweig `beta`, nicht in `main`:

```bash
export SB_GH_REPO=junostuff/GUNSESSION-LOG SB_GH_BRANCH=beta
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/GUNSESSION-LOG/beta/install/install.sh)"
```

Der Installer fragt Domain, TLS (`none`, `selfsigned`, `letsencrypt`), Datenbank, Backups und Firewall ab. Die Zugangsdaten stehen danach in `/root/credentials.txt`.

Danach den Update-Kanal festlegen, sonst sucht der Server Updates im Zweig `approved`:

```bash
echo 'UPDATE_CHANNEL=beta' >> /var/www/schiessbuch/shared/.env
```

Dieser Installer richtet einen einzelnen Verein ein. Das Installationsskript für den Mehrmandanten-Betrieb mit Lizenzserver ist noch in Arbeit.

## Update-Kanäle

Der Updater lädt den Code aus dem Zweig, der dem Kanal entspricht. Eine Änderung wandert von `beta` über `rc` nach `approved`.

| Kanal | Zweig | Versionsschema | Zweck |
| --- | --- | --- | --- |
| Beta | `beta` | `1.4.0-beta.2` | Neues, auf dem Testsystem |
| Release Candidate | `rc` | `1.4.0-rc.1` | Fertig, im Praxistest |
| Approved | `approved` | `1.4.0` | Freigegeben für alle Vereine |

Den Kanal stellt ein Betreiber über `PUT /api/v1/system/repo/channel` ein (`{"channel": "beta"}`) oder mit `UPDATE_CHANNEL` in `shared/.env`. Die Quelle ist `junostuff/GUNSESSION-LOG` und lässt sich mit `UPDATE_GITHUB_REPO` ändern. Ein Wechsel auf einen stabileren Kanal installiert keine ältere Version; erst wenn dieser Kanal eine höhere Version hat, wird aktualisiert.

## Mandanten und Lizenz (Stand: Beta)

- **Mehrmandanten-Betrieb:** Mit `TENANCY=multi` bekommt jeder Verein ein eigenes Datenbankschema mit eigener Rolle. Der Verein wird am Hostnamen erkannt. Updates und Modulverwaltung sind nur im Betreiber-Mandanten möglich.
- **Lizenz:** Eine signierte Lizenzdatei begrenzt die Zahl der Vereine. Ohne Lizenz ist ein Verein erlaubt. Nach Ablauf wird nur die Neuanlage weiterer Vereine gesperrt. Die Installation meldet regelmäßig Installations-ID, Version, Kanal, Betriebsart, Zahl der Vereine und PHP-Version an den Lizenzserver (`LICENSE_SERVER_URL`, Standard `https://lizenz.gunsession.de`). Mitglieder- und Schießdaten werden nicht übertragen. Vereinsnamen nur mit `LICENSE_REPORT_NAMES=true`.
- **Kommerzielle Nutzung:** wird nicht technisch verhindert, sondern im Lizenztext untersagt.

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
| `php/` | API-Kern: Router, Login, Rollen, Updater, Mandanten, Lizenz, Modul-Lader |
| `web/public/` | Weboberfläche |
| `migrations/` | Datenbank-Migrationen je Modul |
| `modules/` | Module |
| `android/` | Android-App (WebView mit NFC) |
| `tools/` | Schlüsselerzeugung und Paketbau |
| `docs/` | API und Updater |

## Stand

Der Code ist bisher nur auf einem Testserver erprobt. Die Mandantenfähigkeit und der Lizenzclient sind neu und noch nicht in der Praxis getestet. Offen: Installationsskript für den Mehrmandanten-Betrieb, Lizenzserver, Betreiber-Konsole, neues Logo und Oberfläche, Umbenennung der internen Namen.

## Lizenz

Ein endgültiger Lizenztext folgt nach rechtlicher Prüfung. Bis dahin sind alle Rechte vorbehalten. Vorgesehen ist: Nutzung durch Vereine erlaubt, kommerzielle Nutzung und gewerbliches Hosting untersagt.
