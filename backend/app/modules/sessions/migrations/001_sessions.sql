CREATE TYPE weapon_class   AS ENUM ('long','short');
CREATE TYPE session_status AS ENUM ('checked_in','confirmed','rejected');
CREATE TYPE session_source AS ENUM ('scan','offline_sync','manual');

CREATE TABLE session_types (
  id serial PRIMARY KEY,
  name text NOT NULL UNIQUE,
  sort int NOT NULL DEFAULT 0,
  active boolean NOT NULL DEFAULT true
);
INSERT INTO session_types(name, sort) VALUES ('Training',1), ('Wettkampf',2);

CREATE TABLE day_flags (
  day date NOT NULL,
  weapon_class weapon_class NOT NULL,
  set_by uuid REFERENCES users(id),
  PRIMARY KEY (day, weapon_class)
);

CREATE TABLE sessions (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_uuid uuid UNIQUE,
  user_id uuid NOT NULL REFERENCES users(id),
  range_id int NOT NULL REFERENCES ranges(id),
  lane_id int REFERENCES lanes(id),
  tag_id int REFERENCES tags(id),
  day date NOT NULL,
  scanned_at timestamptz NOT NULL,
  weapon_class weapon_class NOT NULL,
  session_type_id int NOT NULL REFERENCES session_types(id),
  status session_status NOT NULL DEFAULT 'checked_in',
  source session_source NOT NULL DEFAULT 'scan',
  confirmed_by uuid REFERENCES users(id),
  confirmed_at timestamptz,
  note text,
  deleted_at timestamptz,
  deleted_by uuid REFERENCES users(id),
  delete_reason text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sessions_user_day ON sessions (user_id, day);
CREATE INDEX sessions_day_status ON sessions (day, status);
