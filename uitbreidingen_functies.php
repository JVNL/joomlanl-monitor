<?php
// uitbreidingen_functies.php
//
// Sinds 1.49: één algemene haak voor uitbreidingen, in plaats van een vaste regel per uitbreiding in index.php.
//
// Een uitbreiding is een map uitbreidingen/<naam>/ (naam: kleine letters, cijfers, - of _). De monitor zelf levert
// geen uitbreidingen mee; uitbreidingen/ staat in .gitignore en wordt bij een update niet aangeraakt.
//
// Wat de monitor van een uitbreiding gebruikt (alles optioneel behalve het eerste):
//   uitbreidingen/<naam>/<naam>.php       de pagina van de uitbreiding; de indexpagina toont er een knop naar
//                                          (met ?categorie=eigen|anderen)
//   uitbreidingen/<naam>/uitbreiding.json  {"knop": "Tekst op de knop", "icoon": "⏰"}
//                                          zonder dit bestand: de mapnaam met een hoofdletter, en 🧩
//   uitbreidingen/<naam>/kolom_website.php definieert functie <naam in camelCase>KolomWebsite(PDO $pdo): array
//                                          [site_id => html], getoond onder Online/Offline in de kolom Website
//                                          (bv. map "uptime" → uptimeKolomWebsite(), "mijn-ding" → mijnDingKolomWebsite())
//
// Gaat er in een uitbreiding iets mis, dan wordt die uitbreiding overgeslagen en werkt de monitor gewoon door.

/**
 * @return array<int, array{naam: string, url: string, knop: string, icoon: string, map: string}>
 */
function zoekUitbreidingen(): array
{
    static $uitbreidingen = null;
    if ($uitbreidingen !== null) {
        return $uitbreidingen;
    }

    $uitbreidingen = [];
    $basis = __DIR__ . '/uitbreidingen';
    if (!is_dir($basis)) {
        return $uitbreidingen;
    }

    $namen = @scandir($basis) ?: [];
    sort($namen);
    foreach ($namen as $naam) {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $naam)) {
            continue;
        }
        $map = $basis . '/' . $naam;
        if (!is_dir($map) || !is_file($map . '/' . $naam . '.php')) {
            continue;
        }

        $knop = ucfirst(str_replace(['-', '_'], ' ', $naam));
        $icoon = '🧩';
        if (is_file($map . '/uitbreiding.json')) {
            $info = json_decode((string) @file_get_contents($map . '/uitbreiding.json'), true);
            if (is_array($info)) {
                if (isset($info['knop']) && is_string($info['knop']) && trim($info['knop']) !== '') {
                    $knop = mb_substr(trim($info['knop']), 0, 40);
                }
                if (isset($info['icoon']) && is_string($info['icoon']) && trim($info['icoon']) !== '') {
                    $icoon = mb_substr(trim($info['icoon']), 0, 4);
                }
            }
        }

        $uitbreidingen[] = [
            'naam' => $naam,
            'url' => 'uitbreidingen/' . $naam . '/' . $naam . '.php',
            'knop' => $knop,
            'icoon' => $icoon,
            'map' => $map,
        ];
    }
    return $uitbreidingen;
}

/**
 * Extra regels voor de kolom Website, per site-id, van alle uitbreidingen samen.
 *
 * @return array<int, string> [site_id => html]
 */
function uitbreidingKolommenWebsite(PDO $pdo): array
{
    $kolom = [];
    foreach (zoekUitbreidingen() as $uitbreiding) {
        $bestand = $uitbreiding['map'] . '/kolom_website.php';
        if (!is_file($bestand)) {
            continue;
        }
        $functie = lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $uitbreiding['naam'])))) . 'KolomWebsite';
        try {
            require_once $bestand;
            if (!function_exists($functie)) {
                continue;
            }
            $regels = $functie($pdo);
            if (!is_array($regels)) {
                continue;
            }
            foreach ($regels as $siteId => $html) {
                if (is_string($html) && $html !== '') {
                    $kolom[(int) $siteId] = ($kolom[(int) $siteId] ?? '') . $html;
                }
            }
        } catch (\Throwable $e) {
            continue; // een fout in een uitbreiding mag de monitor niet raken
        }
    }
    return $kolom;
}
