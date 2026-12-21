ALTER TABLE sb_weapons ADD COLUMN IF NOT EXISTS sort_order integer NOT NULL DEFAULT 0;
UPDATE sb_weapons w SET sort_order = r.rn
FROM (SELECT id, row_number() OVER (PARTITION BY user_id ORDER BY label) AS rn FROM sb_weapons) r
WHERE r.id = w.id;
