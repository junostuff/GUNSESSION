ALTER TABLE sb_lanes ADD COLUMN blocked boolean NOT NULL DEFAULT false;
CREATE TABLE sb_display (
  id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  token text NOT NULL
);
