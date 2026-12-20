# Schießbuch

Digitales Schießbuch für Schützenvereine: NFC-Check-in am Schießstand (Android-App), Verwaltungsweb, Reports für Behörden. Modular aufgebaut, Updates ausschließlich per Web-Upload.

Repository: https://github.com/junostuff/veriens_schiessbuch

> **Status:** Das Installationskonzept wird gerade neu aufgesetzt. Die unten beschriebenen Installer sind geplant und noch nicht alle im Repo vorhanden (siehe Abschnitt "Status").

## Voraussetzungen

- Ein frisch installierter Server mit **Debian 13** (manuell aufgesetzt, root-Zugriff)
- Internetzugang für Paketquellen und GitHub
- Optional: eine Domain, die auf den Server zeigt (für HTTPS)

Die Installation richtet auf dem Server Nginx, PostgreSQL und das Backend ein. Es gibt zwei Wege, die beide denselben Setup-Kern im Backend nutzen und deshalb dasselbe Ergebnis liefern.

## Variante 1: Script-Installer

Für alle, die alles in einem Schritt auf der Kommandozeile erledigen wollen.

```bash
# als root auf dem Debian-13-Server (öffentliches Repo)
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/install/install.sh)"
```

Bei einem privaten Repo wird der Aufruf mit einem Token (Fine-grained Token mit Lesezugriff auf "Contents") ausgeführt:

```bash
export SB_GH_TOKEN=<token>
bash -c "$(curl -fsSL -H "Authorization: Bearer $SB_GH_TOKEN" -H "Accept: application/vnd.github.raw" "https://api.github.com/repos/junostuff/veriens_schiessbuch/contents/install/install.sh?ref=main")"
```

Das Script

1. fragt alle nötigen Werte ab (Domain, Vereinsname, Admin-E-Mail, Upload-Limit, Zeitzone, TLS-Modus),
2. installiert Nginx, PostgreSQL und Python-Abhängigkeiten,
3. legt Datenbank, Systembenutzer und den systemd-Dienst an,
4. erzeugt alle Passwörter und Schlüssel zufällig,
5. richtet das Backend ein, führt die Migrationen aus und legt den ersten Admin an,
6. schreibt alle Zugangsdaten nach `/root/credentials.txt` (Rechte 600).

Jede Abfrage lässt sich per Umgebungsvariable `SB_<NAME>` vorbelegen, z. B. `SB_DOMAIN=schiessbuch.example.de`. Vorbelegte Werte werden nicht abgefragt.

## Variante 2: Web-Installer

Für alle, die die Einrichtung im Browser erledigen möchten, zum Beispiel Vereine ohne Linux-Erfahrung. Ein Webassistent kann keine Systempakete installieren, daher besteht diese Variante aus zwei Teilen.

**Schritt 1: Server vorbereiten (einmalig, als root)**

```bash
bash -c "$(curl -fsSL https://raw.githubusercontent.com/junostuff/veriens_schiessbuch/main/install/bootstrap.sh)"
```

(Bei privatem Repo wie oben mit Token und der GitHub-API-URL `.../contents/install/bootstrap.sh?ref=main`.)

`bootstrap.sh` installiert Nginx, PostgreSQL und das Backend, legt aber noch keinen Admin an. Am Ende gibt es die Setup-Adresse und ein einmaliges **Setup-Token** aus.

**Schritt 2: Einrichtungsassistent im Browser**

1. `http://<server>/setup` öffnen und das Setup-Token eingeben.
2. Datenbankverbindung prüfen, Vereinsname und Logo festlegen.
3. Admin-Konto anlegen (optional mit 2FA).
4. Der Assistent führt die Migrationen aus und schließt die Einrichtung ab.

### Sicherheit des Web-Installers

- `/setup` ist nur erreichbar, solange noch kein Admin existiert.
- Der Zugriff erfordert das einmalige Setup-Token.
- Nach Abschluss wird eine Sperrdatei angelegt, danach liefert `/setup` nur noch 404.
- Fehlversuche werden begrenzt.
- Den Assistenten nur über eine vertrauenswürdige Verbindung (LAN oder HTTPS) aufrufen.

## Gemeinsamer Setup-Kern

Beide Varianten rufen denselben Code im Backend auf (Migrationen, Vereinsdaten, erster Admin). Änderungen am Setup werden dort einmal gepflegt und gelten für beide Wege.

## Updates

Updates werden ausschließlich über einen Web-Upload in der Verwaltung eingespielt (signiertes Release-Paket, automatisches Datenbank-Backup, Rollback über Release-Ordner).

## Geplante Struktur

```
install/
  install.sh        Script-Installer (Variante 1)
  bootstrap.sh      Systemvorbereitung für den Web-Installer (Variante 2)
backend/            FastAPI-Backend, modular (app/modules/*, je Modul eigene Migrationen)
  app/setup/        gemeinsamer Setup-Kern + Web-Assistent
web/                Verwaltungsseite
android/            Android-App (Kotlin, später)
```

## Status

| Baustein | Stand |
|--|--|
| Backend-Grundgerüst mit Modul-Loader und Migrationen | vorhanden (wird im Zuge des Neustarts überarbeitet) |
| Script-Installer für Debian 13 | in Arbeit |
| bootstrap.sh und Web-Installer | in Arbeit |
| Module auth, ranges, sessions (Logik) | geplant |
| Android-App | geplant |
