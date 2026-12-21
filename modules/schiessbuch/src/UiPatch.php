<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

/**
 * Liefert ui.js mit Ergänzungen, ohne die große Datei selbst zu ändern:
 * 1. Meine Waffen mit frei wählbarer Reihenfolge (ui-weapons.js ersetzt die Ansicht).
 * 2. Disziplin-Auswahl in üblich (passend zur Waffenart) und unüblich (andere Waffenart).
 * 3. Auszüge je Mitglied und Behördenauskunft (ui-auszug.js).
 * 4. Die Übersicht mit den Auszügen ist einklappbar, der Link Auszug als PDF heißt Erstantrag für WBK.
 * Fehlt eine Stelle im Original, bleibt der jeweilige Teil unverändert.
 */
final class UiPatch
{
    public static function build(string $dir): string
    {
        $js = (string)file_get_contents($dir . '/ui.js');

        // Meine Waffen fragt nur eigene Waffen ab (Vereinswaffen nur in Eintrag und Check-in).
        $js = (string)preg_replace('/(async function viewWeapons\(c\) \{\s*const weapons = await api\("GET", BASE \+ "weapons)"/', '${1}?own=1"', $js, 1);

        $reg = 'SB.register({ path: "/weapons", label: "Waffen", role: "user", view: viewWeapons });';
        $extra = is_file($dir . '/ui-weapons.js') ? (string)file_get_contents($dir . '/ui-weapons.js') : '';
        if ($extra !== '' && str_contains($js, $reg)) {
            $js = str_replace($reg, $extra . "\n  " . str_replace('view: viewWeapons }', 'view: viewWeaponsOrdered }', $reg), $js);
        }

        $marker = str_replace('view: viewWeapons }', 'view: viewWeaponsOrdered }', $reg);
        if (!str_contains($js, $marker)) {
            $marker = $reg;
        }
        $auszug = is_file($dir . '/ui-auszug.js') ? (string)file_get_contents($dir . '/ui-auszug.js') : '';
        if ($auszug !== '' && str_contains($js, $marker)) {
            $js = str_replace($marker, $marker . "\n  " . $auszug, $js);
        }

        // Übersicht mit Auszügen: einklappbar (Kopf und Ende müssen beide vorhanden sein, damit die Klammern stimmen).
        $head = 'h("div", { class: "card" }, h("h2", {}, "Übersicht der letzten 12 Monate"),';
        $tail = '"Besitznachweis (24 Monate) als PDF"));';
        if (str_contains($js, $head) && str_contains($js, $tail)) {
            $js = str_replace(
                [$head, $tail],
                ['h("div", { class: "card" }, h("details", {}, h("summary", {}, "Übersicht der letzten 12 Monate"),', '"Besitznachweis (24 Monate) als PDF")));'],
                $js
            );
        }
        $js = str_replace('}, "Auszug als PDF")', '}, "Erstantrag für WBK")', $js);

        $a1 = 'const list = await loadDisc(assocSel.value, ctx.weapon().kind || "kurz");';
        $a2 = 'opts.push(h("optgroup", { label: g }, items.map(';
        $a3 = 'opts.push(h("option", { value: "__free" }, "Eigene Eingabe …"));';
        if (str_contains($js, $a1) && str_contains($js, $a2) && str_contains($js, $a3)) {
            $b1 = 'const kindNow = ctx.weapon().kind || "kurz";' . "\n"
                . '      const list = await loadDisc(assocSel.value, kindNow);' . "\n"
                . '      const listOther = await loadDisc(assocSel.value, kindNow === "kurz" ? "lang" : "kurz");';
            $b2 = 'opts.push(h("optgroup", { label: "Üblich (" + (kindNow === "kurz" ? "Kurzwaffe" : "Langwaffe") + ") · " + g }, items.map(';
            $unusual = <<<'JS'
const groupsOther = new Map();
      for (const d of listOther) {
        if (!groupsOther.has(d.grp)) groupsOther.set(d.grp, []);
        groupsOther.get(d.grp).push(d);
      }
      for (const [g, items] of groupsOther) {
        opts.push(h("optgroup", { label: "Unüblich (" + (kindNow === "kurz" ? "Langwaffe" : "Kurzwaffe") + ") · " + g }, items.map((d) => h("option",
          { value: d.code, "data-text": (key + " " + d.code + " · " + g + " · " + d.name).slice(0, 120) }, d.code + " " + d.name))));
      }
JS;
            $b3 = $unusual . "\n      " . $a3;
            $js = str_replace([$a1, $a2, $a3], [$b1, $b2, $b3], $js);
        }
        return $js;
    }
}
