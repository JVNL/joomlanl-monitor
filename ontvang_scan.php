<?php
// ontvang_scan.php
// Ontvangt scanresultaten vanuit scan-en-check-website.php (voorheen
// scan_verdacht*.php, geplaatst op elke site) en slaat die op in de
// Sites-tabel.
//
// Ondersteunt twee payload-formaten:
//   - OUD (scan_verdacht.php):        { 'vondsten': [...] }
//   - NIEUW (scan-en-check-website.php e.v.): { 'backdoors': [...], 'root_unknown': [...] }
// zodat oudere en nieuwere scanscript-versies allebei correct verwerkt worden.

error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: text/plain; charset=utf-8');

// De verwerking hieronder kan bij een grote site (honderden extensieregels en duizenden bestand-hashes)
// langer duren dan de tijd die het scanscript op de site op het antwoord wacht. Zonder deze regels kan de
// webserver dit script halverwege afbreken zodra die verbinding wegvalt - met een half bijgewerkte site
// als gevolg (bijvoorbeeld een lege extensielijst, terwijl de rest van het resultaat al was opgeslagen).
ignore_user_abort(true);
@set_time_limit(300);

require_once 'config.php';
require_once 'versie_vergelijk_functies.php';
require_once 'instellingen_functies.php';
require_once 'verdacht_functies.php'; // voor bepaalRisico() als terugval

// Moet hetzelfde zijn als in het scanscript (zie configuratiepagina).
$geheimeCode = ontsleutelWaarde(haalInstelling($pdo, 'geheime_code', ''));

$inhoud = file_get_contents('php://input');

// Sinds 1.38 stuurt het scanscript het resultaat gecodeerd (gzip + base64, als
// application/octet-stream), zodat een webapplicatie-firewall op deze server
// het niet als JSON gaat ontleden (ModSecurity weigert meer dan 1000 JSON-
// sleutels) of op leesbare backdoor-omschrijvingen blokkeert. Oudere
// scanscripts sturen nog gewone JSON; die blijft gewoon werken.
$codering = strtolower(trim((string) ($_SERVER['HTTP_X_MONITOR_CODERING'] ?? '')));
if ($codering === 'base64' || $codering === 'gzip+base64') {
    $gedecodeerd = base64_decode((string) $inhoud, true);
    if ($gedecodeerd !== false && $codering === 'gzip+base64') {
        $gedecodeerd = function_exists('gzdecode') ? @gzdecode($gedecodeerd) : false;
    }
    if ($gedecodeerd === false) {
        http_response_code(400);
        die('Scanresultaat kon niet worden gedecodeerd (' . $codering . ').');
    }
    $inhoud = $gedecodeerd;
}

$data = json_decode($inhoud, true);

if (!$data || ($data['geheime_code'] ?? '') !== $geheimeCode) {
    http_response_code(403);
    die('Ongeldige of ontbrekende geheime code.');
}

$domein = trim($data['domein'] ?? '');

if ($domein === '') {
    http_response_code(400);
    die('Geen domein meegestuurd.');
}

// Sites worden altijd zonder "www."-voorvoegsel opgeslagen (zie
// site_toevoegen.php), maar $_SERVER['HTTP_HOST'] op de site zelf kan dat
// voorvoegsel wél bevatten - anders wordt de site hier ten onrechte niet
// gevonden en gaat het hele scanresultaat verloren.
$domeinVoorVergelijk = preg_replace('#^www\.#i', '', $domein);

$siteStmt = $pdo->prepare("SELECT id FROM sites WHERE domein = ?");
$siteStmt->execute([$domeinVoorVergelijk]);
$siteId = $siteStmt->fetchColumn();

// --------------------------------------------------------------------
// Vondsten samenstellen, ongeacht welk scanscript-formaat is gebruikt.
// --------------------------------------------------------------------

$vondsten = [];

if (isset($data['vondsten']) && is_array($data['vondsten'])) {
    // Oud formaat (scan_verdacht.php: alleen root + tmp, naam-gebaseerd)
    $vondsten = array_merge($vondsten, $data['vondsten']);
}

if (isset($data['backdoors']) && is_array($data['backdoors'])) {
    // Nieuw formaat: backdoors (inhoud-gebaseerde detectie, v5/v6/v7)
    foreach ($data['backdoors'] as $b) {
        $vondsten[] = [
            'type'      => 'backdoor',
            'naam'      => $b['naam'] ?? '(onbekend)',
            'gewijzigd' => $b['gewijzigd'] ?? '',
            'reden'     => $b['reden'] ?? '',
            'risico'    => $b['risico'] ?? null,
            'inhoud'    => $b['inhoud_hash'] ?? null,
        ];
    }
}

if (isset($data['htaccess_verdacht']) && is_array($data['htaccess_verdacht'])) {
    // Verdachte .htaccess-bestanden - stond hier voorheen niet bij, waardoor
    // deze vondsten (ondanks dat ze wél gescand en verstuurd werden) nooit
    // in het beveiligingsrapport terechtkwamen. Nu wel meegenomen.
    foreach ($data['htaccess_verdacht'] as $h) {
        $vondsten[] = [
            'type'      => 'htaccess',
            'naam'      => $h['naam'] ?? '(onbekend)',
            'gewijzigd' => $h['gewijzigd'] ?? '',
            'reden'     => $h['reden'] ?? '',
            'risico'    => $h['risico'] ?? null,
            'inhoud'    => $h['inhoud_hash'] ?? null,
        ];
    }
}

if (isset($data['root_unknown']) && is_array($data['root_unknown'])) {
    // Nieuw formaat: onbekende root-level bestanden/mappen (v5/v6/v7)
    foreach ($data['root_unknown'] as $r) {
        $vondsten[] = [
            'type'      => $r['type'] ?? 'bestand',
            'naam'      => $r['naam'] ?? '(onbekend)',
            'gewijzigd' => $r['gewijzigd'] ?? '',
            // 'reden_override' wordt meegestuurd voor specifiekere gevallen
            // (bijv. backup-configuratiebestanden) - anders de generieke tekst.
            'reden'     => $r['reden_override'] ?? 'onbekend root-level item',
            'risico'    => $r['risico'] ?? null,
            'inhoud'    => $r['inhoud_hash'] ?? null,
        ];
    }
}

if (isset($data['database_verdacht']) && is_array($data['database_verdacht'])) {
    // Database-gebaseerde vondsten (verdachte Super Users, ontmaskeringsteksten
    // in templatestijlen) - rechtstreeks door het scanscript zelf opgehaald via
    // een eigen, alleen-lezen verbinding met de Joomla-database van de site.
    foreach ($data['database_verdacht'] as $dv) {
        $vondsten[] = [
            'type'      => 'database',
            'naam'      => $dv['naam'] ?? '(onbekend)',
            'gewijzigd' => $dv['gewijzigd'] ?? '',
            'reden'     => $dv['reden'] ?? '',
            'risico'    => $dv['risico'] ?? null,
        ];
    }
}

$aantal = count($vondsten);

// Per vondst één regel (zie maakVondstRegel()/parseVerdachtDetails() in
// verdacht_functies.php). Stuurt het scanscript bij een bestand een
// inhoud-vingerafdruk mee, dan komt die erbij: daarmee herkent de monitor
// het bestand bij een volgende scan aan zijn INHOUD in plaats van aan zijn
// wijzigingsdatum. Een bestand dat steeds opnieuw wordt weggeschreven met
// exact dezelfde inhoud, wordt zo niet telkens opnieuw als "nieuw" gemeld.
$bouwDetails = function (array $vondsten, bool $metInhoud): string {
    $details = '';
    foreach ($vondsten as $vondst) {
        $reden = (string) ($vondst['reden'] ?? '?');
        $details .= maakVondstRegel(
            (string) ($vondst['type'] ?? '?'),
            (string) ($vondst['naam'] ?? '?'),
            (string) ($vondst['gewijzigd'] ?? '?'),
            $reden,
            (int) ($vondst['risico'] ?? bepaalRisico($reden)),
            $metInhoud ? ($vondst['inhoud'] ?? null) : null
        ) . "\n";
    }
    return $details;
};

$details = $bouwDetails($vondsten, true);

// De kolom verdacht_details is een MEDIUMTEXT-kolom (maximaal 16 MB, sinds migratiestap 24; daarvoor TEXT met
// maximaal 65.535 bytes, waardoor een lange lijst stil werd afgekapt). Past het geheel met vingerafdrukken niet,
// dan zonder; past het dan nog steeds niet, dan de lijst inkorten met een duidelijke slotregel, zodat nooit
// ongemerkt vondsten wegvallen.
$maxDetailsBytes = 16000000;
if (strlen($details) > $maxDetailsBytes) {
    $details = $bouwDetails($vondsten, false);
}
if (strlen($details) > $maxDetailsBytes) {
    $details = substr($details, 0, $maxDetailsBytes);
    $details = substr($details, 0, (int) strrpos($details, "\n") + 1);
    $details .= maakVondstRegel('cluster', 'LIJST INGEKORT', '', 'LIJST INGEKORT - te veel vondsten om op te slaan; bekijk de ruwe scanuitvoer voor de volledige lijst', 50, null) . "\n";
}

$stmt = $pdo->prepare("
    UPDATE sites
    SET verdacht_aantal = ?,
        verdacht_details = ?,
        verdacht_laatste_scan = NOW()
    WHERE domein = ?
");
$stmt->execute([
    $aantal,
    $details,
    $domeinVoorVergelijk
]);

if ($stmt->rowCount() === 0) {
    echo "Waarschuwing: geen site gevonden in database met domein '$domeinVoorVergelijk'.";
} else {
    echo "OK: scanresultaat opgeslagen voor $domeinVoorVergelijk ($aantal verdachte item(s)).";

    // Sinds 1.47: het resultaat is aangekomen, dus een eerdere melding "resultaat niet aangekomen" klopt niet meer
    // (zie start_scan.php). Ook als de scan niet via de monitor gestart is, bijv. door het scanscript los te openen.
    // Een eigen try: op een database waarin migratiestap 31 nog niet is uitgevoerd, mag dit het opslaan niet hinderen.
    try {
        $pdo->prepare("UPDATE sites SET scan_aankomst_fout = NULL, scan_aankomst_fout_sinds = NULL WHERE domein = ?")
            ->execute([$domeinVoorVergelijk]);
    } catch (\Throwable $e) {
        // Kolom bestaat nog niet - wordt bij het openen van de indexpagina aangemaakt.
    }
}

// --------------------------------------------------------------------
// Bestaand vertrouwen overzetten van "zelfde wijzigingsdatum" naar "zelfde
// inhoud", voor vondsten waarvan nu een inhoud-vingerafdruk bekend is.
// Voorkomt dat eerder vertrouwde, ongewijzigde bestanden na het bijwerken
// van het scanscript allemaal één keer opnieuw als "nieuw" verschijnen. Zie
// zetVertrouwenOverOpInhoud() voor wanneer dat wel en niet gebeurt.
// --------------------------------------------------------------------
if ($siteId) {
    try {
        $aantalOvergezet = zetVertrouwenOverOpInhoud($pdo, (int) $siteId, parseVerdachtDetails($details));
        if ($aantalOvergezet > 0) {
            echo "\nOK: bij $aantalOvergezet eerder vertrouwd(e) bestand(en) is het vertrouwen nu aan de inhoud gekoppeld in plaats van aan de wijzigingsdatum.";
        }
    } catch (\Throwable $e) {
        // Nooit de verwerking van de scan zelf laten mislukken hierdoor.
        echo "\nWaarschuwing: bestaand vertrouwen kon niet aan de inhoud worden gekoppeld - " . $e->getMessage();
    }
}

// --------------------------------------------------------------------
// Automatisch gedetecteerde extra-scanpad-info opslaan, puur om te tonen
// bij Site-instellingen (het scanscript bepaalt zelf, bij elke scan
// opnieuw, hoe ver het omhoog kan/mag kijken op basis van eigenaarschap -
// hier wordt alleen het resultaat daarvan bewaard voor weergave).
// --------------------------------------------------------------------
if (array_key_exists('extra_scan_pad_info', $data)) {
    $stmt = $pdo->prepare("UPDATE sites SET extra_scan_pad_gedetecteerd = ? WHERE domein = ?");
    $stmt->execute([$data['extra_scan_pad_info'], $domeinVoorVergelijk]);
}

// --------------------------------------------------------------------
// Super Users-overzicht opslaan (compleet overzicht, aanvullend op de
// automatische rogue-super-user-detectie die al in $data['root_unknown']/
// verdacht_details terechtkomt) - puur om te tonen bij beveiliging.php.
// --------------------------------------------------------------------
if (array_key_exists('super_users', $data) || array_key_exists('super_users_fout', $data)) {
    $stmt = $pdo->prepare("UPDATE sites SET super_users_json = ?, super_users_fout = ? WHERE domein = ?");
    $stmt->execute([
        isset($data['super_users']) ? json_encode($data['super_users']) : null,
        $data['super_users_fout'] ?? null,
        $domeinVoorVergelijk,
    ]);
}

// --------------------------------------------------------------------
// PHP-versie waarop de website draait (sinds 1.36), getoond op de
// indexpagina. Alleen opgeslagen als het scanscript hem meestuurt - een
// ouder scanscript laat de laatst bekende waarde dus gewoon staan. Alleen
// het versienummer zelf (bv. "8.3.14"), zonder toevoegingen van de
// hostingpartij of het besturingssysteem.
// --------------------------------------------------------------------
if (isset($data['php_versie']) && is_string($data['php_versie'])
    && preg_match('/^(\d{1,2}\.\d{1,2}(?:\.\d{1,3})?)/', $data['php_versie'], $phpMatch)
) {
    try {
        require_once 'auto_migratie.php';
        zorgVoorPhpVersieKolom($pdo);
        $stmt = $pdo->prepare("UPDATE sites SET php_versie = ? WHERE domein = ?");
        $stmt->execute([$phpMatch[1], $domeinVoorVergelijk]);
    } catch (\Throwable $e) {
        // Nooit de verwerking van de scan zelf laten mislukken hierdoor.
        echo "\nWaarschuwing: PHP-versie kon niet worden opgeslagen - " . $e->getMessage();
    }
}

// --------------------------------------------------------------------
// Centraal opgehaalde update-feeds (sinds 1.29): voor update-feeds die de
// site zelf niet kon of mocht ophalen (bijv. omdat de update-server
// verzoeken van websites blokkeert), vult de monitor de nieuwste versie aan
// uit de feed die één van de sites - of de monitor zelf - eerder ophaalde.
// De feed-URL komt gewoon uit het scanresultaat: niets handmatigs in de
// catalogus nodig. Zie feed_terugval_functies.php.
//
// Bewust HIER, vóór de transactie hieronder: zo wachten er geen
// databasevergrendelingen op een netwerkverzoek, en verwerkt de rest van
// dit script (opslaan, catalogus-opruiming) de aangevulde versies precies
// alsof de site ze zelf had gevonden.
// --------------------------------------------------------------------
if ($siteId && isset($data['geinstalleerde_extensies']) && is_array($data['geinstalleerde_extensies'])) {
    require_once 'feed_terugval_functies.php';
    try {
        // Sinds 1.29: update-servers die deze site blokkeerden (captcha,
        // HTTP 403/429) worden voortaan centraal door de monitor opgehaald -
        // het scanscript slaat ze bij volgende scans over.
        if (!empty($data['feed_geblokkeerde_hosts']) && is_array($data['feed_geblokkeerde_hosts'])) {
            foreach (array_slice($data['feed_geblokkeerde_hosts'], 0, 25) as $geblokkeerdeHost) {
                registreerCentraleFeedHost($pdo, (string) $geblokkeerdeHost, $domeinVoorVergelijk);
            }
            echo "\nOK: update-server(s) die deze site blokkeren, worden voortaan centraal door de monitor opgehaald: " . implode(', ', array_map('strval', $data['feed_geblokkeerde_hosts'])) . '.';
        }

        // Sinds 1.29: was deze site aan de beurt om een centraal
        // opgehaalde feed zelf op te halen (zie bepaalProefFeedsVoorSites()),
        // dan stuurt hij de feed mee. Die geldt vanaf nu voor alle sites.
        if (!empty($data['feed_proef_inhoud']) && is_array($data['feed_proef_inhoud'])) {
            $overgenomenFeeds = verwerkProefFeedInhoud($pdo, $data['feed_proef_inhoud'], $domeinVoorVergelijk, (int) $siteId);
            if (!empty($overgenomenFeeds)) {
                echo "\nOK: " . count($overgenomenFeeds) . " update-feed(s) namens de monitor opgehaald door deze site - geldt nu voor alle sites: " . implode(', ', $overgenomenFeeds) . '.';
            }
        }
        // Proeven van deze site die niets opleverden, als zodanig vastleggen -
        // met het IP-adres waarmee de site zich nu meldt, zodat de volgende
        // poging bij voorkeur via een site op een andere server loopt.
        $siteIp = $_SERVER['REMOTE_ADDR'] ?? null;
        registreerSiteIp($pdo, (int) $siteId, $siteIp);
        registreerMislukteProef($pdo, (int) $siteId, $domeinVoorVergelijk, filter_var((string) $siteIp, FILTER_VALIDATE_IP) ? $siteIp : null);

        $terugvalVerslag = vulNieuwsteVersiesAanViaMonitor($pdo, $data['geinstalleerde_extensies']);

        if (!empty($terugvalVerslag['gelukt'])) {
            $delen = [];
            foreach ($terugvalVerslag['gelukt'] as $item) {
                $toelichting = $item['vers']
                    ? 'zojuist opgehaald'
                    : 'opgehaald op ' . date('d-m-Y H:i', strtotime((string) $item['laatst_gelukt_op']));
                if (!empty($item['handmatig'])) {
                    $toelichting = 'handmatig ingevuld op ' . date('d-m-Y H:i', strtotime((string) $item['laatst_gelukt_op']));
                } elseif ($item['fout'] !== null && !$item['vers']) {
                    $toelichting = 'laatst bekende versie, ' . $toelichting . ' - laatste poging: ' . $item['fout'];
                }
                $delen[] = "{$item['naam']} => {$item['versie']} ({$toelichting})";
            }
            echo "\nOK: " . count($terugvalVerslag['gelukt']) . " nieuwste versie(s) via de monitor bepaald: " . implode(', ', $delen) . '.';
        }
        if (!empty($terugvalVerslag['mislukt'])) {
            $delen = [];
            foreach ($terugvalVerslag['mislukt'] as $item) {
                $delen[] = "{$item['naam']} ({$item['reden']})";
            }
            echo "\nLet op: ook via de monitor (nog) geen nieuwste versie bekend voor: " . implode('; ', $delen) . '.';
        }
    } catch (\Throwable $e) {
        // Nooit de verwerking van de scan zelf laten mislukken door de terugval.
        echo "\nWaarschuwing: terugval via de monitor kon niet worden uitgevoerd - " . $e->getMessage();
    }
}

// --------------------------------------------------------------------
// Geïnstalleerde extensies opslaan (v11: volledige, automatisch
// gedetecteerde lijst rechtstreeks uit de database van de site zelf).
// --------------------------------------------------------------------

if ($siteId) {
    // Alles hieronder (extensies, catalogus, bestand-hashes) in ÉÉN transactie:
    //  - atomair: er ontstaat nooit meer een site met een leeggehaalde extensielijst of half vervangen
    //    hashes doordat de verwerking halverwege stopt - bij een fout wordt alles teruggedraaid en blijft
    //    de vorige, complete stand staan;
    //  - veel sneller: duizenden losse INSERTs met een eigen commit per stuk (elk een schijfschrijfactie)
    //    worden nu in één keer weggeschreven.
    $pdo->beginTransaction();

    $extensieFout = $data['extensies_fout'] ?? null;

    $extensiesUpdateStmt = $pdo->prepare("
        UPDATE sites
        SET extensies_laatste_scan = NOW(),
            extensies_fout = ?
        WHERE id = ?
    ");
    $extensiesUpdateStmt->execute([$extensieFout, $siteId]);

    // Sinds 1.37: het scanscript meldt dat er op deze plek geen Joomla-installatie (meer) staat - geen
    // configuration.php én geen administrator-map, bv. een site die is omgezet naar een statische pagina.
    // Dan de laatst bekende Joomla-gegevens wissen: zonder dit bleven de Joomla-versie en de extensielijst van
    // vóór de omzetting staan (een lege extensielijst wordt hieronder bewust gezien als "kon niet ophalen",
    // niet als "geen extensies", zodat een tijdelijke databasestoring de lijst niet wist). De Joomla-versie
    // wordt door haal_versies_op.php met COALESCE bijgewerkt, dus blijft na het wissen ook leeg zolang het
    // manifest niet te vinden is.
    $geenJoomla = ($data['geen_joomla'] ?? false) === true;
    if ($geenJoomla) {
        $pdo->prepare("DELETE FROM site_alle_extensies WHERE site_id = ?")->execute([$siteId]);
        $pdo->prepare("DELETE FROM site_extensies WHERE site_id = ?")->execute([$siteId]);
        $pdo->prepare("UPDATE sites SET joomla_versie = NULL WHERE id = ?")->execute([$siteId]);
        echo "\nOK: geen Joomla-installatie op deze site - Joomla-versie en extensielijst gewist.";
    }

    // Sinds 1.50: de Joomla-versie ook uit het scanresultaat halen (het "file"-record "joomla" uit #__extensions).
    // haal_versies_op.php leest administrator/manifests/files/joomla.xml via HTTP en houdt bij een mislukte aanvraag
    // de oude waarde vast (COALESCE). Blokkeert een .htaccess (bv. die van Admin Tools) dat bestand, dan bleef de
    // monitor dus voor altijd de versie van vóór de blokkade tonen. Aangetroffen (december 2026): 6.2.0 getoond
    // terwijl de site al op 6.2.2 stond.
    if (!$geenJoomla && isset($data['geinstalleerde_extensies']) && is_array($data['geinstalleerde_extensies'])) {
        foreach ($data['geinstalleerde_extensies'] as $extensie) {
            if (($extensie['type'] ?? '') === 'file' && ($extensie['element'] ?? '') === 'joomla'
                && preg_match('/^\d+\.\d+\.\d+$/', (string) ($extensie['versie'] ?? ''))) {
                $pdo->prepare("UPDATE sites SET joomla_versie = ? WHERE id = ?")->execute([(string) $extensie['versie'], $siteId]);
                break;
            }
        }
    }

    if (isset($data['geinstalleerde_extensies']) && is_array($data['geinstalleerde_extensies'])) {

        // Volledig vervangen: eerst de oude lijst voor deze site weg, dan
        // de nieuwe invoegen. Zo verdwijnen ook extensies die inmiddels
        // verwijderd zijn van de site.
        $verwijderStmt = $pdo->prepare("DELETE FROM site_alle_extensies WHERE site_id = ?");
        $verwijderStmt->execute([$siteId]);

        $invoegStmt = $pdo->prepare("
            INSERT INTO site_alle_extensies
                (site_id, extension_id, naam, type, element, folder, client, enabled, versie, nieuwste_versie, update_feed_url, auteur, package_id, laatst_gezien)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        foreach ($data['geinstalleerde_extensies'] as $extensie) {
            // Bepaalde typen slaan we bewust helemaal niet op (vaste
            // editorplugins, losse "file"-items, onvertaalde PLG_-constantes
            // die bij een groter pakket horen) - die hoeven nooit als losse
            // regel in de extensietabel te verschijnen.
            if (isUitgeslotenVanExtensieoverzicht($extensie)) {
                continue;
            }

            $invoegStmt->execute([
                $siteId,
                $extensie['extension_id'] ?? 0,
                $extensie['naam'] ?? null,
                $extensie['type'] ?? null,
                $extensie['element'] ?? null,
                $extensie['folder'] ?? null,
                $extensie['client'] ?? null,
                isset($extensie['enabled']) ? (int) $extensie['enabled'] : null,
                $extensie['versie'] ?? null,
                $extensie['nieuwste_versie'] ?? null,
                $extensie['update_feed_url'] ?? null,
                $extensie['auteur'] ?? null,
                $extensie['package_id'] ?? 0,
            ]);
        }

        // ------------------------------------------------------------------
        // Automatisch toevoegen aan de handmatige catalogus: NIET per los
        // Joomla-extensieregeltje (dat gaf een enorme, onoverzichtelijke
        // lijst met tientallen losse plugin-onderdelen van dezelfde
        // extensie), maar per GEGROEPEERD PRODUCT - dezelfde groepering
        // (herkomst via map/element, met auteur+versie als vangnet) die ook
        // het extensieoverzicht gebruikt. Zo komt er per daadwerkelijk
        // product hooguit één rij bij, met een sleutel afgeleid van het
        // meest herkenbare onderdeel (bij voorkeur het component).
        // ------------------------------------------------------------------
        $catalogusAutoInsertStmt = $pdo->prepare("
            INSERT IGNORE INTO extensie_catalogus (sleutel, label, manifest_pad, update_feed_url)
            VALUES (?, ?, NULL, ?)
        ");

        // Als de groeperingslogica later verbetert, kan de "representatieve"
        // sleutel van een extensie verschuiven (bijv. van file_baforms naar
        // component_com_baforms). Om te voorkomen dat een eerder handmatig
        // ingevulde update-feed-URL daarmee "verweest" raakt op de oude
        // sleutel, zoeken we bij een NIEUWE sleutel eerst of er al een
        // andere rij met hetzelfde label een feed-URL heeft, en nemen die
        // dan automatisch over.
        //
        // BEWUST beperkt tot component_/package_-sleutels (zie de check
        // vlak vóór het gebruik hieronder): het label komt bij veel
        // producten (via bepaalProductnaamUitNaam()'s "Rol - Productnaam"-
        // patroon) van tíentallen losse, onderling verschillende
        // plugin/file-onderdelen van hetzelfde product - allemaal met
        // hetzelfde gestripte label, maar met compleet eigen identiteit en
        // (vaak ontbrekende) eigen update-feed. Bevestigd misgegaan bij
        // RSForm! Pro: de sleutel "plugin_rsform" (van het losse "Page
        // Cache"-plugintje, altijd "1.0.0", geen eigen feed) kreeg zo de
        // update-feed-URL van het HOOFDCOMPONENT toegewezen, puur omdat
        // een eerdere rij met hetzelfde label "RSForm! Pro" toevallig die
        // URL had - met een structureel verkeerde "verouderd"-melding tot
        // gevolg (1.0.0 vergeleken met de componentversie 3.4.9, in plaats
        // van "Onbekend"). Component/package-sleutels lopen dit risico
        // vrijwel niet: die zijn zelf al de meest betrouwbare, unieke
        // representant van een product (vandaar ook hun voorrang in de
        // representatief_prioriteit-logica elders in dit bestand).
        $zoekFeedOpLabelStmt = $pdo->prepare("
            SELECT update_feed_url FROM extensie_catalogus
            WHERE label = ? AND update_feed_url IS NOT NULL AND update_feed_url != ''
            LIMIT 1
        ");

        $nietKernNietPakket = [];
        foreach ($data['geinstalleerde_extensies'] as $extensie) {
            $rij = [
                'type'    => $extensie['type'] ?? '',
                'element' => $extensie['element'] ?? '',
                'auteur'  => $extensie['auteur'] ?? '',
                'naam'    => $extensie['naam'] ?? '',
                'folder'  => $extensie['folder'] ?? '',
                'versie'  => $extensie['versie'] ?? null,
                'nieuwste_versie' => $extensie['nieuwste_versie'] ?? null,
                'enabled' => $extensie['enabled'] ?? false,
                'package_id' => $extensie['package_id'] ?? 0,
                // Nodig voor isJoomlaKernExtensie(): los verspreide
                // "Joomla! Project"-extensies worden
                // herkend aan hun eigen, niet-joomla.org update-feed.
                'update_feed_url' => $extensie['update_feed_url'] ?? null,
                'status'  => isUpToDate($extensie['versie'] ?? null, $extensie['nieuwste_versie'] ?? null),
            ];

            if (!isJoomlaKernExtensie($rij) && !isOnderdeelVanPakket($rij) && !isUitgeslotenVanExtensieoverzicht($rij)) {
                $nietKernNietPakket[] = $rij;
            }
        }

        $gegroepeerdeProducten = groepeerOpProduct($nietKernNietPakket);

        $nieuwToegevoegdAanCatalogus = 0;
        $feedOvergenomenVanOudeSleutel = 0;

        foreach ($gegroepeerdeProducten as $groep) {
            if (!empty($groep['nieuwste_versie'])) {
                continue; // al een automatische versie bekend, geen catalogus-rij nodig.
            }

            $sleutel = sleutelVoorGegroepeerdProduct($groep);
            if ($sleutel === '') {
                continue;
            }

            $isComponentOfPackageSleutel = strpos($sleutel, 'component_') === 0 || strpos($sleutel, 'package_') === 0;

            $overgenomenFeedUrl = null;
            if ($isComponentOfPackageSleutel) {
                $zoekFeedOpLabelStmt->execute([$groep['naam']]);
                $overgenomenFeedUrl = $zoekFeedOpLabelStmt->fetchColumn();
                $overgenomenFeedUrl = $overgenomenFeedUrl !== false ? $overgenomenFeedUrl : null;
            }

            $catalogusAutoInsertStmt->execute([$sleutel, $groep['naam'], $overgenomenFeedUrl]);
            if ($catalogusAutoInsertStmt->rowCount() > 0) {
                $nieuwToegevoegdAanCatalogus++;
                if ($overgenomenFeedUrl !== null) {
                    $feedOvergenomenVanOudeSleutel++;
                }
            }
        }

        echo "\nOK: " . count($data['geinstalleerde_extensies']) . " extensie(s) opgeslagen voor $domeinVoorVergelijk.";
        if ($feedOvergenomenVanOudeSleutel > 0) {
            echo "\nOK: bij $feedOvergenomenVanOudeSleutel nieuwe sleutel(s) is een bestaande update-feed-URL van een gelijknamige extensie automatisch overgenomen.";
        }
        if ($nieuwToegevoegdAanCatalogus > 0) {
            echo "\nOK: $nieuwToegevoegdAanCatalogus extensie(s) zonder automatische versie toegevoegd aan de catalogus (zie \"Extensietabel beheren\").";
        }

        // ------------------------------------------------------------------
        // Opschonen: catalogus-rijen zonder eigen feed-URL (en nog niet
        // genegeerd) die ooit automatisch zijn aangemaakt omdat een scan op
        // dát moment, op díe ene site, geen automatische nieuwste_versie kon
        // vinden - maar waarvoor inmiddels GEEN ENKELE site meer op de
        // catalogus-rij hoeft te leunen, zijn overbodig geworden.
        //
        // BELANGRIJKE CORRECTIE t.o.v. een eerdere versie van deze opschoning:
        // zo'n rij wordt nu VERWIJDERD, niet meer op genegeerd = 1 gezet.
        // "genegeerd" betekent namelijk niet "deze catalogus-rij is
        // administratief overbodig" - het betekent letterlijk "verberg deze
        // extensie helemaal, overal in de monitor" (zie ook de knop "Negeer
        // alle libraries/taalbestanden", die precies daarvoor bedoeld is).
        // Door genegeerd te gebruiken voor opschoning verdwenen extensies
        // (o.a. RSEvents, iCagenda, Admin Tools, Akeeba, Sourcerer) niet
        // alleen uit het beheer-tabelletje "Extensies zonder update-feed",
        // maar uit het HELE extensieoverzicht - inclusief hun up-to-date-
        // status, die mensen juist wilden blijven zien. Terugzetten via
        // "Niet meer negeren" hielp niet blijvend, want de eerstvolgende
        // scan negeerde dezelfde sleutel gewoon weer.
        //
        // Verwijderen is hier veilig: zo'n rij bevat toch geen eigen data
        // (geen URL, geen manifest_pad) en wordt door de auto-insert-logica
        // hierboven vanzelf opnieuw aangemaakt zodra een site 'm ooit weer
        // nodig heeft (bijv. als een update-site-registratie later alsnog
        // kapotgaat). Rijen die een gebruiker zelf bewust heeft genegeerd
        // (genegeerd = 1) blijven hier volledig buiten schot.
        //
        // "Automatisch bekend op minstens één site" blijft ook nu NIET
        // genoeg reden: verschillende sites kunnen voor dezelfde extensie
        // een compleet andere update-site-registratie hebben. Een sleutel
        // wordt dus alleen opgeruimd als ECHT GEEN ENKELE site 'm nog nodig
        // heeft.
        // ------------------------------------------------------------------
        $alleVersieStatusStmt = $pdo->query("
            SELECT type, element, folder, naam, auteur, package_id, enabled, update_feed_url,
                   (nieuwste_versie IS NOT NULL AND nieuwste_versie != '') AS heeft_versie
            FROM site_alle_extensies
        ");

        $sleutelsMetAutomatischeVersie = [];
        $sleutelsNogNodig             = [];
        // NIEUW: houdt bij of een sleutel op MINSTENS één site ooit als los,
        // zelfstandig product is gezien (dus niet kern/pakketonderdeel/
        // uitgesloten daar). Zonder dit blijft een sleutel die OVERAL
        // onderdeel van een pakket is (bijv. AcyMailing-subplugins die
        // altijd via package_id aan pkg_acymailing hangen) voor altijd in
        // de catalogus staan: zijn ruwe nieuwste_versie-kolom wordt nergens
        // gevuld (dat gebeurt alleen via het package_id-vangnet in-memory
        // bij het tonen van het overzicht, nooit teruggeschreven naar
        // site_alle_extensies), dus hij voldeed nooit aan
        // "heeft_versie" - en werd dus nooit als "overbodig" herkend,
        // ondanks dat hij nergens ooit een eigen feed nodig heeft.
        $sleutelsWelEensLosRelevant = [];
        foreach ($alleVersieStatusStmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
            $sleutel = maakExtensieSleutel($rij['type'] ?? '', $rij['element'] ?? '');
            if ($sleutel === '') {
                continue;
            }

            // Zelfde drie uitsluitingsfuncties als het echte overzicht: als
            // deze rij hier kern, pakketonderdeel, of sowieso uitgesloten
            // is, telt hij niet mee als "op deze site nog een losse
            // catalogus-rij nodig".
            if (isJoomlaKernExtensie($rij) || isOnderdeelVanPakket($rij) || isUitgeslotenVanExtensieoverzicht($rij)) {
                continue;
            }

            $sleutelsWelEensLosRelevant[$sleutel] = true;

            if (!empty($rij['heeft_versie'])) {
                $sleutelsMetAutomatischeVersie[$sleutel] = true;
            } else {
                // Minstens één site heeft deze extensie met een NOG
                // ONBEKENDE versie - die site heeft de catalogus-rij dus
                // nog steeds nodig, ongeacht wat andere sites hebben.
                $sleutelsNogNodig[$sleutel] = true;
            }
        }

        $catalogusZonderFeedStmt = $pdo->query("
            SELECT sleutel
            FROM extensie_catalogus
            WHERE (update_feed_url IS NULL OR update_feed_url = '')
              AND genegeerd = 0
        ");

        $verwijderOverbodigeRijStmt = $pdo->prepare("DELETE FROM extensie_catalogus WHERE sleutel = ? AND genegeerd = 0");
        $aantalOverbodigeRijenVerwijderd = 0;
        foreach ($catalogusZonderFeedStmt->fetchAll(PDO::FETCH_COLUMN) as $sleutel) {
            // Twee onafhankelijke redenen om een sleutel zonder eigen feed
            // op te ruimen:
            //   1. de oorspronkelijke check: overal waar hij automatisch
            //      een versie heeft, en nergens meer als "nog nodig" geldt;
            //   2. NIEUW: hij is nergens (meer) een los, zelfstandig
            //      product - overal kern/pakketonderdeel/uitgesloten, of
            //      helemaal niet meer gedetecteerd. Zo'n sleutel zal nooit
            //      een eigen feed nodig hebben, ongeacht zijn (nooit
            //      gevulde) automatische-versie-status.
            $heeftOveralAutomatischeVersie = isset($sleutelsMetAutomatischeVersie[$sleutel]) && !isset($sleutelsNogNodig[$sleutel]);
            $nergensLosRelevant            = !isset($sleutelsWelEensLosRelevant[$sleutel]);

            if ($heeftOveralAutomatischeVersie || $nergensLosRelevant) {
                $verwijderOverbodigeRijStmt->execute([$sleutel]);
                $aantalOverbodigeRijenVerwijderd += $verwijderOverbodigeRijStmt->rowCount();
            }
        }

        if ($aantalOverbodigeRijenVerwijderd > 0) {
            echo "\nOK: $aantalOverbodigeRijenVerwijderd overbodige lege catalogus-rij(en) opgeruimd (nergens meer een site die de fallback nodig heeft) - blijven vanzelf gewoon zichtbaar in het extensieoverzicht.";
        }
    } elseif ($extensieFout !== null && !$geenJoomla) {
        echo "\nWaarschuwing: extensielijst kon niet worden opgehaald - $extensieFout";
    }

    // ----------------------------------------------------------------
    // Extensiebestand-hashes opslaan (voor de vergelijking tussen sites -
    // zie vergelijk_extensie_bestanden.php). Ook hier: volledig vervangen
    // per site, zodat verwijderde/gewijzigde bestanden niet blijven hangen.
    // ----------------------------------------------------------------
    $verwijderHashesStmt = $pdo->prepare("DELETE FROM extensie_bestand_hashes WHERE site_id = ?");
    $verwijderHashesStmt->execute([$siteId]);

    if (isset($data['extensie_bestand_hashes']) && is_array($data['extensie_bestand_hashes'])) {
        // "ON DUPLICATE KEY UPDATE" i.p.v. een kale INSERT: hetzelfde
        // bestandspad kan in zeldzame gevallen bij twee verschillende,
        // elkaar overlappende extensiegroepen tegelijk horen (bijv. bij
        // pakketten met gedeelde onderliggende bestanden) - de unieke
        // sleutel op (site_id, relatief_pad) staat dan een gewone INSERT
        // niet toe. Bij zo'n dubbel pad wint gewoon de laatst aangeleverde
        // groep/hash, in plaats van dat de hele scanverwerking crasht.
        $invoegHashStmt = $pdo->prepare("
            INSERT INTO extensie_bestand_hashes (site_id, groep_sleutel, relatief_pad, hash, laatst_gezien)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE groep_sleutel = VALUES(groep_sleutel), hash = VALUES(hash), laatst_gezien = NOW()
        ");

        $aantalHashesOpgeslagen = 0;
        foreach ($data['extensie_bestand_hashes'] as $groepSleutel => $bestanden) {
            if (!is_array($bestanden)) {
                continue;
            }
            foreach ($bestanden as $relatiefPad => $hash) {
                if (!is_string($hash) || strlen($hash) !== 64) {
                    continue; // geen geldige sha256-hex-hash, overslaan
                }
                $invoegHashStmt->execute([$siteId, (string) $groepSleutel, (string) $relatiefPad, $hash]);
                $aantalHashesOpgeslagen++;
            }
        }

        if ($aantalHashesOpgeslagen > 0) {
            echo "\nOK: $aantalHashesOpgeslagen extensiebestand-hash(es) opgeslagen voor $domeinVoorVergelijk.";
        }
    }

    $pdo->commit();
}
