ALTER TABLE club_theme ADD COLUMN IF NOT EXISTS update_channel text CHECK (update_channel IN ('beta', 'rc', 'approved'));
