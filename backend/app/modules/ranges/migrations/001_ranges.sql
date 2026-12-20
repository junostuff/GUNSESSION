CREATE TYPE range_kind AS ENUM ('long','short');
CREATE TABLE ranges (
  id serial PRIMARY KEY,
  name text NOT NULL,
  kind range_kind NOT NULL,
  location text,
  active boolean NOT NULL DEFAULT true
);
CREATE TABLE lanes (
  id serial PRIMARY KEY,
  range_id int NOT NULL REFERENCES ranges(id) ON DELETE CASCADE,
  name text NOT NULL,
  distance_m int,
  active boolean NOT NULL DEFAULT true,
  UNIQUE (range_id, name)
);
CREATE TABLE tags (
  id serial PRIMARY KEY,
  uid text NOT NULL UNIQUE,
  range_id int NOT NULL REFERENCES ranges(id),
  lane_id  int REFERENCES lanes(id),
  label text,
  active boolean NOT NULL DEFAULT true,
  created_at timestamptz NOT NULL DEFAULT now(),
  last_seen_at timestamptz
);
