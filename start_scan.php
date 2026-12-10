<?php
// start_scan.php
//
// Dit script benadert op elke site het bestand "scan-en-check-website.php"
// (bijv. https://voorbeeld.nl/scan-en-check-website.php), zodat het
// scanscript op de site zelf wordt gestart.
//
// Dit script wacht NIET op het volledige scanresultaat: het scanscript
// stuurt de uitkomst zelf (asynchroon) terug naar ontvang_scan.php.
// Zowel index.php als beveiliging.php roepen na dit script zelf automatisch
// check_sites.php en haal_versies_op.php aan (met een korte wachttijd en
// een voortgangsbalk) - er is geen handmatige "Check sites"-stap meer
// nodig. De cronjob (cron_alles_scannen.php) doet dit ook al zelf,
// stapsgewijs, zonder op deze tekst te vertrouwen.
//
// Dit bestand wordt niet automatisch gedraaid, maar handmatig via de
// knop "Scan verdacht" op index.php.
//
// BELANGRIJK: alle sites worden PARALLEL benaderd (via curl_multi), niet
// na elkaar. Bij veel sites duurt elke afzonderlijke scan al snel 10+
// seconden - na elkaar afgehandeld liep de totale tijd bij meerdere sites
// dan ook zo op tot boven de time-outgrens van de server/proxy (HTTP 504).
// Parallel duurt het geheel nog maar zo lang als de traagste site.

error_reporting(E_ALL);
ini_set('display_errors', 1);
// PHP's eigen standaard max_execution_time (vaak 30 of 60 seconden, afhankelijk
// van de hostingpartij) zou anders los van onderstaande curl-timeouts alsnog
// het hele script kunnen afkappen, met een onduidelijke lege/halve reactie
// tot gevolg in plaats van een net afgeronde lijst met resultaten.
set_time_limit(0);

require_once 'config.php';
require_once 'endpoint_beveiliging.php';
require_once 'instellingen_functies.php';
require_once 'feed_terugval_functies.php';
require_once 'auto_migratie.php';

// Alleen-status-modus (gebruikt door beveiliging.php bij "Herscan alleen deze website"): geeft
// terug wanneer het meest recente scanresultaat van deze site BIJ DE MONITOR is aangekomen, zonder
// een scan te starten. Zo kan de pagina wachten tot er echt een NIEUW resultaat is, in plaats van
// na een vaste wachttijd aan te nemen dat het gelukt is - het scanscript stuurt zijn uitkomst zelf
// terug, en dat kan langer duren of mislukken. Toegang is al geregeld door endpoint_beveiliging.php
// hierboven (ingelogde sessie of cron-code).
if (isset($_GET['alleen_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    $statusStmt = $pdo->prepare("SELECT verdacht_laatste_scan FROM sites WHERE id = ?");
    $statusStmt->execute([(int) ($_GET['site_id'] ?? 0)]);
    $laatsteScanTijd = $statusStmt->fetchColumn();
    echo json_encode(['laatste_scan' => ($laatsteScanTijd !== false && $laatsteScanTijd !== null) ? (string) $laatsteScanTijd : '']);
    exit;
}

// We doen net alsof we een gewone browser zijn (Chrome), zodat
// firewalls/security-plugins ons niet als "bot" blokkeren.
const SCAN_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
    . '(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

/**
 * Herkent aan de responsheaders dat een antwoord uit een cache komt (browser-achtige headers doen er hier
 * niet toe: dit is een server-naar-server-verzoek). Geeft een korte beschrijving terug, of null.
 * $koppen: header-naam (kleine letters) => waarde.
 */
function bepaalCacheTrefferUitKoppen(array $koppen): ?string
{
    // Verschillende cache-lagen melden een treffer in hun eigen header (HIT/STALE/REVALIDATED...).
    $cacheKoppen = ['x-cache', 'x-cache-status', 'x-proxy-cache', 'x-fastcgi-cache', 'x-nginx-cache',
        'cf-cache-status', 'x-litespeed-cache', 'x-lsadc-cache', 'x-varnish-cache', 'x-sg-cache', 'x-cache-hit'];
    foreach ($cacheKoppen as $naam) {
        if (isset($koppen[$naam]) && preg_match('/\b(hit|stale|revalidated|updating)\b/i', $koppen[$naam])) {
            return $naam . ': ' . $koppen[$naam];
        }
    }
    // "Age" > 0: een tussenliggende cache heeft dit antwoord al een tijd vast.
    if (isset($koppen['age']) && (int) $koppen['age'] > 0) {
        return 'age: ' . $koppen['age'];
    }
    // Varnish: twee ids in X-Varnish = uit de cache geleverd.
    if (isset($koppen['x-varnish']) && preg_match('/^\d+\s+\d+/', trim($koppen['x-varnish']))) {
        return 'x-varnish: ' . $koppen['x-varnish'];
    }

    return null;
}

/**
 * Controleert of het antwoord van het scanscript VERS is, dus echt door een nu uitgevoerde scan is
 * geschreven, en niet uit een cache komt. Twee onafhankelijke aanwijzingen:
 *  1. de responsheaders melden een cache-treffer (werkt ook bij een nog niet bijgewerkt scanscript);
 *  2. een bijgewerkt scanscript ("Scanmap:" in de uitvoer) echoot altijd de meegestuurde ververs-code
 *     terug ("Ververs-code: ..."); ontbreekt die, dan is dit een oud opgeslagen antwoord.
 * Een ouder scanscript zonder beide kenmerken geeft geen melding (die werkt zichzelf bij zodra hij
 * één keer echt draait) - er wordt alleen gewaarschuwd bij een aantoonbaar verouderd antwoord.
 *
 * @return string|null beschrijving van waaróm het antwoord verouderd lijkt, of null als het in orde is
 */
function bepaalVerouderdAntwoord(string $inhoud, string $verversCode, array $koppen): ?string
{
    $cacheTreffer = bepaalCacheTrefferUitKoppen($koppen);
    if ($cacheTreffer !== null) {
        return 'de cache van de site meldt een treffer: ' . $cacheTreffer;
    }

    $isBijgewerktScanscript = stripos($inhoud, 'Scanmap:') !== false || stripos($inhoud, 'Ververs-code:') !== false;
    if ($isBijgewerktScanscript && $verversCode !== '' && strpos($inhoud, $verversCode) === false) {
        return 'de meegestuurde ververs-code komt niet terug in de uitvoer';
    }

    return null;
}

/**
 * Start de scan op alle meegegeven sites tegelijk (parallel), en geeft per
 * site een leesbare statusregel terug.
 *
 * @param array $sites elk element: ['domein' => ..., 'scan_bestandsnaam' => ...|null]
 * @param int $poging huidige pogingnummer (1 = eerste poging) - intern gebruikt
 *   om de automatische herhaalpoging hieronder te begrenzen, zodat een
 *   structureel (niet-tijdelijk) kapotte site niet tot een onbegrensde
 *   herhaling leidt.
 * @param int $timeoutSeconden maximale wachttijd per site voor deze ronde -
 *   lager bij een herhaalpoging (zie hieronder), om de totale tijd van dit
 *   hele PHP-verzoek ruim onder een gebruikelijke gateway-/proxy-timeout
 *   (vaak 60 seconden) te houden. Bij veel sites tegelijk (bijv. "alles
 *   scannen") loopt anders eerste-poging-timeout + wachtpauze +
 *   herhaalpoging-timeout samen op tot ruim boven zo'n limiet, met een
 *   HTTP 504 tot gevolg - ook al waren de individuele sites zelf niet het
 *   probleem.
 * @return string[] statusregels, in dezelfde volgorde als $sites
 */
/**
 * Haalt een PHP-foutmelding (Fatal error, Parse error, geheugen- of tijdslimiet) uit het antwoord van het
 * scanscript, als leesbare tekst van één regel. null als er geen PHP-fout in staat.
 *
 * Aanleiding (september 2026): het scanscript liep op een site vast op de geheugenlimiet. PHP geeft zo'n fout
 * met display_errors aan als gewone HTML met HTTP 200 - de monitor meldde dan "Onverwachte inhoud ... mogelijk
 * stuurt een .htaccess-bestand dit verzoek door", terwijl de echte oorzaak letterlijk in het antwoord stond.
 */
function haalPhpFoutUitAntwoord(string $inhoud): ?string
{
    // Heeft het scanscript zijn laatste blok ("=== MONITOR ===") bereikt, dan is het niet gecrasht - ook als er
    // ergens in de uitvoer een foutmelding staat (bv. het fragment van een kapotte update-feed van een ander).
    if (strpos($inhoud, '=== MONITOR ===') !== false) {
        return null;
    }

    $tekst = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($inhoud), ENT_QUOTES, 'UTF-8')));
    // Strikt het PHP-formaat: "Fatal error: ... in <pad> on line N" (hoofdlettergevoelig, zoals PHP het schrijft).
    if (!preg_match('/(?:PHP )?(?:Fatal error|Parse error): .{1,600}? on line \d+/', $tekst, $m)) {
        return null;
    }

    return $m[0];
}

/**
 * Sinds 1.47: leest uit de uitvoer van het scanscript of het scanresultaat bij de monitor is aangekomen. Het
 * scanscript stuurt zijn resultaat zelf naar ontvang_scan.php en schrijft in het blok "=== MONITOR ===" wat daarop
 * terugkwam. Voorheen keek deze pagina alleen of het scanscript gestart was; kwam het resultaat daarna niet aan
 * (bijv. tegengehouden door een botbeveiliging van de server waarop de monitor draait), dan bleef het vorige
 * resultaat zonder enige melding op de monitor staan.
 *
 * @return array ['status' => 'aangekomen'|'niet_aangekomen'|'onbekend', 'reden' => string|null]
 *   'onbekend': geen MONITOR-blok in de uitvoer (bijv. een ouder scanscript, of de uitvoer is niet helemaal
 *   afgewacht) - dan wordt er niets over de aankomst vastgelegd.
 */
function bepaalAankomstUitUitvoer(string $inhoud): array
{
    $positie = strpos($inhoud, '=== MONITOR ===');
    if ($positie === false) {
        return ['status' => 'onbekend', 'reden' => null];
    }
    $blok = substr($inhoud, $positie);

    if (strpos($blok, 'Naar monitor gestuurd') !== false) {
        return ['status' => 'aangekomen', 'reden' => null];
    }

    // Sinds 1.49 meldt het scanscript via welk adres het de monitor probeerde te bereiken; dat komt achter de reden,
    // zodat de tooltip bij "Resultaat niet aangekomen" laat zien welk adres vrijgegeven moet worden.
    $verbinding = preg_match('/^Verbinding: (IPv[46]), vanaf (\S+) naar (\S+)/m', $blok, $mv)
        ? " - via {$mv[1]} vanaf {$mv[2]}" : '';
    $resultaat = bepaalAankomstReden($blok);
    if ($resultaat['status'] === 'niet_aangekomen' && $verbinding !== '') {
        $resultaat['reden'] .= $verbinding;
    }
    return $resultaat;
}

/**
 * De reden uit het blok "=== MONITOR ===" van het scanscript (zie bepaalAankomstUitUitvoer()).
 */
function bepaalAankomstReden(string $blok): array
{
    if (strpos($blok, 'kon monitor niet bereiken') !== false) {
        $detail = preg_match('/kon monitor niet bereiken \(([^)\n]{1,200})\)/', $blok, $m) ? ' (' . $m[1] . ')' : '';
        return ['status' => 'niet_aangekomen', 'reden' => 'de website kon de monitor niet bereiken' . $detail];
    }
    if (preg_match('/monitor gaf HTTP (\d+) terug/', $blok, $m)) {
        // Sinds 1.49: ook een stukje van het antwoord, want daarin staat vaak wie het verzoek weigerde (bv. de
        // webserver of een beveiliging van de hostingpartij van de monitor).
        $fragment = '';
        if (preg_match('/Antwoord:\s*(.*?)(?:\n=== |\z)/s', substr($blok, (int) strpos($blok, $m[0])), $ma)) {
            $fragment = trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]*>/', ' ', $ma[1])));
            $fragment = $fragment !== '' ? ': "' . mb_substr($fragment, 0, 160) . '"' : '';
        }
        return ['status' => 'niet_aangekomen', 'reden' => 'de monitor weigerde het resultaat (HTTP ' . $m[1] . ')' . $fragment];
    }
    if (stripos($blok, 'Domein niet in monitor-database') !== false) {
        return ['status' => 'niet_aangekomen', 'reden' => 'de monitor herkende het domein van de website niet'];
    }
    if (strpos($blok, 'Onverwacht antwoord van monitor') !== false) {
        $antwoord = substr($blok, (int) strpos($blok, 'Onverwacht antwoord van monitor'));
        $bot = herkenBotBeveiligingsPagina(preg_replace('/^[^\n]*\n\s*/', '', $antwoord));
        return [
            'status' => 'niet_aangekomen',
            'reden'  => $bot !== null
                ? 'tegengehouden op de server van de monitor (' . $bot . ')'
                : 'de monitor gaf een onverwacht antwoord',
        ];
    }

    return ['status' => 'onbekend', 'reden' => null];
}

/**
 * @param array $aankomst (uitvoer, per index) de aankomst van het scanresultaat, zie bepaalAankomstUitUitvoer() -
 *   alleen gevuld voor sites waar het scanscript gestart is (sinds 1.47).
 */
function startScansParallel(array $sites, int $poging = 1, int $timeoutSeconden = 30, array &$aankomst = []): array
{
    // Update-servers die websites blokkeren (bijv. de botbeveiliging van
    // SiteGround bij Balbooa) haalt de monitor centraal op; het scanscript
    // krijgt ze mee als "niet zelf opvragen" (sinds 1.29, zie
    // feed_terugval_functies.php). Sinds 1.47 per site: alleen de centrale
    // servers van de eigen extensies van die site. Eén keer per verzoek
    // bepalen; een herhaalpoging gebruikt een deel van dezelfde sites.
    static $centraleFeedHostsPerSite = null;
    // Sinds 1.29: per feed van zo'n server mag hooguit eens per 12 uur
    // één site (bij toerbeurt) de feed toch zelf ophalen en doorgeven aan
    // de monitor (?cfp=...). Bij de eerste aanroep bepaald voor alle sites;
    // een herhaalpoging hergebruikt dezelfde toewijzing.
    static $proefFeedsPerDomein = [];
    if ($centraleFeedHostsPerSite === null) {
        global $pdo;
        $centraleFeedHostsPerSite = centraleFeedHostsParametersPerSite($pdo, array_column($sites, 'id'));
        if (!empty($centraleFeedHostsPerSite)) {
            // "Probeer nu via deze site" op het extensieoverzicht (sinds
            // 1.29): bij een herscan van precies één site met
            // ?proef_nu=1 krijgt die site de feeds direct toegewezen, zonder
            // de wachttijd af te wachten.
            if (!empty($_GET['proef_nu']) && isset($_GET['site_id']) && count($sites) === 1) {
                $proefFeedsPerDomein = forceerProefFeedsVoorSite($pdo, (string) reset($sites)['domein']);
            } else {
                $proefFeedsPerDomein = bepaalProefFeedsVoorSites($pdo, array_column($sites, 'domein'));
            }
        }
    }

    $multiHandle = curl_multi_init();
    $handles = [];
    $verversCodes = [];
    $antwoordKoppen = [];

    foreach ($sites as $index => $site) {
        $domein = $site['domein'];
        $bestandsnaam = bepaalScanBestandsnaam($site);

        // Elke aanroep een unieke URL (?nc=...) en expliciet "niet uit een cache": anders kan een cache
        // van de site (browser-achtig, Cloudflare, LiteSpeed/Varnish) een oud antwoord uitleveren, waarbij
        // het scanscript helemaal niet draait - terwijl deze pagina dan toch "scan gestart" meldt.
        $verversCode = '';
        $antwoordKoppen[$index] = [];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => bepaalVerseScanUrl($site, $bestandsnaam, $verversCode) . ($centraleFeedHostsPerSite[(int) $site['id']] ?? '')
                . (!empty($proefFeedsPerDomein[$domein]) ? '&cfp=' . implode(',', $proefFeedsPerDomein[$domein]) : ''),
            CURLOPT_HTTPHEADER => ['Cache-Control: no-cache', 'Pragma: no-cache'],
            CURLOPT_HEADERFUNCTION => function ($ch, $regel) use (&$antwoordKoppen, $index) {
                $delen = explode(':', $regel, 2);
                if (count($delen) === 2) {
                    $antwoordKoppen[$index][strtolower(trim($delen[0]))] = trim($delen[1]);
                }
                return strlen($regel);
            },
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $timeoutSeconden,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => SCAN_USER_AGENT,
        ]);
        $handles[$index] = $ch;
        $verversCodes[$index] = $verversCode;
    }

    foreach ($handles as $ch) {
        curl_multi_add_handle($multiHandle, $ch);
    }

    // Alle verzoeken tegelijk laten lopen totdat ze allemaal klaar zijn.
    $actief = null;
    do {
        $status = curl_multi_exec($multiHandle, $actief);
        if ($actief) {
            curl_multi_select($multiHandle, 1.0);
        }
    } while ($actief && $status === CURLM_OK);

    // Sinds 1.49: de uitkomst per verzoek komt bij curl_multi alleen via curl_multi_info_read(); curl_errno() geeft
    // voor een handle uit een multi-verzoek altijd 0. Daardoor werd een time-out (curl-fout 28) tot nu toe nooit
    // herkend en als "gestart (HTTP 0)" gemeld.
    $multiFoutcodes = [];
    while (($info = curl_multi_info_read($multiHandle)) !== false) {
        $sleutelHandle = is_object($info['handle']) ? spl_object_id($info['handle']) : (int) $info['handle'];
        $multiFoutcodes[$sleutelHandle] = (int) $info['result'];
    }

    $resultaten = [];
    foreach ($sites as $index => $site) {
        $domein = $site['domein'];
        $ch = $handles[$index];
        $errno = $multiFoutcodes[is_object($ch) ? spl_object_id($ch) : (int) $ch] ?? curl_errno($ch);
        $errstr = $errno !== 0 ? (curl_error($ch) !== '' ? curl_error($ch) : curl_strerror($errno)) : '';
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $inhoud = curl_multi_getcontent($ch);

        if ($errno === 28 && (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0) {
            // Sinds 1.49: time-out NA een geslaagde verbinding = het scanscript draait, maar is nog niet klaar (een grote
            // site, of sinds 1.49 een ruimer tijdsbudget voor de bestandsscan). Het loopt op de site gewoon door en
            // stuurt zijn resultaat zelf naar de monitor; komt dat niet aan, dan meldt de indexpagina dat aan de hand
            // van scan_laatste_poging (sinds 1.47). Voorheen werd dit ten onrechte "⛔ Scan niet gestart".
            $resultaten[$index] = "$domein: gestart (scanscript na {$timeoutSeconden} s nog bezig - het stuurt zijn resultaat zelf naar de monitor)";
            $aankomst[$index] = ['status' => 'onbekend', 'reden' => null];
        } elseif ($errno !== 0) {
            $resultaten[$index] = "$domein: FOUT ($errno: $errstr)";
        } elseif ($httpCode === 403 || $httpCode === 401) {
            $resultaten[$index] = "$domein: ⚠️ Toegang geweigerd (HTTP $httpCode) - dit wijst vaak op een .htaccess-bestand "
                . "in de hoofdmap van de site (of een daarboven liggende map) dat het verzoek blokkeert, bijvoorbeeld "
                . "door een kwaadwillende \"deny from all\"-regel. Controleer de .htaccess-bestanden handmatig via FTP.";
        } elseif ($httpCode >= 200 && ($phpFout = haalPhpFoutUitAntwoord((string) $inhoud)) !== null) {
            // Het scanscript draaide wél, maar crashte (bv. geheugen- of tijdslimiet). Bewust vóór de controle op
            // "JOOMLA BACKDOOR-SCAN" hieronder: de crash kan ook ná die kopregel gebeuren, en dan werd dit ten
            // onrechte als "gestart" gemeld. Geldt ook voor HTTP 500, dat PHP bij een fatale fout soms teruggeeft.
            $hint = '';
            if (stripos($phpFout, 'Allowed memory size') !== false) {
                $hint = ' Het scanscript liep tegen de geheugenlimiet van de site aan - meestal door één zeer groot bestand '
                    . '(het genoemde regelnummer wijst de plek in het scanscript aan, niet het bestand zelf).';
            } elseif (stripos($phpFout, 'Maximum execution time') !== false) {
                $hint = ' Het scanscript liep tegen de tijdslimiet van de site aan.';
            }
            $resultaten[$index] = "$domein: ⚠️ Het scanscript crashte op de site (HTTP $httpCode): $phpFout.$hint";
        } elseif ($httpCode >= 500) {
            $resultaten[$index] = "$domein: ⚠️ Serverfout (HTTP $httpCode) bij het aanroepen van het scanscript - vermoedelijk crasht het "
                . 'scanscript op de site zonder zichtbare foutmelding. Open het scanscript handmatig in de browser of bekijk de PHP-foutlog van de site.';
        } elseif ($httpCode >= 200 && $httpCode < 300 && stripos((string) $inhoud, 'JOOMLA BACKDOOR-SCAN') === false) {
            // Verzoek kwam "ergens" aan (HTTP 200), maar de inhoud is niet
            // ons eigen scanscript - bijv. omdat een .htaccess het verzoek
            // stiekem doorstuurt naar een heel andere pagina (een
            // ongebruikelijke, maar wel voorkomende manier waarop een
            // kwaadwillend .htaccess-bestand zich gedraagt).
            $resultaten[$index] = "$domein: ⚠️ Onverwachte inhoud ontvangen (geen scanresultaat herkend, ondanks HTTP $httpCode) - "
                . "mogelijk stuurt een .htaccess-bestand in de hoofdmap van de site dit verzoek door naar iets anders. "
                . "Controleer de .htaccess-bestanden handmatig via FTP.";
        } elseif ($httpCode >= 200 && $httpCode < 300
            && ($verouderdReden = bepaalVerouderdAntwoord((string) $inhoud, $verversCodes[$index] ?? '', $antwoordKoppen[$index] ?? [])) !== null) {
            // Er kwam wél een scanuitvoer terug, maar een OUDE: het scanscript is niet echt uitgevoerd, dus
            // er komt ook geen nieuw resultaat bij de monitor aan. Zonder deze controle werd dit als
            // "gestart" gemeld en bleef het rapport ongemerkt de oude stand tonen.
            $resultaten[$index] = "$domein: ⚠️ De site gaf een verouderd antwoord terug ($verouderdReden) - het scanscript is dus niet echt uitgevoerd "
                . "en er komt geen nieuw scanresultaat. Waarschijnlijk houdt een cache (de hostingpartij, Cloudflare of LiteSpeed) het antwoord van deze URL vast. "
                . "Sluit het scanscript uit van caching, of hernoem het via Site-instellingen: een nieuwe bestandsnaam is een nieuwe URL, zonder oude cache-invoer.";
        } else {
            $resultaten[$index] = "$domein: gestart (HTTP $httpCode)";
            // Sinds 1.47: ook of het resultaat bij de monitor is aangekomen. Achter "gestart (...)", zodat de
            // bestaande herkenning van een geslaagde start hieronder ongewijzigd blijft werken.
            $aankomst[$index] = bepaalAankomstUitUitvoer((string) $inhoud);
            if ($aankomst[$index]['status'] === 'niet_aangekomen') {
                $resultaten[$index] .= ' - ⚠️ resultaat niet aangekomen: ' . $aankomst[$index]['reden'];
            }
        }

        // Sinds 1.49: hoe lang deze site erover deed, zodat te zien is welke site een scan van alle sites ophoudt.
        $resultaten[$index] .= ' [' . number_format((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME), 1, ',', '') . ' s]';

        curl_multi_remove_handle($multiHandle, $ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated
    }

    curl_multi_close($multiHandle);

    // ------------------------------------------------------------------
    // Automatische herhaalpoging: bij sommige sites (bijv. door een
    // beveiligingslaag/WAF die een onbekend verzoek de eerste keer met een
    // tussenpagina afvangt, of een kort moment van cold-start-traagheid)
    // faalt de EERSTE aanvraag structureel, terwijl een tweede aanvraag
    // vlak daarna gewoon slaagt. In plaats van de gebruiker dat zelf
    // handmatig te laten herhalen, proberen we dat hier automatisch één
    // keer opnieuw - alleen voor de sites waar dat nodig is, en pas na een
    // korte pauze (direct opnieuw hetzelfde verzoek sturen heeft bij zo'n
    // tussenpagina namelijk vaak geen zin).
    $opnieuwProberen = [];
    if ($poging < 2) {
        foreach ($resultaten as $index => $regel) {
            if (strpos($regel, 'Onverwachte inhoud ontvangen') !== false) {
                $opnieuwProberen[$index] = $sites[$index];
            }
        }
    }

    if (!empty($opnieuwProberen)) {
        sleep(2);
        $herhaalResultaten = startScansParallel($opnieuwProberen, $poging + 1, 15, $aankomst);
        foreach ($herhaalResultaten as $index => $herhaalRegel) {
            $resultaten[$index] = strpos($herhaalRegel, 'Onverwachte inhoud ontvangen') !== false
                ? $herhaalRegel // ook de herhaalpoging mislukte - waarschuwing laten staan
                : $herhaalRegel . ' (na automatische herhaalpoging)';
        }
    }

    return $resultaten;
}

// Alle sites ophalen, of - als ?site_id= is meegegeven - alleen die ene site.
$siteId = isset($_GET['site_id']) ? (int) $_GET['site_id'] : 0;
// Bij "alle sites" (geen site_id) kan de indexpagina meegeven welke
// categorie momenteel wordt bekeken, zodat "Scan en check sites" alleen de
// sites in die categorie raakt - dus niet zomaar alles door elkaar. Wordt
// dit helemaal niet meegegeven (bijv. de cronjob, die altijd alles wil
// scannen), dan blijven ALLE sites - ongeacht categorie - gewoon
// meegenomen, zoals altijd.
$categorie = isset($_GET['categorie']) && $_GET['categorie'] === 'anderen' ? 'anderen' : (isset($_GET['categorie']) ? 'eigen' : null);

if ($siteId > 0) {
    $stmt = $pdo->prepare("SELECT id, domein, scan_bestandsnaam, url_subpad FROM sites WHERE id = ?");
    $stmt->execute([$siteId]);
    $sites = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($categorie !== null) {
    $sql = "SELECT id, domein, scan_bestandsnaam, url_subpad FROM sites WHERE categorie = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$categorie]);
    $sites = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $sql = "SELECT id, domein, scan_bestandsnaam, url_subpad FROM sites";
    $resultaat = $pdo->query($sql);
    $sites = $resultaat->fetchAll(PDO::FETCH_ASSOC);
}

$aankomstPerSite = [];
// Sinds 1.47: het starttijdstip vastleggen VOOR de scans beginnen, met de klok van de database (dezelfde klok als
// verdacht_laatste_scan in ontvang_scan.php). Het resultaat komt al binnen terwijl deze pagina nog op de uitvoer
// wacht; een tijdstip van ná de scans zou dus altijd later zijn dan de aankomst.
$scanStartTijd = (string) $pdo->query("SELECT NOW()")->fetchColumn();
$startMicrotijd = microtime(true);
$log = startScansParallel($sites, 1, 30, $aankomstPerSite);
$duurScans = microtime(true) - $startMicrotijd;

// Sinds 1.43: per site bewaren of het scanscript gestart kon worden. Voorheen stond een mislukte start (bv. HTTP 403)
// alleen in deze uitvoer, die je alleen ziet bij een handmatige scan. De indexpagina toonde dan gewoon het vorige
// scanresultaat (bv. "Schoon"), en ook de notificatiemail zweeg. Nu staat de reden bij de site tot een volgende start
// wél lukt; "sinds" blijft bij herhaalde mislukkingen op de eerste keer staan.
zorgVoorScanStartFoutKolommen($pdo);
$zetFout = $pdo->prepare("UPDATE sites SET scan_start_fout = ?, scan_start_fout_sinds = COALESCE(scan_start_fout_sinds, NOW()) WHERE id = ?");
$wisFout = $pdo->prepare("UPDATE sites SET scan_start_fout = NULL, scan_start_fout_sinds = NULL WHERE id = ?");
// Sinds 1.47: per site ook het tijdstip van de laatste geslaagde start, en of het resultaat daarvan bij de monitor
// aankwam. Een geslaagde aankomst wist de melding ook in ontvang_scan.php; hier wordt hij daarnaast gezet als het
// scanscript zelf meldt dat het resultaat niet aankwam. Is dat niet uit de uitvoer op te maken ("onbekend"), dan
// blijft de bestaande melding staan; de indexpagina ziet dan aan de tijdstippen of het resultaat verouderd is.
zorgVoorScanAankomstKolommen($pdo);
$zetPoging = $pdo->prepare("UPDATE sites SET scan_laatste_poging = ? WHERE id = ?");
$zetAankomstFout = $pdo->prepare("UPDATE sites SET scan_aankomst_fout = ?, scan_aankomst_fout_sinds = COALESCE(scan_aankomst_fout_sinds, NOW()) WHERE id = ?");
$wisAankomstFout = $pdo->prepare("UPDATE sites SET scan_aankomst_fout = NULL, scan_aankomst_fout_sinds = NULL WHERE id = ?");
foreach ($sites as $index => $site) {
    $regel = $log[$index] ?? '';
    $zonderDomein = substr($regel, strlen($site['domein']) + 2); // "<domein>: " eraf
    if (strpos($zonderDomein, 'gestart (') === 0) {
        $wisFout->execute([(int) $site['id']]);
        $zetPoging->execute([$scanStartTijd, (int) $site['id']]);
        $aankomst = $aankomstPerSite[$index] ?? ['status' => 'onbekend', 'reden' => null];
        if ($aankomst['status'] === 'niet_aangekomen') {
            $zetAankomstFout->execute([(string) $aankomst['reden'], (int) $site['id']]);
        } elseif ($aankomst['status'] === 'aangekomen') {
            $wisAankomstFout->execute([(int) $site['id']]);
        }
    } else {
        $zetFout->execute([trim(str_replace('⚠️', '', $zonderDomein)), (int) $site['id']]);
    }
}

echo implode("\n", $log);
echo "\n\n" . date('Y-m-d H:i:s') . " - scanscript aangeroepen op " . count($sites) . " site(s), in "
    . number_format($duurScans, 1, ',', '') . " s (inclusief eventuele herhaalpoging).\n";
