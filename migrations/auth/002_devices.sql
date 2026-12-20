CREATE TABLE auth_devices (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  user_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  name text NOT NULL,
  client_type text NOT NULL CHECK (client_type IN ('web','app')),
  refresh_hash text NOT NULL UNIQUE,
  prev_refresh_hash text,
  refresh_expires_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  last_used_at timestamptz NOT NULL DEFAULT now(),
  revoked_at timestamptz
);
CREATE INDEX auth_devices_user ON auth_devices(user_id);
CREATE INDEX auth_devices_prev ON auth_devices(prev_refresh_hash);

CREATE TABLE auth_access_tokens (
  token_hash text PRIMARY KEY,
  device_id uuid NOT NULL REFERENCES auth_devices(id) ON DELETE CASCADE,
  expires_at timestamptz NOT NULL
);
CREATE INDEX auth_access_expires ON auth_access_tokens(expires_at);

CREATE TABLE auth_throttle (
  key text NOT NULL,
  at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX auth_throttle_key ON auth_throttle(key, at);
