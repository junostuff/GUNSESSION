CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE TYPE user_role   AS ENUM ('shooter','range_officer','admin');
CREATE TYPE user_status AS ENUM ('pending','active','disabled');
CREATE TABLE users (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  email text NOT NULL UNIQUE,
  password_hash text NOT NULL,
  first_name text NOT NULL,
  last_name  text NOT NULL,
  member_no  text,
  role   user_role   NOT NULL DEFAULT 'shooter',
  status user_status NOT NULL DEFAULT 'pending',
  totp_secret text,
  totp_enabled boolean NOT NULL DEFAULT false,
  approved_by uuid REFERENCES users(id),
  approved_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX users_name_trgm ON users
  USING gin ((first_name || ' ' || last_name) gin_trgm_ops);

CREATE TABLE audit_log (
  id bigserial PRIMARY KEY,
  at timestamptz NOT NULL DEFAULT now(),
  actor_id uuid REFERENCES users(id),
  action text NOT NULL,
  entity text NOT NULL,
  entity_id text,
  details jsonb
);
CREATE FUNCTION audit_immutable() RETURNS trigger AS $$
BEGIN RAISE EXCEPTION 'audit_log ist unveränderlich'; END $$ LANGUAGE plpgsql;
CREATE TRIGGER audit_no_change BEFORE UPDATE OR DELETE ON audit_log
  FOR EACH ROW EXECUTE FUNCTION audit_immutable();
