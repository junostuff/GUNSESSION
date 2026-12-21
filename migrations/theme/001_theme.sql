CREATE TABLE IF NOT EXISTS club_theme (
  id integer PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  colors jsonb NOT NULL DEFAULT '{}',
  updated_at timestamptz NOT NULL DEFAULT now()
);
