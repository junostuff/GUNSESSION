CREATE TABLE sb_associations (
  key text PRIMARY KEY CHECK (key ~ '^[a-z][a-z0-9_]{1,19}$'),
  name text NOT NULL,
  active boolean NOT NULL DEFAULT true
);
CREATE TABLE sb_disciplines (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  association text NOT NULL REFERENCES sb_associations(key),
  code text NOT NULL,
  grp text NOT NULL,
  kind text NOT NULL CHECK (kind IN ('kurz','lang')),
  name text NOT NULL,
  active boolean NOT NULL DEFAULT true,
  UNIQUE (association, code)
);
CREATE INDEX IF NOT EXISTS sb_entries_range_kind ON sb_entries(range_name, weapon_kind);

INSERT INTO sb_associations(key, name) VALUES ('bds', 'Bund Deutscher Sportschützen 1975 e.V. (BDS)');

-- BDS-Kennziffernliste (Standardprogramm, Silhouette, Perkussion, IPSC, Western, Steel Challenge)
-- Kurzwaffe 25 m: Präzision (10xx) und Kombi (11xx) haben dieselben Klassen
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', p.pre || c.suf, p.grp, 'kurz', c.name
FROM (VALUES ('10', '25 m Präzision'), ('11', '25 m Kombi')) AS p(pre, grp)
CROSS JOIN (VALUES
  ('01', 'Pistole bis 9 mm'), ('02', 'Pistole über 9 mm'), ('03', 'Pistole Magnum bis .357'), ('04', 'Pistole Magnum über .357'),
  ('06', 'Revolver bis .38'), ('07', 'Revolver über .38'), ('08', 'Revolver Magnum bis .357'), ('09', 'Revolver Magnum über .357'),
  ('10', 'Freie Klasse Pistole/Revolver .22/5,6 mm – offene Visierung'),
  ('11', 'Freie Klasse Pistole/Revolver mind. .30/7,62 mm'),
  ('12', 'Freie Klasse Pistole/Revolver .22/5,6 mm – mit Optik'),
  ('14', 'Dienst-Sportpistole/-revolver'),
  ('15', 'Freie Klasse Pistole/Revolver .32 S&W long')
) AS c(suf, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Mehrdistanz Kurzwaffe', 'kurz', name FROM (VALUES
  ('1201', 'Pistole bis 9 mm'), ('1202', 'Pistole über 9 mm'), ('1205', 'Revolver unter 4"'), ('1206', 'Revolver bis .38'),
  ('1207', 'Revolver über .38'), ('1208', 'Revolver Magnum bis .357'), ('1209', 'Revolver Magnum über .357'),
  ('1210', 'Freie Klasse Pistole/Revolver .22/5,6 mm – offene Visierung'),
  ('1211', 'Freie Klasse Pistole/Revolver mind. .30/7,62 mm'),
  ('1212', 'Freie Klasse Pistole/Revolver .22/5,6 mm – mit Optik'), ('1214', 'Dienst-Sportpistole/-revolver')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Fallscheiben Kurzwaffe', 'kurz', name FROM (VALUES
  ('1301', 'Pistole'), ('1306', 'Revolver'), ('1310', 'Freie Klasse Pistole .22 lfB/5,6 mm – offene Visierung'),
  ('1316', 'Freie Klasse Pistole mind. .30/7,62 mm'), ('1317', 'Freie Klasse Revolver mind. .30/7,62 mm'),
  ('1318', 'Freie Klasse Revolver .22 lfB/5,6 mm – offene Visierung'), ('1319', 'Freie Klasse Pistole .22/5,6 mm – mit Optik'),
  ('1320', 'Freie Klasse Revolver .22/5,6 mm – mit Optik')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, '25 m Speed', 'kurz', name FROM (VALUES
  ('1401', 'Pistole Standardkaliber'), ('1403', 'Pistole Magnum (alle)'), ('1406', 'Revolver Standardkaliber'),
  ('1408', 'Revolver Magnum (alle)'), ('1410', 'Freie Klasse Pistole/Revolver .22/5,6 mm – offene Visierung'),
  ('1413', 'Single Action Revolver'), ('1416', 'Freie Klasse Pistole mind. .30/7,62 mm'),
  ('1417', 'Freie Klasse Revolver mind. .30/7,62 mm'), ('1418', 'Freie Klasse Revolver .22/5,6 mm – offene Visierung'),
  ('1419', 'Freie Klasse Pistole .22/5,6 mm – mit Optik'), ('1420', 'Freie Klasse Revolver .22/5,6 mm – mit Optik')
) AS v(code, name);

-- Langwaffe: gemeinsame Klassen für 50 m, Zeitserie, Fertigkeit, Symbolscheibe, Fallscheiben, Speed und Mehrdistanz
CREATE TEMP TABLE sb_cls(suf text, name text);
INSERT INTO sb_cls(suf, name) VALUES
  ('01', 'Sportgewehr Selbstlader Kurzwaffenpatrone – offene Visierung (SG SL KW)'),
  ('02', 'Sportgewehr Selbstlader KK – optische Visierung (SG SL KK)'),
  ('03', 'Unterhebelrepetierer Kurzwaffenpatrone – offene Visierung (LA KW)'),
  ('04', 'Unterhebelrepetierer KK – offene Visierung (LA KK)'),
  ('05', 'Dienstsportgewehr KK – offene Kimme (DSG KK)'),
  ('06', 'Dienstsportgewehr KK – geschlossene Kimme + Diopter (DSG D KK)'),
  ('07', 'Matchsportgewehr KK (MSG KK)'),
  ('08', 'Präzisionssportgewehr KK (PSG KK)'),
  ('09', 'Freie Klasse (FSG) – nur .22 WinMag oder .17 HMR'),
  ('10', 'Sportgewehr Selbstlader Kurzwaffenpatrone – optische Visierung (SG SL KW)'),
  ('11', 'Unterhebelrepetierer Kurzwaffenpatrone – optische Visierung (LA KW)'),
  ('12', 'Sportgewehr Selbstlader KK – offene Visierung (SG SL KK)'),
  ('13', 'Zielfernrohrgewehr KK (ZG 50 KK)'),
  ('14', 'Unterhebelrepetierer KK – optische Visierung (LA KK)'),
  ('15', 'Zielfernrohrgewehr Kurzwaffenpatrone (ZG 50 KW)'),
  ('16', 'Präzisionsgewehr Kleinkaliber Light Varmint (PG KK LV)'),
  ('17', 'Präzisionsgewehr Kleinkaliber Heavy Varmint (PG KK HV)');

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('21', '50 m Schießen')) AS t(pre, grp) JOIN sb_cls c ON true;
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('23', '50 m Zeitserie')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('01', '02', '10', '12');
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('24', '50 m Fertigkeit')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('01', '02', '10', '12');
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('25', 'Fallscheiben Büchse')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('01', '02', '03', '04', '10', '11', '12', '14');
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('26', '50 m Symbolscheibe')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('02', '10');
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('46', 'Speed Büchse')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('01', '02', '03', '04', '10', '11', '12', '14');
INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', t.pre || c.suf, t.grp, 'lang', c.name FROM (VALUES ('48', 'Mehrdistanz Büchse')) AS t(pre, grp)
JOIN sb_cls c ON c.suf IN ('01', '02', '03', '10', '12');
DROP TABLE sb_cls;

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, '100 m Schießen', 'lang', name FROM (VALUES
  ('3101', 'Matchsportgewehr (MSG)'), ('3102', 'Präzisionssportgewehr (PSG)'), ('3103', 'Jagdgewehr bis 6,4 mm (JG)'),
  ('3104', 'Jagdgewehr über 6,4 mm (JG)'), ('3105', 'Unterhebelrepetierer (LA)'), ('3106', 'Dienstsportgewehr – offene Kimme (DSG oK)'),
  ('3107', 'Dienstsportgewehr – geschlossene Kimme und Diopter (DSG gK + D)'), ('3108', 'Präzisionsgewehr bis 7 mm (PG)'),
  ('3109', 'Dienstsportgewehr Selbstlader – offene Kimme (DSG SL oK)'),
  ('3110', 'Dienstsportgewehr Selbstlader – geschlossene Kimme und Diopter (DSG SL gK + D)'),
  ('3111', 'Dienstsportgewehr – Zielfernrohr (DSG ZF)'),
  ('3112', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge unter 47 mm'),
  ('3113', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge mind. 47 mm'),
  ('3114', 'Sportgewehr Selbstlader – optische Visierung – Hülsenlänge unter 47 mm'),
  ('3115', 'Sportgewehr Selbstlader – optische Visierung – Hülsenlänge mind. 47 mm'),
  ('3117', 'Zielfernrohrgewehr über 7 mm (ZG)'), ('3118', 'Zielfernrohrgewehr bis 7 mm (ZG)'),
  ('3119', 'Präzisionsgewehr über 7 mm (PG)'), ('3123', 'Zielfernrohrgewehr Selbstlader (ZG SL)')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, '100 m Zeitserie', 'lang', name FROM (VALUES
  ('3311', 'Dienstsportgewehr Selbstlader – offene Visierung (DSG SL)'),
  ('3312', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge unter 47 mm'),
  ('3313', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge mind. 47 mm'),
  ('3314', 'Sportgewehr Selbstlader – optische Visierung – Hülsenlänge unter 47 mm'),
  ('3315', 'Sportgewehr Selbstlader – optische Visierung – Hülsenlänge mind. 47 mm')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, '100 m Fertigkeit', 'lang', name FROM (VALUES
  ('3412', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge unter 47 mm'),
  ('3413', 'Sportgewehr Selbstlader – offene Visierung – Hülsenlänge mind. 47 mm'),
  ('3416', 'Zielfernrohrgewehr Selbstlader – Hülsenlänge unter 47 mm'),
  ('3420', 'Zielfernrohrgewehr Selbstlader – Hülsenlänge mind. 47 mm')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, '300 m Schießen', 'lang', name FROM (VALUES
  ('4101', 'Matchsportgewehr (MSG)'), ('4102', 'Dienstsportgewehr – offene Kimme (DSG oK)'),
  ('4103', 'Dienstsportgewehr – geschlossene Kimme und Diopter (DSG gK + D)'), ('4105', 'Hochleistungsgewehr (HG)'),
  ('4106', 'Zielfernrohrgewehr Selbstlader (ZG SL 300)'), ('4107', 'Zielfernrohrgewehr über 7 mm (ZG)'),
  ('4108', 'Präzisionsgewehr bis 7 mm (PG)'), ('4109', 'Präzisionsgewehr über 7 mm (PG)'), ('4110', 'Zielfernrohrgewehr bis 7 mm (ZG)')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, grp, 'lang', name FROM (VALUES
  ('4301', 'Speed Flinte', 'Selbstladeflinte – offene Visierung'), ('4302', 'Speed Flinte', 'Selbstladeflinte – optische Visierung'),
  ('4303', 'Speed Flinte', 'Repetierflinte – offene Visierung'), ('4304', 'Speed Flinte', 'Repetierflinte – optische Visierung'),
  ('4401', 'Fallscheiben Flinte', 'Selbstladeflinte – offene Visierung'), ('4402', 'Fallscheiben Flinte', 'Selbstladeflinte – optische Visierung'),
  ('4403', 'Fallscheiben Flinte', 'Repetierflinte – offene Visierung'), ('4404', 'Fallscheiben Flinte', 'Repetierflinte – optische Visierung'),
  ('4405', 'Fallscheiben Flinte', 'Doppelflinte mit Ejektor'), ('4406', 'Fallscheiben Flinte', 'Doppelflinte ohne Ejektor'),
  ('4501', 'Mehrdistanz Flinte', 'Selbstladeflinte – offene Visierung'), ('4503', 'Mehrdistanz Flinte', 'Repetierflinte – offene Visierung'),
  ('4505', 'Mehrdistanz Flinte', 'Freie Klasse'),
  ('4700', 'Wurfscheibe', 'Trap'), ('4701', 'Wurfscheibe', 'Skeet'), ('4702', 'Wurfscheibe', 'Skeet – Vorderschaftrepetierflinte'),
  ('4703', 'Wurfscheibe', 'Parcours'), ('4704', 'Wurfscheibe', 'Parcours – Vorderschaftrepetierflinte'),
  ('4901', '500 m Long Range', 'Long Range (LR 1)'), ('4902', '500 m Long Range', 'Long Range (LR 2)'),
  ('4903', '500 m Long Range', 'Long Range (LR 3)'), ('4904', '500 m Long Range', 'Long Range (LR 4)'),
  ('5401', 'Silhouette Gewehr', 'Big Bore Rifle – Silhouette'), ('5402', 'Silhouette Gewehr', 'Big Bore Rifle – Hunting'),
  ('5501', 'Silhouette Gewehr', 'Small Bore Rifle – Silhouette'), ('5502', 'Silhouette Gewehr', 'Small Bore Rifle – Light'),
  ('7101', 'Field Target', 'Klasse 1 Pressluftgewehr max. 16,3 Joule'),
  ('7102', 'Field Target', 'Klasse 2 Feder- und Gasdruckkolbengewehr max. 16,3 Joule')
) AS v(code, grp, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Silhouette Kurzwaffe', 'kurz', name FROM (VALUES
  ('5101', 'Big Bore Pistol – Revolver'), ('5102', 'Big Bore Pistol – Production'), ('5103', 'Big Bore Pistol – Standing'),
  ('5104', 'Big Bore Pistol – Unlimited'), ('5201', 'Small Bore Pistol – Revolver'), ('5202', 'Small Bore Pistol – Production'),
  ('5203', 'Small Bore Pistol – Standing'), ('5204', 'Small Bore Pistol – Unlimited'),
  ('5301', 'Field Pistol – Production'), ('5302', 'Field Pistol – Production any sights')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Perkussion Kurzwaffe', 'kurz', name FROM (VALUES
  ('6100', 'Standard Perkussionspistole'), ('6110', 'Freie Perkussionspistole'), ('6120', 'Standard Steinschlosspistole – gezogener Lauf'),
  ('6130', 'Standard Steinschlosspistole – glatter Lauf'), ('6140', 'Standard Perkussionsrevolver I'),
  ('6150', 'Standard Perkussionsrevolver II'), ('6160', 'Standard Perkussionsrevolver – offener Rahmen'),
  ('6170', 'Freier Perkussionsrevolver'), ('6180', 'Standard Patronen Revolver'), ('6190', 'Standard Radschlosspistole')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Perkussion Langwaffe', 'lang', name FROM (VALUES
  ('6400', 'Standard Perkussionsgewehr I'), ('6410', 'Standard Perkussionsgewehr II'), ('6420', 'Freies Perkussionsgewehr'),
  ('6430', 'Standard Perkussionsdienstgewehr'), ('6440', 'Perkussions-Hinterlader'),
  ('6450', 'Standard Steinschlossgewehr – gezogener Lauf I'), ('6460', 'Standard Steinschlossgewehr – gezogener Lauf II'),
  ('6470', 'Muskete'), ('6480', 'Standard Einzelladergewehr'), ('6490', 'Standard Mehrladergewehr'), ('6500', 'Standard Radschlossgewehr')
) AS v(code, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, grp, kind, name FROM (VALUES
  ('8101', 'IPSC Kurzwaffe', 'kurz', 'Open Division'), ('8102', 'IPSC Kurzwaffe', 'kurz', 'Standard Division Pistole'),
  ('8104', 'IPSC Kurzwaffe', 'kurz', 'Production Division'), ('8105', 'IPSC Kurzwaffe', 'kurz', 'Standard Division Revolver'),
  ('8106', 'IPSC Kurzwaffe', 'kurz', 'Standard Klasse Kleinkaliber-Pistole'), ('8107', 'IPSC Kurzwaffe', 'kurz', 'Offene Klasse Kleinkaliber-Pistole'),
  ('8108', 'IPSC Kurzwaffe', 'kurz', 'Classic Division'), ('8109', 'IPSC Kurzwaffe', 'kurz', 'Production Optics Division'),
  ('8201', 'IPSC Flinte', 'lang', 'Open Division'), ('8202', 'IPSC Flinte', 'lang', 'Modifizierte Division'),
  ('8203', 'IPSC Flinte', 'lang', 'Standard Division'), ('8204', 'IPSC Flinte', 'lang', 'Standard Division Repetierer'),
  ('8301', 'IPSC Büchse', 'lang', 'Open Division Selbstlader'), ('8302', 'IPSC Büchse', 'lang', 'Standard Division Selbstlader'),
  ('8303', 'IPSC Büchse', 'lang', 'Open Division Repetierer'), ('8304', 'IPSC Büchse', 'lang', 'Standard Division Repetierer'),
  ('8305', 'IPSC Büchse', 'lang', 'Sportgewehr Selbstlader Kleinkaliber mit optischer Visierung'),
  ('8306', 'IPSC Büchse', 'lang', 'Sportgewehr Selbstlader Kleinkaliber mit offener Visierung'),
  ('8307', 'IPSC Büchse', 'lang', 'Standard Division Repetierer 10')
) AS v(code, grp, kind, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, grp, kind, name FROM (VALUES
  ('9101', 'Western 1890er', 'kurz', 'Revolver bis 1899 – starre Visierung'), ('9102', 'Western 1890er', 'kurz', 'Revolver bis 1899 – verstellbare Visierung'),
  ('9103', 'Western 1890er', 'lang', 'Vorderschaftrepetierbüchse'), ('9104', 'Western 1890er', 'lang', 'Unterhebelrepetierbüchse'),
  ('9105', 'Western 1890er', 'lang', 'Vorderschaftrepetierflinte bis 1897 (zivil)'), ('9106', 'Western 1890er', 'lang', 'Unterhebelrepetierflinte bis 1887'),
  ('9107', 'Western 1890er', 'lang', 'Doppelflinte'),
  ('9201', 'Western 1880er', 'kurz', 'Revolver bis 1890 – starre Visierung'), ('9202', 'Western 1880er', 'lang', 'Vorderschaftrepetierbüchse bis 1884'),
  ('9203', 'Western 1880er', 'lang', 'Unterhebelrepetierbüchse bis 1884'), ('9204', 'Western 1880er', 'lang', 'Unterhebelrepetierflinte bis 1887'),
  ('9205', 'Western 1880er', 'lang', 'Hahndoppelflinte'),
  ('9301', 'Western 1870er', 'kurz', 'Vorderlader-Revolver bis 1870 – starre Visierung'), ('9302', 'Western 1870er', 'lang', 'Unterhebelrepetierbüchse bis 1873'),
  ('9303', 'Western 1870er', 'lang', 'Hahndoppelflinte'),
  ('9401', 'Western 97-11', 'kurz', 'Halbautomatische Pistole Standard'), ('9402', 'Western 97-11', 'kurz', 'Halbautomatische Pistole Modifiziert'),
  ('9403', 'Western 97-11', 'lang', 'Vorderschaftrepetierbüchse'), ('9404', 'Western 97-11', 'lang', 'Unterhebelrepetierbüchse'),
  ('9405', 'Western 97-11', 'lang', 'Vorderschaftrepetierflinte Mod. 1897 (auch militärisch)'),
  ('9406', 'Western 1900/1917 DAO', 'kurz', '1900 (Double Action Only) Revolver'),
  ('9407', 'Western 1900/1917 DAO', 'lang', '1900 (Double Action Only) Unterhebel- und Vorderschaftrepetierflinte'),
  ('9408', 'Western 1900/1917 DAO', 'kurz', '1917 (Double Action Only) Revolver'),
  ('9409', 'Western 1900/1917 DAO', 'lang', '1917 (Double Action Only) Unterhebel- und Vorderschaftrepetierflinte'),
  ('9501', 'Western Sidematch Rifle', 'lang', 'Unterhebelrepetierbüchse'), ('9502', 'Western Sidematch Rifle', 'lang', 'Einzellader Büchse')
) AS v(code, grp, kind, name);

INSERT INTO sb_disciplines(association, code, grp, kind, name)
SELECT 'bds', code, 'Steel Challenge', kind, name FROM (VALUES
  ('10001', 'kurz', 'Open Pistol'), ('10002', 'kurz', 'Open Revolver'), ('10003', 'kurz', 'Standard Pistol'),
  ('10004', 'kurz', 'Standard Revolver'), ('10005', 'kurz', 'Open Rimfire Pistol'), ('10006', 'kurz', 'Standard Rimfire Pistol'),
  ('10007', 'lang', 'Open Semi Auto Rifle'), ('10008', 'lang', 'Open Manual Rifle'), ('10009', 'lang', 'Standard Semi Auto Rifle'),
  ('10010', 'lang', 'Standard Manual Rifle'), ('10011', 'lang', 'Open Rimfire Rifle'), ('10012', 'lang', 'Standard Rimfire Rifle')
) AS v(code, kind, name);
