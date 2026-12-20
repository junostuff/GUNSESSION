# Updater und Module

Updates und Module werden als signierte ZIP-Pakete über die Verwaltung hochgeladen (`POST /api/v1/system/updates` bzw. `/system/modules`). Es gibt keinen anderen Weg, Code einzuspielen.

## Ablauf eines Core-Updates

1. Upload von `package` (ZIP) und `signature` (.sig). Nur Betreiber mit gültiger Sitzung.
2. Prüfung der Ed25519-Signatur (über den SHA-256 der ZIP) gegen `shared/keys/update.pub`, dann Manifest, Version (muss neuer sein), `min_version` und PHP-Version.
3. Antwort `202`, die Verarbeitung läuft danach weiter. Fortschritt: `GET /system/updates/{id}`.
4. `pg_dump`-Backup nach `shared/backups/`, Entpacken nach `releases/r<Zeitstempel>-<Version>` (jede Datei wird gegen die SHA-256 im Manifest geprüft, Symlinks und Pfade außerhalb werden abgelehnt), Wartungsmodus, Migrationen, atomares Umschalten von `current`, Funktionsprüfung auf `/api/v1/health`.
5. Bei einem Fehler: `current` zurück auf die alte Version, bei bereits ausgeführten Migrationen wird das Backup eingespielt. Status `rolled_back`.
6. `POST /system/updates/{id}/rollback` setzt die aktive Version auf den Vorgänger zurück. Die Datenbank bleibt dabei unverändert, Migrationen müssen deshalb abwärtskompatibel sein.

## Module

Ein Modul ist ein signiertes ZIP mit `manifest.json` (`type: module`, `key`, `version`, `depends`, optional `min_core`) und optional `migrations/*.sql`. Es landet in `shared/modules/<key>/<version>`, `shared/modules/<key>/current` zeigt auf die aktive Version. Aktivieren, deaktivieren und entfernen geht über `/system/modules/{key}`. Beim Entfernen bleiben die Daten in der Datenbank erhalten. Der Modul-Loader der App liest die aktiven Pfade über `Modules::enabledPaths()`.

## Pakete bauen (lokal, nicht auf dem Server)

```bash
php tools/keygen.php ~/.schiessbuch/release.key
php tools/make-release.php --type=core --version=0.3.0 --key=~/.schiessbuch/release.key
```

Der geheime Schlüssel bleibt lokal. `keygen.php` verweigert einen Speicherort im Repository. Den öffentlichen Schlüssel legst du auf dem Server unter `shared/keys/update.pub` ab.

## Voraussetzungen auf dem Server

- PHP 8.2 oder neuer mit `pdo_pgsql`, `zip`, `sodium`, `opcache`.
- PHP-FPM-Pool läuft als Benutzer `schiessbuch`. Dieser Benutzer darf `/var/www/schiessbuch` (für den Symlink `current`), `releases/` und `shared/` beschreiben und `shared/.env` lesen.
- `postgresql-client` (`/usr/bin/pg_dump`, `/usr/bin/pg_restore`).
- Nginx leitet `/api/v1/system/` an `php/public/index.php` weiter. PHP: `upload_max_filesize` und `post_max_size` mindestens so groß wie `client_max_body_size`.
- Optionale Einstellungen in `.env`: `UPDATE_PUBKEY` (statt Datei), `APP_HOST` (Host-Header für die Funktionsprüfung), `APP_BASE`.
