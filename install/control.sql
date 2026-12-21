-- Verwaltungsschema für den Mehrmandanten-Betrieb. Aufruf: psql -v app=<Datenbankbenutzer der App> -f control.sql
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
GRANT USAGE ON SCHEMA control TO :"app";
GRANT SELECT ON control.tenants TO :"app";
GRANT UPDATE (synced_stamp) ON control.tenants TO :"app";
