CREATE TABLE sb_sessions (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  title text NOT NULL,
  session_date date NOT NULL,
  time_from time,
  time_to time,
  range_name text NOT NULL,
  note text,
  created_by uuid REFERENCES users(id) ON DELETE SET NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sb_sessions_date ON sb_sessions(session_date);

ALTER TABLE sb_entries ADD COLUMN session_id uuid REFERENCES sb_sessions(id) ON DELETE SET NULL;
CREATE UNIQUE INDEX sb_entries_session_user ON sb_entries(session_id, user_id) WHERE session_id IS NOT NULL;
