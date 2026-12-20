CREATE TABLE sb_weapons (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  user_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  label text NOT NULL,
  manufacturer text,
  model text,
  caliber text NOT NULL,
  kind text NOT NULL CHECK (kind IN ('kurz','lang')),
  wbk_no text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sb_weapons_user ON sb_weapons(user_id);

CREATE TABLE sb_entries (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  user_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  shot_date date NOT NULL,
  time_from time,
  time_to time,
  activity text NOT NULL DEFAULT 'training' CHECK (activity IN ('training','competition')),
  discipline text NOT NULL,
  weapon_id uuid REFERENCES sb_weapons(id) ON DELETE SET NULL,
  weapon_label text NOT NULL,
  caliber text NOT NULL,
  weapon_kind text NOT NULL CHECK (weapon_kind IN ('kurz','lang')),
  shots integer NOT NULL CHECK (shots >= 0),
  score integer CHECK (score >= 0),
  range_name text NOT NULL,
  note text,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','confirmed','rejected')),
  confirmed_by uuid REFERENCES users(id),
  confirmed_at timestamptz,
  reject_reason text,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sb_entries_user_date ON sb_entries(user_id, shot_date DESC);
CREATE INDEX sb_entries_status ON sb_entries(status);
