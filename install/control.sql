-- Verwaltungsschema für den Mehrmandanten-Betrieb. Aufruf als Datenbank-Superuser:
--   psql -d <Datenbank> -v app=<Datenbankbenutzer der App> -f control.sql
-- Die Datei ist wiederholbar und kann auf bestehenden Installationen erneut ausgeführt werden.
CREATE SCHEMA IF NOT EXISTS control;
CREATE TABLE IF NOT EXISTS control.tenants (
  id serial PRIMARY KEY,
  slug text NOT NULL UNIQUE CHECK (slug ~ '^[a-z][a-z0-9]{1,30}$'),
  host text NOT NULL UNIQUE,
  schema_name text NOT NULL UNIQUE,
  role_name text NOT NULL UNIQUE,
  is_platform boolean NOT NULL DEFAULT false,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended')),
  synced_stamp text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS tenants_one_platform ON control.tenants (is_platform) WHERE is_platform;
-- Der App-Benutzer legt Vereine über die Weboberfläche an und löscht sie (eigene Rollen und Schemas je Verein).
ALTER ROLE :"app" CREATEROLE;
GRANT USAGE ON SCHEMA control TO :"app";
GRANT SELECT, INSERT, DELETE ON control.tenants TO :"app";
GRANT UPDATE (status, synced_stamp) ON control.tenants TO :"app";
-- SELECT auf die Sequenz braucht pg_dump (Backup vor Updates und beim Löschen eines Vereins).
GRANT USAGE, SELECT ON SEQUENCE control.tenants_id_seq TO :"app";
