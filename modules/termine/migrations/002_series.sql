CREATE TABLE tm_series (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  title text NOT NULL,
  start_date date NOT NULL,
  time_from time,
  time_to time,
  location text NOT NULL,
  note text,
  freq text NOT NULL CHECK (freq IN ('weekly', 'monthly', 'yearly')),
  until_date date,
  skip_dates date[] NOT NULL DEFAULT '{}',
  created_by uuid REFERENCES users(id) ON DELETE SET NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now()
);

ALTER TABLE tm_events ADD COLUMN series_id uuid REFERENCES tm_series(id) ON DELETE SET NULL;
CREATE UNIQUE INDEX tm_events_series_date ON tm_events(series_id, event_date) WHERE series_id IS NOT NULL;
