CREATE TABLE sb_ranges (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL UNIQUE,
  note text,
  active boolean NOT NULL DEFAULT true
);
CREATE TABLE sb_lanes (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  range_id uuid NOT NULL REFERENCES sb_ranges(id) ON DELETE CASCADE,
  label text NOT NULL,
  tag_token text NOT NULL UNIQUE DEFAULT replace(gen_random_uuid()::text, '-', ''),
  active boolean NOT NULL DEFAULT true,
  UNIQUE (range_id, label)
);
CREATE TABLE sb_occupancy (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  lane_id uuid NOT NULL REFERENCES sb_lanes(id) ON DELETE CASCADE,
  user_id uuid NOT NULL REFERENCES users(id),
  started_at timestamptz NOT NULL DEFAULT now(),
  ended_at timestamptz
);
CREATE UNIQUE INDEX sb_occupancy_open_lane ON sb_occupancy(lane_id) WHERE ended_at IS NULL;
CREATE UNIQUE INDEX sb_occupancy_open_user ON sb_occupancy(user_id) WHERE ended_at IS NULL;
