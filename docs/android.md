# Android-App

Die App ist eine schlanke Hülle um die Weboberfläche (WebView). Beim ersten Start fragt sie nach der Server-Adresse. Anmeldung, Zwei-Faktor-Code und alle Seiten laufen wie im Browser. PDF- und CSV-Downloads landen im Ordner Downloads. Für den CSV-Import (nur Betreiber) öffnet die App die Dateiauswahl.

## APK bauen

1. Auf GitHub im Repository „Actions“ öffnen, den Workflow „Android APK“ wählen und „Run workflow“ klicken. Der Bau startet auch bei jedem Push in `android/`.
2. Nach etwa drei bis fünf Minuten den Lauf öffnen und unten unter „Artifacts“ `schiessbuch-apk` herunterladen.
3. Die ZIP-Datei entpacken und `app-release.apk` auf dem Handy installieren („Installation aus unbekannten Quellen“ erlauben).

## Fester Signaturschlüssel (empfohlen)

Ohne eigenen Schlüssel erzeugt jeder Lauf einen neuen. Dann lässt sich eine neuere APK nicht über die alte installieren; die alte App muss zuerst gelöscht werden. Für stabile Updates einmalig einen Schlüssel anlegen:

```bash
keytool -genkeypair -keystore release.jks -alias schiessbuch -keyalg RSA -keysize 2048 -validity 10000
base64 -w0 release.jks
```

Die Ausgabe und die Passwörter unter Settings > Secrets and variables > Actions als Repository-Secrets eintragen:

- `KEYSTORE_BASE64`: Ausgabe von `base64 -w0 release.jks`
- `KEYSTORE_PASSWORD`: Passwort des Schlüsselspeichers (Schlüssel- und Speicherpasswort müssen gleich sein)
- `KEY_ALIAS`: z. B. `schiessbuch`

Die Datei `release.jks` sicher aufbewahren und nicht ins Repository legen.

## Lokal bauen

In Android Studio den Ordner `android/` öffnen und „Build > Build APK“ wählen. JDK 17 und Android SDK 34 sind nötig.

## Grenzen der ersten Version

- Kein Offline-Betrieb: Ohne Verbindung zeigt die App eine Fehlerseite mit „Erneut versuchen“.
- Die App erlaubt auch unverschlüsselte `http://`-Adressen, damit sie im Vereinsnetz ohne Zertifikat läuft. Für Zugriffe von außen sollte der Server HTTPS nutzen.
- Downloads über `blob:`-Adressen (z. B. die Beispiel-CSV im Import) gehen nur im Browser.
