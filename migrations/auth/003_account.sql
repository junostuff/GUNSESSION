CREATE TABLE password_resets (
  token_hash text PRIMARY KEY,
  user_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  expires_at timestamptz NOT NULL,
  used_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX password_resets_user ON password_resets(user_id);

CREATE TABLE smtp_settings (
  id integer PRIMARY KEY CHECK (id = 1),
  host text NOT NULL DEFAULT '',
  port integer NOT NULL DEFAULT 587,
  security text NOT NULL DEFAULT 'starttls' CHECK (security IN ('ssl','starttls','none')),
  username text NOT NULL DEFAULT '',
  password_enc text NOT NULL DEFAULT '',
  from_email text NOT NULL DEFAULT '',
  from_name text NOT NULL DEFAULT '',
  base_url text NOT NULL DEFAULT '',
  updated_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO smtp_settings(id) VALUES (1);
