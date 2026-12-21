CREATE TABLE IF NOT EXISTS gs_settings (
  id smallint PRIMARY KEY CHECK (id = 1),
  enabled boolean NOT NULL DEFAULT false,
  updated_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO gs_settings(id) VALUES (1) ON CONFLICT DO NOTHING;

CREATE TABLE IF NOT EXISTS gs_guests (
  user_id uuid PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  home_slug text NOT NULL,
  home_user_id uuid NOT NULL,
  home_club text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  last_login_at timestamptz,
  UNIQUE (home_slug, home_user_id)
);

CREATE TABLE IF NOT EXISTS gs_used (
  nonce text PRIMARY KEY,
  used_at timestamptz NOT NULL DEFAULT now()
);
