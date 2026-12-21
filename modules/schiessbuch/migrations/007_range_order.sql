ALTER TABLE sb_ranges ADD COLUMN sort_order integer NOT NULL DEFAULT 0;
UPDATE sb_ranges r SET sort_order = s.rn FROM (SELECT id, row_number() OVER (ORDER BY name) AS rn FROM sb_ranges) s WHERE s.id = r.id;
