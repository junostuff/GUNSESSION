CREATE TABLE club_settings (
  id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  club_name text NOT NULL DEFAULT 'Mein Verein',
  address text,
  logo_path text,
  checkin_dedupe_minutes int NOT NULL DEFAULT 60,
  auto_confirm boolean NOT NULL DEFAULT false,
  updated_at timestamptz DEFAULT now()
);
INSERT INTO club_settings DEFAULT VALUES;
