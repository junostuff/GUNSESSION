CREATE TABLE vw_weapons (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  label text NOT NULL,
  manufacturer text,
  model text,
  caliber text NOT NULL,
  kind text NOT NULL CHECK (kind IN ('kurz','lang')),
  serial_no text,
  wbk_no text,
  location text,
  status text NOT NULL DEFAULT 'available' CHECK (status IN ('available','maintenance','retired')),
  note text,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX vw_weapons_status ON vw_weapons(status);
