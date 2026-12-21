ALTER TABLE sb_entries ADD COLUMN IF NOT EXISTS club_weapon_id uuid;
CREATE INDEX IF NOT EXISTS sb_entries_club_weapon ON sb_entries(club_weapon_id) WHERE club_weapon_id IS NOT NULL;
