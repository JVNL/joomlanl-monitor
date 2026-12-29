<?php
// VINGERAFDRUK - JOOMLANL_MONITOR_SCANSCRIPT_9f3c7a1e2b4d - zie isEigenScanScriptInhoud()
// OUDE VINGERAFDRUK (overgang, mag weg vanaf 1.39) - COMPACTWEB_MONITOR_SCANSCRIPT_9f3c7a1e2b4d
// scan-en-check-website.php (voorheen scan_verdacht_v11.php)
// Focus: Backdoors + root-level onbekende mappen + volledige extensielijst
// Uitbreiding t.o.v. v4: dynamische functie-aanroepen, upload-backdoors,
// variabele functies, create_function()
// Uitbreiding t.o.v. v7: verdubbelde mapnamen (models/models, views/views)
// en verdachte .htaccess-bestanden (buiten root, of met zelfbeschermende
// FilesMatch/Require all denied-payload)
// Uitbreiding t.o.v. v10: leest ook de volledige, actuele extensielijst
// (naam/type/versie) rechtstreeks uit de eigen Joomla-database van de site
// (via configuration.php), zodat de monitor niet meer afhankelijk is van
// een handmatig bijgehouden lijst met "bekende" extensies.
// Uitbreiding t.o.v. v11: leest ook Joomla's eigen geregistreerde
// update-locaties (#__update_sites) uit, en haalt daarmee voor elke
// extensie van derden direct zelf de nieuwste beschikbare versie op -
// dus automatische update-controle voor de VOLLEDIGE extensielijst,
// niet alleen voor de handmatige catalogus.
// Alles wat dieper in de structuur zit = niet relevant

error_reporting(E_ALL);
ini_set('display_errors', 1);

// Sommige (vooral goedkopere) hostingpakketten hanteren een vrij krappe
// standaard geheugen- en tijdslimiet (bijv. 128M / 30s) - bij een site met
// veel bestanden/extensies kan de volledige scan (alle bestanden
// doorzoeken + extensiebestanden hashen + resultaat versturen) daar net
// overheen gaan, met een kale HTTP 500 tot gevolg. We proberen dit hier
// zelf te verruimen; lukt dat niet (sommige hostingpartijen blokkeren dit
// bewust), dan wordt dat stilletjes genegeerd met @ - de scan draait dan
// gewoon door binnen de bestaande limiet, zoals voorheen.
@ini_set('memory_limit', '256M');
@set_time_limit(120);

// KRITIEK: expliciet platte tekst, geen HTML. Zonder dit interpreteert de
// browser deze pagina standaard als HTML - en als de ruwe inhoud van een
// opgehaalde update-feed toevallig een <meta http-equiv="refresh">-tag
// bevat (bijv. Balbooa's SiteGround-captchapagina), voert de browser die
// zomaar uit en springt de pagina zelf onmiddellijk weg. Met een expliciete
// text/plain-header wordt zulke ingesloten HTML altijd als kale tekst
// getoond, nooit uitgevoerd.
header('Content-Type: text/plain; charset=utf-8');

// Dit script moet bij ÉLK verzoek echt draaien: het antwoord is per definitie een momentopname (de actuele
// scan, of het resultaat van een beheeractie). Cache-lagen tussen de monitor en dit bestand - de browser,
// een CDN als Cloudflare, of de paginacache van de hostingpartij (LiteSpeed, Varnish, nginx) - mogen dat
// antwoord dus nooit bewaren en opnieuw uitleveren: dan draait er niets, toont de scanuitvoer steeds een
// oud moment en komt er geen nieuw resultaat bij de monitor aan. (Ontdekt bij metius.nl: na meerdere
// herscans toonde het 📋-icoontje steeds de uitvoer van 17:00.) De laatste twee headers zijn specifiek voor
// LiteSpeed en nginx en doen verder niets op andere servers.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-LiteSpeed-Cache-Control: no-cache');
header('X-Accel-Expires: 0');

$geheimeCode = '__GEHEIME_CODE__';
// realpath() erbij: __DIR__ alleen volstaat niet als er ergens in het pad
// (bijv. /home/gebruikersnaam zelf) een symlink zit - dan zou __DIR__ een
// andere, niet-kanonieke tekstvorm geven dan de kanonieke vorm die
// realpath() verderop consequent gebruikt (o.a. bij de automatische
// detectie van het extra scanpad), met als gevolg dat een simpele
// tekstvergelijking tussen de twee (bijv. "is dit pad een submap van dat
// pad") ten onrechte niet zou matchen ondanks dat het feitelijk dezelfde
// map is.
$startMap = realpath(__DIR__) ?: __DIR__;

// VINGERAFDRUK (zie de tweede regel van dit bestand) - deze exacte
// regel staat, ongewijzigd, in ELK scanscript dat ooit uit dit sjabloon is
// gegenereerd (ongeacht bestandsnaam, monitor-installatie of geheime code).
// Wordt gebruikt om zulke scanscripts betrouwbaar als "eigen/vertrouwd" te
// herkennen op basis van INHOUD in plaats van bestandsnaam - nodig zodra
// dezelfde site door meerdere monitor-installaties wordt beheerd (elk met
// een eigen, willekeurig gegenereerde bestandsnaam), of na een handmatige
// FTP-herupload met een nieuw volgnummer. Zie isEigenScanScriptInhoud().
//
// De vingerafdruk staat bewust helemaal bovenaan: bij de root-level-controle
// wordt alleen het begin van een bestand (4096 bytes) gelezen.
//
// Overgang (1.38): de vingerafdruk heette eerder COMPACTWEB_MONITOR_SCANSCRIPT_.
// Beide worden herkend, en de oude staat als tweede regel ook nog in dit
// bestand, zodat oude en nieuwe scanscripts elkaar wederzijds herkennen
// zolang nog niet elke site is bijgewerkt. De oude regel en de oude naam
// hieronder mogen weg zodra alle scanscripts zichzelf hebben bijgewerkt.
function isEigenScanScriptInhoud($inhoud)
{
    $inhoud = (string) $inhoud;
    return strpos($inhoud, 'JOOMLANL_MONITOR_SCANSCRIPT_9f3c7a1e2b4d') !== false
        || strpos($inhoud, 'COMPACTWEB_MONITOR_SCANSCRIPT_9f3c7a1e2b4d') !== false;
}

/**
 * Wijst de bestandsnaam op een bestand met inloggegevens? De naam wordt
 * (zonder extensie) in woorden gesplitst op alles wat geen letter of cijfer
 * is. Korte afkortingen ("ww", "pw", "ftp") tellen alleen als los woord,
 * zodat bijv. "www" of "software" niet aanslaat; langere woorden
 * ("wachtwoord", "password") ook als deel van een woord
 * ("ftpwachtwoorden", "mypasswords").
 */
function isMogelijkInloggegevensBestand($bestandsnaam)
{
    $naam = strtolower((string) $bestandsnaam);

    // Alleen bestandstypen waar gegevens in staan (tekst, documenten,
    // spreadsheets, archieven, wachtwoordkluizen) of zonder extensie - een
    // webpagina als "inloggen.html" bevat geen inloggegevens.
    if (preg_match('/\.([a-z0-9]{1,5})$/', $naam, $ext)
        && !in_array($ext[1], ['txt', 'text', 'md', 'csv', 'tsv', 'log', 'doc', 'docx', 'odt', 'rtf', 'pdf',
            'xls', 'xlsx', 'ods', 'json', 'ini', 'conf', 'cfg', 'bak', 'old', 'zip', 'rar', '7z', 'kdbx'], true)) {
        return false;
    }
    $naam = preg_replace('/\.[a-z0-9]{1,5}$/', '', $naam);

    if (preg_match('/wachtwoord|password|passwort|passwd|credential|inlog|login/', $naam)) {
        return true;
    }

    $losseWoorden = ['ww', 'pw', 'pwd', 'pass', 'ftp', 'sftp', 'ssh', 'logins', 'accounts', 'secret', 'secrets', 'wachtw'];
    $woorden = preg_split('/[^a-z0-9]+/', $naam, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($woorden as $woord) {
        if (in_array($woord, $losseWoorden, true)) {
            return true;
        }
        // "ftp" aan het begin of eind van een woord ("ftpdingen",
        // "ftpgegevens", "mijnftp"), niet ergens middenin ("giftpakket").
        if (preg_match('/^s?ftp|ftp$/', $woord)) {
            return true;
        }
    }

    return false;
}

/**
 * Kopie van een .htaccess onder een andere naam (".htaccess.bak", ".htaccess.old", "htaccess_oud")?
 */
function isHtaccessKopie($bestandsnaam)
{
    return (bool) preg_match('/^\.?htaccess[._~-].*$/i', (string) $bestandsnaam)
        && !in_array(strtolower((string) $bestandsnaam), ['htaccess.txt', '.htaccess.admintools'], true);
}

/**
 * Lijkt de INHOUD van een klein tekstbestand op een lijst met
 * inloggegevens? Los van de bestandsnaam, want die kan van alles zijn
 * ("ftpdingen.txt", "notities.txt", "bianca.txt"). Twee signalen:
 *
 * 1. Een label met een dubbele punt of isgelijkteken ervoor, zoals
 *    "wachtwoord:", "ww =", "password:", "gebruikersnaam:", "ftp:".
 * 2. Een gebruikersnaam of e-mailadres op een regel, direct gevolgd door
 *    een regel met alleen een wachtwoordachtige reeks (geen spaties, 8+
 *    tekens, minstens drie van: kleine letters, hoofdletters, cijfers,
 *    leestekens). Ook op één regel gescheiden door spatie, tab, ; of |.
 *
 * Alleen tekstachtige bestanden tot 256 KB; er worden maximaal 64 KB
 * gelezen. De gevonden gegevens zelf worden nergens meegestuurd.
 */
function lijktOpInloggegevensInhoud($volledigPad, $bestandsnaam)
{
    $naam = strtolower((string) $bestandsnaam);
    if (preg_match('/\.([a-z0-9]{1,5})$/', $naam, $ext)
        && !in_array($ext[1], ['txt', 'text', 'md', 'csv', 'tsv', 'log', 'ini', 'conf', 'cfg', 'json', 'bak', 'old'], true)) {
        return false;
    }

    $grootte = @filesize($volledigPad);
    if ($grootte === false || $grootte === 0 || $grootte > 262144) {
        return false;
    }

    $inhoud = @file_get_contents($volledigPad, false, null, 0, 65536);
    if ($inhoud === false || $inhoud === '' || strpos($inhoud, "\0") !== false) {
        return false;
    }

    // Signaal 1: gelabelde inloggegevens.
    if (preg_match('/(^|[\s,;|])(wachtwoord|password|passwd|passwort|pwd|pw|ww|pass|gebruikersnaam|gebruiker|username|user|login|inlog|ftp|sftp|ssh)\s*[:=]\s*\S/im', $inhoud)) {
        return true;
    }

    // Een kopie van een .htaccess: signaal 2 slaat aan op gewone regels als "Options +FollowSymlinks" en "Options -Indexes".
    if (isHtaccessKopie($bestandsnaam)) {
        return false;
    }

    // Signaal 2: gebruiker/e-mail + wachtwoordachtige reeks.
    $isWachtwoordachtig = function ($tekst) {
        $tekst = trim($tekst);
        if ($tekst === '' || strlen($tekst) < 8 || strlen($tekst) > 128 || preg_match('/\s/', $tekst)) {
            return false;
        }
        if (preg_match('#^(https?://|www\.)#i', $tekst) || strpos($tekst, '@') !== false) {
            return false;
        }
        $klassen = (int) preg_match('/[a-z]/', $tekst) + (int) preg_match('/[A-Z]/', $tekst)
            + (int) preg_match('/[0-9]/', $tekst) + (int) preg_match('/[^A-Za-z0-9]/', $tekst);
        return $klassen >= 3;
    };
    $isGebruikerachtig = function ($tekst) {
        $tekst = trim($tekst);
        return (bool) preg_match('/^[^\s@]+@[^\s@]+\.[a-z]{2,}$/i', $tekst)
            || (bool) preg_match('/^[a-z][a-z0-9._-]{2,40}$/i', $tekst);
    };

    // Een paar met een e-mailadres telt meteen; met een gewone naam pas
    // vanaf twee paren (anders slaat een boodschappenlijstje met
    // "melk" gevolgd door "Kaas2024Plakjes" al aan).
    $isEmail = function ($tekst) {
        return (bool) preg_match('/@/', $tekst);
    };
    $paren = 0;
    $regels = preg_split('/\r\n|\r|\n/', $inhoud);
    $aantalRegels = count($regels);
    for ($i = 0; $i < $aantalRegels; $i++) {
        $regel = trim($regels[$i]);
        if ($regel === '') {
            continue;
        }
        $gebruiker = null;
        // Op één regel: gebruiker + scheidingsteken + wachtwoord.
        $delen = preg_split('/\s*[\t;|]\s*|\s+/', $regel, -1, PREG_SPLIT_NO_EMPTY);
        if (count($delen) === 2 && $isGebruikerachtig($delen[0]) && $isWachtwoordachtig($delen[1])) {
            $gebruiker = $delen[0];
        } elseif ($isGebruikerachtig($regel) && isset($regels[$i + 1]) && $isWachtwoordachtig($regels[$i + 1])) {
            // Op twee opeenvolgende regels.
            $gebruiker = $regel;
            $i++;
        }
        if ($gebruiker !== null) {
            if ($isEmail($gebruiker) || ++$paren >= 2) {
                return true;
            }
        }
    }

    return false;
}

// ----------------------------------------------------------------------
// Onzichtbare/verhullende Unicode-tekens - gebruikt om een kwaadaardige
// bestandsnaam te verhullen (bijv. lijkt in een bestandsmanager op
// "foto.jpg", bevat in werkelijkheid een onzichtbaar teken vóór ".php").
// Zero-width space/non-joiner/joiner, BOM, en de RTL-override (kan de
// LEESVOLGORDE van een naam omdraaien, bijv. "gnp.exe" tonen terwijl het
// bestand echt "exe.png" heet) zijn de meest gebruikte varianten.
// ----------------------------------------------------------------------
function bevatOnzichtbareUnicodeTekens($tekst)
{
    return (bool) preg_match('/[\x{200B}\x{200C}\x{200D}\x{FEFF}\x{202E}\x{2060}]/u', (string) $tekst);
}

// ----------------------------------------------------------------------
// 0-byte bestand met een SHA-1-hash-achtige naam (evt. met een korte
// willekeurige toevoeging erachter, bijv. "da39a3ee5e6b4b0d3255bfef95601
// 890afd80709BGDtRy") - een bekend restant van geautomatiseerde exploit-
// scanner-/probe-tools. Zulke tools testen op grote schaal of een map
// schrijfbaar is door er een leeg testbestand met een pseudo-willekeurige
// naam neer te zetten en te checken of het via HTTP zichtbaar wordt,
// vaak met "da39a3ee5e6b4b0d3255bfef95601890afd80709" zelf (de bekende
// SHA-1-hash van een lege string) als vaste basis. Het bestand is op
// zichzelf onschuldig (0 bytes, kan geen code bevatten), maar het is wel
// bewijs dat een geautomatiseerde tool ooit schrijftoegang tot die map
// heeft gehad - de moeite van het weten waard, vandaar een lage,
// informatieve melding in plaats van stilzwijgend negeren.
// ----------------------------------------------------------------------
function isVermoedelijkExploitScannerRestant($bestandsnaam, $bestandsgrootte)
{
    if ($bestandsgrootte !== 0) {
        return false;
    }
    return (bool) preg_match('/^[0-9a-f]{40}[a-zA-Z0-9]{0,12}$/', $bestandsnaam);
}

// ============================================================================
// GSOCKET / UITVOERBARE BESTANDEN BUITEN DE WEBSITE / PERSISTENTIE IN HET ACCOUNT
// ============================================================================
//
// Aanleiding (oktober 2026): op een gehackte site stond in de accountroot ~/.config/htop/defunct, een gsocket-
// backdoor (een omgekeerde shell via het relaynetwerk van gsocket) met een vervalste datum uit 2019.
// Het extra scanpad zag het bestand wel, maar meldde het alleen als "afwijkende rechten: 755" (LAAG · 25): het is geen
// PHP, dus geen enkele inhoudscontrole keek ernaar. Zo'n backdoor draait als proces van het account en wordt via cron
// of een opstartbestand van de shell (.bashrc/.profile) steeds opnieuw gestart - het blokkeren van PHP-uitvoering via
// .htaccess helpt daar niet tegen.

/**
 * Tekstsignaturen van gsocket. Opgebouwd uit losse delen, zodat het scanscript zelf de letterlijke tekst niet bevat
 * (anders meldt een tweede scanscript dat buiten de website staat, of een kopie ervan, zichzelf).
 *
 * @return string[]
 */
function gsocketSignaturen(): array
{
    return [
        'GS' . '_ARGS',
        'GSOCKET' . '_ARGS',
        'gs-' . 'netcat',
        'gs.' . 'thc.org',
    ];
}

/**
 * Zoekt de gsocket-signaturen in een bestand, ook in binaire bestanden. Leest in blokken van 1 MB (met overlap, zodat
 * een signatuur op een bloksgrens niet wordt gemist), tot $maxBytes. Geeft de gevonden signatuur terug, of null.
 */
function vindGsocketSignatuur(string $pad, int $maxBytes = 16777216): ?string
{
    if (!@is_file($pad) || !@is_readable($pad)) {
        return null;
    }
    $grootte = @filesize($pad);
    if ($grootte === false || $grootte === 0 || $grootte > $maxBytes) {
        return null;
    }
    $fh = @fopen($pad, 'rb');
    if ($fh === false) {
        return null;
    }
    $signaturen = gsocketSignaturen();
    $overlap = 32;
    $vorige = '';
    $gevonden = null;
    while (!feof($fh)) {
        $blok = fread($fh, 1048576);
        if ($blok === false || $blok === '') {
            break;
        }
        $venster = $vorige . $blok;
        foreach ($signaturen as $signatuur) {
            if (stripos($venster, $signatuur) !== false) {
                $gevonden = $signatuur;
                break 2;
            }
        }
        $vorige = substr($venster, -$overlap);
    }
    fclose($fh);
    return $gevonden;
}

/**
 * True als het bestand met de ELF-kop begint (Linux-programma of gedeelde bibliotheek).
 */
function isElfBestand(string $pad): bool
{
    $kop = @file_get_contents($pad, false, null, 0, 4);
    return $kop === "\x7fELF";
}

/**
 * Het statistiekenscript van DirectAdmin: domains/<domein>/awstats/awstats.pl, door de hostingpartij met rechten 755
 * in het account gezet. Herkend als het precies op die plek staat en zo heet, én:
 *  - byte voor byte gelijk is aan het origineel van de server (/usr/local/awstats/cgi-bin/awstats.pl), of
 *  - een Perl-script is (eerste regel #!...perl, of #!/usr/bin/awstats zoals bij een DirectAdmin-server met AWStats 7.6
 *    aangetroffen) met de kop van AWStats in de eerste 8 KB, en geen ELF-programma.
 * Het tweede geldt ook als het origineel wél leesbaar is maar afwijkt: DirectAdmin zet de kopie neer bij het aanzetten
 * van de statistieken en werkt hem daarna niet bij, dus na een update van AWStats op de server is de kopie gewoon een
 * oudere versie. In de ruwe scanuitvoer staat per script hoe het is herkend (of waarom niet), met de versie uit het
 * script zelf, zodat dat na te gaan is. Een ander bestand in die map valt er niet onder. De controle op gsocket-
 * signaturen blijft voor dit bestand gewoon gelden (zie scanRecursief()).
 */
function isAwstatsScriptVanHost(string $pad): bool
{
    if (!preg_match('#/domains/[^/]+/awstats/awstats\.pl$#', str_replace('\\', '/', $pad)) || !@is_readable($pad)) {
        return false;
    }
    static $uitkomst = [];
    if (isset($uitkomst[$pad])) {
        return $uitkomst[$pad];
    }

    $kop = (string) @file_get_contents($pad, false, null, 0, 65536);
    $versie = preg_match('/\$VERSION\s*=\s*["\']([^"\']{1,60})["\']/', $kop, $m) ? $m[1] : 'onbekend';
    if (preg_match('/\$REVISION\s*=\s*["\']([^"\']{1,20})["\']/', $kop, $m)) {
        $versie = str_replace('$REVISION', $m[1], $versie);
    }
    $perlKop = strpos($kop, "\x7fELF") !== 0 && (bool) preg_match('#^\#![^\n]*(?:perl|awstats)#', $kop)
        && stripos(substr($kop, 0, 8192), 'AWStats') !== false;

    $origineel = '/usr/local/awstats/cgi-bin/awstats.pl';
    $origineelLeesbaar = @is_file($origineel) && @is_readable($origineel);
    $gelijk = false;
    if ($origineelLeesbaar) {
        $eigen = @hash_file('sha256', $pad);
        $gelijk = is_string($eigen) && hash_equals((string) @hash_file('sha256', $origineel), $eigen);
    }

    if ($gelijk) {
        $hoe = 'gelijk aan het origineel van de server';
    } elseif ($perlKop) {
        $hoe = 'Perl-script met AWStats-kop, versie ' . $versie . ($origineelLeesbaar ? ' (wijkt af van het origineel van de server: andere versie?)' : ' (origineel van de server niet leesbaar)');
    } else {
        $hoe = null;
        $GLOBALS['nietHerkendeAwstatsScripts'][$pad] = (strpos($kop, "\x7fELF") === 0 ? 'ELF-programma onder de naam awstats.pl' : 'geen Perl-script met AWStats-kop (eerste regel: '
            . preg_replace('/[^\x20-\x7e]/', '?', substr((string) strtok($kop, "\n"), 0, 60)) . ')') . ($origineelLeesbaar ? ' en niet gelijk aan het origineel van de server' : '');
    }
    if ($hoe !== null) {
        $GLOBALS['herkendeAwstatsScripts'][$pad] = $hoe;
    }
    return $uitkomst[$pad] = ($hoe !== null);
}

/**
 * Is dit een uitvoerbaar bestand (x-bit of ELF) BUITEN de website dat door het account zelf kan zijn neergezet? Dan
 * hoort het als KRITIEK gemeld te worden. Niet: mappen, bestanden binnen de website, en bestanden van een andere
 * eigenaar (bv. root) waarin het account niet kan schrijven - zoals de symlinks van CloudLinux in .cl.selector naar de
 * PHP-programma's van de server. Een aanvaller die als dit account draait, kan zo'n bestand niet neerzetten.
 * Herkend aan eigenaar + schrijfbaarheid, niet aan naam (zelfde regel als isNietDoorAccountBeschrijfbareMap()).
 *
 * @return string|null Omschrijving ("ELF-programma" / "uitvoerbaar (rechten 755)"), of null als het niet geldt.
 */
function uitvoerbaarBuitenWebsite(string $pad, string $startMap): ?string
{
    if (strpos($pad, rtrim($startMap, '/') . '/') === 0 || !@is_file($pad)) {
        return null;
    }
    static $accountUid = null;
    if ($accountUid === null) {
        $accountUid = @fileowner($startMap);
    }
    $eigenaar = @fileowner($pad);
    if ($accountUid !== false && $eigenaar !== false && $eigenaar !== $accountUid && !@is_writable($pad)) {
        return null;
    }
    if (isAwstatsScriptVanHost($pad)) {
        return null;
    }
    $rechten = @fileperms($pad);
    $elf = @is_readable($pad) && isElfBestand($pad);
    $xBit = $rechten !== false && ($rechten & 0111) !== 0;
    if (!$elf && !$xBit) {
        return null;
    }
    $rechtenTekst = $rechten !== false ? substr(sprintf('%o', $rechten), -3) : '?';
    return $elf ? 'ELF-programma (Linux-binary, rechten ' . $rechtenTekst . ')' : 'uitvoerbaar bestand (rechten ' . $rechtenTekst . ')';
}

/**
 * Meldt een uitvoerbaar bestand buiten de website als KRITIEK (zie uitvoerbaarBuitenWebsite()). Een gsocket-signatuur
 * in hetzelfde bestand komt in dezelfde melding. Geeft true terug als er gemeld is, zodat de aanroeper geen tweede
 * melding "afwijkende rechten" voor hetzelfde bestand maakt.
 */
function meldUitvoerbaarBuitenWebsite(string $pad, string $startMap, array &$backdoorVondsten): bool
{
    $soort = uitvoerbaarBuitenWebsite($pad, $startMap);
    if ($soort === null) {
        return false;
    }
    $signatuur = vindGsocketSignatuur($pad);
    $reden = 'KRITIEK - ' . $soort . ' buiten de website, in het hostingaccount. Joomla en de hostingpartij zetten daar geen '
        . 'programma\'s van het account neer; een backdoor in deze vorm (bv. gsocket, vaak in ~/.config/ met een '
        . 'onschuldige naam en een vervalste datum) draait als proces van het account en wordt via cron of .bashrc/.profile '
        . 'steeds opnieuw gestart. Controleer crontab en de opstartbestanden van de shell, laat de hostingpartij het proces '
        . 'stoppen en verwijder het bestand';
    if ($signatuur !== null) {
        $reden .= ' || gsocket-signatuur "' . $signatuur . '" in het bestand - ZEKER BACKDOOR';
    }
    $backdoorVondsten[] = [
        'naam' => $pad,
        'reden' => $reden,
        'risico' => $signatuur !== null ? 100 : 95,
        'bestandspad' => $pad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'grootte' => (int) @filesize($pad),
    ];
    return true;
}

/**
 * Sinds 1.43: heeft dit bestand of deze map de naam van een Linux-kernelproces? Malware (bots, miners, backdoors) geeft
 * zichzelf zo'n naam, zodat het proces in ps/top tussen de echte kernelprocessen niet opvalt - bij voorkeur tussen
 * haakjes, zoals de kernel zijn eigen processen toont. Aanleiding (november 2026): /home/<account>/[rcu_bh], 2,7 MB,
 * rechten 000 en immutable, in de homemap van een account bij een gedeelde hostingpartij. Herkend:
 *  - elke naam die helemaal tussen vierkante haken staat ("[rcu_bh]", "[kworker0:1]", "[kthreadd]");
 *  - de namen van bekende kernelprocessen zonder haken ("kworker", "kthreadd", "ksoftirqd0", "rcu_sched" ...).
 * Alleen buiten de website gemeld: daar zet niemand bestanden met zo'n naam neer.
 */
function isKernelprocesNaam(string $naam): bool
{
    if (preg_match('/^\[[A-Za-z0-9_:.\-]{2,40}\]$/', $naam)) {
        return true;
    }
    return (bool) preg_match('/^(kworker|kthreadd|ksoftirqd|kswapd|kdevtmpfs|khugepaged|kintegrityd|kblockd|kauditd|ksmd|'
        . 'rcu_(sched|bh|preempt|gp|par_gp)|watchdogd|migration)[0-9_:.\-]*$/i', $naam);
}

/**
 * Sinds 1.43: meldt een bestand of map buiten de website met de naam van een kernelproces (zie isKernelprocesNaam()) als
 * KRITIEK, ongeacht rechten of inhoud - het aangetroffen exemplaar had rechten 000 en was niet leesbaar. Geeft true terug
 * als er gemeld is, zodat de aanroeper geen tweede melding "afwijkende rechten" maakt.
 */
function meldKernelprocesNaamBuitenWebsite(string $pad, string $startMap, array &$backdoorVondsten): bool
{
    if (strpos($pad, rtrim($startMap, '/') . '/') === 0 || !isKernelprocesNaam(basename($pad))) {
        return false;
    }
    $isMap = @is_dir($pad);
    $rechten = @fileperms($pad);
    $details = [];
    if ($rechten !== false) {
        $details[] = 'rechten ' . substr(sprintf('%o', $rechten), -3);
    }
    if (!$isMap) {
        $details[] = (int) @filesize($pad) . ' bytes';
        if (!@is_readable($pad)) {
            $details[] = 'niet leesbaar';
        } elseif (isElfBestand($pad)) {
            $details[] = 'ELF-programma';
        }
    }
    $backdoorVondsten[] = [
        'naam' => $pad,
        'reden' => 'KRITIEK - ' . ($isMap ? 'map' : 'bestand') . ' met de naam van een Linux-kernelproces ("' . basename($pad) . '"'
            . (empty($details) ? '' : ', ' . implode(', ', $details)) . ') buiten de website. Malware geeft zichzelf zo\'n naam '
            . 'om in de proceslijst niet op te vallen; de hostingpartij en Joomla zetten zoiets nooit in een account. Kan het '
            . 'bestand niet gewijzigd of verwijderd worden (immutable), dan kan alleen de hostingpartij dat. Controleer crontab '
            . 'en .bashrc/.bash_profile/.profile, en laat de hostingpartij nagaan of er een proces met deze naam draait',
        'risico' => 95,
        'bestandspad' => $pad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'grootte' => $isMap ? 0 : (int) @filesize($pad),
    ];
    return true;
}

/**
 * Sinds 1.43: wat er in .cagefs/tmp (de tijdelijke map van PHP onder CloudLinux, buiten de website) niet hoort. PHP zet
 * daar sessiebestanden (sess_...) en tijdelijke uploads (php...) neer, dus losse bestanden zonder extensie, en geen
 * PHP-bestanden of mappen. Aanleiding (november 2026, op aanwijzing van de hostingpartij): in .cagefs/tmp stonden een
 * PHP-bestand met een nepnaam (wp-compat-<hex>.php, op een Joomla-site), een verborgen map .silent_<hex> en de map
 * alfacgiapi. Die laatste naam hoort bij de ALFA-webshell (ALFA TEaM), die daarin zijn CGI-hulpscripts (Perl/Python)
 * neerzet; daarnaast gebruikt die webshell ook ALFA_DATA en alfasymlink. Melding:
 *  - een map met een naam van de ALFA-webshell (overal buiten de website): KRITIEK;
 *  - een PHP-uitvoerbaar bestand in .cagefs/tmp: VERDACHT, ongeacht inhoud (de inhoudscontrole draait er los van);
 *  - een map in .cagefs/tmp: VERDACHT. Het eigen account-scanslot (jvnl-monitor-scanslot-<uid>.lock) is een bestand.
 * Geeft true terug als er gemeld is.
 */
function meldVerdachtInCageFsTmp(string $pad, string $startMap, array &$backdoorVondsten): bool
{
    if (strpos($pad, rtrim($startMap, '/') . '/') === 0) {
        return false;
    }
    $naam = basename($pad);
    $isMap = @is_dir($pad);
    $inTmp = (bool) preg_match('#[/\\\\]\.cagefs[/\\\\]tmp[/\\\\]#i', $pad);

    if ($isMap && preg_match('/^(alfacgiapi|alfa_data|alfasymlink)$/i', $naam)) {
        $reden = 'KRITIEK - map "' . $naam . '": deze naam hoort bij de ALFA-webshell, die daarin zijn eigen CGI-hulpscripts '
            . '(Perl/Python/shell) neerzet om opdrachten op de server uit te voeren. Zoek de webshell zelf (vaak een PHP-bestand '
            . 'met een onschuldige naam), verwijder beide en controleer crontab';
        $risico = 95;
    } elseif ($inTmp && !$isMap && isPhpUitvoerbareExtensie($naam)) {
        $reden = 'PHP-bestand in .cagefs/tmp (de tijdelijke map van PHP, buiten de website) - PHP zet daar alleen sessie- en '
            . 'uploadbestanden neer, geen .php; een PHP-bestand hier is vrijwel altijd door een aanvaller neergezet, VERDACHT';
        $risico = 80;
    } elseif ($inTmp && !$isMap && $naam[0] === '.' && @is_file($pad) && (int) @filesize($pad) > 64) {
        // Sinds 1.44.3 pas boven 64 bytes: kleiner kan geen payload zijn (een lader schrijft ruim meer), en de host zet zelf
        // kleine verborgen lock-bestanden in de tmp van elk account (bv. .crontab.lock, leeg of met een proces-id).
        // Alleen een gewoon bestand: CageFS zet de socket van de PostgreSQL-server als ".s.PGSQL.5432" in de tmp van elk
        // account (sinds 1.44.1 niet meer gemeld) - een socket is geen bestand en kan geen payload bevatten.
        // Sinds 1.44: verborgen bestand. PHP noemt sessiebestanden "sess_..." (zonder punt); de lader hierboven bewaarde
        // zijn payload als ".sess-<hash>.dat" - op het eerste gezicht een sessiebestand.
        $reden = 'verborgen bestand in .cagefs/tmp (de tijdelijke map van PHP, buiten de website) - PHP zet daar geen bestanden '
            . 'met een punt voorop neer (sessies heten sess_...); kan de opgehaalde payload van een lader zijn, VERDACHT';
        $risico = 75;
    } elseif ($inTmp && $isMap) {
        $reden = 'map in .cagefs/tmp (de tijdelijke map van PHP, buiten de website)' . ($naam[0] === '.' ? ', verborgen' : '')
            . ' - PHP zet daar alleen losse sessie- en uploadbestanden neer, geen mappen; kijk wat erin staat, VERDACHT';
        $risico = 70;
    } else {
        return false;
    }
    $backdoorVondsten[] = [
        'naam' => $pad,
        'reden' => $reden,
        'risico' => $risico,
        'bestandspad' => $pad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'grootte' => $isMap ? 0 : (int) @filesize($pad),
    ];
    return true;
}

/**
 * Meldt een gsocket-signatuur in een (niet-uitvoerbaar, niet-PHP) bestand. Geeft true terug als er gemeld is.
 */
function meldGsocketSignatuur(string $pad, string $startMap, array &$backdoorVondsten): bool
{
    $signatuur = vindGsocketSignatuur($pad);
    if ($signatuur === null) {
        return false;
    }
    $binnen = strpos($pad, rtrim($startMap, '/') . '/') === 0;
    $backdoorVondsten[] = [
        'naam' => $binnen ? str_replace($startMap, '', $pad) : $pad,
        'reden' => 'KRITIEK - gsocket-signatuur "' . $signatuur . '" (gsocket: omgekeerde shell via een relayserver) - ZEKER BACKDOOR. '
            . 'Controleer crontab en .bashrc/.bash_profile/.profile op een regel die dit start, laat de hostingpartij het proces stoppen',
        'risico' => 100,
        'bestandspad' => $pad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'grootte' => (int) @filesize($pad),
    ];
    return true;
}

/**
 * Kenmerken van een gsocket-starter in crontab of een opstartbestand van de shell: de signaturen hierboven, plus
 * "defunct" (de procesnaam waaronder gsocket zich verstopt) en "exec -a" (een proces onder een valse naam starten).
 *
 * @return string|null het eerste gevonden kenmerk
 */
function vindPersistentieKenmerk(string $regel): ?string
{
    foreach (array_merge(gsocketSignaturen(), ['defunct', 'exec' . ' -a']) as $kenmerk) {
        if (stripos($regel, $kenmerk) !== false) {
            return $kenmerk;
        }
    }
    return null;
}

/**
 * Crontab en de opstartbestanden van de shell (.bashrc, .bash_profile, .profile) van het account doorzoeken op een
 * regel die een backdoor start (zie vindPersistentieKenmerk()). Elke gevonden regel wordt als KRITIEK gemeld.
 * Draait los van het extra scanpad: de crontab is van het account, niet van een map. In de ruwe scanuitvoer staat wat
 * er gelezen kon worden, en de actieve crontab-regels zelf (een crontab zonder kenmerk is niet per se schoon).
 *
 * @param string[] $homeKandidaten mappen waar de opstartbestanden kunnen staan
 */
function scanAccountPersistentie(array $homeKandidaten, array &$backdoorVondsten): void
{
    $kortRegel = function (string $regel): string {
        $regel = trim(preg_replace('/\s+/', ' ', $regel));
        return strlen($regel) > 200 ? substr($regel, 0, 200) . '…' : $regel;
    };

    // --- Crontab ---
    $cronRegels = null;
    $cronBron = '';
    $uitgeschakeld = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    if (function_exists('shell_exec') && !in_array('shell_exec', $uitgeschakeld, true)) {
        // Exitcode erachter plakken: zonder crontab geeft "crontab -l" geen uitvoer maar een foutmelding ("no crontab
        // for ..."), en dat moet "0 regels" opleveren, niet "niet te lezen".
        $uitvoer = @shell_exec('crontab -l 2>&1; echo "__EXITCODE=$?"');
        if (is_string($uitvoer) && preg_match('/__EXITCODE=(\d+)\s*$/', $uitvoer, $m)) {
            $tekst = substr($uitvoer, 0, -strlen($m[0]));
            if ($m[1] === '0') {
                $cronRegels = preg_split('/\r?\n/', $tekst);
                $cronBron = 'crontab -l';
            } elseif (stripos($tekst, 'no crontab') !== false) {
                $cronRegels = [];
                $cronBron = 'crontab -l, geen crontab ingesteld';
            }
        }
    }
    if ($cronRegels === null) {
        $gebruiker = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (string) (@posix_getpwuid(posix_geteuid())['name'] ?? '') : (string) @get_current_user();
        if ($gebruiker !== '') {
            foreach (['/var/spool/cron/' . $gebruiker, '/var/spool/cron/crontabs/' . $gebruiker] as $spool) {
                if (@is_file($spool) && @is_readable($spool)) {
                    $cronRegels = preg_split('/\r?\n/', (string) @file_get_contents($spool));
                    $cronBron = $spool;
                    break;
                }
            }
        }
    }
    if ($cronRegels === null) {
        echo "Crontab: niet te lezen (shell_exec uitgeschakeld en geen leesbaar spoolbestand) - controleer handmatig in het hostingpaneel\n";
    } else {
        $actief = array_values(array_filter(array_map('trim', $cronRegels), function ($r) {
            return $r !== '' && $r[0] !== '#';
        }));
        echo 'Crontab (' . $cronBron . '): ' . count($actief) . " actieve regel(s)\n";
        foreach ($actief as $regel) {
            echo '  ' . $kortRegel($regel) . "\n";
            $kenmerk = vindPersistentieKenmerk($regel);
            if ($kenmerk !== null) {
                $backdoorVondsten[] = [
                    'naam' => 'crontab: ' . $kortRegel($regel),
                    'reden' => 'KRITIEK - cronjob met kenmerk "' . $kenmerk . '" van een backdoor (gsocket of een proces onder een valse naam) - '
                        . 'start de backdoor steeds opnieuw, ook na het verwijderen van de bestanden. Verwijder de regel in het hostingpaneel '
                        . '(Cron Jobs) en laat de hostingpartij het proces stoppen',
                    'risico' => 100,
                    'gewijzigd' => date('Y-m-d H:i'),
                ];
            }
        }
    }

    // --- Opstartbestanden van de shell ---
    $gezien = [];
    foreach ($homeKandidaten as $home) {
        if (!is_string($home) || $home === '' || !@is_dir($home)) {
            continue;
        }
        foreach (['.bashrc', '.bash_profile', '.profile'] as $naam) {
            $pad = rtrim($home, '/') . '/' . $naam;
            $echt = @realpath($pad);
            if ($echt === false || isset($gezien[$echt]) || !@is_file($pad)) {
                continue;
            }
            $gezien[$echt] = true;
            if (!@is_readable($pad)) {
                echo "Opstartbestand $pad: niet leesbaar\n";
                continue;
            }
            $inhoud = (string) @file_get_contents($pad, false, null, 0, 1048576);
            $treffers = [];
            foreach (preg_split('/\r?\n/', $inhoud) as $nr => $regel) {
                $kaal = ltrim($regel);
                if ($kaal === '' || $kaal[0] === '#') {
                    continue;
                }
                $kenmerk = vindPersistentieKenmerk($regel);
                if ($kenmerk !== null) {
                    $treffers[] = 'regel ' . ($nr + 1) . ' ("' . $kenmerk . '"): ' . $kortRegel($regel);
                }
            }
            echo "Opstartbestand $pad: " . (empty($treffers) ? 'geen kenmerken' : count($treffers) . ' verdachte regel(s)') . "\n";
            if (!empty($treffers)) {
                $backdoorVondsten[] = [
                    'naam' => $pad,
                    'reden' => 'KRITIEK - opstartbestand van de shell start vermoedelijk een backdoor: ' . implode(' | ', $treffers)
                        . '. Wordt uitgevoerd bij elke shell-login van het account. Verwijder de regel(s) en controleer ook de crontab',
                    'risico' => 100,
                    'bestandspad' => $pad,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
                    'grootte' => strlen($inhoud),
                ];
            }
        }
    }
}

/**
 * Leeg index.php (0 bytes): sommige extensies zetten die in hun mappen tegen het tonen van de mapinhoud, net als de
 * index.html van Joomla zelf. Kan niets uitvoeren, dus geen backdoor.
 */
function isLegeIndexPhp(string $pad): bool
{
    return strtolower(basename($pad)) === 'index.php' && @is_file($pad) && @filesize($pad) === 0;
}

// Google Search Console-verificatiebestanden: altijd dit vaste patroon,
// komt op bijna elke site voor, nooit een bedreiging.
function isGoogleVerificatie($naam)
{
    return (bool) preg_match('/^google[a-f0-9]{10,}\.html$/i', $naam);
}

// mySites.guru (een vergelijkbare externe monitoringdienst) laat op sites
// die zij controleren checksumbestanden achter met dit patroon, om
// kernbestanden te kunnen controleren - onschuldig, geen malware.
function isMyJoomlaChecksum($naam)
{
    return (bool) preg_match('/^\.myjoomla\..+\.md5$/i', $naam);
}

// ----------------------------------------------------------------------
// Cloaking-detectie: een schoon Joomla-kernbestand (index.php,
// administrator/index.php) checkt nooit zelf de user-agent op
// zoekmachine-bots, en haalt nooit losse, externe inhoud op. De combinatie
// van BEIDE soorten patronen in hetzelfde kernbestand is een sterk signaal
// voor een cloaking-aanval: andere (vaak spam-/malware-)inhoud tonen aan
// Googlebot/Bingbot dan aan gewone bezoekers, zodat de eigenaar het zelf
// niet snel opmerkt. Losse patronen komen soms ook legitiem voor (bijv.
// file_get_contents voor iets onschuldigs) - vandaar dat alleen de
// COMBINATIE hier gemeld wordt, niet elk patroon apart.
// ----------------------------------------------------------------------
function detecteerCloakingInKernbestand($inhoud)
{
    $botDetectiePatronen = ['HTTP_USER_AGENT', 'Googlebot', 'googlebot', 'bingbot'];
    $externCodePatronen = ['file_get_contents(', 'fopen(', 'curl_exec(', 'curl_init(', 'readfile('];

    $gevondenBot = [];
    foreach ($botDetectiePatronen as $patroon) {
        if (stripos($inhoud, $patroon) !== false) {
            $gevondenBot[] = $patroon;
        }
    }

    if (empty($gevondenBot)) {
        return null;
    }

    $gevondenExtern = [];
    foreach ($externCodePatronen as $patroon) {
        if (stripos($inhoud, $patroon) !== false) {
            $gevondenExtern[] = $patroon;
        }
    }

    if (empty($gevondenExtern)) {
        return null;
    }

    return 'CLOAKING-VERDACHT: bot-detectie (' . implode(', ', $gevondenBot)
        . ') + extern-content-ophalen (' . implode(', ', $gevondenExtern) . ') in hetzelfde kernbestand - '
        . 'kenmerkend voor een aanval die andere inhoud toont aan zoekmachines dan aan bezoekers. '
        . 'HERSTEL: vervang dit kernbestand door het officiële exemplaar (sectie "Kernbestanden" onderaan het rapport, knop '
        . '"Automatisch vervangen door origineel"; verschijnt na een herscan). Verwijder of blokkeer het niet: dan valt de site uit. '
        . 'Zoek daarna ook in andere bestanden naar dezelfde code.';
}

// ----------------------------------------------------------------------
// Massaal-hernoemen-detectie: sommige aanvallen voegen aan bijna alle
// bestanden/mappen in de webroot hetzelfde vreemde achtervoegsel toe
// (bijv. "bestand.php__113576e"), waardoor Joomla niet meer kan starten.
// Eén zo'n bestand is toeval of een eigen back-upnaam; VIJF OF MEER met
// exact hetzelfde achtervoegsel is vrijwel zeker geen toeval.
// ----------------------------------------------------------------------
function vindMassaleHernoeming($startMap, &$rootUnknown)
{
    $suffixTellingen = [];
    $voorbeeldPerSuffix = [];
    $maxTeControlerenItems = 20000; // veiligheidsgrens tegen te lange scans
    $geteld = 0;

    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($startMap, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
    } catch (Exception $e) {
        return;
    }

    foreach ($iterator as $itemInfo) {
        $geteld++;
        if ($geteld > $maxTeControlerenItems) {
            break;
        }

        $pad = $itemInfo->getPathname();
        // _scan_beheer = de eigen quarantaine/prullenbak van dit systeem. Verplaatste bestanden krijgen daar
        // de naam "<datum_tijd_id>__<oorspronkelijke naam>" - tien verwijderde bestanden met dezelfde
        // oorspronkelijke naam (bv. de proefbestanden "s1784789290.gif" van een aanvaller) leken dan op een
        // hernoemaanval met het achtervoegsel "__s1784789290" en gaven een valse melding met risico 95.
        if (preg_match('#[/\\\\](cache|logs?|__MACOSX|tmp|_scan_beheer)[/\\\\]#i', $pad)) {
            continue;
        }

        $naam = $itemInfo->getFilename();

        if (preg_match('/__([a-z0-9]{6,12})(\.[a-z0-9]{1,6})?$/i', $naam, $match)) {
            $suffix = strtolower($match[1]);
            if (!isset($suffixTellingen[$suffix])) {
                $suffixTellingen[$suffix] = 0;
                $voorbeeldPerSuffix[$suffix] = $naam;
            }
            $suffixTellingen[$suffix]++;
        }
    }

    foreach ($suffixTellingen as $suffix => $aantal) {
        if ($aantal >= 5) {
            $rootUnknown[] = [
                // BEWUST 'cluster', niet 'bestand' of 'map': dit is een
                // VERZAMELMELDING over meerdere bestanden tegelijk, geen
                // enkel, op zichzelf staand item. Er bestaat geen zinnig
                // "verwijder dit ene ding" voor een verzamelmelding - zie
                // de toelichting bij vindMassaleUpload() hieronder voor het
                // waarom (een eerdere versie hiervan liet de UI, via een
                // schuivende parsing-fout, per ongeluk een volledige map
                // aanwijzen als doelwit van Quarantaine/Blokkeer/Verwijder).
                'type' => 'cluster',
                // GEEN haakjes in 'naam': verdacht_details wordt weggeschreven
                // als platte tekst in het formaat "[type] naam (gewijzigd) -
                // reden [risico=N]" en later weer teruggeparsed met een regex
                // die op het EERSTE/LAATSTE haakjespaar let (parseVerdachtDetails()
                // in verdacht_functies.php). Haakjes binnen 'naam' zelf laten
                // die regex het verkeerde stuk als 'naam' teruggeven.
                'naam' => "__{$suffix} - achtervoegsel, {$aantal}x aangetroffen",
                'pad' => $startMap,
                'risico' => 95,
                'gewijzigd' => date('Y-m-d H:i'),
                'reden_override' => "MASSAAL HERNOEMEN GEDETECTEERD: {$aantal} bestanden/mappen met hetzelfde verdachte "
                    . "achtervoegsel '__{$suffix}' (bijv. '{$voorbeeldPerSuffix[$suffix]}') - kenmerkend voor een "
                    . "hernoemaanval die de hele website onbereikbaar maakt. Controleer dit met voorrang.",
            ];
        }
    }
}

// ----------------------------------------------------------------------
// Massale-upload-detectie: een geautomatiseerde uploadtool plaatst vaak
// dezelfde payload onder tientallen verschillende bestandsnamen ÉN
// extensies (bv. up_1031.pHp, up_1936.php, up_1946.Pht, up_6089.PhP5,
// ... - allemaal exact 933 bytes) om te testen welke extensie de server
// daadwerkelijk als PHP uitvoert. vindMassaleHernoeming() hierboven let
// juist op een GEDEELD naam-achtervoegsel - dit patroon heeft daarentegen
// bewust overal verschillende namen, dus dat mist dit volledig. Hier wordt
// in plaats daarvan gegroepeerd op bestandsgrootte per map: vijf of meer
// verschillend genoemde, kleine bestanden met exact dezelfde grootte in
// dezelfde map is vrijwel nooit toeval. Echt aangetroffen (augustus 2026,
// images/- en tmp-map: clusters van 933/514/1.106 bytes).
//
// BELANGRIJK, n.a.v. een valse-positieven-golf bij een eerste, te brede
// versie van deze functie: bewust NIET de hele website doorzoeken. Een
// gemiddelde Joomla-site zit vol met legitieme clusters van gelijk-grote
// bestanden - vendor-libraries (bv. phpseclib's EC-curve-bestanden,
// php-tuf's fixture-sleutels), complete taalpakketten (tientallen
// .ini-bestanden van vergelijkbare grootte) en sjabloon-iconensets
// (vlaggetjes, smileys) leveren allemaal dezelfde signatuur op als een
// echte uploadgolf, puur omdat ze uit veel kleine, onderling vergelijkbare
// bestanden bestaan. Alleen de twee mappen waar de kwetsbaarheid ook
// daadwerkelijk vandaan komt - images/ en tmp/ op het topniveau van de
// site - worden daarom doorzocht, net als bij scanNietPhpBestandOpVerstopteCode()
// hierboven.
// ----------------------------------------------------------------------
function vindMassaleUpload($startMap, &$rootUnknown)
{
    $gevoeligeUploadmapNamen = ['images', 'tmp'];
    $maxGrootteVoorClusterCheck = 50000; // legitieme, toevallig identieke bestanden boven deze grootte zijn zeldzaam; payloads waren enkele honderden tot ~1.100 bytes
    $maxTeControlerenItems = 20000; // veiligheidsgrens tegen te lange scans
    $geteld = 0;

    $groottePerMap = []; // [map => [grootte => [bestandsnamen...]]]

    foreach ($gevoeligeUploadmapNamen as $mapNaam) {
        $volledigeUploadmap = $startMap . '/' . $mapNaam;
        if (!is_dir($volledigeUploadmap)) {
            continue;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($volledigeUploadmap, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
        } catch (Exception $e) {
            continue;
        }

        foreach ($iterator as $itemInfo) {
            $geteld++;
            if ($geteld > $maxTeControlerenItems) {
                break 2;
            }

            if (!$itemInfo->isFile()) {
                continue;
            }

            $pad = $itemInfo->getPathname();
            // Behalve de generieke cache/log-mappen ook de bekende, vaste
            // mapnamen die JCH Optimize (een veelgebruikte, legitieme
            // Joomla-snelheidsextensie) zelf aanmaakt voor back-ups en
            // geconverteerde afbeeldingen:
            //  - "jch_optimize_backup_images": back-ups van originele
            //    afbeeldingen vóór optimalisatie (bv. hetzelfde logo meerdere
            //    keren opgeslagen voor verschillende templateposities/
            //    schermbreedtes - vandaar bijna identieke bestandsgroottes);
            //  - "jch-optimize/ng": WebP-("next-gen"-)conversies;
            //  - "jch-optimize/rs/<breedte>": responsive, op vaste breedtes
            //    verkleinde kopieën.
            // Al dit soort automatisch gegenereerde content van dezelfde
            // bronafbeeldingen clustert van nature in bestandsgrootte - geen
            // enkele relatie met een geautomatiseerde uploadtool. Alleen
            // deze CLUSTERdetectie wordt hier overgeslagen; de gewone
            // inhoudscontrole (dubbele-extensietruc/verstopte PHP-code)
            // blijft in deze mappen gewoon actief. Ontdekt bij een echte,
            // legitieme site (augustus 2026).
            if (preg_match('#[/\\\\](cache|logs?|__MACOSX|_scan_beheer|jch_optimize_backup_images|jch-optimize)[/\\\\]#i', $pad)) {
                continue;
            }

            $grootte = $itemInfo->getSize();
            if ($grootte === 0 || $grootte > $maxGrootteVoorClusterCheck) {
                continue;
            }

            $map = dirname($pad);
            $groottePerMap[$map][$grootte][] = $itemInfo->getFilename();
        }
    }

    foreach ($groottePerMap as $map => $groottes) {
        foreach ($groottes as $grootte => $namen) {
            if (count($namen) < 5) {
                continue;
            }

            // Meerdere VERSCHILLENDE extensies binnen hetzelfde cluster is het
            // sterkste signaal (precies het extensie-test-patroon); allemaal
            // dezelfde extensie kán ook een legitiem sjabloon-iconenset e.d.
            // zijn, dus dat melden we lichter en met een andere toonzetting.
            $extensies = [];
            foreach ($namen as $naam) {
                $extensies[strtolower(pathinfo($naam, PATHINFO_EXTENSION))] = true;
            }

            // Zijn ALLE aanwezige extensies in dit cluster sowieso nooit als
            // PHP uit te voeren (audio/video/documentformaten)? Dan slaan we
            // deze melding helemaal over, ongeacht of dat er één of meerdere
            // verschillende zijn. Het hele idee achter deze detectie is een
            // geautomatiseerde tool die dezelfde payload onder meerdere
            // extensies test om te zien welke de server als PHP uitvoert
            // (isPhpUitvoerbareExtensie()) - een cluster van bv. zes gelijk-
            // grote .mid-bestanden (of een combinatie van .mid+.wav van
            // hetzelfde stuk) kan dat per definitie nooit zijn, want geen
            // van die extensies wordt door enige reguliere serverconfiguratie
            // ooit als PHP aangemerkt. Concreet aangetroffen bij een muziek-
            // oefensite: zes koorstemmen (Soprano1/2, Tenore, Contralto, ...)
            // van hetzelfde werk, allemaal .mid, toevallig (vrijwel) even
            // groot omdat ze uit dezelfde notatiesoftware komen - een
            // volkomen onschuldige, verklaarbare situatie die toch "handmatig
            // controleren via FTP" opleverde. Afbeeldingsextensies (jpg/png/
            // gif/bmp/svg/etc.) blijven bewust WEL gemeld: dat zijn precies
            // de formaten die bij een dubbele-extensietruc/polyglot-bestand
            // worden misbruikt (zie isXmlAchtigeProcessingInstructie() en
            // scanNietPhpBestandOpVerstopteCode() hierboven), dus daar is
            // menselijke controle nog steeds zinvol.
            $nooitUitvoerbareExtensies = [
                // audio
                'mid', 'midi', 'wav', 'mp3', 'ogg', 'oga', 'flac', 'm4a', 'aac', 'wma',
                // video
                'mp4', 'mov', 'avi', 'webm', 'mkv', 'wmv', 'm4v',
                // documenten
                'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv',
            ];
            $alleExtensiesVeilig = true;
            foreach (array_keys($extensies) as $ext) {
                if ($ext === '' || !in_array($ext, $nooitUitvoerbareExtensies, true)) {
                    $alleExtensiesVeilig = false;
                    break;
                }
            }
            if ($alleExtensiesVeilig) {
                continue; // geen enkel reëel risico, deze melding overslaan
            }

            $relatieveMap = str_replace($startMap, '', $map);
            if ($relatieveMap === '') {
                $relatieveMap = '/';
            }
            $voorbeeld = implode(', ', array_slice($namen, 0, 5));

            // Meest recente werkelijke bestandsdatum binnen dit cluster, om
            // te TONEN in de "Gewijzigd"-kolom - puur informatief. Dit is
            // bewust losgekoppeld van de "vertrouwen"-hash zelf (zie
            // verdacht_functies.php: 'cluster' telt de datum daar toch al
            // niet mee), maar het scanmoment zelf tonen als "Gewijzigd" was
            // sowieso misleidend - de bestanden zelf kunnen al veel ouder
            // zijn (bv. boekomslagen van maanden terug).
            $meestRecenteWijziging = 0;
            foreach ($namen as $bestandsnaamInCluster) {
                $mtijd = @filemtime($map . DIRECTORY_SEPARATOR . $bestandsnaamInCluster);
                if ($mtijd !== false && $mtijd > $meestRecenteWijziging) {
                    $meestRecenteWijziging = $mtijd;
                }
            }
            $clusterGewijzigd = $meestRecenteWijziging > 0 ? date('Y-m-d H:i', $meestRecenteWijziging) : date('Y-m-d H:i');

            // BEWUST 'type' => 'cluster', niet 'map': dit is een VERZAMEL-
            // melding over meerdere afzonderlijke bestanden in een map die
            // verder gewoon legitieme content bevat (bijv. "images/" met
            // ook duizenden echte foto's) - niet "deze hele map is verdacht".
            // Een eerdere versie gebruikte 'map' hier, met 'naam' als
            // "/images (18 bestanden, ...)" - dat leidde tot een ernstige
            // fout: verdacht_details wordt weggeschreven en teruggeparsed
            // als platte tekst in het formaat "[type] naam (gewijzigd) -
            // reden [risico=N]" (zie parseVerdachtDetails() in
            // verdacht_functies.php). Met haakjes AL in 'naam' zelf, greep
            // die regex het verkeerde haakjespaar en leverde als
            // teruggeparste 'naam' alleen het kale "/images" op - een ECHT
            // BESTAAND pad. De Verwijder/Quarantaine/Blokkeer-knoppen sturen
            // precies die teruggeparste 'naam' als doelwit mee, dus een
            // klik op "Verwijder" verwijderde daardoor de HELE map, inclusief
            // alle legitieme bestanden erin, in plaats van alleen de 18
            // gemelde bestanden. Ontdekt in augustus 2026.
            //
            // Twee onafhankelijke vangnetten tegelijk:
            //  1. 'type' => 'cluster' laat beveiliging.php de destructieve
            //     knoppen (Quarantaine/Blokkeer/Verwijder) helemaal niet
            //     tonen voor dit soort verzamelmeldingen - net als nu al
            //     gebeurt bij 'database'-bevindingen.
            //  2. 'naam' bevat bewust GEEN haakjes meer, zodat zelfs zonder
            //     wijziging 1 (bv. bij hergebruik van deze data elders) de
            //     round-trip-parsing niet meer op een kort, wél bestaand pad
            //     kan uitkomen.
            if (count($extensies) >= 3) {
                $rootUnknown[] = [
                    'type' => 'cluster',
                    'naam' => $relatieveMap . ' - cluster van ' . count($namen) . " bestanden, elk exact {$grootte} bytes",
                    'pad' => $map,
                    'risico' => 90,
                    'gewijzigd' => $clusterGewijzigd,
                    'reden_override' => 'MASSALE UPLOAD GEDETECTEERD: ' . count($namen) . ' verschillend genoemde bestanden ('
                        . count($extensies) . ' verschillende extensies) in "' . $relatieveMap . '" met exact dezelfde bestandsgrootte '
                        . "({$grootte} bytes), bijv. {$voorbeeld} - kenmerkend voor een geautomatiseerde uploadtool die dezelfde payload "
                        . 'onder meerdere extensies test om te zien welke de server als PHP uitvoert. Bekijk en verwijder de afzonderlijke '
                        . 'bestanden handmatig via FTP - deze melding zelf is niet los te verwijderen, want de map bevat ook legitieme content.',
                ];
            } else {
                $rootUnknown[] = [
                    'type' => 'cluster',
                    'naam' => $relatieveMap . ' - cluster van ' . count($namen) . " bestanden, elk exact {$grootte} bytes",
                    'pad' => $map,
                    'risico' => 45,
                    'gewijzigd' => $clusterGewijzigd,
                    'reden_override' => 'Cluster van ' . count($namen) . ' verschillend genoemde bestanden in "' . $relatieveMap
                        . '" met exact dezelfde bestandsgrootte (' . $grootte . " bytes), bijv. {$voorbeeld} - kan toeval zijn "
                        . '(bv. een sjabloon-iconenset), maar is ook een bekend patroon bij bulk-upload. Handmatig controleren via FTP.',
                ];
            }
        }
    }
}

// ============================================================================
// BEHEERSYSTEEM: quarantaine/blokkeer/verwijder/herstel/bekijk
// ============================================================================
// Maakt het mogelijk om, vanaf de monitor (beveiliging.php), rechtstreeks
// actie te ondernemen op een gevonden verdacht bestand - zonder FTP nodig
// te hebben. Alles gebeurt herstelbaar: quarantaine en "verwijderen"
// verplaatsen het item alleen maar (naar een afgeschermde map, met
// chmod 0400), "blokkeren" hernoemt het ter plekke. Pas na een vaste
// bewaartermijn wordt een naar de prullenbak verplaatst item definitief
// verwijderd.
//
// Alles wat dit systeem aanmaakt staat in ÉÉN eigen map (_scan_beheer/),
// die via .htaccess volledig van het web is afgeschermd.

$beheerMap        = $startMap . '/_scan_beheer';
$quarantaineMap   = $beheerMap . '/quarantaine';
$prullenbakMap    = $beheerMap . '/prullenbak';
$beheerManifest   = $beheerMap . '/acties.json';
$prullenbakDagen  = 7;

function zorgBeheerMap(string $beheerMap, string $quarantaineMap, string $prullenbakMap): void
{
    foreach ([$beheerMap, $quarantaineMap, $prullenbakMap] as $map) {
        if (!is_dir($map)) {
            @mkdir($map, 0755, true);
        }
    }

    $ht = $beheerMap . '/.htaccess';
    $htInhoud = "# Afgeschermd - alleen toegankelijk via het scanscript zelf\n"
        . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
    if (!file_exists($ht) || file_get_contents($ht) !== $htInhoud) {
        @file_put_contents($ht, $htInhoud);
    }

    foreach ([$beheerMap, $quarantaineMap, $prullenbakMap] as $map) {
        if (!file_exists($map . '/index.html')) {
            @file_put_contents($map . '/index.html', '');
        }
    }
}

/**
 * Controleert of een opgegeven (relatief) pad daadwerkelijk binnen de
 * website-root valt, en niet dit scanscript zelf is - voorkomt dat een
 * kwaadwillende via een handig geconstrueerd pad buiten de site zou
 * kunnen komen ("directory traversal").
 *
 * @return string|false
 */
function veiligPad(string $pad, string $startMap)
{
    // Basisveiligheid vooraf: geen "..", zodat we hieronder ook zonder een
    // geslaagde realpath() van het eindbestand zelf nooit buiten $startMap
    // kunnen belanden.
    $genormaliseerd = str_replace('\\', '/', ltrim($pad, '/'));
    if ($genormaliseerd === '' || strpos($genormaliseerd, '..') !== false) {
        return false;
    }

    $volledigPad = $startMap . '/' . $genormaliseerd;

    // PHP's eigen realpath-cache kan hier een verouderd "bestaat niet"-
    // resultaat vasthouden (standaard tot 120 seconden) - met name lastig
    // bij bestanden die net (via FTP) zijn geplaatst, vlak vóór het eerste
    // gebruik van deze pagina. clearstatcache() met een specifiek pad is
    // een goedkope operatie (in tegenstelling tot zonder argumenten, wat
    // de HELE cache zou legen) en voorkomt dit soort valse meldingen.
    clearstatcache(true, $volledigPad);

    $rootReal = realpath($startMap);
    if ($rootReal === false) {
        return false;
    }

    $real = realpath($volledigPad);

    if ($real === false) {
        // Op sommige hostingomgevingen geeft een losse stat/realpath-check
        // op dit exacte bestand incidenteel ten onrechte "niet gevonden"
        // terug (bijv. door een cachelaag van het onderliggende
        // bestandssysteem, los van PHP's eigen realpath-cache), terwijl
        // een gewone mapinventarisatie (scandir) - precies wat de scan
        // zelf gebruikt om dit item te vinden - het bestand wél gewoon
        // toont. Als terugvaloptie vertrouwen we daarom op scandir() van
        // de (betrouwbaar op te lossen) bovenliggende map, in plaats van
        // meteen "bestaat niet" te concluderen.
        $delen = explode('/', $genormaliseerd);
        $bestandsnaam = array_pop($delen);
        $submapPad = $rootReal . ($delen ? '/' . implode('/', $delen) : '');
        clearstatcache(true, $submapPad);
        $submapReal = realpath($submapPad);

        if ($submapReal === false
            || ($submapReal !== $rootReal && strpos($submapReal, $rootReal . DIRECTORY_SEPARATOR) !== 0)
        ) {
            return false; // de map zelf is ook niet op te lossen - dan bestaat het echt niet
        }

        $items = @scandir($submapReal) ?: [];
        if (in_array($bestandsnaam, $items, true)) {
            $echteNaam = $bestandsnaam;
        } else {
            // Bestandsnamen met een spatie voor/achteraan (bijv. per ongeluk
            // zo via FTP geplaatst) komen er, door de platte-tekst-opslag
            // van gevonden items ([type] naam (datum) - reden), vertrimd
            // uit te zien in het beveiligingsrapport - de spatie zelf is
            // dan niet meer zichtbaar/beschikbaar. Daarom hier ook een
            // match op de getrimde naam proberen, en zo ja: de écht
            // bestaande (ongetrimde) bestandsnaam gebruiken.
            $echteNaam = null;
            foreach ($items as $i) {
                if (trim($i) === $bestandsnaam) {
                    $echteNaam = $i;
                    break;
                }
            }
            if ($echteNaam === null) {
                return false; // scandir bevestigt ook niet: dan bestaat het echt niet
            }
        }

        $real = $submapReal . '/' . $echteNaam;
    } elseif ($real !== $rootReal && strpos($real, $rootReal . DIRECTORY_SEPARATOR) !== 0) {
        return false;
    }

    $eigenBestand = realpath(__FILE__);
    if ($eigenBestand !== false && $real === $eigenBestand) {
        return false; // nooit dit scanscript zelf
    }
    return $real;
}

/**
 * Zoals veiligPad(), maar staat - uitsluitend voor read-only gebruik bij
 * de "bekijk"-actie - ook paden toe die binnen het ingestelde EXTRA
 * scanpad vallen (bijv. een awstats-map naast public_html), ook al
 * liggen die buiten de eigenlijke website-root. Wijzigende acties
 * (quarantaine/blokkeren/verwijderen) gebruiken bewust de striktere
 * veiligPad() hierboven, niet deze ruimere variant.
 *
 * @return string|false
 */
function veiligPadRuim(string $pad, string $startMap, ?string $extraRoot)
{
    $direct = veiligPad($pad, $startMap);
    if ($direct !== false) {
        return $direct;
    }

    if ($extraRoot === null) {
        return false; // geen extra scanpad (auto-detectie vond niets, of staat uit)
    }

    // $pad kan hier zowel een pad relatief aan $startMap zijn, als een
    // kant-en-klaar absoluut pad (zoals opgeslagen bij vondsten die de
    // scan binnen het extra scanpad zelf heeft gevonden) - allebei
    // proberen.
    foreach ([$startMap . '/' . ltrim($pad, '/'), $pad] as $kandidaat) {
        clearstatcache(true, $kandidaat);
        $real = @realpath($kandidaat);
        if ($real === false) {
            continue;
        }
        if ($real === $extraRoot || strpos($real, $extraRoot . DIRECTORY_SEPARATOR) === 0) {
            if ($real === realpath(__FILE__)) {
                return false; // nooit dit scanscript zelf
            }
            return $real;
        }
    }

    return false;
}

function beheerVerwijderRecursief(string $pad): bool
{
    if (is_file($pad) || is_link($pad)) {
        @chmod($pad, 0644);
        return @unlink($pad);
    }
    if (!is_dir($pad)) {
        return false;
    }
    @chmod($pad, 0755);
    $items = @scandir($pad);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        beheerVerwijderRecursief($pad . '/' . $item);
    }
    return @rmdir($pad);
}

// Leegt de inhoud van tmp/ direct en DEFINITIEF (geen prullenbak) - dat is
// bewust zo gekozen: tmp/ is Joomla's eigen tijdelijke schrijfmap, en de
// inhoud ervan wordt door Joomla zelf al als wegwerpbaar behandeld. Wordt
// sinds 1.16 automatisch, stil, bij het begin van elke volledige scan
// aangeroepen (zie de aanroep vlak vóór "=== JOOMLA BACKDOOR-SCAN") - niet
// langer als losse, handmatige actie vanuit de monitor (die knop is met
// deze automatisering weer verwijderd: hij loste hetzelfde probleem op,
// maar vereiste dat iemand er wél aan dacht om hem te gebruiken).
//
// KRITIEK VEILIGHEIDSPUNT: het doelpad is hier ALTIJD hardcoded naar exact
// "$startMap/tmp" - er wordt nergens een pad van buitenaf (POST-gegevens
// e.d.) overgenomen voor deze functie. Dat is een directe les uit een
// eerder gevonden bug (augustus 2026): een destructieve actie die op basis
// van cliëntgegevens een pad bepaalde, kon door een omweg in de opslag-/
// parsing-laag op een ander, onbedoeld pad uitkomen. Bij deze functie is
// dat scenario volledig uitgesloten, simpelweg omdat er geen input voor
// het doelpad bestaat.
function legeTmpMapAutomatisch(string $startMap): array
{
    $tmpMap = $startMap . '/tmp';
    $tmpMapReal = @realpath($tmpMap);
    $rootReal = @realpath($startMap);

    // Extra controle, ook al is het pad hierboven al hardcoded: de
    // uiteindelijke, opgeloste locatie moet daadwerkelijk een map zijn en
    // daadwerkelijk (rechtstreeks) binnen de website-root vallen.
    if ($tmpMapReal === false || $rootReal === false || !is_dir($tmpMapReal)
        || $tmpMapReal !== $rootReal . DIRECTORY_SEPARATOR . 'tmp') {
        return ['succes' => false, 'foutmelding' => 'tmp-map niet gevonden op de verwachte locatie (' . $startMap . '/tmp).'];
    }

    $items = @scandir($tmpMapReal);
    if ($items === false) {
        return ['succes' => false, 'foutmelding' => 'Kon de inhoud van de tmp-map niet lezen (mogelijk een rechtenprobleem).'];
    }

    $aantalVerwijderd = 0;
    $aantalMislukt = 0;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (beheerVerwijderRecursief($tmpMapReal . '/' . $item)) {
            $aantalVerwijderd++;
        } else {
            $aantalMislukt++;
        }
    }

    return ['succes' => true, 'aantal_verwijderd' => $aantalVerwijderd, 'aantal_mislukt' => $aantalMislukt];
}

function maakOnbegaanbaar(string $pad): void
{
    if (is_file($pad)) {
        @chmod($pad, 0400);
        return;
    }
    if (is_dir($pad)) {
        @chmod($pad, 0700);
        $items = @scandir($pad);
        if ($items) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                maakOnbegaanbaar($pad . '/' . $item);
            }
        }
    }
}

function maakWeerBegaanbaar(string $pad): void
{
    if (is_file($pad)) {
        @chmod($pad, 0644);
        return;
    }
    if (is_dir($pad)) {
        @chmod($pad, 0755);
        $items = @scandir($pad);
        if ($items) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                maakWeerBegaanbaar($pad . '/' . $item);
            }
        }
    }
}

function beheerLaadJson(string $bestand): array
{
    if (!file_exists($bestand)) {
        return [];
    }
    $data = json_decode(file_get_contents($bestand), true);
    return is_array($data) ? $data : [];
}

function beheerBewaarJson(string $bestand, array $data): void
{
    file_put_contents($bestand, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function beheerNieuwId(): string
{
    return date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
}

/**
 * Ruimt verlopen prullenbak-items definitief op - draait bij elke aanroep
 * van dit scanscript (zowel een volledige scan als een beheeractie).
 */
function ruimVerlopenPrullenbakOp(string $beheerManifest): void
{
    $manifest = beheerLaadJson($beheerManifest);
    $gewijzigd = false;
    $nu = time();

    foreach ($manifest as $i => $entry) {
        if (($entry['actie'] ?? '') === 'prullenbak' && !empty($entry['verloopt']) && $entry['verloopt'] <= $nu) {
            if (!empty($entry['opslag']) && file_exists($entry['opslag'])) {
                beheerVerwijderRecursief($entry['opslag']);
            }
            unset($manifest[$i]);
            $gewijzigd = true;
        }
    }

    if ($gewijzigd) {
        beheerBewaarJson($beheerManifest, array_values($manifest));
    }
}

zorgBeheerMap($beheerMap, $quarantaineMap, $prullenbakMap);
ruimVerlopenPrullenbakOp($beheerManifest);

// ----------------------------------------------------------------------
// Extra scanpad (buiten de website-root) - automatische detectie op basis
// van eigenaarschap, in plaats van een handmatig gekozen aantal niveaus.
// Vroeg gedaan (vóór de beheeracties hieronder), zodat zowel de "bekijk"-
// beheeractie als de volledige scan verderop hetzelfde, al-berekende
// resultaat kunnen hergebruiken - dit hoeft dus maar één keer per
// scanmoment te gebeuren.
//
// Werkwijze: vanaf de website-root telkens één map omhoog, zolang die map
// nog dezelfde eigenaar heeft als de website zelf. Zodra de eigenaar
// verandert (bijv. de gedeelde serverhoofdmap, die meestal van root is in
// plaats van het hostingaccount), is de grens van het hostingaccount
// bereikt en wordt daar gestopt - dat is dan precies de accountroot, en
// werkt zo bij elke hostingpartij, zonder specifieke mapnamen te hoeven
// kennen. Een expliciet maximum (6 niveaus) is puur een noodrem tegen
// zeer uitzonderlijke mapstructuren, niet iets dat in de praktijk bereikt
// zou moeten worden.
// ----------------------------------------------------------------------
// Niet strikt op de letterlijke tekst 'auto' controleren, maar op "niet
// leeg": zo blijven ook nog niet-opnieuw-opgeslagen sites, die van vóór
// deze automatische aanpak nog een ouder soort waarde hebben (zoals '..'
// of '../../..' uit eerdere versies van dit scanpad-systeem), gewoon
// werken zonder dat er ergens opnieuw op "Opslaan" gedrukt hoeft te worden.
$extraScanIngeschakeld = ('__EXTRA_SCAN_PAD__' !== '');
$extraScanRootAbsoluut = null;
$extraScanNiveauGebruikt = 0;

if ($extraScanIngeschakeld) {
    $eigenaarWebsite = @fileowner($startMap);
    $huidigPad = $startMap;

    for ($niveau = 1; $niveau <= 6; $niveau++) {
        $volgendPad = @realpath($huidigPad . '/..');
        if ($volgendPad === false || $volgendPad === $huidigPad || !is_readable($volgendPad)) {
            break; // bestandssysteem-root bereikt, of niet (verder) leesbaar
        }

        $eigenaarVolgend = @fileowner($volgendPad);
        if ($eigenaarWebsite !== false && $eigenaarVolgend !== false && $eigenaarVolgend !== $eigenaarWebsite) {
            break; // andere eigenaar: dit hoort niet meer bij dit hostingaccount
        }

        $huidigPad = $volgendPad;
        $extraScanRootAbsoluut = $volgendPad;
        $extraScanNiveauGebruikt = $niveau;
    }
}

// ----------------------------------------------------------------------
// Beheeracties afhandelen - apart van de normale volledige scan. Wordt
// aangeroepen vanaf de monitor (beveiliging.php) om direct actie te
// ondernemen op een specifiek gevonden bestand, of om de huidige
// quarantaine/blokkeer/prullenbak-status op te vragen.
// ----------------------------------------------------------------------
$beheerActies = ['status', 'bekijk', 'quarantaine', 'blokkeer', 'verwijder', 'herstel', 'definitief', 'prullenbak_legen', 'rechten_herstellen', 'herstel_kernbestand'];

if (isset($_POST['actie']) && in_array($_POST['actie'], $beheerActies, true)) {
    header('Content-Type: application/json; charset=utf-8');
    // Sinds 1.37 stuurt de monitor het pad base64-gecodeerd mee als
    // "pad_b64", omdat firewalls (ModSecurity/Imunify360) een leesbaar pad
    // als ".../.htaccess" in een POST weigeren. Deze header laat de monitor
    // weten dat dit scanscript dat begrijpt; oudere scanscripts sturen hem
    // niet, en dan valt de monitor terug op het gewone "pad".
    header('X-Monitor-Padcodering: 1');
    if (isset($_POST['pad_b64'])) {
        $gedecodeerdPad = base64_decode((string) $_POST['pad_b64'], true);
        $_POST['pad'] = $gedecodeerdPad === false ? '' : $gedecodeerdPad;
        unset($gedecodeerdPad);
    }

    if (!isset($_POST['geheime_code']) || !hash_equals($geheimeCode, (string) $_POST['geheime_code'])) {
        http_response_code(403);
        echo json_encode(['succes' => false, 'foutmelding' => 'Ongeldige geheime code.']);
        exit;
    }

    $actie = $_POST['actie'];
    $manifest = beheerLaadJson($beheerManifest);

    // ---- STATUS: huidige quarantaine/blokkeer/prullenbak-lijst ----
    if ($actie === 'status') {
        echo json_encode(['succes' => true, 'manifest' => array_values($manifest), 'prullenbak_dagen' => $prullenbakDagen]);
        exit;
    }

    // ---- BEKIJK: bestand/map read-only tonen ----
    if ($actie === 'bekijk') {
        $pad = veiligPadRuim($_POST['pad'] ?? '', $startMap, $extraScanRootAbsoluut);
        if ($pad === false) {
            echo json_encode(['succes' => false, 'foutmelding' => 'Dit bestand/deze map bestaat niet meer op deze locatie (of het pad klopt niet) - waarschijnlijk al verwijderd, hernoemd of verplaatst sinds de laatste scan. Herscan de site (knop bovenaan) om de lijst bij te werken.']);
            exit;
        }
        if (is_dir($pad)) {
            $items = @scandir($pad) ?: [];
            $lijst = [];
            foreach ($items as $i) {
                if ($i === '.' || $i === '..') {
                    continue;
                }
                $p = $pad . '/' . $i;
                $lijst[] = (is_dir($p) ? '[map]  ' : '[file] ') . $i
                    . (is_file($p) ? '  (' . number_format(filesize($p)) . ' bytes, ' . date('Y-m-d H:i', filemtime($p)) . ')' : '');
            }
            // JSON_INVALID_UTF8_SUBSTITUTE: bestandsnamen kunnen in theorie
            // ongeldige UTF-8-bytes bevatten - zonder deze vlag geeft
            // json_encode() dan stilzwijgend false terug, en dus een lege
            // (maar wel HTTP 200-)respons. Zie de toelichting hieronder bij
            // de bestandsinhoud-variant voor het concrete, aangetroffen geval.
            echo json_encode(['succes' => true, 'type' => 'map', 'inhoud' => $lijst ? implode("\n", $lijst) : '(lege map)'], JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
        $max = 65536;
        $inhoud = @file_get_contents($pad, false, null, 0, $max);
        $grootte = filesize($pad);
        // JSON_INVALID_UTF8_SUBSTITUTE (i.p.v. de standaard, strikte UTF-8-
        // validatie): zonder deze vlag geeft json_encode() gewoon `false`
        // terug zodra de bestandsinhoud niet-geldige UTF-8-bytes bevat - en
        // dus een LEGE respons met HTTP 200, in plaats van een foutmelding
        // of de daadwerkelijke inhoud. Trof precies dit bij het bekijken van
        // een GIF/PHP-polyglot-bestand (een geldige, binaire GIF89a-header
        // gevolgd door PHP-code) - de binaire header-bytes zijn geen geldige
        // UTF-8-tekst. Met deze vlag worden ongeldige bytes vervangen door
        // het standaard vervangingsteken (U+FFFD) i.p.v. de hele respons te
        // laten mislukken; de PHP-payload zelf (gewoon leesbare tekst) blijft
        // gewoon zichtbaar in de "Bekijk"-weergave.
        echo json_encode([
            'succes' => true,
            'type' => 'bestand',
            'inhoud' => ($inhoud === false) ? '(kon bestand niet lezen)' : $inhoud,
            'afgekapt' => $grootte > $max,
            'grootte' => $grootte,
            // Regels die opvallen, met uitleg per regel - de monitor markeert die in de weergave (zwart op geel).
            'markeringen' => ($inhoud === false) ? [] : bepaalVerdachteRegels($inhoud),
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    // ---- KERNBESTAND HERSTELLEN NAAR OFFICIËLE INHOUD ----
    // Aangeroepen vanaf bekijk_kern_afwijking.php (via kern_bestand_actie.php
    // op de monitor) nadat een beheerder handmatig heeft bekeken wat het
    // verschil met het officiële Joomla-pakket precies inhoudt, en heeft
    // gekozen voor "automatisch vervangen". De monitor stuurt de volledige,
    // officiële bestandsinhoud (base64-gecodeerd, om het POST-veld veilig
    // door te geven) mee - dit script downloadt zelf niets, om te
    // voorkomen dat een gecompromitteerde site zelf bepaalt wat "officieel"
    // is.
    if ($actie === 'herstel_kernbestand') {
        $pad = veiligPad($_POST['pad'] ?? '', $startMap);
        if ($pad === false) {
            echo json_encode(['succes' => false, 'foutmelding' => 'Dit bestand bestaat niet meer op deze locatie (of het pad klopt niet). Herscan de site en probeer opnieuw.']);
            exit;
        }
        if (!is_file($pad)) {
            echo json_encode(['succes' => false, 'foutmelding' => 'Dit pad is geen bestand.']);
            exit;
        }

        $inhoudBase64 = $_POST['inhoud_base64'] ?? '';
        $nieuweInhoud = base64_decode($inhoudBase64, true);
        if ($inhoudBase64 === '' || $nieuweInhoud === false || $nieuweInhoud === '') {
            echo json_encode(['succes' => false, 'foutmelding' => 'Geen (geldige) bestandsinhoud meegestuurd - er is niets aangepast.']);
            exit;
        }

        $relatief = str_replace(realpath($startMap), '', $pad);

        // Eerst een herstelbare backup van de HUIDIGE inhoud wegzetten in de
        // bestaande quarantainemap (zelfde "herstel"-mechanisme als bij
        // andere vondsten) - pas dáárna het bestand overschrijven. Bij een
        // mislukte backup wordt er niets overschreven; liever een mislukte
        // actie dan een onherstelbare wijziging.
        $id = beheerNieuwId();
        $backupDoel = $quarantaineMap . '/' . $id . '__' . basename($pad);
        if (!@copy($pad, $backupDoel)) {
            echo json_encode(['succes' => false, 'foutmelding' => "Kon geen backup maken van $relatief vóór het vervangen (bestandsrechten?) - er is niets aangepast."]);
            exit;
        }
        maakOnbegaanbaar($backupDoel);
        $manifest[] = [
            'id' => $id,
            'actie' => 'kernbestand_backup',
            'type' => 'bestand',
            'origineel' => $pad, 'origineel_rel' => $relatief, 'opslag' => $backupDoel,
            'tijd' => date('Y-m-d H:i:s'),
        ];
        beheerBewaarJson($beheerManifest, $manifest);

        $geschreven = @file_put_contents($pad, $nieuweInhoud);
        if ($geschreven === false) {
            echo json_encode(['succes' => false, 'foutmelding' => "Backup van $relatief is gelukt, maar terugschrijven van de officiële inhoud is mislukt (bestandsrechten?). De originele inhoud staat nog gewoon op zijn plek."]);
            exit;
        }

        echo json_encode([
            'succes' => true,
            'melding' => "$relatief is vervangen door de officiële inhoud. De vorige versie is herstelbaar bewaard (zie het beheeroverzicht van deze site).",
            'naam' => $relatief,
        ]);
        exit;
    }

    // ---- QUARANTAINE / BLOKKEER / VERWIJDER (naar prullenbak) ----
    if (in_array($actie, ['quarantaine', 'blokkeer', 'verwijder'], true)) {
        $pad = veiligPad($_POST['pad'] ?? '', $startMap);
        $beheerReal = realpath($beheerMap);

        if ($pad === false) {
            // Onderscheid maken: valt dit pad legitiem binnen het (ruimere)
            // extra scanpad, maar simpelweg buiten de strikte website-
            // root? Dan een duidelijke, andere melding dan bij een echt
            // ongeldig/onbestaand pad - wijzigende acties blijven hier
            // bewust beperkt tot de website-root zelf.
            $valtBinnenExtraScanpad = veiligPadRuim($_POST['pad'] ?? '', $startMap, $extraScanRootAbsoluut) !== false;
            $foutmelding = $valtBinnenExtraScanpad
                ? 'Dit kan om veiligheidsredenen niet, gebruik daarvoor handmatig FTP.'
                : 'Dit bestand/deze map bestaat niet meer op deze locatie (of het pad klopt niet) - waarschijnlijk al verwijderd, hernoemd of verplaatst sinds de laatste scan. Herscan de site (knop bovenaan) om de lijst bij te werken.';
            echo json_encode(['succes' => false, 'foutmelding' => $foutmelding]);
            exit;
        }
        if ($beheerReal && strpos($pad, $beheerReal) === 0) {
            echo json_encode(['succes' => false, 'foutmelding' => 'Dit item staat al in de beheermap.']);
            exit;
        }

        $relatief = str_replace(realpath($startMap), '', $pad);
        $id = beheerNieuwId();
        $type = is_dir($pad) ? 'map' : 'bestand';

        if ($actie === 'blokkeer') {
            $doel = $pad . '.BLOCKED_' . $id;
            if (@rename($pad, $doel)) {
                maakOnbegaanbaar($doel);
                $manifest[] = [
                    'id' => $id, 'actie' => 'geblokkeerd', 'type' => $type,
                    'origineel' => $pad, 'origineel_rel' => $relatief, 'opslag' => $doel,
                    'tijd' => date('Y-m-d H:i:s'),
                ];
                beheerBewaarJson($beheerManifest, $manifest);
                echo json_encode(['succes' => true, 'melding' => "Geblokkeerd (herstelbaar): $relatief", 'naam' => $relatief]);
            } else {
                echo json_encode(['succes' => false, 'foutmelding' => "Blokkeren mislukt voor $relatief (bestandsrechten?)."]);
            }
            exit;
        }

        // quarantaine of verwijder (-> prullenbak)
        $doelMap = ($actie === 'quarantaine') ? $quarantaineMap : $prullenbakMap;
        $doel = $doelMap . '/' . $id . '__' . basename($pad);
        if (@rename($pad, $doel)) {
            maakOnbegaanbaar($doel);
            $entry = [
                'id' => $id,
                'actie' => ($actie === 'quarantaine') ? 'quarantaine' : 'prullenbak',
                'type' => $type,
                'origineel' => $pad, 'origineel_rel' => $relatief, 'opslag' => $doel,
                'tijd' => date('Y-m-d H:i:s'),
            ];
            if ($actie === 'verwijder') {
                $entry['verloopt'] = time() + ($prullenbakDagen * 86400);
            }
            $manifest[] = $entry;
            beheerBewaarJson($beheerManifest, $manifest);

            $label = ($actie === 'quarantaine')
                ? "In quarantaine geplaatst (herstelbaar): $relatief"
                : "Naar prullenbak verplaatst ($prullenbakDagen dagen herstelbaar): $relatief";
            echo json_encode(['succes' => true, 'melding' => $label, 'naam' => $relatief]);
        } else {
            echo json_encode(['succes' => false, 'foutmelding' => "Verplaatsen mislukt voor $relatief (bestandsrechten?)."]);
        }
        exit;
    }

    // ---- RECHTEN HERSTELLEN (naar het gebruikelijke 644 voor bestanden,
    // 755 voor mappen) ----
    if ($actie === 'rechten_herstellen') {
        $pad = veiligPad($_POST['pad'] ?? '', $startMap);

        if ($pad === false) {
            $valtBinnenExtraScanpad = veiligPadRuim($_POST['pad'] ?? '', $startMap, $extraScanRootAbsoluut) !== false;
            $foutmelding = $valtBinnenExtraScanpad
                ? 'Dit kan om veiligheidsredenen niet, gebruik daarvoor handmatig FTP.'
                : 'Dit bestand/deze map bestaat niet meer op deze locatie (of het pad klopt niet) - waarschijnlijk al verwijderd, hernoemd of verplaatst sinds de laatste scan. Herscan de site (knop bovenaan) om de lijst bij te werken.';
            echo json_encode(['succes' => false, 'foutmelding' => $foutmelding]);
            exit;
        }

        $isMap = is_dir($pad);
        $doelRechten = $isMap ? 0755 : 0644;
        $doelOctaalTekst = $isMap ? '755' : '644';

        $relatief = str_replace(realpath($startMap), '', $pad);
        $huidigeRechten = @fileperms($pad);

        if ($huidigeRechten === false) {
            echo json_encode(['succes' => false, 'foutmelding' => "Kon de huidige bestandsrechten van $relatief niet bepalen."]);
            exit;
        }

        $huidigOctaal = substr(sprintf('%o', $huidigeRechten), -3);

        if ($huidigOctaal === $doelOctaalTekst) {
            echo json_encode(['succes' => true, 'melding' => "$relatief stond al op $doelOctaalTekst - niets te doen.", 'naam' => $relatief]);
            exit;
        }

        if (@chmod($pad, $doelRechten)) {
            echo json_encode(['succes' => true, 'melding' => "Rechten van $relatief hersteld: $huidigOctaal → $doelOctaalTekst.", 'naam' => $relatief]);
        } else {
            echo json_encode(['succes' => false, 'foutmelding' => "Aanpassen van de rechten van $relatief (huidig: $huidigOctaal) is mislukt - vermoedelijk is dit " . ($isMap ? 'deze map' : 'dit bestand') . " niet eigendom van dit PHP-proces."]);
        }
        exit;
    }

    // ---- HERSTEL (op manifest-id) ----
    if ($actie === 'herstel') {
        $zoekId = $_POST['id'] ?? '';
        foreach ($manifest as $i => $entry) {
            if ($entry['id'] !== $zoekId) {
                continue;
            }
            if (empty($entry['opslag']) || !file_exists($entry['opslag'])) {
                unset($manifest[$i]);
                beheerBewaarJson($beheerManifest, array_values($manifest));
                echo json_encode(['succes' => false, 'foutmelding' => 'Opgeslagen item niet gevonden, manifest opgeschoond.']);
                exit;
            }

            if (($entry['actie'] ?? '') === 'kernbestand_backup') {
                maakWeerBegaanbaar($entry['opslag']);
                $backupInhoud = @file_get_contents($entry['opslag']);
                if ($backupInhoud === false) {
                    maakOnbegaanbaar($entry['opslag']);
                    echo json_encode(['succes' => false, 'foutmelding' => 'Kon de backup niet lezen.']);
                    exit;
                }
                if (@file_put_contents($entry['origineel'], $backupInhoud) === false) {
                    maakOnbegaanbaar($entry['opslag']);
                    echo json_encode(['succes' => false, 'foutmelding' => 'Terugschrijven van de backup is mislukt (bestandsrechten?).']);
                    exit;
                }
                @unlink($entry['opslag']);
                unset($manifest[$i]);
                beheerBewaarJson($beheerManifest, array_values($manifest));
                echo json_encode(['succes' => true, 'melding' => 'Hersteld: ' . $entry['origineel_rel'] . ' (de eerder vervangen inhoud staat er weer op.)']);
                exit;
            }

            if (file_exists($entry['origineel'])) {
                echo json_encode(['succes' => false, 'foutmelding' => 'Er staat al iets op de oorspronkelijke plek: ' . $entry['origineel_rel']]);
                exit;
            }
            $ouderMap = dirname($entry['origineel']);
            if (!is_dir($ouderMap)) {
                @mkdir($ouderMap, 0755, true);
            }
            maakWeerBegaanbaar($entry['opslag']);
            if (@rename($entry['opslag'], $entry['origineel'])) {
                maakWeerBegaanbaar($entry['origineel']);
                unset($manifest[$i]);
                beheerBewaarJson($beheerManifest, array_values($manifest));
                echo json_encode(['succes' => true, 'melding' => 'Hersteld: ' . $entry['origineel_rel'] . ' (staat nu weer actief op de site!)']);
            } else {
                maakOnbegaanbaar($entry['opslag']);
                echo json_encode(['succes' => false, 'foutmelding' => 'Herstellen mislukt (bestandsrechten?).']);
            }
            exit;
        }
        echo json_encode(['succes' => false, 'foutmelding' => 'Onbekend item.']);
        exit;
    }

    // ---- DEFINITIEF VERWIJDEREN (op manifest-id) ----
    if ($actie === 'definitief') {
        $zoekId = $_POST['id'] ?? '';
        foreach ($manifest as $i => $entry) {
            if ($entry['id'] !== $zoekId) {
                continue;
            }
            if (!empty($entry['opslag']) && file_exists($entry['opslag'])) {
                beheerVerwijderRecursief($entry['opslag']);
            }
            unset($manifest[$i]);
            beheerBewaarJson($beheerManifest, array_values($manifest));
            echo json_encode(['succes' => true, 'melding' => 'Definitief verwijderd: ' . $entry['origineel_rel']]);
            exit;
        }
        echo json_encode(['succes' => false, 'foutmelding' => 'Onbekend item.']);
        exit;
    }

    // ---- PRULLENBAK LEGEN ----
    if ($actie === 'prullenbak_legen') {
        $aantal = 0;
        foreach ($manifest as $i => $entry) {
            if (($entry['actie'] ?? '') !== 'prullenbak') {
                continue;
            }
            if (!empty($entry['opslag']) && file_exists($entry['opslag'])) {
                beheerVerwijderRecursief($entry['opslag']);
            }
            unset($manifest[$i]);
            $aantal++;
        }
        beheerBewaarJson($beheerManifest, array_values($manifest));
        echo json_encode(['succes' => true, 'melding' => "Prullenbak geleegd ($aantal item(en) definitief verwijderd)."]);
        exit;
    }

}

// Mappen op ROOT LEVEL die vertrouwd zijn
$vertrouwdeRootMappen = [
    'administrator',
    'api',
    'bin',
    'cache',
    'cgi-bin',
    'cli',
    'components',
    'files',
    'images',
    'includes',
    'language',
    'layouts',
    'libraries',
    'media',
    'modules',
    'plugins',
    'templates',
    'tmp',
    '_scan_beheer',
    'private_html', // standaardmap bij Vimexx (en vergelijkbare hostingpartijen), geen Joomla-onderdeel maar ook geen probleem
    'log', // bevat o.a. joomla-scheduler.php (Joomla's ingebouwde takenplanner) - legitiem, geen Joomla-kernonderdeel maar ook geen probleem
    'phocadownload', // standaard uploadmap van de Phoca Download-extensie (com_phocadownload), niet in de website-root zelf maar er wel naast
    'phocadownloadpap', // vergelijkbare, door Phoca Download aangemaakte map
    'phocacartattachment', // standaardmap van de Phoca Cart-extensie (com_phocacart, webshop), voor bijlagen
    'phocacartdownload', // standaardmap van Phoca Cart voor downloadbare productbestanden
    'phocacartdownloadpublic', // vergelijkbare, door Phoca Cart aangemaakte map voor publiek toegankelijke downloads
    'phocamapskml', // standaardmap van de Phoca Maps-extensie (com_phocamaps) voor KML-bestanden
    '.well-known', // standaard webmap voor domeinvalidatie (bijv. Let's Encrypt/ACME), hoort bij vrijwel elke moderne website
];

// Vertrouwde bestanden op root level
$vertrouwdeRootBestanden = [
    'index.php',
    'index.html',
    'configuration.php',
    'htaccess.txt',
    '.htaccess',
    '.htaccess.admintools',
    'robots.txt',
    'robots.txt.dist',
    'web.config',
    'web.config.txt',
    'LICENSE.txt',
    'README.txt',
    'README.md',
    'logo.png',
    'favicon.ico',
    '.user.ini',
];

// Scan-scripts zelf
$ignoreerBestanden = [
    'scan_verdacht.php',
    'scan_verdacht_v2.php',
    'scan_verdacht_v3.php',
    'scan_verdacht_v4.php',
    'scan_verdacht_v5.php',
    'scan_verdacht_v6.php',
    'scan_verdacht_v7.php',
    'scan_verdacht_v10.php',
    'scan_verdacht_v11.php',
    'scan-en-check-website.php',
    'scan_template.php',
    basename(__FILE__), // dekt ook een eventuele eigen, aangepaste bestandsnaam
];

$backdoorVondsten = [];
$rootLevelUnknown = [];
$htaccessVondsten = [];
$mogelijkLegitiem = [];

// ============================================================================
// BACKDOOR-DETECTIE
// ============================================================================

/**
 * Schat het risico (0-100) van een vondst in op basis van de reden-tekst -
 * wordt rechtstreeks in de scanuitvoer/payload meegegeven ("[risico=N]"),
 * zodat de monitor dit niet zelf hoeft te herberekenen en er een badge bij
 * kan tonen. Zie ook de identieke kopie in verdacht_functies.php (die dient
 * als terugval voor scanresultaten van vóór deze functionaliteit).
 */
function bepaalRisico(string $reden): int
{
    $mapping = [
        'ZEKER BACKDOOR'           => 100,
        'PURE BACKDOOR'            => 100,
        'ONE-LINER BACKDOOR'       => 95,
        'payload extraction'       => 85,
        'HIDDEN ENTRY POINT'       => 85,
        'UPLOAD BACKDOOR'          => 80,
        'LOADER PATROON'           => 80,
        'OBFUSCATED BACKDOOR'      => 90,
        'BACKDOOR PATROON'         => 90,
        'OBFUSCATED FUNCTION CALL' => 70,
        'KRITIEK'                  => 75,
        'LOS PHP-BESTAND IN VERDUBBELDE MAP' => 80,
        'Verdubbelde mapnaam'      => 65,
        'VERDACHT'                 => 55,
    ];

    foreach ($mapping as $sleutel => $score) {
        if (stripos($reden, $sleutel) !== false) {
            return $score;
        }
    }

    return 50;
}

/**
 * Joomla's echte kernbestanden (index.php, administrator/index.php,
 * api/index.php, includes/app.php) voeren NOOIT code uit vóórdat de
 * _JEXEC-bootstrap is gedefinieerd. Staat daar toch iets, dan is dat een
 * zeer sterk signaal van een "prepended payload" - het exacte patroon dat
 * bij echte Joomla-hacks wordt gebruikt (bv. code die zichzelf vóór de
 * originele bestandsinhoud plakt). Dit is, in tegenstelling tot de meeste
 * andere patronen hierboven, geen kans-inschatting maar een vrijwel
 * valse-positief-vrije test: een schoon kernbestand heeft hier simpelweg
 * nooit iets staan.
 */
/**
 * Leest configuration.php op precies dezelfde manier als Joomla zelf dat
 * doet (via de klasse JConfig), en zet op basis daarvan een eigen,
 * alleen-lezen databaseverbinding op. Wordt gebruikt voor de database-
 * gebaseerde controles hieronder (verdachte Super Users, ontmaskerings-
 * teksten in templatestijlen) - geen aparte inloggegevens nodig, en er
 * wordt nergens naar de database geschreven.
 */
function verbindMetJoomlaDatabase(string $startMap): ?array
{
    $configPad = $startMap . '/configuration.php';
    if (!is_readable($configPad)) {
        return null;
    }

    try {
        if (!class_exists('JConfig')) {
            require $configPad;
        }
        if (!class_exists('JConfig')) {
            return null;
        }
        $cfg = new JConfig();

        $host = $cfg->host;
        $poort = null;
        if (strpos($host, ':') !== false && substr_count($host, ':') === 1) {
            [$host, $poort] = explode(':', $host, 2);
        }

        $dsn = "mysql:host={$host}" . ($poort ? ";port={$poort}" : '') . ";dbname={$cfg->db};charset=utf8mb4";
        $pdo = new PDO($dsn, $cfg->user, $cfg->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        return ['pdo' => $pdo, 'prefix' => $cfg->dbprefix];
    } catch (\Throwable $e) {
        return null; // db-gebaseerde checks worden dan gewoon overgeslagen, de rest van de scan gaat door
    }
}

/**
 * Zoekt naar Super Users met een gebruikersnaam of e-maildomein dat
 * overeenkomt met bekende aanvallerspatronen - een veelgebruikte manier
 * voor een aanvaller om, na een eerste inbraak, zichzelf een permanente
 * eigen "achterdeur"-account te geven los van de gehackte bestanden.
 */
function scanRogueSuperUsers(?array $dbInfo, array &$vondsten): void
{
    if ($dbInfo === null) {
        return;
    }

    try {
        $pdo = $dbInfo['pdo'];
        $prefix = $dbInfo['prefix'];

        $stmt = $pdo->query(
            "SELECT u.id, u.name, u.username, u.email, u.registerDate
             FROM {$prefix}users u
             INNER JOIN {$prefix}user_usergroup_map m ON m.user_id = u.id
             WHERE m.group_id IN (
                 SELECT id FROM {$prefix}usergroups WHERE title IN ('Super Users', 'Super User')
             )"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
            $reden = null;
            if (stripos($rij['email'], 'secure.local') !== false) {
                $reden = 'e-maildomein "secure.local" (bekend aanvaller-kenmerk)';
            } elseif (preg_match('/webmanager\d+|codex|sppb/i', $rij['username'])) {
                $reden = 'gebruikersnaam komt overeen met een bekend aanvallerspatroon';
            }

            if ($reden !== null) {
                $vondsten[] = [
                    'naam' => 'Super User: ' . $rij['username'] . ' (' . $rij['email'] . ')',
                    'reden' => "VERDACHTE SUPER USER - {$reden}. Geregistreerd op {$rij['registerDate']}. Controleer via Joomla Beheerder → Gebruikers → Beheren, en verwijder het account als het niet van jou is.",
                    'risico' => 95,
                    'gewijzigd' => $rij['registerDate'],
                ];
            }
        }
    } catch (\Throwable $e) {
        // #__users/#__user_usergroup_map ontbreekt of query mislukte - niet fataal, gewoon overslaan
    }
}

/**
 * Zoekt naar ontmaskeringsteksten ("Hacked by", "Owned by", enz.) in de
 * parameters van templatestijlen - een teken dat een aanvaller de site
 * (deels) heeft gedefaced, ook als de rest van de site verder nog normaal
 * werkt.
 */
function scanTemplateDefacement(?array $dbInfo, array &$vondsten): void
{
    if ($dbInfo === null) {
        return;
    }

    try {
        $pdo = $dbInfo['pdo'];
        $prefix = $dbInfo['prefix'];

        $stmt = $pdo->query("SELECT id, template, title, params FROM {$prefix}template_styles");
        $patronen = [
            '/Hacked\s+by/i', '/Owned\s+by/i', '/Pwned\s+by/i', '/Defaced\s+by/i',
            '/H4cked/i', '/0wned/i', '/w4s\s+here/i', '/was\s+here/i',
            '/greetz\s+to/i', '/shell\s+by/i', '/r00ted/i',
        ];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
            foreach ($patronen as $patroon) {
                if (preg_match($patroon, (string) $rij['params'], $m)) {
                    $vondsten[] = [
                        'naam' => 'Templatestijl: ' . $rij['title'] . ' (' . $rij['template'] . ')',
                        'reden' => "MOGELIJKE DEFACEMENT - tekst \"{$m[0]}\" gevonden in de parameters van deze templatestijl. Controleer en herstel handmatig via Joomla Beheerder → Websites → Templates → Stijlen.",
                        'risico' => 90,
                        'gewijzigd' => date('Y-m-d H:i'),
                    ];
                    break;
                }
            }
        }
    } catch (\Throwable $e) {
        // #__template_styles ontbreekt of query mislukte - niet fataal
    }
}

/**
 * Kwaadaardige JCE-editorprofielen (tabel #__wf_profiles). Via het lek in JCE (CVE-2026-48907, juni 2026) konden
 * aanvallers zonder in te loggen een editorprofiel importeren dat het uploaden van PHP toestaat, en daarmee steeds
 * opnieuw een webshell neerzetten. Zo'n profiel staat in de database, niet in de bestanden: na het opruimen van de
 * bestanden en het bijwerken van JCE blijft het staan, en daarmee de ingang. Aangetroffen profiel (juni 2026):
 *   naam "J545316", ordering -99999 (altijd als eerste gekozen), types "1,8" (Public + Super Users),
 *   plugins browser/image/media/link/file, params {"browser":{"filetypes":"images=jpg,...;files=php,txt,gif",
 *   "upload":{"validate_mimetype":"0",...},"features":{"upload":1,...}}}.
 *
 * Signalen (per profiel samengevoegd tot één melding, risico = het hoogste):
 *  - een uitvoerbare extensie (php, phtml, phar ...) in een lijst met toegestane bestandstypen in de params - 100;
 *  - naam van de vorm J + cijfers, zoals bij de aanval - 95;
 *  - toegankelijk voor Public (1) of Guest (9) én een plugin waarmee bestanden te beheren of te uploaden zijn - 85;
 *  - een sterk negatieve volgorde (ordering -1000 of lager), zodat het profiel altijd voorgaat - 70;
 *  - controle op het bestandstype bij uploaden uitgezet (validate_mimetype 0): alleen meegenomen naast een ander
 *    signaal. Los is het een melding ter info (30): het wordt ook bewust uitgezet, bv. voor svg/webp.
 * Een profiel voor Public met alleen opmaakknoppen (bv. voor reacties van bezoekers) wordt dus niet gemeld.
 */
function scanJceProfielen(?array $dbInfo, array &$vondsten): void
{
    if ($dbInfo === null) {
        return;
    }

    try {
        $pdo = $dbInfo['pdo'];
        $prefix = $dbInfo['prefix'];
        $stmt = $pdo->query("SELECT * FROM {$prefix}wf_profiles");
        if ($stmt === false) {
            return;
        }
        $bestandsPlugins = ['browser', 'file', 'image', 'media', 'imgmanager', 'imgmanager_ext', 'mediamanager', 'filemanager', 'templatemanager'];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
            $naam = (string) ($rij['name'] ?? '');
            $params = (string) ($rij['params'] ?? '');
            $groepen = array_filter(array_map('trim', explode(',', (string) ($rij['types'] ?? ''))), 'strlen');
            $plugins = array_filter(array_map('trim', explode(',', strtolower((string) ($rij['plugins'] ?? '')))), 'strlen');
            $signalen = [];
            $risico = 0;

            if (preg_match('/(?:^|[=,;:"\s])(php[0-9s]?|phtml|phar|pht|shtml|cgi)(?=\s*(?:[,;"]|$))/i', $params, $m, PREG_OFFSET_CAPTURE)) {
                // Stukje van de params rond de treffer meegeven, zodat te zien is in welke instelling het staat.
                $begin = max(0, $m[1][1] - 60);
                $context = preg_replace('/\s+/', ' ', substr($params, $begin, 100));
                $signalen[] = 'staat het uploaden van "' . strtolower($m[1][0]) . '"-bestanden toe - ZEKER BACKDOOR (ingang voor webshells) [in de '
                    . 'params: …' . $context . '…]';
                $risico = max($risico, 100);
            }
            if (preg_match('/^J\d{4,}$/', $naam)) {
                $signalen[] = 'naam van dezelfde vorm als bij de aanval op JCE (J + cijfers)';
                $risico = max($risico, 95);
            }
            $publiek = array_intersect($groepen, ['1', '9']);
            $metBestanden = array_intersect($plugins, $bestandsPlugins);
            if (!empty($publiek) && !empty($metBestanden)) {
                $signalen[] = 'toegankelijk zonder in te loggen (gebruikersgroep ' . implode('/', array_map(function ($g) {
                    return $g === '1' ? 'Public' : 'Guest';
                }, $publiek)) . ') met bestandsbeheer (' . implode(', ', $metBestanden) . ')';
                $risico = max($risico, 85);
            }
            // Zwak signaal: wordt ook bewust uitgezet (bv. om svg/webp te kunnen uploaden). Alleen meetellen naast een
            // ander signaal; los levert het een melding ter info op (zie hieronder).
            $mimetypeUit = (bool) preg_match('/"validate_mimetype"\s*:\s*"?0"?/', $params);
            if ((int) ($rij['ordering'] ?? 0) <= -1000) {
                $signalen[] = 'volgorde ' . (int) $rij['ordering'] . ' (gaat altijd voor alle andere profielen)';
                $risico = max($risico, 70);
            }

            if (empty($signalen)) {
                if ($mimetypeUit) {
                    $vondsten[] = [
                        'naam' => 'JCE-profiel: ' . $naam . ' (id ' . (int) ($rij['id'] ?? 0) . (empty($rij['published']) ? ', niet gepubliceerd' : '') . ')',
                        'reden' => 'TER INFO: in dit JCE-profiel staat de controle op het bestandstype bij uploaden uit (validate_mimetype). '
                            . 'Wordt vaak bewust uitgezet, bv. voor svg- of webp-bestanden; verder niets verdachts aan dit profiel. '
                            . 'Bewust zo ingesteld? Dan kan deze melding vertrouwd worden.',
                        'risico' => 30,
                        'gewijzigd' => date('Y-m-d H:i'),
                    ];
                }
                continue;
            }
            if ($mimetypeUit) {
                $signalen[] = 'controle op het bestandstype bij uploaden uitgezet';
            }
            $vondsten[] = [
                'naam' => 'JCE-profiel: ' . $naam . ' (id ' . (int) ($rij['id'] ?? 0) . (empty($rij['published']) ? ', niet gepubliceerd' : '') . ')',
                'reden' => 'KWAADAARDIG JCE-EDITORPROFIEL? Dit profiel ' . implode('; ', $signalen) . '. Via het lek in JCE (juni 2026) zetten '
                    . 'aanvallers zo\'n profiel in de database; het blijft staan na het opruimen van de bestanden en het bijwerken van JCE. '
                    . 'Niet zelf aangemaakt? Verwijderen via Componenten → JCE Editor → Profielen, en daarna images/ en tmp/ nalopen op PHP-bestanden.',
                'risico' => $risico,
                'gewijzigd' => date('Y-m-d H:i'),
            ];
        }
    } catch (\Throwable $e) {
        // #__wf_profiles ontbreekt (JCE niet geïnstalleerd) of query mislukte - niet fataal
    }
}

function checkKernIntegriteit(string $inhoud): ?string
{
    $openTagPos = stripos($inhoud, '<?php');
    if ($openTagPos === false) {
        return null;
    }

    $bootstrapPatroon = '/(?:\\\\?\bdefine\s*\(\s*[\'"]_JEXEC[\'"]\s*,\s*1\s*\)|\bconst\s+_JEXEC\s*=\s*1)\s*;/i';
    if (!preg_match($bootstrapPatroon, $inhoud, $m, PREG_OFFSET_CAPTURE)) {
        return null; // geen bootstrap-regel gevonden - waarschijnlijk geen (recent) kernbestand, niets te controleren
    }

    $prefix = substr($inhoud, $openTagPos + 5, $m[0][1] - ($openTagPos + 5));

    $verdachtePatronen = [
        'stream-wrapper-verwijzing (zip://, phar://, enz.)' => '/(zip|phar|compress\.zlib|compress\.bzip2|data):\/\//i',
        'numerieke byte-array (chr()-decodering)' => '/array\s*\(\s*(\d{2,3}\s*,\s*){6,}\d{2,3}\s*\)/i',
        'eval()' => '/\beval\s*\(/i',
        'base64_decode()' => '/base64_decode\s*\(/i',
        'assert()' => '/\bassert\s*\(/i',
        'shell-/procesuitvoeringsfunctie' => '/\b(system|exec|shell_exec|passthru|proc_open)\s*\(/i',
    ];

    foreach ($verdachtePatronen as $label => $patroon) {
        if (preg_match($patroon, $prefix)) {
            $voorbeeld = trim(preg_replace('/\s+/', ' ', $prefix));
            $voorbeeld = strlen($voorbeeld) > 160 ? substr($voorbeeld, 0, 160) . '…' : $voorbeeld;
            return "KERNBESTAND GECOMPROMITTEERD - code wordt uitgevoerd vóór Joomla's _JEXEC-bootstrap ({$label}). Dit betekent dat de site NU actief is besmet, bij elke paginaweergave. Fragment: {$voorbeeld}";
        }
    }

    return null;
}

/**
 * Herkent de "anti-spam e-mailencoder": PHP-code die een e-mailadres tijdens
 * de uitvoering zelf omzet naar %XX-tekens en dat als document.write(unescape(...))
 * naar de browser stuurt, zodat spam-harvesters het adres niet in de bron zien.
 * Standaardtechniek in template-engines en Composer-libraries (Smarty's
 * {mailto}, en soortgelijke helpers in andere libraries).
 *
 * Dit is een POSITIEVE herkenning op inhoud - geen uitsluiting op pad of
 * bestandsnaam. Een bestand dat hieraan niet voldoet wordt gewoon gemeld, en
 * een aanvaller kan er dus geen blinde vlek mee creëren door een bestand
 * onder een bekend pad neer te zetten: de inhoud moet zelf aantoonbaar de
 * onschuldige vorm hebben. PATROON 20 blijft daardoor voor élke andere vorm
 * van document.write(unescape(...)) volledig actief.
 *
 * Alle vier voorwaarden moeten kloppen (anders: false = gewoon melden):
 *  1. Elke document.write(unescape(...))-aanroep krijgt als argument een door
 *     PHP zelf ingevoegde variabele (bv. '...unescape(\'' . $js_encode . '\')')
 *     - dus geen letterlijke, vooraf versleutelde payload in de bron.
 *  2. Die variabele wordt in hetzelfde bestand opgebouwd door zelf %XX-tekens
 *     te genereren ($var .= '%' . bin2hex(...) of dechex(...)) - precies wat
 *     een encoder doet, en niet wat een payload-houder doet.
 *  3. Nergens in het bestand staat een aaneengesloten reeks van 8+ letterlijke
 *     %XX-/%uXXXX-tekens (kenmerk van een ingebakken injectie-payload).
 *  4. Het bestand leest geen $_GET/$_POST/$_REQUEST/$_COOKIE en bevat geen
 *     eval()/assert()/base64_decode()/gzinflate()/gzuncompress()/str_rot13()
 *     - de routes waarlangs bezoekersinvoer of verstopte code in zo'n
 *     variabele zou kunnen belanden.
 */
function isPhpZijdigeUnescapeEncoder(string $inhoud): bool
{
    $aantalAanroepen = preg_match_all('/document\.write\s*\(\s*unescape\s*\(/i', $inhoud);
    if ($aantalAanroepen === 0) {
        return false;
    }

    // Voorwaarde 1: elk argument is een door PHP ingevoegde variabele (niet
    // beginnend met "_", dus nooit $_GET e.d. / $GLOBALS).
    $aantalIngevoegd = preg_match_all(
        '/document\.write\s*\(\s*unescape\s*\(\s*\\\\?[\'"](?:\s*[\'"])?\s*(?:\.\s*)?\{?\$([a-z]\w*)/i',
        $inhoud,
        $treffers
    );
    if ($aantalIngevoegd !== $aantalAanroepen) {
        return false;
    }

    // Voorwaarde 2: elke ingevoegde variabele wordt door dit bestand zelf als %XX-reeks opgebouwd.
    foreach (array_unique($treffers[1]) as $variabele) {
        $encoderPatroon = '/\$' . preg_quote($variabele, '/') . '\s*\.=\s*[\'"]%[\'"]\s*\.\s*(?:bin2hex|dechex)\s*\(/i';
        if (!preg_match($encoderPatroon, $inhoud)) {
            return false;
        }
    }

    // Voorwaarde 3: geen ingebakken, vooraf versleutelde payload.
    if (preg_match('/(?:%(?:u[0-9a-f]{4}|[0-9a-f]{2})){8,}/i', $inhoud)) {
        return false;
    }

    // Voorwaarde 4: geen bezoekersinvoer en geen verstopte/uitvoerbare code.
    if (preg_match('/\$_(?:GET|POST|REQUEST|COOKIE)\b/i', $inhoud)
        || preg_match('/\b(?:eval|assert|base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(/i', $inhoud)) {
        return false;
    }

    return true;
}

/**
 * Geeft de PHP-code terug ZONDER commentaar (// # en /* *\/ /** *\/), zodat een patroon dat op een uitvoerbare
 * CONSTRUCTIE zoekt (bv. een aanroep van create_function()) niet aanslaat op een woord in een opmerking.
 * Voorbeelden uit de praktijk: Smarty's modifier.capitalize.php noemt create_function() alleen in een
 * bugnotitie in de commentaarkop, en phpQuery beschrijft in een docblock "$_SERVER['HTTP_HOST'] (if any)" -
 * beide zijn daardoor als backdoor gemeld.
 *
 * Veilig tegen omzeiling: commentaar wordt nooit uitgevoerd, dus een aanvaller kan er geen werkende code in
 * verstoppen; er wordt gesplitst met PHP's eigen tokenizer (dus precies zoals PHP zelf commentaar herkent,
 * ook rond "?>" en in strings/heredocs). Alleen het commentaar zelf verdwijnt: strings, inline HTML en code
 * blijven staan. Is de tokenizer-extensie niet beschikbaar, dan komt de oorspronkelijke tekst ongewijzigd
 * terug (dan gedraagt de scan zich als voorheen).
 */
/**
 * Voegt meldingen over HETZELFDE bestand samen tot één vondst. Meerdere onafhankelijke controles kunnen hetzelfde
 * bestand melden: een inhoudspatroon (backdoor-lijst, naam "/index.php"), de cloaking-controle op kernbestanden
 * (root-level lijst, naam "index.php", zonder slash) en checkKernIntegriteit(). Dat gaf drie rijen voor één bestand
 * (metius.nl, index.php), waarbij een actie op de ene rij de andere niet meenam.
 *  - dubbele backdoor-vondsten met dezelfde (genormaliseerde) naam: één rij, alle redenen achter elkaar, hoogste risico;
 *  - een root-level "bestand"-melding over een bestand dat al als backdoor is gemeld: de reden gaat naar die vondst.
 * Een root-level melding over een bestand dat verder nergens is gemeld (bv. alleen de cloaking-controle) blijft staan.
 */
function normaliseerVondstNaam(string $naam): string
{
    return '/' . ltrim(str_replace('\\', '/', $naam), '/');
}

function voegDubbeleVondstenSamen(array &$backdoorVondsten, array &$rootLevelUnknown): void
{
    $uniek = [];
    $positie = [];
    foreach ($backdoorVondsten as $vondst) {
        $sleutel = normaliseerVondstNaam((string) ($vondst['naam'] ?? ''));
        if (!isset($positie[$sleutel])) {
            $positie[$sleutel] = count($uniek);
            $uniek[] = $vondst;
            continue;
        }
        $i = $positie[$sleutel];
        if (strpos((string) $uniek[$i]['reden'], (string) $vondst['reden']) === false) {
            $uniek[$i]['reden'] .= ' || ' . $vondst['reden'];
        }
        $uniek[$i]['risico'] = max((int) ($uniek[$i]['risico'] ?? 0), (int) ($vondst['risico'] ?? 0));
    }

    $overig = [];
    foreach ($rootLevelUnknown as $melding) {
        $sleutel = normaliseerVondstNaam((string) ($melding['naam'] ?? ''));
        if (($melding['type'] ?? '') === 'bestand' && isset($positie[$sleutel])) {
            $i = $positie[$sleutel];
            $extra = (string) ($melding['reden_override'] ?? '');
            if ($extra !== '' && strpos((string) $uniek[$i]['reden'], $extra) === false) {
                $uniek[$i]['reden'] .= ' || ' . $extra;
            }
            $uniek[$i]['risico'] = max((int) ($uniek[$i]['risico'] ?? 0), (int) ($melding['risico'] ?? 0));
            continue;
        }
        $overig[] = $melding;
    }

    $backdoorVondsten = $uniek;
    $rootLevelUnknown = $overig;
}

/**
 * Geeft elke vondst die over één los bestand gaat een inhoud-vingerafdruk mee ('inhoud_hash': de eerste 32
 * hexadecimale tekens van de sha256 van het bestand). De monitor herkent het bestand daarmee bij een volgende
 * scan aan zijn INHOUD in plaats van aan zijn wijzigingsdatum.
 *
 * Waarom: sommige programma's schrijven hun eigen bestanden regelmatig opnieuw weg met exact dezelfde inhoud
 * (bijvoorbeeld als zelfherstel). De wijzigingsdatum verspringt dan bij elke keer, terwijl er inhoudelijk niets
 * verandert - met als gevolg dat een bestand dat al beoordeeld en vertrouwd was, bij elke scan opnieuw als
 * "nieuw" werd gemeld. Andersom is de datum ook eenvoudig terug te zetten na een echte wijziging; de inhoud niet.
 *
 * Bewust één centrale stap vlak voor het versturen, in plaats van op elke plek waar een vondst wordt aangemaakt:
 * zo geldt dit vanzelf voor alle bestaande én toekomstige soorten vondsten, zonder dat er een lijst van
 * bestandsnamen, mappen of programma's voor hoeft te worden bijgehouden.
 *
 * Geen vingerafdruk (de monitor valt dan terug op de wijzigingsdatum, zoals voorheen) bij:
 *  - mappen, verzamelmeldingen en database-vondsten: daar is geen "ene" bestandsinhoud;
 *  - bestanden die niet leesbaar zijn;
 *  - bestanden groter dan $maxBytes (denk aan een back-uparchief in de root): die bij elke scan volledig inlezen
 *    kost te veel tijd;
 *  - alles na de eerste $maxBestanden bestanden, als noodrem bij een uitzonderlijk groot aantal vondsten.
 */
function voegInhoudVingerafdrukkenToe(array &$vondsten, int &$aantalGedaan, int $maxBestanden = 2000, int $maxBytes = 16777216): void
{
    foreach ($vondsten as &$vondst) {
        if ($aantalGedaan >= $maxBestanden) {
            break;
        }

        $pad = $vondst['bestandspad'] ?? ($vondst['pad'] ?? null);
        if (!is_string($pad) || $pad === '' || !@is_file($pad) || !@is_readable($pad)) {
            continue;
        }

        $grootte = @filesize($pad);
        if ($grootte === false || $grootte > $maxBytes) {
            continue;
        }

        $sha256 = @hash_file('sha256', $pad);
        if (!is_string($sha256) || strlen($sha256) !== 64) {
            continue;
        }

        $vondst['inhoud_hash'] = substr($sha256, 0, 32);
        $aantalGedaan++;
    }
    unset($vondst);
}

/**
 * Splitst PHP-code op in aparte "scopes": de body van elke functie/methode/closure als los blok,
 * plus de rest (buiten elke functie) als laatste blok. Gebruikt om detecteerEvalOpVerzoekinvoer()
 * per functie te laten kijken i.p.v. over het hele bestand heen - anders wordt een variabele die in
 * functie A toevallig dezelfde naam heeft als een variabele in functie B (bijv. de veelgebruikte naam
 * $value) tussen die twee functies "besmet", ook al hebben ze niets met elkaar te maken. Zonder
 * tokenizer: het hele bestand als één blok (oud gedrag).
 *
 * @return string[] minstens 1 blok
 */
function splitsInFunctieBlokken(string $inhoud): array
{
    // Zie verwijderPhpCommentaar(): boven 1 MB geen tokenizer (geheugen).
    if (!function_exists('token_get_all') || strlen($inhoud) > 1024 * 1024) {
        return [$inhoud];
    }

    $tokens = @token_get_all($inhoud);
    $n = count($tokens);
    $blokken = [];
    $globaal = '';

    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        if (is_array($tok) && $tok[0] === T_FUNCTION) {
            // vind de '{' die de functiebody opent (of ';' bij een abstract/interface-methode zonder body)
            $j = $i + 1;
            $braceStart = null;
            while ($j < $n) {
                if ($tokens[$j] === '{') {
                    $braceStart = $j;
                    break;
                }
                if ($tokens[$j] === ';') {
                    break;
                }
                $j++;
            }
            if ($braceStart === null) {
                $globaal .= is_array($tok) ? $tok[1] : $tok;
                continue;
            }
            // 'function naam(...)...' zelf (parameters/return-type) hoort niet écht tot de body,
            // maar kan wel meegeteld worden bij "globaal" voor de zekerheid (kost niets, params bevatten
            // zelden request-invoer of eval)
            for ($k = $i; $k < $braceStart; $k++) {
                $globaal .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            }
            // matchende '}' zoeken op accolade-diepte
            $diepte = 0;
            $body = '';
            $eind = $braceStart;
            for ($k = $braceStart; $k < $n; $k++) {
                $t = $tokens[$k];
                $tekst = is_array($t) ? $t[1] : $t;
                if ($t === '{') {
                    $diepte++;
                } elseif ($t === '}') {
                    $diepte--;
                }
                $body .= $tekst;
                if ($diepte === 0) {
                    $eind = $k;
                    break;
                }
            }
            $blokken[] = $body;
            $i = $eind;
            continue;
        }
        $globaal .= is_array($tok) ? $tok[1] : $tok;
    }

    $blokken[] = $globaal;

    return $blokken;
}

/**
 * Detecteert eval()/assert() die code uitvoert die uit het verzoek komt ($_REQUEST/$_POST/$_GET/$_COOKIE) - direct,
 * of via tussenvariabelen (bv. $a = $_REQUEST["x"]; $a = ontsleutel($a, $sleutel); eval($a);). Dat is een
 * "remote code execution"-achterdeur: iedereen die de URL kent, kan willekeurige PHP laten uitvoeren.
 *
 * Bestaande patronen zochten naar vaste vormen (eval(base64_decode(...)), een specifieke XOR-lus). Deze controle
 * volgt in plaats daarvan de gegevensstroom: welke variabelen worden (indirect) uit het verzoek gevuld, en wordt zo'n
 * variabele aan eval()/assert() gegeven? Een "versleutel"-stap ertussen (bv. tweemaal XOR met dezelfde sleutel, wat de
 * invoer gewoon teruggeeft) helpt de aanvaller dan niet meer. Gevonden bij metius.nl (september 2026):
 * administrator/modules/mod_version/mod_version/index.php, met ?jack=<php-code>, ontsnapte aan alle inhoudspatronen.
 *
 * Commentaar wordt genegeerd (zie verwijderPhpCommentaar()). Bewust conservatief: alleen variabelen die daadwerkelijk aan
 * eval()/assert() worden doorgegeven, en alleen invoer uit de vier verzoek-superglobals.
 *
 * BELANGRIJK: de gegevensstroom wordt per FUNCTIE gevolgd (splitsInFunctieBlokken()), niet over het hele bestand
 * heen. Reden: bij een eerdere, bestandsbrede versie werd bijv. RSForm! (com_rsform/helpers/rsform.php,
 * controller.php) ten onrechte gemeld - de veelgebruikte parametervariabele $value wordt in de ene, geheel
 * losstaande functie (formulierverwerking) gevuld vanuit $_POST, en in een compleet andere functie (het
 * uitvoeren van een door de sitebeheerder zelf ingevoerde PHP-validatiesnippet, uit de database) toevallig ook
 * $value genoemd en aan eval() gegeven - twee ongerelateerde variabelen met dezelfde naam, geen echte
 * gegevensstroom. Per-functie scoping lost dit op zonder de echte detectie (alles binnen één functie, zoals bij
 * mod_version) te verzwakken.
 */
function detecteerEvalOpVerzoekinvoer(string $inhoud): ?string
{
    // Goedkoop voorfilter: zonder eval/assert én een verzoek-superglobal is er niets te volgen.
    if (!preg_match('/\b(?:eval|assert)\s*\(/i', $inhoud) || !preg_match('/\$_(?:REQUEST|POST|GET|COOKIE)\b/i', $inhoud)) {
        return null;
    }

    $code = verwijderPhpCommentaar($inhoud);
    $bron = '\$_(?:REQUEST|POST|GET|COOKIE)\b';

    $melding = 'EVAL OP VERZOEKINVOER - eval()/assert() voert code uit die (direct, of via tussenvariabelen en een "versleutel"-stap) uit '
        . '$_REQUEST/$_POST/$_GET/$_COOKIE komt: iedereen die de URL kent kan willekeurige PHP-code laten uitvoeren, ZEKER BACKDOOR';

    foreach (splitsInFunctieBlokken($code) as $blok) {
        // Ook hier eerst het goedkope voorfilter, nu per blok: de meeste blokken bevatten geen eval/assert.
        if (!preg_match('/\b(?:eval|assert)\s*\(/i', $blok)) {
            continue;
        }

        // 1. Rechtstreeks: eval( ... $_POST[...] ... ) binnen één opdracht.
        if (preg_match('/\b(?:eval|assert)\s*\(\s*@?[^;]{0,200}?' . $bron . '/i', $blok)) {
            return $melding;
        }

        // 2. Via variabelen: eerst alles verzamelen wat (indirect) uit het verzoek komt - BINNEN DIT BLOK.
        $besmet = [];
        if (preg_match_all('/foreach\s*\(\s*' . $bron . '\s+as\s+(?:\$\w+\s*=>\s*)?\$(\w+)/i', $blok, $lussen)) {
            foreach ($lussen[1] as $naam) {
                $besmet[$naam] = true;
            }
        }
        preg_match_all('/\$(\w+)\s*\.?=(?!=)([^;]*);/s', $blok, $toewijzingen, PREG_SET_ORDER);
        for ($ronde = 0; $ronde < 8; $ronde++) {
            $veranderd = false;
            foreach ($toewijzingen as $t) {
                $naam = $t[1];
                if (isset($besmet[$naam])) {
                    continue;
                }
                $isBesmet = (bool) preg_match('/' . $bron . '/i', $t[2]);
                if (!$isBesmet && preg_match_all('/\$(\w+)/', $t[2], $gebruikt)) {
                    foreach ($gebruikt[1] as $gebruiktNaam) {
                        if (isset($besmet[$gebruiktNaam])) {
                            $isBesmet = true;
                            break;
                        }
                    }
                }
                if ($isBesmet) {
                    $besmet[$naam] = true;
                    $veranderd = true;
                }
            }
            if (!$veranderd) {
                break;
            }
        }

        // 3. Wordt zo'n variabele aan eval()/assert() gegeven? Let op: eval($obj->property) telt hier BEWUST
        // niet mee, ook als $obj besmet is - (?!\s*->) na de variabelenaam. Anders wordt "de eigenschap van een
        // object" verward met "de variabele zelf": bij RSForm! (com_rsform/controller.php, ajaxValidate())
        // wordt $form (via $formId, via $post) uiteindelijk afgeleid van verzoekgegevens, maar wat er echt naar
        // eval() gaat is $form->ScriptProcess - een database-veld (het door de sitebeheerder zelf ingevoerde
        // PHP-validatiescript), geselecteerd via het formulier-ID, niet de request-tekst zelf. $formId bepaalt
        // alleen WELK al bestaand, door de beheerder geschreven script wordt uitgevoerd, niet de inhoud ervan.
        // eval($var['sleutel']) (array-toegang) blijft wel gewoon meetellen - alleen "->eigenschap" wordt
        // uitgesloten.
        if ($besmet && preg_match_all('/\b(?:eval|assert)\s*\(\s*@?\s*\$(\w+)(?!\s*->)/i', $blok, $aanroepen)) {
            foreach ($aanroepen[1] as $naam) {
                if (isset($besmet[$naam])) {
                    return $melding;
                }
            }
        }
    }

    return null;
}

/**
 * Geeft de PHP-code terug zonder commentaar, maar MET behoud van alle regeleinden, zodat regelnummers overeen
 * blijven komen met het oorspronkelijke bestand (zie bepaalVerdachteRegels()). Zonder tokenizer: ongewijzigd.
 */
function maskeerPhpCommentaar(string $inhoud): string
{
    // Zie verwijderPhpCommentaar(): boven 1 MB geen tokenizer (geheugen).
    if (!function_exists('token_get_all') || strlen($inhoud) > 1024 * 1024) {
        return $inhoud;
    }

    $uit = '';
    foreach (@token_get_all($inhoud) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $uit .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $uit .= $token[1];
        } else {
            $uit .= $token;
        }
    }

    return $uit;
}

/**
 * Bepaalt welke REGELS van een bestand opvallen en legt per regel in gewoon Nederlands uit waarom. Bedoeld voor de
 * "Bekijk"-weergave op de monitor, zodat ook iemand zonder PHP-kennis ziet waar in de code de achterdeur zit.
 *
 * Twee niveaus: "hoog" (de kern van een achterdeur: code uitvoeren, een opdracht op de server draaien, een geüpload
 * bestand opslaan, en de regels waarlangs invoer van de bezoeker bij zo'n eval() terechtkomt) en "letop" (een
 * aanwijzing die op zichzelf ook in gewone code voorkomt: invoer van de bezoeker lezen, tekst omzetten, gegevens bij een
 * andere server ophalen). Dit is een automatische aanwijzing en geen oordeel: legitieme code kan ook markeringen krijgen.
 *
 * @return array<int, array{regel:int, ernst:string, uitleg:string}> op regelnummer gesorteerd, hoogstens 300
 */
function bepaalVerdachteRegels(string $inhoud): array
{
    if (strpos($inhoud, '<?') === false) {
        return [];
    }

    $code = maskeerPhpCommentaar($inhoud);
    $bron = '\$_(?:REQUEST|POST|GET|COOKIE)\b';
    $markeringen = [];

    $markeer = function (int $regel, string $ernst, string $uitleg) use (&$markeringen) {
        if (!isset($markeringen[$regel])) {
            $markeringen[$regel] = ['regel' => $regel, 'ernst' => $ernst, 'uitleg' => $uitleg];
            return;
        }
        if ($ernst === 'hoog') {
            $markeringen[$regel]['ernst'] = 'hoog';
        }
        if (strpos($markeringen[$regel]['uitleg'], $uitleg) === false && strlen($markeringen[$regel]['uitleg']) < 420) {
            $markeringen[$regel]['uitleg'] .= ' ' . $uitleg;
        }
    };

    // ---- 1. Per regel: constructies die bij achterdeuren horen.
    $regelRegels = [
        ['/\beval\s*\(/i', 'hoog', 'eval() voert tekst uit als PHP-code. Vrijwel altijd een teken van een achterdeur.'],
        ['/\bassert\s*\(\s*[@$]/i', 'hoog', 'assert() met een variabele kan, net als eval(), tekst als code uitvoeren.'],
        ['/\b(?:system|exec|shell_exec|passthru|popen|proc_open|pcntl_exec)\s*\(/i', 'hoog', 'Voert een opdracht uit op de server zelf.'],
        ['/\bmove_uploaded_file\s*\(/i', 'hoog', 'Slaat een door de bezoeker geüpload bestand op de server op.'],
        ['/\bfile_put_contents\s*\([^;]{0,200}' . $bron . '/i', 'hoog', 'Schrijft gegevens van de bezoeker naar een bestand: zo kan een aanvaller zelf bestanden aanmaken of aanpassen.'],
        ['/\b(?:include|require)(?:_once)?\s*\(?\s*' . $bron . '/i', 'hoog', 'Laadt een bestand dat de bezoeker zelf opgeeft.'],
        ['/\bmd5\s*\(\s*\$_(?:REQUEST|POST|GET)/i', 'hoog', 'Controleert een wachtwoord dat de bezoeker meestuurt: een verborgen "inlog" voor een aanvaller.'],
        ['/NOPQRSTUVWXYZABCDEFGHIJKLM/', 'hoog', 'ROT13-tabel: wordt gebruikt om een adres of tekst onleesbaar te maken.'],
        ['/\b(?:file_put_contents|fopen)\s*\(\s*\$\w+/i', 'letop', 'Schrijft naar een bestand waarvan de naam in een variabele staat (vaak door de bezoeker bepaald).'],
        ['/\b(?:base64_decode|gzinflate|gzuncompress|str_rot13|convert_uudecode)\s*\(/i', 'letop', 'Zet verborgen (versleutelde of samengeperste) tekst weer om. Wordt vaak gebruikt om schadelijke code te verstoppen.'],
        ['/\b(?:curl_exec|fsockopen)\s*\(|\bfile_get_contents\s*\(\s*[\'"]?https?:/i', 'letop', 'Haalt gegevens op bij een andere server.'],
        ['/' . $bron . '/i', 'letop', 'Leest gegevens die de bezoeker meestuurt. Een aanvaller kan hiermee opdrachten geven.'],
        ['/\$\$\w+\s*\(/', 'letop', 'Roept een functie aan waarvan de naam in een variabele staat. Dat verbergt wat er gebeurt.'],
        ['/\bcreate_function\s*\(/i', 'letop', 'Maakt een functie van tekst (een oude manier om code uit tekst uit te voeren).'],
        ['/document\.write\s*\(\s*unescape/i', 'letop', 'Schrijft (verborgen) JavaScript naar de pagina. Bekend van spam-injecties, maar ook van e-mailverbergers.'],
        ['/googlebot|bingbot/i', 'letop', 'Kijkt of de bezoeker een zoekmachine is. Bekend van "cloaking": zoekmachines iets anders tonen dan mensen.'],
        ['/\bgoto\s+[A-Za-z_]\w*\s*;/', 'letop', 'goto-sprong: wordt in achterdeuren gebruikt om code op te knippen en onleesbaar te maken.'],
        ['/(?:compress\.zlib|compress\.bzip2|phar|zip):\/\//i', 'hoog', 'Laadt een (gecomprimeerd) bestand via een stream-wrapper: zo wordt verstopte code uit een "onschuldig" bestand uitgevoerd.'],
        ['/new\s+class\s*\(\s*[\'"]/i', 'letop', 'Anonieme klasse met een tekst als argument: bekende vorm van een lader die een verstopt bestand includet.'],
    ];
    foreach (explode("\n", $code) as $i => $tekst) {
        if (trim($tekst) === '') {
            continue;
        }
        foreach ($regelRegels as $r) {
            if (preg_match($r[0], $tekst)) {
                $markeer($i + 1, $r[1], $r[2]);
            }
        }
    }

    // ---- 2. De gegevensstroom: hoe komt invoer van de bezoeker bij een eval()/assert() terecht?
    $regelVan = function (int $offset) use ($code) {
        return substr_count($code, "\n", 0, $offset) + 1;
    };
    $toewijzingen = [];
    if (preg_match_all('/\$(\w+)\s*\.?=(?!=)([^;]*);/s', $code, $t, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($t as $x) {
            $toewijzingen[] = ['naam' => $x[1][0], 'rhs' => $x[2][0], 'regel' => $regelVan($x[0][1])];
        }
    }
    $besmet = [];
    $lusRegel = [];
    if (preg_match_all('/foreach\s*\(\s*' . $bron . '\s+as\s+(?:\$\w+\s*=>\s*)?\$(\w+)/i', $code, $l, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($l as $x) {
            $besmet[$x[1][0]] = true;
            $lusRegel[$x[1][0]] = $regelVan($x[0][1]);
        }
    }
    for ($ronde = 0; $ronde < 8; $ronde++) {
        $veranderd = false;
        foreach ($toewijzingen as $a) {
            if (isset($besmet[$a['naam']])) {
                continue;
            }
            $isBesmet = (bool) preg_match('/' . $bron . '/i', $a['rhs']);
            if (!$isBesmet && preg_match_all('/\$(\w+)/', $a['rhs'], $gebruikt)) {
                foreach ($gebruikt[1] as $g) {
                    if (isset($besmet[$g])) {
                        $isBesmet = true;
                        break;
                    }
                }
            }
            if ($isBesmet) {
                $besmet[$a['naam']] = true;
                $veranderd = true;
            }
        }
        if (!$veranderd) {
            break;
        }
    }
    if ($besmet && preg_match_all('/\b(?:eval|assert)\s*\(\s*@?\s*\$(\w+)/i', $code, $ev, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        $werk = [];
        foreach ($ev as $x) {
            $naam = $x[1][0];
            if (!isset($besmet[$naam])) {
                continue;
            }
            $markeer($regelVan($x[0][1]), 'hoog', 'Hier wordt $' . $naam . ' uitgevoerd als PHP-code - en de inhoud komt van de bezoeker. '
                . 'Dit is de achterdeur: wie de URL kent, kan hier eigen code laten uitvoeren.');
            $werk[] = $naam;
        }
        $gezien = [];
        while ($werk) {
            $v = array_pop($werk);
            if (isset($gezien[$v])) {
                continue;
            }
            $gezien[$v] = true;
            if (isset($lusRegel[$v])) {
                $markeer($lusRegel[$v], 'hoog', 'Hier wordt $' . $v . ' gevuld met invoer van de bezoeker.');
            }
            foreach ($toewijzingen as $a) {
                if ($a['naam'] !== $v) {
                    continue;
                }
                $direct = (bool) preg_match('/' . $bron . '/i', $a['rhs']);
                $markeer($a['regel'], 'hoog', $direct
                    ? 'Hier komt invoer van de bezoeker binnen (in $' . $v . ').'
                    : '$' . $v . ' wordt hier afgeleid van de invoer van de bezoeker (vaak een bewerking of "versleuteling" om het te verbergen).');
                if (preg_match_all('/\$(\w+)/', $a['rhs'], $deps)) {
                    foreach ($deps[1] as $d) {
                        if (isset($besmet[$d])) {
                            $werk[] = $d;
                        }
                    }
                }
            }
        }
    }

    ksort($markeringen);

    return array_slice(array_values($markeringen), 0, 300);
}

/**
 * True als $map niets anders bevat dan het opgegeven PHP-bestand (eventueel met een index.html en/of
 * .htaccess ernaast). Bij een lees-/scanfout: false (dan geen extra melding).
 */
function isLosPhpBestandInMap(string $map, string $bestandpad): bool
{
    $lijst = @scandir($map);
    if ($lijst === false) {
        return false;
    }

    $overig = array_diff($lijst, ['.', '..', 'index.html', '.htaccess', basename($bestandpad)]);

    return count($overig) === 0;
}

function verwijderPhpCommentaar(string $inhoud): string
{
    // token_get_all() kost een veelvoud (50-100x) van de bestandsgrootte aan geheugen - bij een groot PHP-bestand
    // liep de scan daardoor vast op de geheugenlimiet ("Allowed memory size exhausted"). Boven 1 MB de tekst
    // ongewijzigd teruggeven (hetzelfde gedrag als zonder tokenizer): hooguit een extra treffer in commentaar,
    // nooit een gemiste echte treffer.
    if (!function_exists('token_get_all') || strlen($inhoud) > 1024 * 1024) {
        return $inhoud;
    }

    $uit = '';
    foreach (@token_get_all($inhoud) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $uit .= ' '; // een spatie, zodat de tekst rondom het commentaar niet aan elkaar plakt
                continue;
            }
            $uit .= $token[1];
        } else {
            $uit .= $token;
        }
    }

    return $uit;
}

/**
 * Decodeert letterlijke base64-reeksen (40+ tekens) die in de code staan, en geeft de leesbare uitkomst terug
 * (alleen reeksen die na decodering vrijwel volledig uit tekst bestaan). Er wordt NIETS uitgevoerd.
 *
 * Aanleiding (september 2026, Vimexx-site): in libraries/loader.php stond één regel
 *   eval('goto L_ctwotd; ... L_ctwotd: $xfaz = base64_decode(\'bmV3IGNsYXNzKCdjb21wcmVzcy56bGli...\'); ... eval($xfaz); ...');
 * die pas na decodering zijn werk laat zien:
 *   new class('compress.zlib://' . 'administrator/components/com_media/layouts/default-c8287be1.less') {
 *       function __construct($x) { @InCLuDe_onCE($x); } };
 * Alle bestaande patronen zoeken naar leesbare tekst (bv. include + compress.zlib:// dicht bij elkaar, PATROON 14),
 * en zagen dus niets. Door de base64-reeksen hier zelf te decoderen kunnen dezelfde controles ook op de verborgen
 * code worden losgelaten.
 */
function haalIngebedBase64Tekst(string $inhoud, int $maxReeksen = 40): string
{
    if (!preg_match_all('/[A-Za-z0-9+\/]{40,}={0,2}/', $inhoud, $treffers)) {
        return '';
    }

    $uit = '';
    $aantal = 0;
    foreach (array_unique($treffers[0]) as $reeks) {
        if (++$aantal > $maxReeksen) {
            break;
        }
        if (strlen($reeks) > 400000) {
            continue;
        }
        $gedecodeerd = base64_decode($reeks, true);
        if ($gedecodeerd === false || $gedecodeerd === '') {
            // Een reeks die midden in een langere string begint kan een ongeldige lengte hebben - één keer bijsnijden.
            $gedecodeerd = base64_decode(substr($reeks, 0, strlen($reeks) - (strlen($reeks) % 4)), true);
            if ($gedecodeerd === false || $gedecodeerd === '') {
                continue;
            }
        }
        $proef = substr($gedecodeerd, 0, 2000);
        $leesbaar = preg_match_all('/[\x09\x0A\x0D\x20-\x7E]/', $proef);
        // Niet-ASCII tekens (bv. de Chinese variabelenamen in de lader hierboven) tellen als UTF-8 ook mee.
        $utf8Bytes = preg_match_all('/[\x80-\xFF]/', $proef);
        if ($utf8Bytes > 0 && function_exists('mb_check_encoding') && !mb_check_encoding($proef, 'UTF-8')) {
            $utf8Bytes = 0;
        }
        if (($leesbaar + $utf8Bytes) / max(1, strlen($proef)) < 0.9) {
            continue; // binaire data (bv. een ingebedde afbeelding), geen verstopte code
        }
        $uit .= $gedecodeerd . "\n";
    }

    return $uit;
}

/**
 * True als include/require(_once) ergens met "gemengde" hoofdletters is geschreven (bv. "InCLuDe_onCE",
 * "iNCluDE_ONcE"). PHP-sleutelwoorden zijn hoofdletterongevoelig, dus dit werkt gewoon - maar geen enkele
 * normale programmeur schrijft het zo: het is puur bedoeld om scanners te ontlopen die op "include" zoeken.
 * "include", "INCLUDE" en "Include" tellen niet mee.
 */
function heeftVermomdeInclude(string $code): bool
{
    if (!preg_match_all('/\b(include|require)(_once)?\b/i', $code, $treffers)) {
        return false;
    }
    foreach ($treffers[0] as $woord) {
        if ($woord !== strtolower($woord) && $woord !== strtoupper($woord) && $woord !== ucfirst(strtolower($woord))) {
            return true;
        }
    }

    return false;
}

/**
 * Herkent een "dropper": een bestand dat verstopte PHP-code (als letterlijke base64- of hex-reeks in de broncode) weer
 * leesbaar maakt en als bestand op de server wegschrijft. Er hoeft daarbij geen eval() en geen verzoekinvoer aan te pas
 * te komen, dus de bestaande patronen (die base64 alleen i.c.m. eval of $_POST/$_GET meetellen) zagen dit niet. Typisch
 * gebruik: een opgeruimde achterdeur bij elke paginaweergave of via cron opnieuw neerzetten.
 *
 * Voorwaarden (allebei nodig):
 *  - het bestand schrijft naar een bestand (file_put_contents/fwrite/fputs);
 *  - er staat een letterlijke reeks in die na decoderen PHP-code is: base64 (ook omgekeerd, voor strrev()), hex (voor
 *    hex2bin()/pack('H*')), en ook als die reeks daarna nog met gzinflate/gzuncompress/gzdecode uitgepakt moet worden.
 *    "PHP-code" = een <?php- of <?=-opening, of een aanroep van eval/assert/system/exec/shell_exec/passthru/popen/
 *    proc_open/create_function/move_uploaded_file.
 *
 * Bewust NIET: decoderen naar iets anders dan PHP. Bijv. een agent die zijn eigen .htaccess als base64 meedraagt en
 * wegschrijft is geen dropper van code (aanleiding oktober 2026: een externe virusscanner maakte zo'n legitiem bestand
 * leeg). Er wordt NIETS uitgevoerd; alleen gedecodeerd en bekeken.
 *
 * @return string|null korte leesbare proef van de gevonden PHP-payload, of null
 */
function detecteerDropper(string $inhoud): ?string
{
    if (!preg_match('/\b(?:file_put_contents|fwrite|fputs)\s*\(/i', $inhoud)) {
        return null;
    }

    $isPhp = function (string $s): bool {
        return (bool) (preg_match('/<\?(?:php\b|=)/i', $s)
            || preg_match('/\b(?:eval|assert|system|exec|shell_exec|passthru|popen|proc_open|create_function|move_uploaded_file)\s*\(/i', $s));
    };
    // Een gedecodeerde reeks kan nog gecomprimeerd zijn (gzinflate(base64_decode(...))): dan ook dat proberen.
    $varianten = function (string $s): array {
        $uit = [$s];
        foreach (['gzinflate', 'gzuncompress', 'gzdecode'] as $f) {
            if (function_exists($f)) {
                $u = @$f($s);
                if (is_string($u) && $u !== '') {
                    $uit[] = $u;
                }
            }
        }
        return $uit;
    };
    $proef = function (string $s): string {
        $s = preg_replace('/\s+/', ' ', substr($s, 0, 300));
        $s = preg_replace('/[^\x20-\x7E]/', '?', $s);
        return substr(trim($s), 0, 90);
    };

    $kandidaten = [];
    if (preg_match_all('/[A-Za-z0-9+\/]{40,}={0,2}/', $inhoud, $t)) {
        foreach (array_slice(array_unique($t[0]), 0, 60) as $reeks) {
            if (strlen($reeks) > 2000000) {
                continue;
            }
            foreach ([$reeks, strrev($reeks)] as $r) {
                $d = base64_decode($r, true);
                if ($d === false) {
                    $d = base64_decode(substr($r, 0, strlen($r) - (strlen($r) % 4)), true);
                }
                if (is_string($d) && $d !== '') {
                    $kandidaten[] = $d;
                }
            }
        }
    }
    if (preg_match_all('/(?:[0-9a-fA-F]{2}){20,}/', $inhoud, $t)) {
        foreach (array_slice(array_unique($t[0]), 0, 30) as $reeks) {
            $d = @hex2bin($reeks);
            if (is_string($d) && $d !== '') {
                $kandidaten[] = $d;
            }
        }
    }

    foreach ($kandidaten as $d) {
        foreach ($varianten($d) as $v) {
            if ($isPhp($v)) {
                return $proef($v);
            }
        }
    }

    return null;
}

/**
 * Herkent een "lader": een regel code die zelf weinig doet, maar een elders verstopt bestand (de payload) laadt en
 * uitvoert. Kenmerken uit de praktijk (september 2026, tientallen laders op één site):
 *  - eval('goto L_xxxxxx; ...') - de code is opgeknipt in stukjes met goto-sprongen ertussen, zodat de volgorde
 *    onleesbaar wordt; normale code gebruikt nauwelijks goto, en nooit in combinatie met eval();
 *  - een anonieme klasse (new class('compress.zlib://...')) of include/require met een stream-wrapper
 *    (compress.zlib://, phar://, zip://) - vaak pas zichtbaar na het decoderen van een base64-reeks;
 *  - include_once met vermomde hoofdletters (zie heeftVermomdeInclude()).
 * De payload zelf is een gzip-bestand met een onschuldige extensie (.less, .js, .png, .webp, .htm ...) en wordt
 * apart gevonden door controleerVermomdGecomprimeerdBestand().
 *
 * @return array{reden:string, payloads:string[]}|null
 */
function detecteerVerborgenLader(string $inhoud): ?array
{
    $heeftEval = (bool) preg_match('/\beval\s*\(/i', $inhoud);
    $aantalGotos = preg_match_all('/\bgoto\s+[A-Za-z_]\w*\s*;/', $inhoud);
    $gedecodeerd = (preg_match('/base64_decode|eval\s*\(/i', $inhoud)) ? haalIngebedBase64Tekst($inhoud) : '';
    $alles = $inhoud . "\n" . $gedecodeerd;

    $signalen = [];

    if (preg_match('/\beval\s*\(\s*[\'"]\s*goto\s+[A-Za-z_]\w*\s*;/i', $inhoud)) {
        $signalen[] = "eval('goto ...') - code opgeknipt met goto-sprongen en daarna uitgevoerd";
    } elseif ($heeftEval && $aantalGotos >= 5) {
        $signalen[] = "{$aantalGotos}x goto i.c.m. eval() - opgeknipte, onleesbaar gemaakte code";
    }

    $wrapper = '(?:compress\.zlib|compress\.bzip2|phar|zip|data)';
    $heeftWrapperLader = preg_match('/new\s+class\s*\(\s*[\'"]' . $wrapper . ':\/\//i', $alles)
        || preg_match('/\b(?:include|require)(?:_once)?\s*[\(\s]\s*[^;]{0,120}' . $wrapper . ':\/\//i', $alles)
        || (preg_match('/[\'"]' . $wrapper . ':\/\/[\'"]/i', $alles) && preg_match('/\b(?:include|require)(?:_once)?\b/i', $alles));
    if ($heeftWrapperLader) {
        $signalen[] = 'laadt een bestand via een stream-wrapper (compress.zlib://, phar://, zip://)'
            . ($gedecodeerd !== '' && !preg_match('/' . $wrapper . ':\/\//i', $inhoud) ? ', verstopt in een base64-reeks' : '');
    }

    // Eerst goedkoop op de ruwe tekst; alleen bij een treffer de (geheugenintensieve) tokenizer erop, om een
    // treffer die alleen in commentaar staat alsnog weg te filteren. Voorheen draaide de tokenizer hier op ELK
    // PHP-bestand.
    if ((heeftVermomdeInclude($inhoud) && heeftVermomdeInclude(verwijderPhpCommentaar($inhoud))) || heeftVermomdeInclude($gedecodeerd)) {
        $signalen[] = 'include/require met vermomde hoofdletters (bv. "InCLuDe_onCE")';
    }

    // Eén los signaal is (behalve bij eval('goto')) te weinig; twee of meer is een lader.
    $zeker = isset($signalen[0]) && strpos($signalen[0], "eval('goto") === 0;
    if (!$zeker && count($signalen) < 2) {
        return null;
    }

    // Het pad van de payload uit de (gedecodeerde) code halen, zodat die in de melding kan staan.
    $payloads = [];
    if (preg_match_all('/' . $wrapper . ':\/\/[\'"]?\s*(?:\.\s*)?[\'"]?([A-Za-z0-9_\-\/\.]{3,200})[\'"]/i', $alles, $p)) {
        foreach ($p[1] as $pad) {
            $pad = ltrim($pad, '/');
            if ($pad !== '' && strpos($pad, '..') === false) {
                $payloads[$pad] = true;
            }
        }
    }

    return [
        'reden' => 'VERBORGEN LADER - ' . implode('; ', $signalen) . ', ZEKER BACKDOOR',
        'payloads' => array_keys($payloads),
    ];
}

/**
 * Herkent een achterdeur die zijn functienamen uit een tekentabel opbouwt in plaats van ze leesbaar in de code te zetten.
 * Aangetroffen (oktober 2026, als filefuns.php in de domeinmap boven public_html, samen met een .htaccess die een vaste
 * set backdoornamen toelaat): alle code opgeknipt met tientallen goto-sprongen; de naam "range" opgebouwd uit losse
 * ge-escapete tekens ("\x72" . "\141" . ...); daarmee een tabel van alle tekens van "~" tot spatie; en alle gevaarlijke
 * functienamen (create_function, base64_decode, file_get_contents, filter_input ...) alleen als getallenreeksen die
 * via die tabel worden vertaald. In de tekst staat dus nergens een herkenbare functienaam, alleen eval() zelf, en
 * geen van de andere patronen sloeg aan. Alleen in combinatie gemeld: eval() + veel goto + minstens één van de twee
 * tabeltrucs - die combinatie komt in normale code niet voor.
 */
function detecteerTekentabelObfuscatie(string $inhoud): ?string
{
    if (!preg_match('/\beval\s*\(/i', $inhoud)) {
        return null;
    }
    $aantalGotos = preg_match_all('/\bgoto\s+[A-Za-z_]\w*\s*;/', $inhoud);
    if ($aantalGotos < 5) {
        return null;
    }

    $esc = '"\\\\(?:x[0-9a-fA-F]{1,2}|[0-7]{1,3})"';
    $signalen = [];
    if (preg_match('/(?:' . $esc . '\s*\.\s*){3,}' . $esc . '/', $inhoud)) {
        $signalen[] = 'functienaam opgebouwd uit losse ge-escapete tekens ("\\x72" . "\\141" . ...)';
    }
    if (preg_match('/\(\s*["\'](?:~|\\\\176|\\\\x7[eE])["\']\s*,\s*["\'](?: |\\\\40|\\\\x20)["\']\s*\)/', $inhoud)) {
        $signalen[] = 'tekentabel van "~" tot spatie (range) om functienamen uit getallen te vertalen';
    }
    if (empty($signalen)) {
        return null;
    }

    return 'GEOBFUSCEERDE ACHTERDEUR - ' . $aantalGotos . 'x goto i.c.m. eval(); ' . implode('; ', $signalen)
        . ' - functienamen zijn zo onzichtbaar gemaakt voor scanners, ZEKER BACKDOOR';
}

/**
 * Sinds 1.44: lader zonder eval() - de code is opgeknipt met goto-sprongen, en voert opgehaalde code uit via include
 * van een variabel pad. Aanleiding (november 2026): .cagefs/tmp/wp-compat-<hex>.php op een Joomla-site, 2 KB. Alle
 * functienamen (file_get_contents, file_put_contents, stream_context_create, sys_get_temp_dir ...) opgebouwd uit losse
 * ge-escapete stukjes en via een array aangeroepen ($_r["g"](...)); de URL van de payload ook uit stukjes; de payload
 * wordt elke twee uur opgehaald, als verborgen ".sess-<hash>.dat" in de tijdelijke map van PHP gezet en met include
 * uitgevoerd. Geen eval(), dus PATROON 28/29 sloegen niet aan. Gemeld bij de combinatie: minstens 5x goto + include/
 * require van een variabele + (een functie aangeroepen via een variabele/array, of veel ge-escapete tekens) - komt in
 * normale code niet voor.
 */
function detecteerGotoIncludeLader(string $inhoud): ?string
{
    $aantalGotos = preg_match_all('/\bgoto\s+[A-Za-z_]\w*\s*;/', $inhoud);
    if ($aantalGotos < 5) {
        return null;
    }
    if (!preg_match('/\b(include|require)(_once)?\s*\(?\s*\$\w+/i', $inhoud)) {
        return null;
    }
    $signalen = [];
    if (preg_match('/\$\w+\s*\[\s*["\'][^"\']{1,20}["\']\s*\]\s*\(/', $inhoud)) {
        $signalen[] = 'functies aangeroepen via een array ($x["..."](...))';
    }
    $aantalEscapes = preg_match_all('/\\\\(?:x[0-9a-fA-F]{2}|[0-7]{2,3})/', $inhoud);
    if ($aantalEscapes >= 40) {
        $signalen[] = $aantalEscapes . ' ge-escapete tekens';
    }
    if (empty($signalen)) {
        return null;
    }

    return 'GEOBFUSCEERDE LADER - ' . $aantalGotos . 'x goto i.c.m. include van een variabel pad; ' . implode('; ', $signalen)
        . ' - haalt vermoedelijk code op en voert die uit zonder eval(), ZEKER BACKDOOR';
}

/**
 * Bekende, complete remote-beheerscripts ("file manager"-achterdeuren) herkennen aan vaste namen in de code.
 * "aqua": Chinese remote file manager (september 2026 in .cagefs/tmp aangetroffen), met o.a. eval() van
 * meegestuurde code (bundle_beima), zelfverspreiding (spread), code bovenin index.php zetten, defines.php schrijven
 * en alle geschreven bestanden een willekeurige datum in 2020 geven om niet op te vallen.
 */
function detecteerBekendRemoteBeheerscript(string $inhoud): ?string
{
    $aquaKenmerken = ['HTTP_X_AQUA_TOKEN', 'HTTP_X_AQUA_ENC', 'aqua_json(', 'bundle_beima', 'aqua_touch_2020', 'bundle_harden_nonwp', 'aqua_force_write('];
    $gevonden = 0;
    foreach ($aquaKenmerken as $kenmerk) {
        if (stripos($inhoud, $kenmerk) !== false) {
            $gevonden++;
        }
    }
    if ($gevonden >= 2) {
        return '"aqua" remote file manager - voert meegestuurde PHP-code uit, kopieert zichzelf, injecteert code in index.php/defines.php '
            . 'en geeft bestanden een nepdatum in 2020, ZEKER BACKDOOR';
    }

    return null;
}

/**
 * Leest de eerste twee bytes van een bestand: gzip-bestanden beginnen altijd met 1F 8B.
 */
function isGzipBestand(string $pad): bool
{
    $fh = @fopen($pad, 'rb');
    if ($fh === false) {
        return false;
    }
    $kop = @fread($fh, 2);
    @fclose($fh);

    return $kop === "\x1f\x8b";
}

/**
 * Een gzip-gecomprimeerd bestand met de extensie van een gewoon, statisch bestand (.less, .scss, .js, .css, .png,
 * .jpg, .webp, .htm, .html, ...) is een verstopte payload: een webserver of browser doet daar niets mee, maar PHP kan
 * het via include('compress.zlib://...') gewoon uitvoeren. Legitiem gecomprimeerde bestanden hebben altijd een
 * eigen extensie (.gz, .tgz, .svgz) - Joomla levert bv. "*.min.js.gz" mee, die dus niet meetellen.
 *
 * Aanleiding (september 2026): elf van zulke payloads in administrator/components/com_media en com_mails, met namen
 * die precies naast een echt bestand pasten (MediaActionPlugin-lib.htm naast MediaActionPlugin.php, core-edit.webp,
 * vendor-Dispatcher.scss) en een nepdatum. Geen enkele bestaande controle keek naar zulke bestanden.
 */
function controleerVermomdGecomprimeerdBestand(string $pad, array &$backdoorVondsten, string $startMap): void
{
    $naam = basename($pad);
    if (preg_match('/\.(gz|tgz|svgz|gzip|taz)$/i', $naam)) {
        return;
    }
    $grootte = @filesize($pad);
    if ($grootte === false || $grootte < 20 || $grootte > 5 * 1024 * 1024) {
        return;
    }
    if (!isGzipBestand($pad)) {
        return;
    }

    // Streamend uitpakken en alleen het begin lezen: gzdecode() pakte het HELE bestand uit in het geheugen, en een
    // gzip van een paar MB (bv. een database-dump met een misleidende extensie) wordt uitgepakt al gauw tientallen MB.
    $uitgepakt = false;
    if (function_exists('gzopen')) {
        $gz = @gzopen($pad, 'rb');
        if ($gz !== false) {
            $uitgepakt = @gzread($gz, 200000);
            @gzclose($gz);
        }
    }
    $bevatPhp = is_string($uitgepakt) && preg_match('/<\?(php\b|=)/i', $uitgepakt);
    $extensie = strtolower(pathinfo($naam, PATHINFO_EXTENSION));
    $extTekst = $extensie !== '' ? '.' . $extensie : 'zonder extensie';

    if ($bevatPhp) {
        $reden = 'VERSTOPTE PHP-PAYLOAD - gzip-gecomprimeerd PHP-bestand vermomd als "' . $extTekst . '"-bestand. Wordt door een lader elders '
            . 'uitgevoerd via include(\'compress.zlib://...\'). Verwijderen, en zoek de lader die ernaar verwijst, ZEKER BACKDOOR';
        $risico = 100;
    } else {
        $reden = 'Gzip-gecomprimeerd bestand met een misleidende extensie ("' . $extTekst . '") - echte gecomprimeerde bestanden eindigen op .gz. '
            . 'Mogelijk een verstopte payload, VERDACHT';
        $risico = 70;
    }

    $backdoorVondsten[] = [
        'naam' => str_replace($startMap, '', $pad),
        'reden' => $reden,
        'risico' => $risico,
        'bestandspad' => $pad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'grootte' => (int) $grootte,
    ];
}

/**
 * Mapnamen die een aanvaller willekeurig genereert en in bestaande Joomla-mappen wegzet: een kort voorvoegsel plus
 * 5-6 hexadecimale tekens (app59b4fb, ext492682, cache34f3bd, static34a766, sysc6f3f7, libe3663e), of alleen hex/
 * cijfers (4ff9d, a0f02, 331736). Bij één opgeschoonde site (september 2026) stonden er ruim dertig, verspreid over
 * administrator/, api/, components/, libraries/, media/, modules/, plugins/ en templates/.
 * Er moet minstens één cijfer in het hex-deel zitten, zodat gewone woorden van alleen a-f (bv. "facade") niet
 * meetellen.
 */
function isWillekeurigeAanvallersMapnaam(string $naam): bool
{
    return (bool) preg_match('/^(?:[a-z]{2,6})?(?=[0-9a-f]*[0-9])[0-9a-f]{5,6}$/', $naam);
}

/**
 * True als de map direct (niet dieper) minstens één PHP-uitvoerbaar bestand bevat.
 */
function mapBevatPhpBestand(string $map): bool
{
    $items = @scandir($map);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item !== '.' && $item !== '..' && isPhpUitvoerbareExtensie($item) && is_file($map . '/' . $item)) {
            return true;
        }
    }

    return false;
}

/**
 * True als het bestand begint met een onvoorwaardelijke die()/exit() - bv. "<?php die(); ?>" (Akeeba Backup-logs,
 * akstorage-bestanden) of "#<?php die('Forbidden.'); ?>" (Joomla-logs). Zo'n bestand is een databestand met een
 * .php-extensie, bewust zo gemaakt dat het via de browser niets prijsgeeft: PHP stopt bij de eerste opdracht, dus
 * alles daarna wordt nooit uitgevoerd - ook niet via include(). Het kan per definitie geen achterdeur zijn, hoe groot
 * het ook is en wat er ook in staat. Herkenning op INHOUD (alleen de eerste bytes), niet op pad of naam, dus geen
 * blinde vlek: een aanvaller die zo'n kop gebruikt, maakt zijn eigen bestand daarmee zelf onbruikbaar.
 *
 * Bewust NIET herkend: "defined('_JEXEC') or die" e.d. - dat is voorwaardelijk en draait binnen Joomla gewoon door.
 *
 * Aanleiding (september 2026): een Akeeba-backuplog van 55,6 MB liet de scan vastlopen op de geheugenlimiet, en werd
 * daarna (met de groottegrens) als "VERDACHT / VERWIJDEREN!" gemeld.
 */
function isNietUitvoerbaarPhpDatabestand(string $pad): bool
{
    $fh = @fopen($pad, 'rb');
    if ($fh === false) {
        return false;
    }
    $kop = (string) @fread($fh, 256);
    @fclose($fh);

    return (bool) preg_match(
        '/^(?:\xEF\xBB\xBF)?#?<\?php\s+(?:die|exit)\s*(?:\(\s*(?:\'[^\']*\'|"[^"]*"|\d+)?\s*\))?\s*(?:;|\?>)/i',
        $kop
    );
}

function scanPhpVoorBackdoors($bestandpad, &$vondsten, &$mogelijkLegitiem, $ignoreerBestanden = [])
{
    $bestandsnaam = basename($bestandpad);
    if (in_array($bestandsnaam, $ignoreerBestanden)) {
        return;
    }

    if (!@is_readable($bestandpad)) {
        return;
    }

    // Databestand met een die()-kop (Akeeba-logs e.d.): kan nooit code uitvoeren, dus niets te scannen - zie
    // isNietUitvoerbaarPhpDatabestand(). Bewust vóór de groottegrens hieronder, want juist deze bestanden zijn vaak groot.
    if (isNietUitvoerbaarPhpDatabestand($bestandpad)) {
        return;
    }

    // Geheugenklep: de inhoud wordt hieronder meerdere keren bewerkt (regexen, tokenizer), wat een veelvoud van de
    // bestandsgrootte aan geheugen kost. Een normaal PHP-bestand is zelden groter dan enkele honderden KB; boven
    // deze grens wordt het bestand niet inhoudelijk gescand maar WEL gemeld, zodat opvullen geen blinde vlek geeft.
    $maxInhoudGrootte = 4 * 1024 * 1024;
    $grootte = @filesize($bestandpad);
    if ($grootte !== false && $grootte > $maxInhoudGrootte) {
        $vondsten[] = [
            'naam' => str_replace(__DIR__, '', $bestandpad),
            'reden' => 'TE GROOT OM INHOUDELIJK TE SCANNEN - PHP-uitvoerbaar bestand van ' . round($grootte / 1048576, 1) . ' MB. '
                . 'Normale PHP-bestanden zijn vrijwel nooit zo groot; controleer handmatig wat dit is (logbestand, database-dump, '
                . 'of een opgevulde achterdeur), VERDACHT',
            'risico' => 55,
            'bestandspad' => $bestandpad,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($bestandpad) ?: time()),
            'grootte' => (int) $grootte,
        ];
        return;
    }

    $inhoud = file_get_contents($bestandpad);
    if ($inhoud === false || strlen($inhoud) === 0) {
        return;
    }

    // Elk scanscript uit dit sjabloon bevat (in zijn eigen broncode, als
    // voorbeeldtekst binnen de backdoor-detectiepatronen hieronder) letterlijk
    // rijtjes als "eval(eval(base64_decode" - dat is precies waar deze
    // patronen zelf op zoeken. Zonder deze uitzondering zou elk scanscript
    // dat (nog) niet exact onder zijn eigen huidige bestandsnaam draait -
    // bijv. het scanscript van een tweede monitor-installatie voor dezelfde
    // site, of een net herupload bestand met een nieuw volgnummer - zichzelf
    // dus ten onrechte als "ZEKER BACKDOOR" aanmerken.
    if (isEigenScanScriptInhoud($inhoud)) {
        return;
    }

    $reden = null;
    $verdacht = false;

    // PATROON 1: Dubbele <?php tags
    if (preg_match('/<\?php\s*<\?php\s*(eval|base64|gzinflate)/i', $inhoud)) {
        $reden = 'Dubbele <?php tags gevolgd door eval/base64 - BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 2: eval(eval(base64_decode(...)))
    if (!$verdacht && preg_match('/eval\s*\(\s*eval\s*\(\s*base64_decode/i', $inhoud)) {
        $reden = 'eval(eval(base64_decode)) - dubbel gelaagde obfuscatie, ZEKER BACKDOOR';
        $verdacht = true;
    }

    // PATROON 3: <?php direct gevolgd door eval(base64_decode
    if (!$verdacht && preg_match('/<\?php\s{0,10}eval\s*\(\s*base64_decode/i', $inhoud)) {
        $reden = '<?php direct naar eval(base64_decode) - BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 4: preg_match op data:image/png + eval
    if (!$verdacht && preg_match('/preg_match\s*\([^)]*data:image.*\)/is', $inhoud) &&
        preg_match('/eval\s*\(/i', $inhoud)) {
        if (preg_match('/preg_match.*data:image.*eval|eval.*preg_match.*data:image/is', $inhoud)) {
            $reden = 'preg_match(data:image/png) + eval - payload extraction, BACKDOOR PATROON';
            $verdacht = true;
        }
    }

    // PATROON 5: Nummergegeven mappen met index.php met eval
    if (!$verdacht && basename(dirname($bestandpad)) && preg_match('/^\d+$/', basename(dirname($bestandpad)))) {
        if (preg_match('/eval\s*\(/i', $inhoud)) {
            $reden = 'index.php in nummergegeven map met eval() - HIDDEN ENTRY POINT';
            $verdacht = true;
        }
    }

    // PATROON 6: Zeer korte PHP-bestand dat alleen eval(base64_decode bevat
    if (!$verdacht && strlen($inhoud) < 300 && preg_match('/^<\?php\s*eval\s*\(\s*base64_decode/i', $inhoud)) {
        if (preg_match_all('/\n/', $inhoud) < 5) {
            $reden = 'Extreem kort bestand met direct eval(base64_decode) - PURE BACKDOOR';
            $verdacht = true;
        }
    }

    // PATROON 7: Combinatie: strrev + base64_decode + eval
    if (!$verdacht && preg_match('/strrev\s*\([\'"]/', $inhoud) &&
        preg_match('/base64_decode/i', $inhoud) &&
        preg_match('/eval\s*\(/i', $inhoud)) {
        if (strlen($inhoud) < 1000) {
            $reden = 'strrev() + base64_decode + eval in korte routine - OBFUSCATED BACKDOOR';
            $verdacht = true;
        }
    }

    // PATROON 8: <?php direct naar $foo = base64_decode met eval
    if (!$verdacht && preg_match('/<\?php\s{0,20}\$\w+\s*=\s*base64_decode.*eval/is', $inhoud)) {
        $reden = '<?php $var=base64_decode...eval - ONE-LINER BACKDOOR';
        $verdacht = true;
    }

    // ------------------------------------------------------------------
    // NIEUWE PATRONEN (v5, patroon 11 aangescherpt in v6)
    // ------------------------------------------------------------------

    // PATROON 9: Dynamische array-functieaanroep ($p[7](), $arr[$i]()) i.c.m. superglobal
    // Vangt het "image.18.php"-cookie-loader patroon: functienamen zitten
    // niet als tekst in het bestand, maar worden runtime opgebouwd/aangeroepen.
    if (!$verdacht && preg_match('/\$\w+\s*\[\s*[\'"]?\w*[\'"]?\s*\]\s*(?:\(|\/\*|\/\/|#)/', $inhoud)) {
        // Voorfilter (goedkoop): ook een commentaar tussen ] en ( laten we door - de echte controle
        // gebeurt hieronder op de code zónder commentaar. Alleen kijken naar uitvoerbare code: een opmerking als "$_SERVER['HTTP_HOST'] (if any)" in
        // een docblock (phpQuery) lijkt anders op een dynamische aanroep. Zie verwijderPhpCommentaar().
        $code9 = verwijderPhpCommentaar($inhoud);
        if (preg_match('/\$\w+\s*\[\s*[\'"]?\w*[\'"]?\s*\]\s*\(/', $code9)) {
            // Let op: ook detecteren als de superglobal eerst aan een losse
            // variabele wordt toegekend (bv. $c = $_COOKIE; ... $c[11] ...),
            // vandaar geen verplichte '[' direct na de superglobal-naam.
            if (preg_match('/\$_(COOKIE|REQUEST|POST|GET|SERVER)\b/i', $code9)) {
                // extra check: include/require/move_uploaded_file/fwrite/fopen in de buurt
                // verhoogt de kans dat dit een loader is i.p.v. legitiem array-gebruik
                if (preg_match('/\b(include|require|include_once|require_once|fwrite|fopen|move_uploaded_file)\b/i', $code9)) {
                    $reden = 'Dynamische array/variabele functie-aanroep i.c.m. superglobal en include/fwrite/fopen - COOKIE/REQUEST LOADER PATROON';
                    $verdacht = true;
                }
            }
        }
    }

    // PATROON 10: move_uploaded_file() achter een custom request-trigger,
    // buiten de bekende Joomla media-manager context.
    // Vangt het "github.50.php"-upload-backdoor patroon.
    if (!$verdacht && preg_match('/move_uploaded_file\s*\(/i', $inhoud)) {
        if (preg_match('/isset\s*\(\s*\$_(REQUEST|GET|POST)\s*\[\s*[\'"]\w+[\'"]\s*\]\s*\)/i', $inhoud)) {
            // Joomla's eigen media manager/upload handlers zitten in
            // components/com_media of administrator/components/com_media;
            // buiten die paden is een losse move_uploaded_file() achter
            // een willekeurige request-trigger sterk verdacht.
            //
            // Uitzondering: onze EIGEN monitorsoftware heeft zelf ook een
            // (legitieme) logo-upload-functie die move_uploaded_file()
            // gebruikt. Als de monitor toevallig binnen het scanbereik van
            // een gemonitorde site staat (bijv. op hetzelfde
            // hostingaccount), zou de scan anders zichzelf als verdacht
            // aanmerken. Bewust NIET op mapnaam gecontroleerd (een
            // aanvaller zou zijn eigen backdoor net zo goed "monitor" of
            // "00-beheer" kunnen noemen) - wel op een functienaam die
            // uniek is voor onze eigen codebase en in een echte Joomla-
            // site nooit zou voorkomen.
            $isEigenMonitorBestand = strpos($inhoud, 'genereerFaviconsVanLogo') !== false
                || strpos($inhoud, 'bepaalScanBestandsnaam') !== false;

            // Joomla's eigen media manager/upload handlers zitten in
            // components/com_media of administrator/components/com_media,
            // maar UITSLUITEND in een klein aantal bekende, vaste submappen
            // (src/tmpl/views/etc. - afhankelijk van de Joomla-versie).
            //
            // BEWUST NIET "overal waar 'com_media' in het pad voorkomt"
            // uitsluiten: een aanvaller kan zijn eigen backdoor net zo goed
            // diep WEGSTOPPEN onder com_media zelf, in een eigen, willekeurig
            // genoemde submap (bv. "com_media/oglzj1c/ekcfvyd/1cfblku/") -
            // dat pad bevat immers ook "com_media", maar hoort er functioneel
            // niets mee te maken. Concreet aangetroffen (augustus 2026): een
            // upload-backdoor precies zo weggestopt, die zonder deze
            // aanscherping volledig gemist zou zijn als 'ie toevallig geen
            // ander patroon (bv. PATROON 11) had geraakt.
            $zitInEchteComMediaKernmap = (bool) preg_match(
                '#[/\\\\]com_media[/\\\\](src|tmpl|views|controllers|models|helpers|layouts|forms|language|table|field|fields|service|presets)[/\\\\]#i',
                $bestandpad
            );

            if (!$isEigenMonitorBestand && !$zitInEchteComMediaKernmap) {
                $reden = 'move_uploaded_file() achter custom request-parameter, buiten de bekende com_media-kernmappen - UPLOAD BACKDOOR PATROON';
                $verdacht = true;
            }
        }
    }

    // PATROON 11: Variabele functie via samengestelde string, bv. $f = 'ev'.'al'; $f(...)
    // of variabele-variabele aanroep $$x(...)
    // LET OP: $$var() komt legitiem voor in templating/compiler-libraries
    // (bv. Blade-compilers zoals fof40/View/Compiler/Blade.php), dus alleen
    // flaggen als er ook onvertrouwde input (superglobal) of eval/base64
    // in hetzelfde bestand voorkomt - anders te veel false positives.
    //
    // Twee-of-meer stringdelen (niet alleen exact twee): een aanvaller kan
    // een functienaam net zo makkelijk in drie of meer stukken knippen
    // (bv. "as"."se"."rt" i.p.v. "ass"."ert") - de eerdere, striktere regex
    // (precies twee delen, direct gevolgd door een puntkomma) miste dat.
    // Aangescherpt n.a.v. een concreet aangetroffen GIF/PHP-polyglot-
    // webshell ("sys"."tem"), die met de oude regex overigens al wél werd
    // gevangen (dat was exact twee delen) - deze verruiming dekt daarnaast
    // ook varianten met meer stukken.
    if (!$verdacht && preg_match('/\$\w+\s*=\s*(?:[\'"]\w*[\'"]\s*\.\s*){1,}[\'"]\w*[\'"]\s*;/', $inhoud)) {
        if (preg_match('/\$\$?\w+\s*\(/', $inhoud)) {
            if (preg_match('/\$_(COOKIE|REQUEST|POST|GET|SERVER)\b/i', $inhoud) || preg_match('/\b(eval|base64_decode)\s*\(/i', $inhoud)) {
                $reden = 'Samengestelde functienaam via string-concatenatie (twee of meer delen) + dynamische aanroep, i.c.m. superglobal/eval - OBFUSCATED FUNCTION CALL';
                $verdacht = true;
            }
        }
    }
    if (!$verdacht && preg_match('/\$\$\w+\s*\(/', $inhoud)) {
        if (preg_match('/\$_(COOKIE|REQUEST|POST|GET|SERVER)\b/i', $inhoud) || preg_match('/\b(eval|base64_decode)\s*\(/i', $inhoud)) {
            $reden = 'Variabele-variabele functie-aanroep ($$var()) i.c.m. superglobal/eval - OBFUSCATED FUNCTION CALL';
            $verdacht = true;
        }
    }

    // PATROON 12: create_function() - verouderd, maar nog steeds als eval-vervanger misbruikt.
    // LET OP: oudere legitieme libraries (bv. GeSHi, de syntax-highlighter
    // die Joomla's content-plugin 'geshi' gebruikt) gebruiken create_function()
    // simpelweg als callback-mechanisme uit een tijd vóór closures - dat is op
    // zichzelf geen backdoor. Alleen flaggen bij onvertrouwde input in
    // hetzelfde bestand, of bij een verdacht klein bestand (grote libraries
    // zoals geshi.php zijn typisch tientallen tot honderden KB's groot).
    if (!$verdacht && preg_match('/create_function\s*(?:\(|\/\*|\/\/|#)/i', $inhoud)) {
        // Voorfilter (goedkoop): een commentaar tussen de naam en ( laten we ook door. Alleen een échte aanroep telt, niet het woord in een opmerking: Smarty's modifier.capitalize.php
        // noemt create_function() alleen in een bugnotitie in de commentaarkop en werd daardoor ten
        // onrechte als backdoor gemeld. Zie verwijderPhpCommentaar().
        $code12 = verwijderPhpCommentaar($inhoud);
        if (preg_match('/create_function\s*\(/i', $code12)) {
            $isKleinBestand = strlen($inhoud) < 5000;
            $heeftSuperglobal = preg_match('/\$_(COOKIE|REQUEST|POST|GET|SERVER)\b/i', $code12);
            if ($isKleinBestand || $heeftSuperglobal) {
                $reden = 'create_function() gebruikt i.c.m. superglobal-input of in klein bestand - vaak misbruikt als eval()-vervanger, VERDACHT';
                $verdacht = true;
            }
        }
    }

    // PATROON 13: Verdubbelde mapnaam (bv. models/models, views/views, helpers/helpers)
    // Puur structureel patroon - kijkt niet naar de inhoud van het bestand,
    // want deze backdoors zijn vaak zwaar geobfusceerd en missen soms alle
    // bovenstaande tekstuele signalen. Een schone Joomla-core of -extensie
    // heeft NOOIT een submap met exact dezelfde naam als zijn oudermap.
    //
    // BELANGRIJKE NUANCE: dit patroon komt ook legitiem voor bij third-party
    // extensies/libraries die hun EIGEN naam als mapnaam herhalen (Composer-
    // stijl: vendor/phpmailer/phpmailer, vendor/simplepie/simplepie, maar ook
    // components/com_kunena/.../kunena/kunena, plugins/content/geshi/geshi).
    // De ECHTE aanvaller op indiemonumentdeventer.nl gebruikte juist generieke
    // Joomla MVC-structuurnamen (models, views, helpers, controllers, tables,
    // categories, search, icons, error, less, common) omdat die overal
    // voorkomen en niet opvallen - een extensienaam als "kunena" of "geshi"
    // deed hij niet na. Alleen bij die generieke namen is dit een KRITIEKE
    // melding; bij een eigen extensienaam is het slechts ter info.
    if (strpos(str_replace('\\', '/', $bestandpad), '/vendor/') === false) {
        $ouderMap = dirname($bestandpad);
        $grootouderMap = dirname($ouderMap);
        $ouderMapNaam = basename($ouderMap);

        if ($ouderMapNaam !== '' && $ouderMapNaam !== '.' && $ouderMapNaam === basename($grootouderMap)) {
            $genericeJoomlaMapnamen = [
                'models', 'model', 'views', 'view', 'helpers', 'helper',
                'controllers', 'controller', 'tables', 'table', 'layouts', 'layout',
                'elements', 'element', 'fields', 'field', 'less', 'common', 'error',
                'errors', 'icons', 'icon', 'categories', 'category', 'commentimga',
                'search', 'includes', 'include', 'src', 'lib', 'core', 'utils',
                'util', 'assets', 'asset', 'json', 'xml',
            ];

            if (in_array(strtolower($ouderMapNaam), $genericeJoomlaMapnamen, true)) {
                if (!$verdacht) {
                    $reden = 'Verdubbelde mapnaam (map "' . $ouderMapNaam . '" zit direct in een map die ook "' . $ouderMapNaam . '" heet) - '
                        . 'komt in een schone Joomla-installatie nooit voor, typisch patroon voor automatisch geplaatste backdoors (bv. models/models, views/views)';
                    $verdacht = true;
                }
            } elseif (strtolower(basename($bestandpad)) === 'index.php' && isLosPhpBestandInMap($ouderMap, $bestandpad)) {
                // Verdubbelde mapnaam, óók bij een niet-generieke naam, MAAR de map bevat verder niets dan
                // één bestand met de naam index.php. Een aanvaller maakt een verse, lege map met dezelfde naam
                // aan en zet daar alleen zijn eigen index.php in (het bestand dat er als een onschuldige
                // "index"-placeholder uitziet). Ontdekt bij metius.nl (september 2026): dertien van zulke
                // bestanden (o.a. modules/mod_search/tmpl/tmpl/index.php, bestaat nergens in Joomla) bleven als
                // "ter info" staan, terwijl ze exact dezelfde wijzigingstijden hadden als de al bevestigde
                // webshells uit dezelfde aanvalsgolf.
                //
                // BEWUST ALLEEN index.php: een eerste versie van deze regel meldde elk enkel PHP-bestand in een
                // verdubbelde map, en gaf daarmee een valse melding op iCagenda (hoezer.nl), dat elke class in
                // een eigen map met dezelfde naam zet (administrator/components/com_icagenda/src/Utilities/
                // Utilities/Utilities.php, namespace iCutilities\Utilities). Dat is een gangbare PSR-4-achtige
                // indeling (map = klassenaam, bestand = klassenaam.php), dus een enkel bestand in een
                // verdubbelde map zegt op zichzelf niets. Alle dertien aangetroffen aanvallersbestanden heetten
                // index.php; andere bestandsnamen blijven "ter info", zoals voorheen.
                $meldingLos = 'LOS PHP-BESTAND IN VERDUBBELDE MAP - map "' . $ouderMapNaam . '" zit direct in een map die ook "' . $ouderMapNaam
                    . '" heet en bevat verder niets dan dit ene index.php-bestand. Een index.php als enige inhoud van een dubbel genoemde map is het '
                    . 'typische patroon van een door een aanvaller aangemaakte schuilplaats, VERDACHT';
                if ($verdacht) {
                    $reden .= ' [+ ' . $meldingLos . ']';
                } else {
                    $reden = $meldingLos;
                    $verdacht = true;
                }
            } else {
                // Waarschijnlijk een extensie/library die zijn eigen naam herhaalt
                // (Kunena, GeSHi, etc.) - alleen ter info, niet als kritiek melden,
                // tenzij er sowieso al een ander (tekstueel) signaal is afgegaan.
                if ($verdacht) {
                    $reden .= ' [+ verdubbelde mapnaam "' . $ouderMapNaam . '/' . $ouderMapNaam . '" - waarschijnlijk bijkomstig, maar wel opvallend]';
                } else {
                    $mogelijkLegitiem[] = [
                        'naam' => str_replace(__DIR__, '', $bestandpad),
                        'reden' => 'Verdubbelde mapnaam "' . $ouderMapNaam . '/' . $ouderMapNaam . '" - dit patroon komt legitiem voor bij extensies/libraries '
                            . 'die hun eigen naam herhalen (bv. Kunena, GeSHi, PHPMailer). Alleen verdacht als de datum afwijkt van je overige, bekend-schone '
                            . 'bestanden van dezelfde extensie, of als er los daarvan andere signalen zijn.',
                        'gewijzigd' => date('Y-m-d H:i', filemtime($bestandpad)),
                        'grootte' => strlen($inhoud),
                    ];
                }
            }
        }
    }

    // PATROON 14: Payload geladen via een stream-wrapper-truc (zip://, phar://,
    // compress.zlib://, compress.bzip2://, data://) i.c.m. require/include.
    // Een bekende ontwijkingstechniek om simpele signatuurscanners te omzeilen:
    // de payload zit "verstopt" in een ander bestandsformaat (bv. een zip- of
    // afbeeldingsbestand) en wordt via de stream-wrapper alsnog als PHP geladen.
    //
    // Vereist een ECHT openingshaakje direct na require/require_once/include/
    // include_once (dus een daadwerkelijke functieaanroep, geen los voorkomen
    // van het woord "require" in gewone tekst/commentaar), en de stream-
    // wrapper-tekst moet vlak bij dat haakje staan (binnen 80 tekens) - dus
    // ook echt het argument van die aanroep zijn, niet toevallig iets
    // verderop in de code (bijv. een losse strpos()-vergelijking).
    if (!$verdacht && preg_match('/(?:require|include)(?:_once)?\s*\(\s*.{0,80}?(zip|phar|compress\.zlib|compress\.bzip2|data):\/\//is', $inhoud)) {
        $reden = 'Payload geladen via stream-wrapper-truc (zip://, phar://, compress.zlib:// of data://) i.c.m. require/include - ontwijkingstechniek, BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 15: Numerieke byte-array + chr()-decodering.
    // Een obfuscatietechniek waarbij tekens niet als leesbare string, maar als
    // reeks losse ASCII-getallen worden opgeslagen en pas runtime via chr()
    // worden samengevoegd - bedoeld om tekstuele signatuurscanners te omzeilen.
    if (!$verdacht && preg_match('/\$\w+\s*=\s*array\s*\(\s*(\d{2,3}\s*,\s*){6,}\d{2,3}\s*\)\s*;.{0,300}?chr\s*\(\s*\$\w+\[\$?\w+\]\s*\)/is', $inhoud)) {
        $reden = 'Numerieke byte-array + chr()-decodering - obfuscatietechniek om tekstscanners te omzeilen, BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 16: chr()-gebaseerde tekenreeksobfuscatie van een gevoelige
    // functienaam (bv. "bas"."e6".chr(52)."_"."de"."cod".chr(101), wat
    // runtime "base64_decode" oplevert) i.c.m. eval() en superglobal-input.
    // Ontdekt bij een echte, actief werkende webshell (augustus 2026,
    // vermomd als "baforms_helper.php") die alle bestaande 15 patronen
    // omzeilde: geen enkele gevaarlijke functienaam (eval/base64_decode)
    // komt daar ooit als leesbare tekst voor, dus geen van de tekstuele
    // patronen hierboven sloeg aan - alleen de bestandsgrootte-cluster-
    // detectie (vindMassaleUpload()) ving 'm toevallig op, en dan nog met
    // een laag vertrouwen.
    //
    // Drie of meer chr()-aanroepen die zelf onderdeel zijn van een
    // stringconcatenatie is op zichzelf al zeldzaam in legitieme code (een
    // enkele chr(13).chr(10) voor regeleindes komt weleens voor, drie-of-
    // meer-in-context vrijwel nooit) - alleen samen met eval() ÉN
    // superglobal-input in hetzelfde bestand is de combinatie specifiek
    // genoeg om laag-risico valse-positieven te vermijden.
    if (!$verdacht) {
        $aantalChrInConcatenatie = preg_match_all('/(?:[\'"][^\'"]*[\'"]\s*\.\s*)?chr\s*\(\s*[\'"]?\d{1,3}[\'"]?\s*\)\s*\.?/i', $inhoud);
        if ($aantalChrInConcatenatie >= 3
            && preg_match('/\beval\s*\(/i', $inhoud)
            && preg_match('/\$_(POST|GET|REQUEST|COOKIE|SESSION)\b/i', $inhoud)) {
            $reden = "chr()-gebaseerde tekenreeksobfuscatie van een gevoelige functienaam ({$aantalChrInConcatenatie}x) i.c.m. eval() en "
                . 'superglobal-input - OBFUSCATED BACKDOOR (geavanceerde webshell-vermomming, omzeilt tekstuele signatuurscanners)';
            $verdacht = true;
        }
    }

    // PATROON 17: Server-Side Request Forgery via cURL - de doel-URL van een
    // uitgaand HTTP-verzoek komt rechtstreeks uit user-input, zonder enige
    // validatie. Legitieme code die zelf een URL opbouwt (bv. een update-
    // check naar een vaste, hardgecodeerde feed-URL) doet dit nooit met een
    // superglobal als CURLOPT_URL-waarde; alleen een op afstand bestuurbare
    // "URL-fetcher"-backdoor (vaak gebruikt om interne diensten te bereiken,
    // of als tussenstation om andere payloads op te halen) ziet er zo uit.
    if (!$verdacht && preg_match('/curl_setopt\s*\(\s*\$\w+\s*,\s*CURLOPT_URL\s*,\s*\$_(GET|POST|REQUEST|COOKIE)\b/i', $inhoud)) {
        $reden = 'Doel-URL van een cURL-verzoek komt rechtstreeks uit user-input (CURLOPT_URL vanuit $_GET/$_POST/...) - SSRF/URL-fetcher-backdoor, BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 18: XOR-decodeerlus als obfuscatietechniek. Op zichzelf is een
    // XOR-lus geen bewijs van kwaad opzet (ook legitieme, eigen versleutel-
    // routines gebruiken dit patroon), dus wordt dit alleen gemeld in
    // combinatie met eval() ÉN superglobal-input in hetzelfde bestand -
    // exact dezelfde conservatieve aanpak als bij de andere obfuscatie-
    // patronen (chr()-ketens, byte-arrays) hierboven.
    if (!$verdacht) {
        $heeftXorLus = preg_match('/for\s*\(\s*\$\w+\s*=\s*0\s*;.{0,60}\^\s*\$\w+\s*\[.{0,20}%\s*(strlen|count)\s*\(/is', $inhoud);
        if ($heeftXorLus
            && preg_match('/\beval\s*\(/i', $inhoud)
            && preg_match('/\$_(POST|GET|REQUEST|COOKIE|SESSION)\b/i', $inhoud)) {
            $reden = 'XOR-decodeerlus i.c.m. eval() en superglobal-input - obfuscatietechniek om payload te ontsleutelen, OBFUSCATED BACKDOOR';
            $verdacht = true;
        }
    }

    // PATROON 19: mail() waarbij het ontvanger-adres (het EERSTE argument)
    // rechtstreeks uit user-input komt. Een gewoon contactformulier gebruikt
    // $_POST wél voor de inhoud (bericht, onderwerp, afzendernaam), maar
    // vrijwel nooit voor het ontvanger-adres zelf - dat staat in legitieme
    // code altijd vast (het eigen contactadres van de site). Een mail()-
    // aanroep waarbij een bezoeker zelf het ontvanger-adres bepaalt, is een
    // bekend patroon voor een open-mail-relay/spam-backdoor.
    if (!$verdacht && preg_match('/\bmail\s*\(\s*\$_(GET|POST|REQUEST)\b/i', $inhoud)) {
        $reden = 'mail() met het ontvanger-adres rechtstreeks uit $_GET/$_POST/$_REQUEST - open-mail-relay/spam-backdoor, BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 20: Client-side JS-injectie ingebed in een PHP-bestand: een
    // verborgen iframe (display:none) of een document.write() met
    // unescape() - beide bekende technieken om malafide inhoud (drive-by
    // download, doorverwijzing, spam-SEO) te tonen aan zoekmachines/
    // bezoekers zonder dat de site-eigenaar het ziet bij een gewone
    // paginaweergave. Anders dan de PHP-gerichte patronen hierboven richt
    // dit patroon zich op ingebedde HTML/JS-payload, die bij een defacement
    // vaak gewoon in een bestaand .php-bestand wordt geplakt in plaats van
    // als los bestand te worden neergezet.
    //
    // UITZONDERING (september 2026, Smarty's {mailto} in com_eventgallery en
    // in elke andere extensie die Smarty meelevert): document.write(unescape(...))
    // is ook de standaardmanier waarop PHP-libraries e-mailadressen tegen
    // spam-harvesters verbergen. Zie isPhpZijdigeUnescapeEncoder() - die
    // herkent die onschuldige vorm op INHOUD (niet op pad), zodat het bestand
    // gewoon gescand blijft en een aanvaller er geen blinde vlek mee krijgt.
    if (!$verdacht && preg_match('/document\.write\s*\(\s*unescape\s*\(/i', $inhoud)
        && !isPhpZijdigeUnescapeEncoder($inhoud)) {
        $reden = 'document.write(unescape(...)) - obfuscated JavaScript-injectie, BACKDOOR PATROON';
        $verdacht = true;
    }
    //
    // LET OP (ontdekt augustus 2026, live op vrijwel alle klantsites): een
    // verborgen iframe alléén is GEEN betrouwbaar signaal. Een jarenlang
    // gangbare, volkomen onschuldige techniek voor bestand-uploaden-zonder-
    // paginaherlading gebruikt exact zo'n verborgen iframe als "doelvenster"
    // voor het formulier (form target="..."), zonder eigen src (of met
    // src="" / src="about:blank") - puur om de respons op te vangen, niet
    // om iets te laden. Dat patroon triggerde deze check op z'n eentje al
    // op de uploader-sjabloon van een veelgebruikte forms-extensie
    // (com_baforms), op vrijwel alle sites tegelijk. Daarom nu aanvullend
    // eisen dat de iframe ook een externe, absolute src heeft (http(s)://
    // naar een ander domein) - precies het kenmerk van een echte
    // kwaadaardige doorverwijzing, en precies wat een upload-doelvenster
    // nooit heeft.
    if (!$verdacht && preg_match_all('/<iframe\b[^>]*>/i', $inhoud, $iframeTags)) {
        foreach ($iframeTags[0] as $iframeTag) {
            $heeftDisplayNone = preg_match('/style\s*=\s*["\']?[^"\'>]*display\s*:\s*none/i', $iframeTag);
            $heeftExterneSrc  = preg_match('/\bsrc\s*=\s*["\']https?:\/\//i', $iframeTag);
            if ($heeftDisplayNone && $heeftExterneSrc) {
                $reden = 'Verborgen iframe (display:none) met externe src - bekende techniek voor onzichtbare doorverwijzing/drive-by-injectie, VERDACHT';
                $verdacht = true;
                break;
            }
        }
    }

    // PATROON 21: Bekende webshell-naambanners. Deze specifieke, herkenbare
    // strings komen voor in nog steeds actief gebruikte, publiek
    // beschikbare webshell-families - dreigingsonderzoek (Recorded Future,
    // 2026) noemt WSO- en b374k-varianten nog altijd als de meest genoemde
    // open-source webshells. Vangt specifiek de kant-en-klare, ONGEWIJZIGDE
    // variant; een aanvaller die de banner zelf aanpast/obfusceert (heel
    // gangbaar, precies om dit soort signature-checks te ontlopen) wordt
    // hier niet door gevangen - dat is waar de gedrag-gebaseerde patronen
    // hierboven voor dienen. Bewust GEEN generieke/regionale namen
    // (Cyber Shell, Ninja Shell, IndoXploit e.d.) - daar is geen betrouwbare
    // aanwijzing voor dat die nog actueel voorkomen.
    //
    // LET OP (ontdekt augustus 2026, com_kunena op bmwcruiser.nl): een
    // kale substring-match (stripos) op "FilesMan" sloeg ook aan op
    // legitieme identifiers die toevallig met die letters beginnen, zoals
    // een klasse/helper genaamd "FilesManager" - heel aannemelijk in
    // bestanden die specifiek over bijlagebeheer gaan (UserItem.php,
    // UserAttachmentsDisplay.php). Daarom nu een woordgrens (\b) aan beide
    // kanten van elke banner, zodat "FilesMan" alleen als op zichzelf
    // staand woord telt, niet als voorvoegsel van een langer, onschuldig
    // woord.
    if (!$verdacht) {
        $webshellBanners = ['WSO 2.', 'wso_version', 'c99shell', 'c99madshell', 'r57shell', 'FilesMan', 'b374k'];
        foreach ($webshellBanners as $banner) {
            if (preg_match('/\b' . preg_quote($banner, '/') . '\b/i', $inhoud)) {
                $reden = "Bekende webshell-naambanner (\"{$banner}\") aangetroffen - BACKDOOR PATROON (kant-en-klare, ongewijzigde webshell)";
                $verdacht = true;
                break;
            }
        }
    }

    // PATROON 31: gsocket-signatuur (zie gsocketSignaturen()) - een PHP-bestand dat de gsocket-client binnenhaalt of
    // start. Komt in een normaal Joomla-bestand niet voor.
    if (!$verdacht) {
        foreach (gsocketSignaturen() as $signaal) {
            if (stripos($inhoud, $signaal) !== false) {
                $reden = "gsocket-signatuur (\"{$signaal}\") aangetroffen - ZEKER BACKDOOR (start of downloadt een omgekeerde shell via een relayserver)";
                $verdacht = true;
                break;
            }
        }
    }

    // PATROON 22: Cryptominer-signalen. Protocol-/toolnamen die specifiek
    // bij server-side cryptomining horen, ongeacht welke concrete pool
    // erachter zit - bewust GEEN dienstnaam zoals "Coinhive" (die dienst
    // bestaat sinds 2019 niet meer en zou dus hooguit een oude, allang
    // dode infectie kunnen raken, nooit een nieuwe).
    if (!$verdacht) {
        $minerStrings = ['xmrig', 'stratum+tcp://', 'cryptonight', 'crypto-loot', 'webminerpool'];
        foreach ($minerStrings as $signaal) {
            if (stripos($inhoud, $signaal) !== false) {
                $reden = "Cryptominer-signaal (\"{$signaal}\") aangetroffen - BACKDOOR PATROON (server-side cryptomining)";
                $verdacht = true;
                break;
            }
        }
    }

    // PATROON 23: str_rot13() + eval() - "Undergrounds Webshells"-familie
    // (auteur "haxorgt"). De hele payload (file manager + shell-commando's
    // + upload) zit in een heredoc-string die pas at runtime via
    // str_rot13() ontsleuteld en met eval() uitgevoerd wordt - geen van de
    // bovenstaande patronen (die op leesbare eval/base64-combinaties
    // zoeken) pikt dit op: geen zichtbare eval(base64_decode, geen tweede
    // <?php-tag in de brontekst (ontstaat pas na decodering), en geen
    // herkenbare stringmarkers (ook die zijn zelf geROT13'd). str_rot13()
    // heeft vrijwel geen legitiem gebruik in Joomla-extensies - combinatie
    // met eval() in hetzelfde bestand is op zichzelf al een zeer sterk
    // signaal. Ontdekt op touwslagerij.com (media/-submappen van
    // plg_system_osmylicensesmanager, com_templates en twee vendor-mappen),
    // sept 2026.
    if (!$verdacht && preg_match('/str_rot13\s*\(/i', $inhoud) && preg_match('/eval\s*\(/i', $inhoud)) {
        if (preg_match('/eval\s*\(\s*["\']?\?>["\']?\s*\.\s*str_rot13/i', $inhoud)) {
            $reden = 'eval("?>".str_rot13(...)) - exacte vingerafdruk van de "Undergrounds Webshells"-familie (str_rot13-versleutelde heredoc-payload), ZEKER BACKDOOR';
        } else {
            $reden = 'str_rot13() + eval() in hetzelfde bestand - vrijwel geen legitiem gebruik in Joomla-extensies, sterk verdacht op verborgen payload';
        }
        $verdacht = true;
    }

    // PATROON 24: verborgen bestemmings-URL via de ROT13-tabel + een externe aanvraag. De code bevat de letter-
    // vertaaltabel van ROT13 ("NOPQRSTUVWXYZABCDEFGHIJKLM...") als tekst, gebruikt die met strtr() om een versleutelde
    // URL te ontsleutelen, en haalt daarmee inhoud van een externe server op (curl/file_get_contents) om die aan
    // zoekmachines/bezoekers te tonen. Kenmerk van cloaking-/spam-injecties in Joomla-index.php-bestanden (de
    // "2DUAN"-familie, aangetroffen bij metius.nl, september 2026: de URL stond als "%34%31%35%35%2D%72%61..." in de
    // code). Beide onderdelen samen komen in legitieme code vrijwel nooit voor.
    if (!$verdacht && strpos($inhoud, 'NOPQRSTUVWXYZABCDEFGHIJKLM') !== false
        && preg_match('/\bstrtr\s*\(/i', $inhoud)
        && (preg_match('/\b(curl_exec|fsockopen)\s*\(/i', $inhoud)
            || (preg_match('/\bfile_get_contents\s*\(/i', $inhoud) && strpos($inhoud, '://') !== false))) {
        $reden = 'Versleutelde bestemming: ROT13-vertaaltabel met strtr() i.c.m. een externe aanvraag (curl/file_get_contents) - de URL van de externe server is verborgen in de code, typisch voor cloaking-/spam-injecties, BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 25: wachtwoord-hash-beveiligde bestandsschrijver: md5() van een verzoekparameter wordt vergeleken met een
    // vaste hash, en daarna wordt een bestand geschreven waarvan de NAAM ook uit het verzoek komt (fopen($var) + fwrite).
    // Dat is de verborgen achterdeur die bij dezelfde injectie hoorde (?pwd=...&gv=<bestandsnaam>): wie het wachtwoord
    // kent, kan bestanden aanmaken - en omdat de inhoud de naam bevat, ook een PHP-bestand.
    if (!$verdacht && preg_match('/md5\s*\(\s*\$_(REQUEST|POST|GET)\s*\[[^\]]+\]\s*\)/i', $inhoud)
        && preg_match('/==\s*[\'"][0-9a-f]{32}[\'"]/i', $inhoud)
        && preg_match('/fopen\s*\(\s*\$\w+/i', $inhoud)
        && preg_match('/fwrite\s*\(/i', $inhoud)) {
        $reden = 'Wachtwoord-hash (md5 van een verzoekparameter vergeleken met een vaste hash) i.c.m. een bestand schrijven met een naam uit het verzoek - verborgen bestandsschrijver, UPLOAD BACKDOOR PATROON';
        $verdacht = true;
    }

    // PATROON 30: dropper - verstopte PHP-code (base64/hex, evt. omgekeerd of gecomprimeerd) die naar een bestand
    // wordt weggeschreven, zonder eval() of verzoekinvoer. Zie detecteerDropper(). Ook toegevoegd als het bestand al om
    // een andere reden is gemeld: de proef van de payload helpt bij het opruimen (wat zet hij steeds terug?).
    $dropperProef = detecteerDropper($inhoud);
    if ($dropperProef !== null) {
        $dropperReden = 'DROPPER - bevat verstopte PHP-code (base64/hex) en schrijft naar een bestand: zet een achterdeur (opnieuw) neer, '
            . 'ook nadat die is opgeruimd. Begin van de verstopte code: "' . $dropperProef . '", BACKDOOR PATROON';
        if ($verdacht) {
            $reden .= ' [+ ' . $dropperReden . ']';
        } else {
            $reden = $dropperReden;
            $verdacht = true;
        }
    }

    // PATROON 27: bekende, complete remote-beheerscripts (zie detecteerBekendRemoteBeheerscript()).
    // Als herkend, gaat de naam van het script vóór een eventuele algemenere reden die al gevonden was.
    $beheerscript = detecteerBekendRemoteBeheerscript($inhoud);
    if ($beheerscript !== null) {
        $reden = $verdacht ? $beheerscript . ' [+ ' . $reden . ']' : $beheerscript;
        $verdacht = true;
    }

    // PATROON 28: verborgen lader (eval('goto ...'), stream-wrapper-include in een base64-reeks, vermomde include) -
    // zie detecteerVerborgenLader(). Net als PATROON 26 ook toegevoegd als het bestand al om een andere reden is gemeld:
    // het pad van de payload is dan precies de informatie die nodig is om op te ruimen.
    $lader = detecteerVerborgenLader($inhoud);
    if ($lader !== null) {
        $laderReden = $lader['reden'];
        if (!empty($lader['payloads'])) {
            $siteRoot = $GLOBALS['startMap'] ?? dirname($bestandpad);
            $delen = [];
            foreach ($lader['payloads'] as $payloadPad) {
                $bestaat = is_file(rtrim($siteRoot, '/') . '/' . $payloadPad);
                $delen[] = $payloadPad . ($bestaat ? ' - STAAT ER NOG, ook verwijderen' : ' - al weg');
            }
            $laderReden .= '. Laadt payload: ' . implode('; ', $delen);
        }
        // Zit de lader als losse regel in een verder normaal bestand (een kernbestand, een templatebestand)? Dan is
        // quarantaine of verwijderen de verkeerde actie: daarmee verdwijnt ook de echte code en valt de site uit.
        // Bij de aanleiding stond hij in libraries/loader.php, dat bij elke paginaweergave wordt geladen.
        if (strlen($inhoud) > 3000) {
            $laderReden .= '. LET OP: dit lijkt een INJECTIE in een bestaand bestand - niet in quarantaine zetten of verwijderen (dan valt de site uit), '
                . 'maar vervangen door een schoon exemplaar (kernbestand: officieel Joomla-pakket; template/extensie: opnieuw installeren)';
        }
        if ($verdacht) {
            $reden .= ' [+ ' . $laderReden . ']';
        } else {
            $reden = $laderReden;
            $verdacht = true;
        }
    }

    // PATROON 29: functienamen uit een tekentabel (goto + eval + range-tabel / losse ge-escapete tekens) - zie
    // detecteerTekentabelObfuscatie().
    $tabelMelding = detecteerTekentabelObfuscatie($inhoud);
    if ($tabelMelding !== null) {
        if ($verdacht) {
            $reden .= ' [+ ' . $tabelMelding . ']';
        } else {
            $reden = $tabelMelding;
            $verdacht = true;
        }
    }

    // PATROON 32 (sinds 1.44): lader zonder eval() - goto + include van een variabel pad, zie detecteerGotoIncludeLader().
    $gotoLader = detecteerGotoIncludeLader($inhoud);
    if ($gotoLader !== null) {
        if ($verdacht) {
            $reden .= ' [+ ' . $gotoLader . ']';
        } else {
            $reden = $gotoLader;
            $verdacht = true;
        }
    }

    // PATROON 26: eval()/assert() op invoer uit het verzoek - ook via tussenvariabelen en een "versleutel"-stap.
    // Wordt óók uitgevoerd als het bestand al door een ander patroon (bv. de locatie) is gemeld: de inhoudelijke reden
    // hoort er dan bij, want dat is het bewijs dat het echt een achterdeur is en niet alleen een verdachte plek.
    $evalMelding = detecteerEvalOpVerzoekinvoer($inhoud);
    if ($evalMelding !== null) {
        if ($verdacht) {
            $reden .= ' [+ ' . $evalMelding . ']';
        } else {
            $reden = $evalMelding;
            $verdacht = true;
        }
    }

    if ($verdacht) {
        $vondsten[] = [
            'naam' => str_replace(__DIR__, '', $bestandpad),
            'reden' => $reden,
            'risico' => bepaalRisico($reden),
            'bestandspad' => $bestandpad,
            'gewijzigd' => date('Y-m-d H:i', filemtime($bestandpad)),
            'grootte' => strlen($inhoud),
        ];
    }
}

// ============================================================================
// VERDACHTE .HTACCESS-BESTANDEN
// ============================================================================
//
// Symptomen die we hier specifiek herkennen (gezien op deze site):
//   1. Een .htaccess buiten de root - een schone Joomla-installatie plaatst
//      er normaal maar één, in de root van de site.
//   2. Een FilesMatch-blok met "Require all denied" op een lijst
//      (php/phtml/.suspected/etc.) - dit is precies de zelfbeschermings-
//      truc die we op deze site in vrijwel elke map aantroffen: het
//      voorkomt dat scanners of de eigenaar de eigen backdoor-bestanden
//      via een directe request kunnen aanroepen of laten uitvoeren.
/**
 * Bekende, automatisch door extensies gegenereerde .htaccess-bestanden die
 * legitiem scriptuitvoering blokkeren in hun eigen upload-/afbeeldingenmap
 * (via <FilesMatch>) - een goede beveiligingsmaatregel op zich, maar die
 * anders ten onrechte als "meer dan een simpel deny-blok" gemeld wordt.
 * Herkenning gebeurt op een specifieke, herkenbare tekstsignatuur in de
 * inhoud zelf (niet zomaar op de aanwezigheid van FilesMatch alleen, want
 * dát kan net zo goed door een echte backdoor gebruikt worden).
 */
function isBekendGoedaardigeHtaccess(string $inhoud): bool
{
    $bekendeSignaturen = [
        'generated automatically by iCagenda',
        'automatically generated by Admin Tools',
    ];

    foreach ($bekendeSignaturen as $signatuur) {
        if (stripos($inhoud, $signatuur) !== false) {
            return true;
        }
    }

    return false;
}

/**
 * Zoekt auto_prepend_file/auto_append_file in een php.ini/.user.ini (directive = waarde) of een .htaccess (php_value).
 * PHP laadt zo'n bestand bij ELK PHP-verzoek in die map en alles eronder, dus ook voor index.php en de
 * beheeromgeving, zonder dat er een regel in Joomla zelf verandert.
 *
 * Aangetroffen (december 2026, na de YOOtheme-exploit): een .user.ini in de root met alleen een auto_prepend_file naar
 * een eigen bestand van de aanvaller. De root-.user.ini staat op de lijst met vertrouwde namen en de controle op
 * verzwakkende instellingen keek hier niet naar, dus er kwam geen enkele melding.
 *
 * Eén regel is genoeg voor een melding. Een firewall of beveiligingsdienst van de hostingpartij laadt zichzelf soms ook
 * zo; bewust geen uitzondering op bestandsnaam of commentaar, want die kan een aanvaller overnemen. Vertrouwen volstaat.
 */
function zoekAutoPrependRegels(string $inhoud, string $bestandpad, string $startMap): array
{
    $isHtaccess = strtolower(basename($bestandpad)) === '.htaccess';
    $patroon = $isHtaccess
        ? '/^[ \t]*php_(?:admin_)?value[ \t]+(auto_(?:prepend|append)_file)[ \t]+(.+)$/im'
        : '/^[ \t]*(auto_(?:prepend|append)_file)[ \t]*=(.*)$/im';
    if (!preg_match_all($patroon, $inhoud, $treffers, PREG_SET_ORDER)) {
        return [];
    }

    $redenen = [];
    foreach ($treffers as $t) {
        $waarde = trim($t[2]);
        if (preg_match('/^(["\'])(.*?)\1/', $waarde, $m)) {
            $waarde = trim($m[2]);
        } elseif (!$isHtaccess) {
            $waarde = trim(preg_replace('/;.*$/', '', $waarde));
        }
        if ($waarde === '' || strtolower($waarde) === 'none') {
            continue; // leeg of "none" zet het juist uit
        }

        $doel = preg_match('#^(/|[A-Za-z]:[\\\\/])#', $waarde) ? $waarde : dirname($bestandpad) . '/' . $waarde;
        $toestand = @is_file($doel)
            ? 'dat bestand staat er nog'
            : 'dat bestand is niet gevonden (al verwijderd, of niet leesbaar voor het scanscript)';
        $redenen[] = strtolower($t[1]) . ' laadt "' . str_replace(rtrim($startMap, '/') . '/', '', $waarde)
            . '" bij elk PHP-verzoek; ' . $toestand . '. Een firewall of beveiligingsdienst van je hostingpartij kan dit zelf zo instellen: '
            . 'herken je het bestand, kies dan Vertrouwen. Zo niet, dan kan een aanvaller zo zijn code actief houden, buiten Joomla om: '
            . 'haal EERST deze regel weg en wacht 5 minuten (PHP onthoudt een .user.ini standaard zo lang), verwijder '
            . 'daarna pas het geladen bestand: andersom geeft elke PHP-pagina een fatale fout';
    }

    return array_values(array_unique($redenen));
}

/**
 * Regels die een aanvaller in een verder normale .htaccess zet om zijn eigen toegang te houden. De rest van het
 * bestand (de gewone Joomla-regels) blijft dan intact, dus de controle op zelfbescherming ziet niets.
 *
 * Aangetroffen (december 2026, na de YOOtheme-exploit), in één root-.htaccess:
 *  1. RewriteRule ^<willekeurige naam>.php$ - [L], bovenaan: dat ene bestand blijft rechtstreeks aan te roepen, wat
 *     de regels eronder ook blokkeren.
 *  2. Een blokkade van de customizer (het gebruikte lek) voor iedereen behalve één vast IP-adres. Lijkt een
 *     beveiliging, maar houdt alleen andere aanvallers (en de beheerder) buiten.
 */
function zoekAanvallersregelsInHtaccess(string $inhoud, string $bestandpad): array
{
    $redenen = [];
    $isAdminTools = stripos($inhoud, 'automatically generated by Admin Tools') !== false;
    $doorlaten = [];
    $voorwaarden = [];

    foreach (preg_split('/\r\n|\r|\n/', $inhoud) as $regel) {
        $regel = trim($regel);
        if (preg_match('/^RewriteCond\s+(.+)$/i', $regel, $m)) {
            $voorwaarden[] = $m[1];
            continue;
        }
        if (!preg_match('/^RewriteRule\s+(\S+)\s+(\S+)(?:\s+\[([^\]]*)\])?/i', $regel, $m)) {
            continue;
        }
        $vlaggen = array_map('trim', explode(',', strtoupper($m[3] ?? '')));

        // 1. Eén vast PHP-bestand in de root, images/, media/ of tmp/ ongemoeid doorlaten.
        if ($m[2] === '-' && array_intersect($vlaggen, ['L', 'LAST', 'END'])
            && !array_intersect($vlaggen, ['F', 'FORBIDDEN', 'G', 'GONE'])) {
            $naam = str_replace('\\', '', trim($m[1], '"\'^$'));
            $naam = ltrim($naam, '/');
            if (preg_match('#^(?:(?:images|media|tmp)/)?[A-Za-z0-9_.-]+\.(?:php\d?|phtml|phar)$#i', $naam)
                && strtolower($naam) !== 'index.php') {
                $doel = dirname($bestandpad) . '/' . $naam;
                $bestaat = @is_file($doel);
                // Het scanscript van een monitor staat er zelf vaak ook zo in.
                $kop = $bestaat ? (string) @file_get_contents($doel, false, null, 0, 4096) : '';
                $isEigen = $naam === basename(__FILE__) || isEigenScanScriptInhoud($kop);
                // In een .htaccess van Admin Tools blijven regels voor verwijderde bestanden gewoon staan.
                if (!$isEigen && ($bestaat || !$isAdminTools)) {
                    $doorlaten[$naam] = $naam . ($bestaat ? ' (staat er nog)' : ' (niet gevonden)');
                }
            }
        }

        // 2. Blokkade van customizer/graphql/com_ajax met een uitzondering voor een vast IP-adres.
        if (array_intersect($vlaggen, ['F', 'FORBIDDEN'])) {
            $alles = implode("\n", $voorwaarden) . "\n" . $m[1];
            if (preg_match('/customizer|graphql|com_ajax/i', $alles)) {
                foreach ($voorwaarden as $voorwaarde) {
                    if (preg_match('/^\S*(?:REMOTE_ADDR|X-Forwarded-For|CF-Connecting-IP)\S*\s+!(\S+)/i', $voorwaarde, $v)
                        && preg_match('/\d{1,3}(?:\.\d{1,3}){1,3}|[0-9a-f]{1,4}(?::[0-9a-f]{0,4}){2,7}/i', str_replace('\\', '', $v[1]), $ip)) {
                        $redenen[] = 'blokkeert de customizer/com_ajax voor iedereen behalve IP-adres ' . $ip[0]
                            . ' - is dat niet je eigen adres of dat van je hostingpartij, dan houdt een aanvaller zo het lek voor zichzelf open';
                    }
                }
            }
        }
        $voorwaarden = [];
    }

    if (!empty($doorlaten)) {
        array_unshift($redenen, 'RewriteRule die een los PHP-bestand altijd doorlaat: ' . implode(', ', $doorlaten)
            . ' - zo houdt een aanvaller zijn webshell bereikbaar');
    }
    if (preg_match('/\bJZK\d*[-_]MITIGASI\b|\bjzk_self\b/i', $inhoud)) {
        $redenen[] = 'bevat het merkteken (JZK-MITIGASI) van een bekende aanvalskit';
    }

    return array_values(array_unique($redenen));
}

function scanHtaccessVoorMalware($bestandpad, &$vondsten, $startMap, bool $isWebrootMap = false)
{
    if (!@is_readable($bestandpad)) {
        return;
    }

    $inhoud = @file_get_contents($bestandpad, false, null, 0, 1024 * 1024);
    if ($inhoud === false) {
        return;
    }

    // Vóór de uitzonderingen hieronder: deze regels kunnen ook in een .htaccess van een bekende extensie zijn bijgezet.
    $aanvallersregels = array_merge(
        zoekAutoPrependRegels($inhoud, $bestandpad, $startMap),
        zoekAanvallersregelsInHtaccess($inhoud, $bestandpad)
    );

    if (empty($aanvallersregels) && isBekendGoedaardigeHtaccess($inhoud)) {
        return;
    }

    // AWStats is een losse, door de hostingpartij zelf geplaatste tool voor
    // bezoekersstatistieken - geen onderdeel van de Joomla-site zelf. Op
    // mapnaam uitgezonderd, maar ALLEEN van de lichte "ongebruikelijke
    // .htaccess"-melding hieronder (AWStats' eigen .htaccess varieert per
    // versie). De kritieke patronen worden ook hier gewoon gemeld: in
    // oktober 2026 stond in awstats/ precies dezelfde kwaadaardige .htaccess
    // (plus twee backdoors), die door een volledige uitzondering op mapnaam
    // onzichtbaar bleef.
    $isAwstatsMap = strtolower(basename(dirname($bestandpad))) === 'awstats';

    // Akeeba Backup (zowel de oudere "com_akeeba" als de nieuwere
    // "com_akeebabackup"-naamgeving) plaatst standaard een eigen
    // .htaccess in zijn backup-map, die vaker dan een kaal deny-blok
    // bevat (bijv. een FilesMatch-blok om alle bestandstypes te blokkeren,
    // niet alleen php) - een bekend, vast patroon van de extensie zelf,
    // geen aanwijzing voor iets verdachts. Uitgesloten op pad, niet op
    // inhoud (die kan per Akeeba-versie verschillen).
    $genormaliseerdPadKleinLetters = strtolower(str_replace('\\', '/', $bestandpad));
    if (empty($aanvallersregels) && preg_match('#/com_akeeba(backup)?/backup/\.htaccess$#', $genormaliseerdPadKleinLetters)) {
        return;
    }

    $redenen = [];
    $kritiek = false;

    if (!empty($aanvallersregels)) {
        $redenen[] = 'VERDACHTE REGELS: ' . implode(' | ', $aanvallersregels)
            . '. Horen ze er niet, haal dan alleen deze regels weg; het hele bestand verwijderen haalt ook de gewone Joomla-regels weg';
        $kritiek = true;
    }

    // Het echte gevaar: FilesMatch + een deny-regel op php/phtml/.suspected-
    // achtige extensies - dit is de zelfbeschermingstruc die we op deze site
    // massaal aantroffen. Dit alleen is voldoende voor een KRITIEKE melding.
    // Zowel de nieuwere Apache 2.4-schrijfwijze ("Require all denied") als
    // de oudere, nog altijd veelgebruikte Apache 2.2-schrijfwijze ("Order
    // allow,deny" + "Deny from all") worden herkend - een echt aangetroffen
    // exemplaar bleek de oudere schrijfwijze te gebruiken, dus alleen op de
    // nieuwere controleren zou dit soort gevallen missen.
    $heeftDenyRegel = preg_match('/Require\s+all\s+denied/i', $inhoud)
        || (preg_match('/Deny\s+from\s+all/i', $inhoud) && preg_match('/Order\s+allow\s*,\s*deny/i', $inhoud));

    if (preg_match('/FilesMatch/i', $inhoud) && $heeftDenyRegel) {
        if (preg_match('/\.\s*\(.*\b(php\d?|phtml|suspected|phar)\b/i', $inhoud) || stripos($inhoud, 'suspected') !== false) {
            $redenen[] = 'FilesMatch + deny-regel (Require all denied, of Order/Deny from all) op php/phtml/.suspected-achtige extensies - '
                . 'typische zelfbescherming van een backdoor (blokkeert scanners/direct aanroepen van de eigen malware-bestanden)';
            $kritiek = true;
        }
    }

    // Een RewriteRule die alles naar index.php stuurt, buiten de root, is ook
    // een sterk signaal (dat was het cloaking-mechanisme op deze site).
    if (preg_match('/RewriteRule\s+\.\s+index\.php/i', $inhoud)) {
        $redenen[] = 'RewriteRule die alle requests naar index.php stuurt (cloaking-patroon) in een .htaccess buiten de root';
        $kritiek = true;
    }

    // Locatie buiten de root is op zichzelf GEEN bewijs van malware - veel
    // Joomla-extensies (bv. Akeeba backup, Composer-vendor-mappen) plaatsen
    // bewust een klein defensief .htaccess-je ("deny from all") in hun eigen
    // map om directory-browsing te blokkeren. Alleen melden als aparte,
    // lichte waarschuwing zodat je het kan verifiëren, niet als kritiek.
    // $isWebrootMap: de .htaccess staat in een webroot van het account (bv. public_html, met de site zelf in een submap
    // daaronder) - daar is een uitgebreide .htaccess heel gewoon, dus geen "ongebruikelijk buiten de root"-melding.
    if (!$kritiek && !$isAwstatsMap && !$isWebrootMap) {
        $genormaliseerdeRoot = rtrim(str_replace('\\', '/', $startMap), '/');
        $genormaliseerdeMap = rtrim(str_replace('\\', '/', dirname($bestandpad)), '/');
        $isKleinDefensiefBlok = strlen($inhoud) < 400 && !preg_match('/RewriteRule|RewriteCond|FilesMatch/i', $inhoud);
        if ($genormaliseerdeMap !== $genormaliseerdeRoot && !$isKleinDefensiefBlok) {
            $redenen[] = 'Ongebruikelijke .htaccess buiten de root (in "' . str_replace($startMap, '', dirname($bestandpad)) . '") '
                . 'met meer dan een simpel deny-blok - handmatig controleren';
        }
    }

    if (!empty($redenen)) {
        $redenTekst = ($kritiek ? '[KRITIEK] ' : '[TER INFO] ') . implode(' | ', $redenen);
        $vondsten[] = [
            'naam' => str_replace($startMap, '', $bestandpad),
            'reden' => $redenTekst,
            'risico' => $kritiek ? 75 : 30,
            'bestandspad' => $bestandpad,
            'gewijzigd' => date('Y-m-d H:i', filemtime($bestandpad)),
            'grootte' => strlen($inhoud),
        ];
    }
}

/**
 * Herkent of een aangetroffen "<?" op een gegeven positie het begin is van
 * een onschuldige, XML-/SGML-achtige "processing instruction" (bv. "<?xml
 * version=...? >", "<?xpacket begin=...? >", "<?adobe-xap-filters esc=...? >")
 * in plaats van een echte PHP-openingstag.
 *
 * Principe i.p.v. een losse, steeds groeiende woordenlijst: een generieke
 * processing instruction heeft de vorm "<?naam ...? >" met een naam van
 * kleine letters/cijfers/koppeltekens, en bevat NERGENS een PHP-variabele-
 * sigil ($) - dat laatste is precies wat écht PHP-code (vrijwel) altijd wél
 * heeft. "<?php" en "<?=" zijn hierop een uitzondering: die worden ALTIJD
 * als echte PHP-tag behandeld, ongeacht wat erna komt, want die twee vormen
 * hebben geen andere legitieme betekenis dan "hier begint PHP-code".
 *
 * Ontdekt nadat een eerdere versie, die alleen "xml" en "xpacket" met naam
 * uitsloot, alsnog aansloeg op een heel gewone, originele foto: die bleek
 * behalve de twee "xpacket"-varianten ook nog een "<?adobe-xap-filters
 * esc=...? >" te bevatten - onderdeel van dezelfde, standaard Adobe XMP-
 * metadata-wrapper, maar met een andere naam dan de al uitgesloten twee.
 */
function isXmlAchtigeProcessingInstructie(string $inhoud, int $tagPositie): bool
{
    $eindePositie = strpos($inhoud, '?>', $tagPositie);
    $venster = $eindePositie !== false
        ? substr($inhoud, $tagPositie, $eindePositie - $tagPositie + 2)
        : substr($inhoud, $tagPositie, 500);

    // "<?php" en "<?=" zijn ALTIJD een echte PHP-tag, nooit een processing
    // instruction - deze twee vormen hebben immers geen andere betekenis.
    if (preg_match('/^<\?(php\b|=)/i', $venster)) {
        return false;
    }

    // Generieke XML-/SGML-achtige processing instruction: "<?" direct
    // gevolgd door een naam van kleine letters/cijfers/koppeltekens, zonder
    // dat er ergens in het venster (tot en met de afsluitende "? >") een
    // PHP-variabele-sigil ($) voorkomt.
    return (bool) (preg_match('/^<\?[a-z][a-z0-9-]*(\s|\?>)/i', $venster) && strpos($venster, '$') === false);
}

/**
 * Lichte, EXTENSIE-ONAFHANKELIJKE inhoudscontrole - alleen toegepast binnen
 * bekende uploadmappen (images/tmp/media, zie $gevoeligeUploadmapNamen
 * hieronder). De gewone extensie-gebaseerde controle (isPhpUitvoerbareExtensie())
 * leest een bestand nooit als de extensie niet overeenkomt - dat mist twee
 * bekende trucs die specifiek op uploadmappen gericht zijn:
 *   - de dubbele-extensietruc, bv. "foto.php.gif" (eindigt op .gif, dus
 *     genegeerd door de gewone check, terwijl de inhoud echt PHP is);
 *   - een bestand zonder enige extensie (bv. "sourcerer_php_<hash>",
 *     bewust vermomd als een naam die bij een bekende, legitieme extensie
 *     past - RegularLabs' Sourcerer in dit geval).
 * Allebei daadwerkelijk aangetroffen (augustus 2026, tmp/-map).
 *
 * Bewust een lage bestandsgrootte-grens: een echte foto/video in een
 * uploadmap is vrijwel altijd groter dan dit, terwijl de aangetroffen
 * verstopte payloads stuk voor stuk enkele honderden tot ~1.100 bytes
 * waren. Zonder deze grens zou elk groot mediabestand in de uploadmap
 * volledig ingelezen moeten worden, wat de scan onnodig zwaar maakt voor
 * vrijwel zekere valse positieven.
 */
function scanNietPhpBestandOpVerstopteCode($bestandpad, &$backdoorVondsten, &$mogelijkLegitiem, $ignoreerBestanden, $startMap)
{
    if (!@is_readable($bestandpad)) {
        return;
    }

    // Bekende, legitieme code-/opmaak-/documentextensies overslaan: deze
    // horen weliswaar niet per se in images/tmp thuis, maar bevatten in de
    // praktijk vaker onschuldig de tekens "<?php" (bv. documentatie,
    // voorbeeldcode in een syntax-highlighter, of simpelweg tekst erover)
    // dan een daadwerkelijk verstopte backdoor - dat leverde bij een eerste
    // versie van deze check al een valse-positief op. De focus blijft
    // bewust op bestanden zonder extensie en op afbeeldings-/document-
    // achtige extensies, want dát is precies waarmee een backdoor zich in
    // een uploadmap vermomt.
    $overgeslagenExtensies = ['js', 'css', 'json', 'md', 'less', 'scss', 'map', 'sql', 'yml', 'yaml'];
    $extensie = strtolower(pathinfo($bestandpad, PATHINFO_EXTENSION));
    // Een verborgen bestand als ".AOZ2rZ" heeft voor pathinfo() de "extensie" AOZ2rZ - in werkelijkheid heeft het er geen.
    if (preg_match('/^\.[^.]+$/', basename($bestandpad))) {
        $extensie = '';
    }
    if ($extensie !== '' && in_array($extensie, $overgeslagenExtensies, true)) {
        return;
    }

    // Bestanden zonder extensie mogen groter zijn: de "aqua"-achterdeur in .cagefs/tmp was 61.997 bytes en viel net
    // buiten de oude grens van 60.000. Een foto heeft altijd een extensie, dus dit maakt de scan nauwelijks zwaarder.
    $maxGrootte = $extensie === '' ? 1024 * 1024 : 60000;
    $grootte = @filesize($bestandpad);
    if ($grootte === false || $grootte === 0 || $grootte > $maxGrootte) {
        return;
    }

    $inhoud = @file_get_contents($bestandpad);
    if ($inhoud === false || $inhoud === '') {
        return;
    }

    // Zoek naar élke vorm van een PHP-openingstag: "<?php", de korte
    // echo-tag "<?=", én de kale korte tag "<?" (bv. "<? $a=...;"). Die
    // laatste twee werden eerder bewust NIET meegenomen (een reeks van
    // 2-3 bytes komt in binaire data simpelweg te vaak toevallig voor),
    // maar de leesbaarheidscontrole hieronder (het venster ná de tag moet
    // er ook daadwerkelijk als broncode uitzien) vangt dat toevalsrisico
    // inmiddels al af - en de kale korte tag is precies de vorm die bij
    // een concreet aangetroffen GIF/PHP-polyglot-webshell werd gebruikt
    // (GIF89a-header direct gevolgd door "<? $a=..."), specifiek om
    // detectie op de langere "<?php" te omzeilen.
    //
    // GENERIEKE uitzondering voor XML-/SGML-achtige processing instructions
    // (bv. "<?xml version=...? >", "<?xpacket begin=...? >", "<?adobe-xap-
    // filters esc=...? >") i.p.v. een steeds groeiende, losse woordenlijst.
    // Eén enkele, echte foto bleek bij nader onderzoek zomaar DRIE van dit
    // soort "<?"-voorkomens te bevatten (de volledige Adobe XMP-metadata-
    // wrapper: "<?xpacket begin=...? >", "<?adobe-xap-filters esc=...? >" én
    // "<?xpacket end=...? >") - een eerdere versie die alleen "xml" en
    // "xpacket" met naam uitsloot, miste de tweede en bleef daardoor toch
    // nog onterecht aanslaan. Elk toekomstig, nog onbekend PI-achtig
    // voorschriftje (welke naam dan ook) wordt nu automatisch net zo
    // herkend, zie isXmlAchtigeProcessingInstructie() hieronder.
    //
    // "<?php" en "<?=" worden daarbij ALTIJD als echte PHP-tag behandeld,
    // ongeacht wat erna komt.
    if (!preg_match_all('/<\?/', $inhoud, $alleTagsMatch, PREG_OFFSET_CAPTURE)) {
        return; // geen PHP-openingstag aangetroffen, verder geen actie nodig
    }
    $tagPositie = false;
    foreach ($alleTagsMatch[0] as $tagVondst) {
        $kandidaatPositie = $tagVondst[1];
        if (isXmlAchtigeProcessingInstructie($inhoud, $kandidaatPositie)) {
            continue; // legitieme XML-/XMP-achtige processing instruction, overslaan
        }
        $tagPositie = $kandidaatPositie;
        break;
    }
    if ($tagPositie === false) {
        return; // alle aangetroffen "<?"-voorkomens waren legitieme processing instructions
    }

    // Vervolgcontrole: ziet het stuk NA de tag er ook daadwerkelijk als
    // leesbare (PHP-)broncode uit, of is dit gewoon toevallige binaire
    // troep die toevallig met "<?php" begint? Echte broncode bestaat
    // vrijwel volledig uit leesbare ASCII-tekens/witruimte; binaire
    // beelddata ernaast is dat typisch niet. Bewust ruim genomen venster
    // (300 bytes) zodat ook een korte payload gevolgd door verdere
    // (evt. binaire) troep verderop in het bestand niet ten onrechte wordt
    // afgekeurd.
    $venster = substr($inhoud, $tagPositie, 300);
    $aantalLeesbaar = preg_match_all('/[\x09\x0A\x0D\x20-\x7E]/', $venster);
    $leesbareVerhouding = strlen($venster) > 0 ? $aantalLeesbaar / strlen($venster) : 0;
    if ($leesbareVerhouding < 0.90) {
        return; // ziet eruit als toevallige binaire ruis, geen echte broncode
    }

    // Extra scrutiny, alléén voor de ambigue KALE korte tag (dus niet voor
    // "<?php"/"<?=" - die twee zijn zo specifiek dat verdere twijfel niet
    // nodig is): het percentage-leesbaar-criterium hierboven is getest tegen
    // GECOMPRIMEERDE beeldformaten (JPEG) en werkt daar goed, maar een
    // ONGECOMPRIMEERD formaat zoals BMP slaat ruwe pixelbytes rechtstreeks
    // op - bij een lichtgekleurde afbeelding (bv. een boekomslag met een
    // lichte achtergrond) kan zo'n venster toevallig ruim boven de 90%-
    // grens uitkomen zonder ook maar enigszins op code te lijken. Concreet
    // aangetroffen bij een echt, onschuldig BMP-bestand (augustus 2026).
    // Daarom hier aanvullend eisen dat het venster ook daadwerkelijk iets
    // bevat dat op PHP-syntax lijkt: een "$variabele" of een bekende
    // gevaarlijke functienaam - iets wat toevallige ruis, in tegenstelling
    // tot puur toevallig veel leesbare tekens, vrijwel nooit oplevert.
    $isKaleKorteTag = !preg_match('/^<\?(php\b|=)/i', $venster);
    if ($isKaleKorteTag) {
        $lijktOpPhpSyntax = preg_match('/\$[a-zA-Z_]\w*/', $venster)
            || preg_match('/\b(eval|assert|system|exec|shell_exec|passthru|popen|proc_open|base64_decode|base64_encode|create_function|gzinflate|gzuncompress|str_rot13)\s*\(/i', $venster);
        if (!$lijktOpPhpSyntax) {
            return; // toevallig veel leesbare tekens, maar nergens iets dat op PHP lijkt
        }
    }

    // Wél een PHP-openingstag: alsnog door dezelfde patroonherkenning halen
    // als een normaal .php-bestand (kan alsnog een concrete backdoor-vondst
    // toevoegen aan $backdoorVondsten).
    $aantalVondstenVoor = count($backdoorVondsten);
    scanPhpVoorBackdoors($bestandpad, $backdoorVondsten, $mogelijkLegitiem, $ignoreerBestanden);

    // Ook als geen van de specifieke patronen raakte: een PHP-openingstag in
    // een bestand met een niet-PHP(-achtige) extensie, in een uploadmap, is
    // op zichzelf al reden genoeg voor een melding - dit is precies de
    // dubbele-extensietruc/naamvermomming zelf, los van wat de PHP-code doet.
    if (count($backdoorVondsten) === $aantalVondstenVoor) {
        $backdoorVondsten[] = [
            'naam' => str_replace($startMap, '', $bestandpad),
            'reden' => 'PHP-openingstag aangetroffen in een bestand met een niet-PHP(-achtige) extensie in een uploadmap - '
                . 'mogelijke dubbele-extensietruc (bv. "foto.php.gif") of vermomd bestand zonder passende extensie, VERDACHT',
            'risico' => 70,
            'bestandspad' => $bestandpad,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($bestandpad) ?: time()),
            'grootte' => strlen($inhoud),
        ];
    }
}

// ============================================================================
// SCAN ALLES RECURSIEF VOOR BACKDOORS
// ============================================================================

/**
 * Bekende, legitieme third-party libraries die door hun programmeerstijl
 * (dynamische functie-aanroepen i.c.m. bestandsfuncties, create_function())
 * regelmatig als valse-positief backdoor worden herkend.
 *
 * Uitsluiting gebeurt op INHOUD, niet op pad: een bestand wordt alleen
 * overgeslagen als de SHA-256 van zijn inhoud exact overeenkomt met een
 * vastgelegde, gecontroleerde variant van dat bestand. Een pad- of
 * bestandsnaam-uitsluiting zou een blinde vlek zijn - een aanvaller kan onder
 * hetzelfde pad een backdoor neerzetten en die wordt dan nooit meer gescand.
 * Hier valt een gewijzigd bestand direct weer onder de gewone scan, en een
 * identiek exemplaar op een andere plek (bv. dezelfde library in een andere
 * extensie) wordt juist wél herkend.
 *
 * Regeleinden worden voor de hash genormaliseerd (\r\n => \n), zodat een
 * CRLF- en een LF-variant van hetzelfde bestand dezelfde vingerafdruk hebben.
 * Zelf de hash bepalen: tr -d '\r' < bestand.php | sha256sum
 *
 * Nieuwe variant toevoegen: eerst de inhoud controleren (bv. vergelijken met
 * de officiële release) en bij de juiste bestandsnaam de hash + een korte
 * herkomst/toelichting zetten. Bestandsnaam staat er alleen bij om niet elk
 * PHP-bestand te hoeven hashen; de hash bepaalt de uitkomst.
 *
 * Eerder hier (verwijderd, augustus/september 2026):
 *  - Smarty's {mailto}: herkent PATROON 20 nu zelf op inhoud
 *    (isPhpZijdigeUnescapeEncoder()).
 *  - RegularLabs helpers/assignments/php.php: bestaat niet meer in de
 *    huidige Regular Labs Library (src/Php.php, die schoon scant).
 */
function isBekendeLegitiemeLibrary(string $volledigPad, string $startMap): bool
{
    // bestandsnaam (kleine letters) => [ sha256 => herkomst ]
    static $bekendeBestanden = [
        'phpquery.php' => [
            '1bda9c57c8ab6ac65fd125a1d71abc0d062a5b6a25e520ee276f701f02194d93'
                => 'phpQuery 0.9.5 (one-file-build, plus PHP 8-compatibiliteitspatches), meegeleverd door com_rsseo',
        ],
    ];

    $bestandsnaam = strtolower(basename(str_replace('\\', '/', $volledigPad)));
    if (!isset($bekendeBestanden[$bestandsnaam])) {
        return false;
    }

    // Niet uitleesbaar of onverwacht groot: nooit blind overslaan.
    $grootte = @filesize($volledigPad);
    if ($grootte === false || $grootte > 2 * 1024 * 1024 || !@is_readable($volledigPad)) {
        return false;
    }

    $inhoud = @file_get_contents($volledigPad);
    if ($inhoud === false) {
        return false;
    }

    $hash = hash('sha256', str_replace("\r\n", "\n", $inhoud));

    return isset($bekendeBestanden[$bestandsnaam][$hash]);
}

/**
 * Herkent alle extensies die door minstens één veelgebruikte Apache-/
 * LiteSpeed-/hostingconfiguratie als PHP (of, bij .shtml, als server-side-
 * uitvoerbaar) kunnen worden aangemerkt.
 *
 * Uitgebreid n.a.v. een echte vondst (augustus 2026, images/- en tmp-map)
 * waarbij een geautomatiseerde uploadtool exact dezelfde payload onder
 * tientallen extensie-varianten plaatste (up_1031.pHp, up_1946.Pht,
 * up_6089.PhP5, up_6220.php8, ...) om te testen welke extensie de server
 * daadwerkelijk als PHP uitvoert. De eerdere, vaste lijst
 * (.php/.phtml/.php5/.phar, met maar één cijfer na "php") miste daarbij
 * o.a. .pht, .shtml en meercijferige varianten als .php56 - precies de
 * varianten die in die uploadgolf zaten.
 */
function isPhpUitvoerbareExtensie(string $bestandsnaam): bool
{
    return (bool) preg_match('/\.(phtml|pht|phar|shtml|php\d*)$/i', $bestandsnaam);
}

/**
 * Controleert een php.ini/.user.ini-bestand op een combinatie van
 * beveiligingsverzwakkende directives - kenmerkend voor een "sleutel zonder
 * slot" die een aanvaller vlak vóór (of samen met) een webshell neerzet, om
 * lokaal (in die map en alles eronder) de door de hostingpartij ingestelde
 * restricties (disable_functions/open_basedir) te omzeilen.
 *
 * Bewust een drempel van TWEE-OF-MEER signalen, niet één: een site-eigenaar
 * kan best legitiem een eigen php.ini in een submap hebben staan (bv. om de
 * uploadlimiet of geheugenlimiet te verhogen) - dat gebruikt vrijwel nooit
 * deze specifieke combinatie. "safe_mode" alleen al is op zichzelf al een
 * sterke aanwijzing (die instelling bestaat sinds PHP 5.4 niet meer, dus
 * geen enkele moderne, zelfgeschreven configuratie zou 'm ooit vermelden -
 * dat wijst op een verouderd, kant-en-klaar aanvalssjabloon), maar telt hier
 * toch als "maar één signaal" om dat conservatief te houden.
 */
function scanPhpIniVoorVerzwakkingen($bestandpad, &$backdoorVondsten, $startMap)
{
    $inhoud = @file_get_contents($bestandpad, false, null, 0, 262144);
    if ($inhoud === false || $inhoud === '') {
        return;
    }

    // Eén auto_prepend_file/auto_append_file is al genoeg, los van de drempel van twee hieronder.
    $autoPrepend = zoekAutoPrependRegels($inhoud, $bestandpad, $startMap);
    if (!empty($autoPrepend)) {
        $backdoorVondsten[] = [
            'naam' => str_replace($startMap, '', $bestandpad),
            'reden' => 'AUTO_PREPEND - ' . implode(' | ', $autoPrepend) . '. VERDACHT',
            'risico' => 85,
            'bestandspad' => $bestandpad,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($bestandpad) ?: time()),
            'grootte' => strlen($inhoud),
        ];
        return;
    }

    $signalen = [];

    if (preg_match('/^\s*disable_functions\s*=\s*(none)?\s*$/im', $inhoud)) {
        $signalen[] = 'disable_functions leeggemaakt';
    }
    if (preg_match('/^\s*open_basedir\s*=\s*(off|none)?\s*$/im', $inhoud)) {
        $signalen[] = 'open_basedir uitgeschakeld';
    }
    if (preg_match('/^\s*safe_mode(_gid)?\s*=/im', $inhoud)) {
        // "safe_mode" bestaat sinds PHP 5.4 (2012) niet meer - de aanwezigheid
        // ervan is op zichzelf al een teken van een verouderd, gekopieerd
        // aanvalssjabloon, ongeacht de ingestelde waarde.
        $signalen[] = 'verouderde/niet-bestaande "safe_mode"-directive aanwezig';
    }
    if (preg_match('/^\s*(exec|shell_exec)\s*=\s*on\s*$/im', $inhoud)) {
        $signalen[] = '"exec"/"shell_exec" expliciet aangezet (bestaat niet als officiële php.ini-directive - typisch voor kant-en-klare aanvalssjablonen)';
    }

    if (count($signalen) < 2) {
        return; // te weinig signalen, mogelijk een legitieme, handmatige aanpassing
    }

    $backdoorVondsten[] = [
        'naam' => str_replace($startMap, '', $bestandpad),
        'reden' => 'Beveiligingsverzwakkende php.ini-directives aangetroffen (' . implode('; ', $signalen) . ') - '
            . 'kenmerkend voor een "sleutel zonder slot" die vlak vóór/samen met een webshell wordt geplaatst om '
            . 'hostingbrede restricties (disable_functions/open_basedir) lokaal te omzeilen. Controleer deze map en '
            . 'alles eronder handmatig via FTP op een bijbehorend bestand. VERDACHT',
        'risico' => 85,
        'bestandspad' => $bestandpad,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($bestandpad) ?: time()),
        'grootte' => strlen($inhoud),
    ];
}

// ============================================================================
// INHOUDSGEHEUGEN - ongewijzigde, eerder schoon bevonden bestanden niet opnieuw inlezen
// ============================================================================
//
// Op een trage server haalt de bestandsscan de tijdsgrens van scanRecursief() niet altijd: het inlezen en doorzoeken
// van tienduizenden bestanden kost daar meer dan de beschikbare seconden, met elke scan opnieuw de melding "SCAN
// ONVOLLEDIG" (aanleiding oktober 2026: vier sites bij dezelfde hostingpartij, 17.000 tot 46.000 bestanden in 45
// seconden). Het overgrote deel van die bestanden verandert tussen twee scans niet. Dit geheugen onthoudt per bestand
// dat het eerder op inhoud is gecontroleerd zonder enige vondst, samen met een handtekening uit stat(): grootte,
// mtime, ctime en inode. Is die handtekening bij de volgende scan gelijk, dan is het bestand niet gewijzigd en wordt
// het niet opnieuw ingelezen. Een onvolledige scan wordt zo bij de volgende scan vanzelf aangevuld.
//
// Waarom dit veilig is:
// - ctime (tijdstip van de laatste wijziging van inhoud of metadata) kan een gewone gebruiker niet terugzetten: elke
//   schrijfactie, ook touch() en het terugzetten van mtime, zet ctime op "nu". Een backdoor met een nepdatum valt dus
//   niet onder het geheugen.
// - Alleen bestanden zonder enige vondst gaan erin. Een bestand met een melding (ook "ter info") wordt elke scan
//   opnieuw volledig gecontroleerd.
// - Het geheugen hoort bij precies deze inhoud van het scanscript. Elke nieuwe versie (nieuwe of aangepaste patronen,
//   via de automatische update) begint met een leeg geheugen en controleert dus alles opnieuw.
// - Elk bestand wordt hoe dan ook minstens eens per INHOUDSGEHEUGEN_MAX_DAGEN dagen opnieuw ingelezen.
// - Een bestand waarvan de uitkomst afhangt van wat er náást staat (index.php in een verdubbelde mapnaam, zie
//   isLosPhpBestandInMap()) gaat nooit in het geheugen.
// - Alleen het inlezen van de inhoud wordt overgeslagen. De controles op pad en naam (PHP in images/ of in een map
//   voor statische bestanden, back-uparchieven, willekeurige mapnamen), de .htaccess- en php.ini-controle en de
//   rechtencontrole draaien elke scan gewoon.
//
// Het geheugenbestand staat in _scan_beheer (afgeschermd met .htaccess) en bevat als sleutel alleen een hash van het
// pad, dus geen leesbare bestandsnamen. Scannen twee monitors dezelfde site met elk een eigen scanscript, dan heeft
// elk scanscript zijn eigen geheugenbestand; een geheugenbestand dat INHOUDSGEHEUGEN_MAX_DAGEN dagen niet is
// bijgewerkt, wordt opgeruimd.
const INHOUDSGEHEUGEN_MAX_DAGEN = 30;

$inhoudsgeheugen = [
    'actief' => false,
    'bestand' => '',
    'oud' => [],
    'nieuw' => [],
    'bezocht' => [],
    'overgeslagen' => 0,
    'gecontroleerd' => 0,
    'seconden' => 0.0,
    'melding' => '',
];

/**
 * Laadt het geheugen dat bij deze inhoud van het scanscript hoort. Lukt iets niet (eigen bestand niet leesbaar,
 * beheermap niet beschrijfbaar), dan blijft het geheugen uit en wordt alles gewoon ingelezen, zoals voorheen.
 */
function inhoudsgeheugenStart(string $beheerMap): void
{
    global $inhoudsgeheugen;

    $eigenInhoud = @file_get_contents(__FILE__);
    if ($eigenInhoud === false || !is_dir($beheerMap) || !is_writable($beheerMap)) {
        $inhoudsgeheugen['melding'] = 'uitgeschakeld (scanscript niet leesbaar of _scan_beheer niet beschrijfbaar) - alle bestanden ingelezen';
        return;
    }

    $vingerafdruk = substr(hash('sha256', $eigenInhoud), 0, 16);
    $inhoudsgeheugen['bestand'] = $beheerMap . '/inhoudsgeheugen_' . $vingerafdruk . '.json';
    $inhoudsgeheugen['actief'] = true;

    $oud = [];
    if (is_file($inhoudsgeheugen['bestand']) && !is_link($inhoudsgeheugen['bestand'])) {
        $data = json_decode((string) @file_get_contents($inhoudsgeheugen['bestand']), true);
        if (is_array($data) && isset($data['bestanden']) && is_array($data['bestanden'])) {
            $oud = $data['bestanden'];
        }
    }
    $inhoudsgeheugen['oud'] = $oud;
    // Begint als kopie: een bestand dat deze scan niet aan de beurt komt (scanbudget op) houdt zo zijn plek.
    $inhoudsgeheugen['nieuw'] = $oud;
    $inhoudsgeheugen['melding'] = empty($oud) ? 'nieuw opgebouwd (eerste scan met deze versie van het scanscript)' : '';
}

/**
 * Handtekening van een bestand voor het geheugen, of null als het bestand er niet voor in aanmerking komt.
 */
function inhoudsgeheugenHandtekening(string $pad): ?string
{
    global $inhoudsgeheugen;

    if (!$inhoudsgeheugen['actief']) {
        return null;
    }

    // Uitkomst kan afhangen van de buren in de map (index.php in een verdubbelde mapnaam) - nooit onthouden.
    $ouder = basename(dirname($pad));
    if ($ouder !== '' && $ouder === basename(dirname(dirname($pad)))) {
        return null;
    }

    $s = @stat($pad);
    if ($s === false) {
        return null;
    }

    return $s['size'] . ':' . $s['mtime'] . ':' . $s['ctime'] . ':' . $s['ino'];
}

/**
 * True als dit bestand, met precies deze handtekening, eerder schoon is bevonden en dat niet te lang geleden is.
 */
function inhoudsgeheugenIsBekendSchoon(string $pad, string $handtekening): bool
{
    global $inhoudsgeheugen;

    $sleutel = substr(md5($pad), 0, 20);
    $inhoudsgeheugen['bezocht'][$sleutel] = true;

    $waarde = $inhoudsgeheugen['oud'][$sleutel] ?? null;
    if (!is_string($waarde)) {
        return false;
    }

    $delen = explode('|', $waarde, 2);
    $gecontroleerdOp = (int) ($delen[1] ?? 0);
    // Sinds 1.49 per bestand gespreid over 23 tot 30 dagen (vast per bestand, afgeleid van de sleutel). Voorheen
    // verliepen alle bestanden die in dezelfde scan schoon waren bevonden op dezelfde dag, en moest één scan alles
    // opnieuw inlezen - op een trage server met een onvolledige scan ("Scan afgerond voor N%") als gevolg.
    $maxDagen = INHOUDSGEHEUGEN_MAX_DAGEN - (hexdec($sleutel[0]) % 8);
    if ($delen[0] !== $handtekening || (time() - $gecontroleerdOp) > $maxDagen * 86400) {
        unset($inhoudsgeheugen['nieuw'][$sleutel]);
        return false;
    }

    $inhoudsgeheugen['overgeslagen']++;
    return true;
}

/**
 * Legt de uitkomst van een inhoudscontrole vast: schoon (geen enkele vondst) gaat in het geheugen, anders eruit.
 */
function inhoudsgeheugenNaControle(string $pad, ?string $handtekening, bool $schoon, float $seconden): void
{
    global $inhoudsgeheugen;

    $inhoudsgeheugen['gecontroleerd']++;
    $inhoudsgeheugen['seconden'] += $seconden;

    if (!$inhoudsgeheugen['actief']) {
        return;
    }

    $sleutel = substr(md5($pad), 0, 20);
    $inhoudsgeheugen['bezocht'][$sleutel] = true;

    if ($schoon && $handtekening !== null) {
        $inhoudsgeheugen['nieuw'][$sleutel] = $handtekening . '|' . time();
    } else {
        unset($inhoudsgeheugen['nieuw'][$sleutel]);
    }
}

/**
 * Schrijft het geheugen weg (via een tijdelijk bestand + rename, zodat een afgebroken scan nooit een half bestand
 * achterlaat) en ruimt verouderde geheugenbestanden op. Na een volledige scan vervallen de regels van bestanden die
 * niet meer bestaan; na een onvolledige scan blijven ze staan, want dan is niet alles langsgekomen.
 */
function inhoudsgeheugenBewaar(bool $scanVolledig): void
{
    global $inhoudsgeheugen;

    if (!$inhoudsgeheugen['actief']) {
        return;
    }

    $bestanden = $inhoudsgeheugen['nieuw'];
    if ($scanVolledig) {
        $bestanden = array_intersect_key($bestanden, $inhoudsgeheugen['bezocht']);
    }

    $json = json_encode(['aangemaakt' => date('c'), 'bestanden' => $bestanden]);
    $tijdelijk = $inhoudsgeheugen['bestand'] . '.tmp';
    if ($json === false || @file_put_contents($tijdelijk, $json, LOCK_EX) === false || !@rename($tijdelijk, $inhoudsgeheugen['bestand'])) {
        @unlink($tijdelijk);
        $inhoudsgeheugen['melding'] = trim($inhoudsgeheugen['melding'] . ' - kon niet worden opgeslagen in _scan_beheer');
    }

    // Opruimen: alleen bestanden met precies dit naampatroon, direct in de beheermap, geen symlinks, en alleen als
    // ze al INHOUDSGEHEUGEN_MAX_DAGEN dagen niet zijn bijgewerkt (een andere monitor die deze site scant, werkt zijn
    // eigen geheugenbestand bij elke scan bij en raakt het dus niet kwijt).
    $beheerMap = dirname($inhoudsgeheugen['bestand']);
    foreach ((array) @scandir($beheerMap) as $naam) {
        if (!is_string($naam) || !preg_match('/^inhoudsgeheugen_[0-9a-f]{16}\.json(\.tmp)?$/', $naam)) {
            continue;
        }
        $volledig = $beheerMap . '/' . $naam;
        if ($volledig === $inhoudsgeheugen['bestand'] || is_link($volledig) || !is_file($volledig)) {
            continue;
        }
        if ((time() - (int) @filemtime($volledig)) > INHOUDSGEHEUGEN_MAX_DAGEN * 86400) {
            @unlink($volledig);
        }
    }
}

/**
 * Sinds 1.49: hoeveel seconden de bestandsscan (scanRecursief) mag duren. Was vast 45 s. Op een trage server kost
 * alleen het doorlopen van alle mappen al zoveel tijd - ook als het inhoudsgeheugen vrijwel niets meer laat inlezen -
 * dat de scan steeds net niet af kwam. Na de bestandsscan heeft de rest van het scanscript (extensies, Super Users,
 * versturen) nog tijd nodig; daarom 60 s reserve onder de tijdslimiet die de server echt toestaat
 * (set_time_limit(120) bovenaan, als de server dat toelaat), met 45 s als ondergrens (zoals voorheen) en 75 s als
 * bovengrens. Bij de gebruikelijke 120 s wordt dat 60 s.
 */
function bepaalScanRecursieBudget(): int
{
    $limiet = (int) ini_get('max_execution_time');
    if ($limiet <= 0) {
        return 75; // geen tijdslimiet ingesteld
    }
    return max(45, min(75, $limiet - 60));
}

// ============================================================================
// VOORTGANG BIJ EEN ONVOLLEDIGE SCAN - hoeveel is er blijven liggen?
// ============================================================================
//
// Is het scanbudget van scanRecursief() op, dan wordt de rest van de bestanden alleen nog geteld (niet gelezen),
// zodat de melding "SCAN ONVOLLEDIG" een percentage kan noemen: verwerkt / (verwerkt + resterend). De telling volgt
// dezelfde route als scanRecursief() zelf (dezelfde overgeslagen namen, dezelfde dieptegrens, dezelfde bescherming
// tegen een map die naar de website-root wijst), zodat beide getallen over dezelfde verzameling gaan. Het tellen
// heeft een eigen, korte tijdsgrens; is die op, dan is het percentage een bovengrens ("hoogstens N%").
const SCAN_TELBUDGET_SECONDEN = 15;

/**
 * Telt één resterend item mee, en bij een map ook alles daaronder. Geeft false terug als de telling is gestopt
 * (eigen tijdsgrens op) - de aanroeper stopt dan ook.
 */
/**
 * True voor een map BUITEN de website (in het extra scanpad) die niet van het hostingaccount zelf is en waarin het
 * account ook niet kan schrijven - bijv. CloudLinux' kopieën van alle PHP-versies in .cagefs/opt/alt/php44 t/m php84,
 * die van root zijn. Een aanvaller die als dit account draait, kan daar niets neerzetten, dus doorzoeken heeft geen zin;
 * het kost alleen het scanbudget (aanleiding oktober 2026: ruim 160.000 items in de accountroot, steeds gestopt op 92%).
 * Mappen van het account zelf (zoals .cagefs/tmp, waar eerder echte achterdeuren stonden) blijven gewoon meegescand.
 * Herkend aan eigenaar + schrijfbaarheid, niet aan naam.
 */
function isNietDoorAccountBeschrijfbareMap(string $pad, string $startMap): bool
{
    static $accountUid = null;
    if ($accountUid === null) {
        $accountUid = @fileowner($startMap);
    }
    if ($accountUid === false || strpos($pad, rtrim($startMap, '/') . '/') === 0) {
        return false;
    }
    $eigenaar = @fileowner($pad);
    if ($eigenaar === false || $eigenaar === $accountUid) {
        return false;
    }
    if (@is_writable($pad)) {
        return false;
    }
    $GLOBALS['scanVreemdeMappenOvergeslagen'] = ($GLOBALS['scanVreemdeMappenOvergeslagen'] ?? 0) + 1;
    return true;
}

function telResterendItem(string $volledigPad, string $startMap, int $diepte): bool
{
    static $telStart = null;
    if ($telStart === null) {
        $telStart = microtime(true);
    }

    if (!empty($GLOBALS['scanTellingOnvolledig'])) {
        return false;
    }
    if ((microtime(true) - $telStart) > SCAN_TELBUDGET_SECONDEN) {
        $GLOBALS['scanTellingOnvolledig'] = true;
        return false;
    }

    $GLOBALS['scanResterendeItems'] = ($GLOBALS['scanResterendeItems'] ?? 0) + 1;

    // @: een symlink die buiten open_basedir wijst gaf hier een waarschuwing in de scanuitvoer.
    if (!@is_dir($volledigPad)) {
        return true;
    }
    $werkelijk = @realpath($volledigPad);
    $werkelijkeStart = @realpath($startMap);
    if ($werkelijk !== false && $werkelijkeStart !== false && $werkelijk === $werkelijkeStart) {
        return true;
    }
    // Zelfde overslagregel als scanRecursief(), anders klopt het percentage niet. Niet nog eens meetellen.
    $aantalVoor = $GLOBALS['scanVreemdeMappenOvergeslagen'] ?? 0;
    if (isNietDoorAccountBeschrijfbareMap($volledigPad, $startMap)) {
        $GLOBALS['scanVreemdeMappenOvergeslagen'] = $aantalVoor;
        return true;
    }

    // Zelfde dieptegrens als scanRecursief(): die wordt voor deze map aangeroepen met $diepte + 1 en stopt boven 10.
    if ($diepte + 1 > 10 || !@is_readable($volledigPad)) {
        return true;
    }
    $items = @scandir($volledigPad);
    if ($items === false) {
        return true;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === 'cache' || $item === 'log' || $item === 'logs' || $item === '_scan_beheer') {
            continue;
        }
        if (!telResterendItem($volledigPad . '/' . $item, $startMap, $diepte + 1)) {
            return false;
        }
    }

    return true;
}

/**
 * Percentage van de bestandsscan dat is afgerond, of null als het budget niet op was (scan volledig).
 *
 * @return array{procent: int, bovengrens: bool, verwerkt: int, resterend: int}|null
 */
function bepaalScanVoortgang(): ?array
{
    if (empty($GLOBALS['scanBudgetOp'])) {
        return null;
    }

    $verwerkt = (int) ($GLOBALS['scanVerwerkteItems'] ?? 0);
    $resterend = max(1, (int) ($GLOBALS['scanResterendeItems'] ?? 0));
    // Afronden naar beneden en nooit 100: een onvolledige scan mag niet als "100%" in beeld komen.
    $procent = min(99, (int) floor($verwerkt * 100 / ($verwerkt + $resterend)));

    return [
        'procent' => $procent,
        'bovengrens' => !empty($GLOBALS['scanTellingOnvolledig']),
        'verwerkt' => $verwerkt,
        'resterend' => $resterend,
    ];
}

function scanRecursief($pad, &$backdoorVondsten, &$htaccessVondsten, &$mogelijkLegitiem, $ignoreerBestanden, $startMap, $diepte = 0, array $topNiveauNegeren = [], &$rechtenAfwijkingen = null, $inGevoeligeUploadmap = false)
{
    // Mappen waarvan de INHOUD (dus alles eronder, ongeacht diepte) als
    // "gevoelige uploadmap" wordt beschouwd voor scanNietPhpBestandOpVerstopteCode()
    // hierboven - typische plekken waar een aanvaller een bestand kan
    // uploaden zonder dat er ergens een extensie-restrictie geldt. Alleen
    // toegepast op het eerste niveau van een scanRecursief()-aanroep, zodat
    // het bepalen van "zit ik in zo'n map" niet op elke diepte opnieuw op
    // naam hoeft (de vlag wordt hieronder gewoon doorgegeven aan de recursie).
    //
    // BEWUST NIET "media" hier: dat is bij Joomla het standaard bezorgpunt
    // voor JS/CSS/lettertype-/afbeeldingsbestanden die extensies zelf
    // meeleveren (bv. media/com_jce/editor/tinymce/...) - vol met legitieme
    // niet-PHP-bestanden die soms toevallig de tekens "<?php" bevatten
    // (bv. een code-editor-plugin met PHP als voorbeeldtaal in zijn eigen
    // broncode). Dat leverde bij een eerste, bredere versie van deze check
    // een valse-positief op (plugin.js van de JCE-editor). "media" is
    // functioneel heel anders dan images/tmp: geen plek waar bezoekers of
    // een aanvaller normaal gesproken zelf bestanden neerzetten.
    static $gevoeligeUploadmapNamen = ['images', 'tmp'];

    // Gedeelde veiligheidsklep over ALLE aanroepen van deze functie heen
    // (dus zowel de hoofdscan van de website als, apart, het extra
    // scanpad) - een `static` variabele in PHP wordt maar één keer
    // aangemaakt en blijft daarna gewoon bestaan, ook bij recursieve
    // aanroepen, dus dit werkt als één gezamenlijk budget voor de hele
    // scan. Nodig sinds .cagefs/.cl.selector bewust NIET meer worden
    // overgeslagen (zie de standaard-uitsluitlijst verderop) - die kunnen
    // op een gedeeld hostingaccount tienduizenden bestanden bevatten
    // (een kopie van elke geïnstalleerde PHP-versie), en zonder deze klep
    // zou dat de tijds-/geheugenlimiet van de server kunnen raken, met een
    // HTTP 500 halverwege de scan tot gevolg in plaats van een nette,
    // vroegtijdige afronding.
    static $totaalVerwerkteItems = 0;
    static $scanStartTijd = null;
    $maxTotaalTeVerwerken = 150000; // was 20.000: een grote site met een .htaccess in vrijwel elke map haalde dat al na 7 seconden (oktober 2026); de tijdsgrens hieronder is de eigenlijke bescherming tegen een time-out
    // Sinds 1.49 afhankelijk van de tijdslimiet die de server echt toestaat (was vast 45 s), zie bepaalScanRecursieBudget().
    static $maxSecondenVoorRecursie = null;
    if ($maxSecondenVoorRecursie === null) {
        $maxSecondenVoorRecursie = bepaalScanRecursieBudget();
    }

    if ($scanStartTijd === null) {
        $scanStartTijd = microtime(true);
    }

    // Budget op: alleen markeren, nog niet melden - pas als er in deze map ook echt iets te bekijken valt (zie de lus
    // hieronder). Anders gaf een volle accountroot een melding op een map die toch al werd overgeslagen.
    $budgetOp = function () use (&$totaalVerwerkteItems, $maxTotaalTeVerwerken, $scanStartTijd, $maxSecondenVoorRecursie): bool {
        if ($totaalVerwerkteItems < $maxTotaalTeVerwerken && (microtime(true) - $scanStartTijd) <= $maxSecondenVoorRecursie) {
            return false;
        }
        // Vanaf hier wordt niets meer verwerkt, dus dit aantal blijft gelijk - nodig voor het percentage (zie
        // telResterendItem()).
        $GLOBALS['scanVerwerkteItems'] = $totaalVerwerkteItems;
        $GLOBALS['scanBudgetReden'] = $GLOBALS['scanBudgetReden'] ?? ($totaalVerwerkteItems >= $maxTotaalTeVerwerken
            ? 'het maximale aantal bestanden (' . number_format($maxTotaalTeVerwerken, 0, ',', '.') . ')'
            : 'de maximale scantijd (' . $maxSecondenVoorRecursie . ' seconden, na ' . number_format($totaalVerwerkteItems, 0, ',', '.') . ' bestanden)');
        return true;
    };

    if ($diepte > 10) {
        return;
    }

    if (!@is_readable($pad)) {
        return;
    }

    $items = @scandir($pad);
    if ($items === false) {
        return;
    }

    // In de website-root tmp/ als EERSTE scannen. De tmp-map wordt vlak voor de scan geleegd
    // (legeTmpMapAutomatisch()); omdat tmp/ alfabetisch bijna achteraan kwam, had een bezoeker op een trage server
    // tientallen seconden de tijd om er alweer een tijdelijk bestand in te laten zetten (bv. Regular Labs:
    // tmp/regularlabs/custom_php/<nummer>_<hash>, PHP zonder extensie), dat dan als verdacht werd gemeld. Direct na
    // het legen scannen maakt dat venster vrijwel nul, zonder iets in tmp/ uit te zonderen: wat er dan toch staat,
    // stond er al of kwam er in die fractie van een seconde bij, en wordt gewoon gemeld.
    if ($diepte === 0 && @realpath($pad) === @realpath($startMap)) {
        $tmpPositie = array_search('tmp', $items, true);
        if ($tmpPositie !== false) {
            unset($items[$tmpPositie]);
            array_unshift($items, 'tmp');
        }
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === 'cache' || $item === 'log' || $item === 'logs' || $item === '_scan_beheer') {
            continue;
        }

        // Alleen van toepassing op het allereerste niveau van DEZE aanroep
        // (dus bijv. alleen direct binnen het extra scanpad, nooit ergens
        // dieper binnen de website zelf) - zie de aanroep bij het extra
        // scanpad hieronder.
        if ($diepte === 0 && in_array($item, $topNiveauNegeren, true)) {
            continue;
        }

        // Pas hier, na de overgeslagen items: alleen een item dat echt bekeken had moeten worden telt als "gemist".
        if ($budgetOp()) {
            $GLOBALS['scanBudgetOp'] = $GLOBALS['scanBudgetOp'] ?? ($pad . '/' . $item);
            // Niet meer scannen, wel nog tellen wat er is blijven liggen: daaruit volgt het percentage dat de monitor
            // toont ("scan afgerond voor N%"). Tellen kost alleen scandir()/is_dir(), geen inhoud lezen. Loopt ook dat
            // tellen tegen zijn eigen tijdsgrens aan, dan stopt het en wordt het percentage een bovengrens.
            if (!telResterendItem($pad . '/' . $item, $startMap, $diepte)) {
                return;
            }
            continue;
        }

        $totaalVerwerkteItems++;

        $volledigPad = $pad . '/' . $item;

        // Alleen dieper dan het topniveau - checkExtraScanpadTopNiveau()
        // heeft de rechten van de topniveau-items zelf al gecontroleerd,
        // dit zou anders dubbele meldingen opleveren voor diezelfde items.
        //
        // Uitzondering: binnen .cagefs/.cl.selector (bewust WEL op inhoud
        // gescand, zie de toelichting bij de standaard-uitsluitlijst
        // verderop - daar is ooit een echte backdoor aangetroffen) slaan we
        // de RECHTENcontrole wél over. CloudLinux zet daar voor elke
        // beschikbare PHP-versie op de server een eigen kopie van dezelfde
        // systeembestanden neer (bijv. tien+ keer hetzelfde
        // "zzzzzzz-pecl.ini", één per PHP-versie) met rechten die het zelf
        // beheert en die structureel afwijken van een normale webmap -
        // zonder deze uitzondering zou dat alleen al tot honderden
        // herhaalde, betekenisloze meldingen leiden. De BACKDOOR-detectie
        // (op inhoud) hierboven blijft binnen deze mappen gewoon volledig
        // actief.
        $binnenCageFsOfClSelector = (bool) preg_match('#[/\\\\]\.(cagefs|cl\.selector)([/\\\\]|$)#i', $volledigPad);

        // Akeeba Backup-archieven van deze site buiten de website-root: geen rechtencontrole. PHP maakt ze op veel
        // servers aan met 666, en elke nieuwe back-up gaf zo weer een nieuwe melding. Zie isAkeebaBackupArchiefVanDezeSite().
        // Uitvoerbaar bestand (x-bit of ELF) buiten de website: KRITIEK, en dan geen tweede melding "afwijkende rechten"
        // voor hetzelfde bestand. Ook binnen .cagefs/.cl.selector: daar zet een aanvaller juist graag iets neer; de
        // systeembestanden van CloudLinux zelf (van root, niet beschrijfbaar) vallen af in uitvoerbaarBuitenWebsite().
        $uitvoerbaarGemeld = !@is_dir($volledigPad) && meldUitvoerbaarBuitenWebsite($volledigPad, $startMap, $backdoorVondsten);
        // Sinds 1.43: naam van een kernelproces buiten de website (bv. "[rcu_bh]") - ook bij rechten 000 of onleesbaar.
        // Is het al als uitvoerbaar bestand gemeld, dan komt er een tweede reden bij dezelfde vondst (samengevoegd).
        if (meldKernelprocesNaamBuitenWebsite($volledigPad, $startMap, $backdoorVondsten)) {
            $uitvoerbaarGemeld = true;
        }
        // Sinds 1.43: PHP-bestanden en mappen in .cagefs/tmp, en mappen van de ALFA-webshell (zie meldVerdachtInCageFsTmp()).
        meldVerdachtInCageFsTmp($volledigPad, $startMap, $backdoorVondsten);

        if ($rechtenAfwijkingen !== null && $diepte > 0 && !$binnenCageFsOfClSelector && !$uitvoerbaarGemeld
            && !isAkeebaBackupArchiefVanDezeSite($volledigPad, $startMap)) {
            $afwijking = controleerBestandsrechten($volledigPad, @is_dir($volledigPad));
            if ($afwijking !== null) {
                $rechtenAfwijkingen[] = $afwijking;
            }
        }

        if (@is_dir($volledigPad)) {
            // Map buiten de website die niet van dit account is en waarin het niet kan schrijven: overslaan, zie
            // isNietDoorAccountBeschrijfbareMap().
            if (isNietDoorAccountBeschrijfbareMap($volledigPad, $startMap)) {
                continue;
            }
            // Bij sommige hostingpartijen (bijv. Vimexx) is "private_html"
            // een symlink die naar exact dezelfde fysieke locatie wijst als
            // de gewone website-root ("public_html") - beide mappen tonen
            // dan letterlijk dezelfde bestanden, niet een kopie ervan. Zonder
            // deze controle zou de hoofdscan (die $startMap al apart en
            // volledig doorzoekt) via het extra scanpad diezelfde bestanden
            // nog een keer tegenkomen, met dubbele "verdacht"-meldingen tot
            // gevolg - één voor elk pad waaronder hetzelfde bestand zichtbaar
            // is. realpath() vergelijken (in plaats van alleen is_link() te
            // checken) vangt dit ongeacht hoe de koppeling technisch is
            // gerealiseerd (symlink, bind mount, of iets anders).
            $werkelijkPadVanMap = @realpath($volledigPad);
            $werkelijkeStartMap = @realpath($startMap);
            if ($werkelijkPadVanMap !== false && $werkelijkeStartMap !== false && $werkelijkPadVanMap === $werkelijkeStartMap) {
                continue;
            }

            // Willekeurig genoemde map (app59b4fb, cache34f3bd, 4ff9d, 331736 ...) met PHP erin, ergens binnen de
            // site - zie isWillekeurigeAanvallersMapnaam(). Alleen dieper dan het topniveau: op het topniveau meldt
            // checkRootLevel() onbekende mappen al.
            if ($diepte > 0 && isWillekeurigeAanvallersMapnaam($item) && mapBevatPhpBestand($volledigPad)) {
                $backdoorVondsten[] = [
                    'naam' => str_replace($startMap, '', $volledigPad),
                    'reden' => 'VERBORGEN MAP - willekeurig gegenereerde mapnaam "' . $item . '" (voorvoegsel + hex-code of alleen cijfers) met PHP erin, '
                        . 'weggezet tussen gewone Joomla-mappen. Bestaat in Joomla en in normale extensies niet; kenmerkend voor een aanvaller die '
                        . 'meerdere reserve-ingangen verspreidt. Controleer of de map bij een extensie hoort en verwijder hem anders in zijn geheel, VERDACHT',
                    'risico' => 85,
                    'bestandspad' => $volledigPad,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                    'grootte' => 0,
                ];
            }

            // Nummermappen (116117, 262449 ...) werden vroeger apart behandeld: alleen de PHP-bestanden direct erin
            // werden gescand, zonder recursie. Daardoor bleef de rest van de inhoud onzichtbaar, o.a. de
            // zelfbeschermings-.htaccess (FilesMatch: alle PHP weigeren behalve index.php) die in september 2026 in
            // images/sampledata/cassiopeia/116117/ en images/yootheme/262449/ stond. Nu gewoon recursief zoals elke
            // map; PATROON 5 (index.php met eval in een nummermap) zit in scanPhpVoorBackdoors() en blijft werken.
            {
                // Normale map: scan recursief. Zodra we op het eerste niveau
                // een bekende uploadmap tegenkomen (images/tmp/media), geldt
                // dat voor de hele submap eronder, ongeacht hoe diep - vandaar
                // dat de vlag hier bepaald wordt en daarna gewoon meegegeven
                // blijft worden aan diepere aanroepen.
                // .cagefs/tmp (CloudLinux, buiten de website, via het extra scanpad) geldt ook als uploadmap: daar
                // stonden in september 2026 zeven kopieën van een complete achterdeur als bestand ZONDER extensie
                // (".AOZ2rZ", ".biqApW", ...), die de gewone scan (alleen .php-achtige extensies) oversloeg.
                $isCageFsTmp = strtolower($item) === 'tmp' && basename($pad) === '.cagefs';
                $doorGevenGevoeligeUploadmap = $inGevoeligeUploadmap || $isCageFsTmp
                    || ($diepte === 0 && in_array(strtolower($item), $gevoeligeUploadmapNamen, true));

                scanRecursief($volledigPad, $backdoorVondsten, $htaccessVondsten, $mogelijkLegitiem, $ignoreerBestanden, $startMap, $diepte + 1, [], $rechtenAfwijkingen, $doorGevenGevoeligeUploadmap);
            }

        } else {
            // 0-byte exploit-scanner-restanten: los van bestandsextensie,
            // dus vóór de php-/.htaccess-specifieke checks hieronder.
            if (isVermoedelijkExploitScannerRestant($item, @filesize($volledigPad))) {
                $backdoorVondsten[] = [
                    'naam' => str_replace($startMap, '', $volledigPad),
                    'reden' => 'TER INFO: 0-byte bestand met een SHA-1-hash-achtige naam - bekend restant van een geautomatiseerde exploit-scanner/probe-tool die testte of deze map schrijfbaar is. Het bestand zelf is onschuldig (0 bytes), maar bewijst wel dat hier ooit schrijftoegang is geweest.',
                    'risico' => 35,
                    'bestandspad' => $volledigPad,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                    'grootte' => 0,
                ];
            }

            // PHP-bestanden: scan (behalve bekende, legitieme libraries met
            // een programmeerstijl die regelmatig als valse-positief wordt gezien)
            $heeftPhpUitvoerbareExtensie = isPhpUitvoerbareExtensie($item);

            // Inhoudsgeheugen (zie inhoudsgeheugenStart()): ongewijzigd sinds een eerdere, schone controle? Dan de drie
            // inhoudscontroles hieronder overslaan. Alles verderop (controles op pad en naam, .htaccess, php.ini) draait
            // altijd. De handtekening wordt bewust vóór het inlezen bepaald: verandert het bestand tijdens de scan, dan
            // klopt de handtekening de volgende keer niet meer en wordt het opnieuw ingelezen.
            $geheugenHandtekening = inhoudsgeheugenHandtekening($volledigPad);
            $uitGeheugen = $geheugenHandtekening !== null && inhoudsgeheugenIsBekendSchoon($volledigPad, $geheugenHandtekening);
            $vondstenVoorInhoud = count($backdoorVondsten) + count($mogelijkLegitiem);
            $inhoudStart = microtime(true);

            if (!$uitGeheugen && $heeftPhpUitvoerbareExtensie && !isBekendeLegitiemeLibrary($volledigPad, $startMap)) {
                scanPhpVoorBackdoors($volledigPad, $backdoorVondsten, $mogelijkLegitiem, $ignoreerBestanden);
            }

            // Extensie-onafhankelijke inhoudscontrole - alleen binnen een
            // gevoelige uploadmap (images/tmp/media) en alleen voor bestanden
            // die de extensiecheck hierboven NIET al meenam (voorkomt een
            // dubbele scan/dubbele melding van hetzelfde bestand).
            if (!$uitGeheugen && !$heeftPhpUitvoerbareExtensie && $inGevoeligeUploadmap) {
                scanNietPhpBestandOpVerstopteCode($volledigPad, $backdoorVondsten, $mogelijkLegitiem, $ignoreerBestanden, $startMap);
            }

            // gsocket-signatuur in een niet-PHP-bestand (ook binair): elk bestand buiten de website, en binnen de website
            // alleen ELF-programma's (PHP-bestanden: zie PATROON 31). Een uitvoerbaar bestand buiten de website is
            // hierboven al gemeld, inclusief signatuur.
            if (!$uitGeheugen && !$heeftPhpUitvoerbareExtensie && !$uitvoerbaarGemeld
                && (strpos($volledigPad, rtrim($startMap, '/') . '/') !== 0 || isElfBestand($volledigPad))) {
                meldGsocketSignatuur($volledigPad, $startMap, $backdoorVondsten);
            }

            // Gzip-payload met de extensie van een gewoon bestand (.less/.js/.png/.webp/.htm ...) - overal, niet alleen
            // in uploadmappen: de aangetroffen payloads stonden juist diep in administrator/components/.
            if (!$uitGeheugen && !$heeftPhpUitvoerbareExtensie) {
                controleerVermomdGecomprimeerdBestand($volledigPad, $backdoorVondsten, $startMap);
            }

            if (!$uitGeheugen) {
                inhoudsgeheugenNaControle(
                    $volledigPad,
                    $geheugenHandtekening,
                    (count($backdoorVondsten) + count($mogelijkLegitiem)) === $vondstenVoorInhoud,
                    microtime(true) - $inhoudStart
                );
            }

            // Los PHP-bestand in een map van media/ die alleen voor statische bestanden is (js/css/images/...).
            // Joomla zelf zet daar nooit PHP neer; aangetroffen (september 2026): media/com_joomlaupdate/js/index.php,
            // media/plg_system_jooa11y/js/index.php, media/com_contenthistory/js/index.php.
            // Uitzondering: een leeg index.php (0 bytes) kan niets uitvoeren - zie isLegeIndexPhp().
            if ($heeftPhpUitvoerbareExtensie && !isLegeIndexPhp($volledigPad)
                && preg_match('#[/\\\\]media[/\\\\].+[/\\\\](js|css|scss|less|images|img|fonts|icons)[/\\\\][^/\\\\]+$#i', $volledigPad)) {
                $backdoorVondsten[] = [
                    'naam' => str_replace($startMap, '', $volledigPad),
                    'reden' => 'PHP-bestand in een map voor statische bestanden (media/.../' . basename(dirname($volledigPad)) . '/) - Joomla en normale extensies '
                        . 'zetten daar geen PHP neer, VERDACHT',
                    'risico' => 70,
                    'bestandspad' => $volledigPad,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                    'grootte' => (int) @filesize($volledigPad),
                ];
            }

            // Elk PHP-uitvoerbaar bestand onder images/ van de website zelf, ongeacht inhoud of grootte. Joomla en
            // normale extensies zetten daar nooit PHP neer (alleen afbeeldingen/uploads); de inhoudscontrole hierboven
            // vangt alleen bekende patronen en slaat lege bestanden over. Aangetroffen (september 2026):
            // images/banners/index.php, images/sampledata/cassiopeia/index.php en images/yootheme/index.php,
            // die door geen enkel inhoudspatroon werden gemeld.
            if ($heeftPhpUitvoerbareExtensie && strpos($volledigPad, $startMap . '/') === 0) {
                $relatiefPad = str_replace('\\', '/', substr($volledigPad, strlen($startMap) + 1));
                if (stripos($relatiefPad, 'images/') === 0) {
                    $grootteImages = (int) @filesize($volledigPad);
                    // Databestand met een die()-kop (bv. een Akeeba-backuplog): kan zelf geen code uitvoeren, maar wordt
                    // toch gemeld - met een eigen, lagere melding. Aangetroffen (oktober 2026): een site die de Akeeba-
                    // uitvoermap in images/ had gezet, waardoor ook de complete back-uparchieven (met configuration.php
                    // en de databasedump) publiek downloadbaar waren. Niet overslaan dus: zo blijft zichtbaar wat er staat.
                    if (isLegeIndexPhp($volledigPad)) {
                        // Leeg index.php: geen achterdeur (kan niets uitvoeren), wel ter info - in september 2026 stonden
                        // zulke lege bestanden naast de zelfbeschermings-.htaccess van een webshellkit in images/.
                        $redenImages = 'TER INFO: leeg index.php (0 bytes) in de afbeeldingsmap (images/) - kan niets uitvoeren, geen '
                            . 'achterdeur. Meestal neergezet tegen het tonen van de mapinhoud; staat er een .htaccess of ander PHP-bestand '
                            . 'naast, kijk dan of het bij een webshellkit hoort';
                        $risicoImages = 20;
                    } elseif (isNietUitvoerbaarPhpDatabestand($volledigPad)) {
                        $redenImages = 'Databestand met .php-extensie en een die()-kop (bv. een Akeeba-backuplog) in de afbeeldingsmap (images/) - '
                            . 'zelf geen achterdeur, maar wijst op een back-up- of logmap op een publiek bereikbare plek. Controleer of er '
                            . 'back-uparchieven naast staan en zet de uitvoermap terug naar een afgeschermde map';
                        $risicoImages = 45;
                    } else {
                        $redenImages = 'PHP-uitvoerbaar bestand in de afbeeldingsmap (images/' . ($grootteImages === 0 ? ', 0 bytes' : '') . ') - Joomla en normale '
                            . 'extensies zetten daar geen PHP neer; mogelijke webshell of ingang voor een volgende besmetting, VERDACHT';
                        $risicoImages = 75;
                    }
                    $backdoorVondsten[] = [
                        'naam' => '/' . $relatiefPad,
                        'reden' => $redenImages,
                        'risico' => $risicoImages,
                        'bestandspad' => $volledigPad,
                        'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                        'grootte' => $grootteImages,
                    ];
                }

                // Sinds 1.50: PHP-uitvoerbaar bestand direct in media/ (niet in een submap). Joomla core zet daar alleen
                // mappen en index.html neer, en extensies zetten hun bestanden altijd in een eigen submap (media/com_xxx/...).
                // De regel voor media/.../js|css|images/ hierboven vangt dit niet. Aangetroffen (december 2026, na de
                // YOOtheme-exploit): media/sys_19dcee.php en media/sys_7a5b9c.php, dezelfde webshells als in images/ en de
                // website-root - alleen die in images/ werd gemeld.
                if (preg_match('#^media/[^/]+$#i', $relatiefPad) && !isLegeIndexPhp($volledigPad)) {
                    $grootteMedia = (int) @filesize($volledigPad);
                    $backdoorVondsten[] = [
                        'naam' => '/' . $relatiefPad,
                        'reden' => 'PHP-uitvoerbaar bestand direct in de mediamap (media/' . ($grootteMedia === 0 ? ', 0 bytes' : '') . ') - Joomla en '
                            . 'normale extensies zetten daar geen PHP neer (extensies gebruiken altijd een eigen submap); mogelijke webshell '
                            . 'of ingang voor een volgende besmetting, VERDACHT',
                        'risico' => 75,
                        'bestandspad' => $volledigPad,
                        'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                        'grootte' => $grootteMedia,
                    ];
                }
            }

            // Back-uparchief of databasedump binnen de website-root, buiten de afgeschermde standaardmap van Akeeba Backup.
            // Zo'n archief bevat de complete site incl. configuration.php (databasewachtwoord, geheime sleutel) en de
            // database met gebruikers; op een gewone plek is het als statisch bestand direct te downloaden, en de
            // bestandsnamen (site + datum/tijd) zijn goed te raden. Aangetroffen (oktober 2026): Akeeba-uitvoermap in images/.
            if (strpos($volledigPad, $startMap . '/') === 0
                && preg_match('/\.(?:jpa|jps|j\d{2}|sql|sql\.gz|sql\.zip|sql\.bz2)$/i', $item)) {
                $relatiefBackup = str_replace('\\', '/', substr($volledigPad, strlen($startMap) + 1));
                // Akeeba levert zelf .jpa-bestanden mee (de herstelscripts in installers/: brs.jpa, brs-joomla.jpa ...) en
                // zet zijn archieven standaard in backup/ - de hele componentmap telt dus niet mee.
                $inAkeebaComponent = (bool) preg_match('#^administrator/components/com_akeeba(?:backup)?/#i', $relatiefBackup);
                // .sql-bestanden alleen op plekken waar een dump terechtkomt: de website-root zelf, images/ en tmp/.
                // Elders zijn het vrijwel altijd meegeleverde installatie- of testbestanden van Joomla of een extensie
                // (com_admin/sql/updates, vendor/.../tests/, plugins/.../db/blank.sql ...). Akeeba-archieven
                // (.jpa/.jps/.jNN) worden overal gemeld behalve in de Akeeba-componentmap.
                $isAkeebaArchief = (bool) preg_match('/\.(?:jpa|jps|j\d{2})$/i', $item);
                $sqlOpDumpplek = !$isAkeebaArchief
                    && (strpos($relatiefBackup, '/') === false || preg_match('#^(?:images|tmp)/#i', $relatiefBackup));
                if (!$inAkeebaComponent && ($isAkeebaArchief || $sqlOpDumpplek)) {
                    $backdoorVondsten[] = [
                        'naam' => '/' . $relatiefBackup,
                        'reden' => 'BACK-UPARCHIEF / DATABASEDUMP binnen de website-root, buiten de afgeschermde standaardmap van Akeeba Backup - '
                            . 'bevat vrijwel zeker configuration.php (databasewachtwoord) en/of de database met gebruikers, en is waarschijnlijk '
                            . 'rechtstreeks te downloaden. Verplaatsen naar een afgeschermde map of buiten de webroot, en bij twijfel '
                            . 'databasewachtwoord en beheerderswachtwoorden wijzigen',
                        'risico' => 70,
                        'bestandspad' => $volledigPad,
                        'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
                        'grootte' => (int) @filesize($volledigPad),
                    ];
                }
            }

            // .htaccess-bestanden: apart scannen op zelfbeschermings-/locatiepatronen
            if (strtolower($item) === '.htaccess') {
                scanHtaccessVoorMalware($volledigPad, $htaccessVondsten, $startMap);
            }

            // php.ini/.user.ini: apart scannen op beveiligingsverzwakkende
            // directives. Deze twee bestandsnamen worden door PHP (op veel
            // hostingconfiguraties, met name CGI/FastCGI) per map gelezen -
            // een aanvaller kan zo'n bestand ergens diep in een eigen,
            // willekeurig genoemde map neerzetten om lokaal de beveiligings-
            // maatregelen van de hostingpartij (disable_functions/
            // open_basedir) te omzeilen, meestal ter voorbereiding op een
            // webshell in dezelfde of een onderliggende map. BEWUST NIET
            // beperkt tot images/tmp (zoals scanNietPhpBestandOpVerstopteCode()
            // hierboven) - dit soort bestanden werd concreet aangetroffen
            // diep genest onder components/com_media/, ver buiten die twee
            // mappen. Getest tegen een echt aangetroffen exemplaar
            // (augustus 2026, samen met een bijbehorende upload-webshell).
            if (strtolower($item) === 'php.ini' || strtolower($item) === '.user.ini') {
                scanPhpIniVoorVerzwakkingen($volledigPad, $backdoorVondsten, $startMap);
            }
        }
    }
}

// ============================================================================
// RECHTENCONTROLE (afwijkingen van het gebruikelijke 755 voor mappen /
// 644 voor bestanden) - alleen gebruikt binnen het extra scanpad, zie
// hieronder. Voor de website zelf is dit bewust niet standaard aan: veel
// hostingpartijen/beveiligingstools zetten daar bewust afwijkende, striktere
// rechten (bijv. configuration.php op 440), en dat is geen probleem.
// ============================================================================

function controleerBestandsrechten($pad, $isMap)
{
    $rechten = @fileperms($pad);
    if ($rechten === false) {
        return null; // niet uit te lezen, geen mening
    }

    $huidigOctaal = substr(sprintf('%o', $rechten), -3);
    $verwachtOctaal = $isMap ? '755' : '644';

    if ($huidigOctaal === $verwachtOctaal) {
        return null;
    }

    // Zowel te ruim (bijv. 777) als te krap (bijv. 555, waardoor de map/
    // het bestand niet meer aan te passen is - soms een teken van
    // manipulatie, soms gewoon een verkeerd bedoelde "beveiliging") wordt
    // gemeld; wat hier de juiste rechten zijn hangt af van de hostingpartij,
    // dus bewust een lager, informatief risico in plaats van een alarm.
    return [
        'type' => $isMap ? 'map' : 'bestand',
        'naam' => $pad,
        'pad' => $pad,
        'risico' => 25,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($pad) ?: time()),
        'reden_override' => "Afwijkende rechten: $huidigOctaal in plaats van het gebruikelijke $verwachtOctaal.",
    ];
}

// ============================================================================
// ONBEKENDE ITEMS + RECHTENAFWIJKINGEN OP HET TOPNIVEAU VAN HET EXTRA
// SCANPAD - lichtere variant van checkRootLevel() hierboven, specifiek voor
// het extra scanpad: geen speciale "vertrouwde bestanden"-lijst (die is
// bedoeld voor een Joomla-website-root, niet voor bijv. een accountroot),
// dus hier wordt - afgezien van de handmatig opgegeven uitsluitlijst -
// letterlijk alles op dat topniveau gemeld. Gebruikt (in tegenstelling tot
// checkRootLevel) het VOLLEDIGE pad als naam, zodat altijd duidelijk blijft
// dat dit van buiten de website zelf komt.
// ============================================================================

// ============================================================================
// AKEEBA BACKUP-ARCHIEVEN VAN DEZE SITE HERKENNEN (buiten de website-root)
// ============================================================================
//
// Akeeba Backup kan zijn archieven buiten de website-root wegschrijven, bijvoorbeeld in een map "Akeeba-Backup" of
// "akeebabackup" in de accountroot. Dat is juist de veilige plek (niet via het web te downloaden), maar het extra
// scanpad meldde zo'n map als "onbekend item" en elk archief met de rechten 666 (zoals PHP ze op veel servers
// aanmaakt) als "afwijkende rechten" - bij elke scan opnieuw, want elke nieuwe back-up heeft een nieuwe naam.
//
// Een archief geldt als back-up van DEZE site als alle drie kloppen:
//  1. de bestandsnaam volgt Akeeba's standaardpatroon met de hostnaam van deze site:
//     site-<host>-<JJJJMMDD>-<UUMMSS><tijdzone>-<willekeurige code>.jpa (ook .jps, .zip en de delen .j01/.z01 ...);
//  2. het bestand (of bij een gesplitst archief het eerste deel) begint met de echte kop van dat formaat: "JPA", "JPS"
//     of de zip-kop. Een ander bestand dat alleen zo is genoemd, valt daar dus buiten;
//  3. het staat buiten de website-root (binnen de website-root blijft een archief juist een melding waard: daar is
//     het vaak te downloaden - zie scanRecursief()).
// Een map geldt als uitvoermap van Akeeba voor deze site als er minstens één zo'n archief in staat en verder alleen
// wat Akeeba er zelf neerzet (index.html/.htaccess/web.config en de eigen logbestanden met een die()-kop), zonder
// submappen. Staat er iets anders tussen, dan wordt de map gewoon gemeld zoals voorheen.
//
// Herkende archieven en mappen worden niet meer gemeld, maar staan wel in de ruwe scanuitvoer (bij "Extra scanpad"),
// zodat altijd na te gaan is wat er is herkend. De inhoudscontrole van scanRecursief() blijft er gewoon overheen gaan.

/**
 * Hostnaam van deze site zoals Akeeba die in [HOST] zet: kleine letters, zonder poort en zonder "www.".
 */
function huidigeSiteHostVoorBackups(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);

    return (string) preg_replace('/^www\./', '', $host);
}

/**
 * True als het eerste van de opgegeven bestanden dat bestaat, begint met de verwachte kop.
 */
function heeftArchiefKop(array $kandidaten, string $kop): bool
{
    foreach ($kandidaten as $kandidaat) {
        if (!is_file($kandidaat) || is_link($kandidaat)) {
            continue;
        }
        $fh = @fopen($kandidaat, 'rb');
        if ($fh === false) {
            continue;
        }
        $begin = (string) @fread($fh, strlen($kop));
        @fclose($fh);
        if ($begin === $kop) {
            return true;
        }
    }

    return false;
}

/**
 * Is dit bestand een echt Akeeba Backup-archief (of deel daarvan) van deze site, buiten de website-root?
 */
function isAkeebaBackupArchiefVanDezeSite(string $pad, string $startMap): bool
{
    static $uitkomsten = [];
    if (isset($uitkomsten[$pad])) {
        return $uitkomsten[$pad];
    }
    $uitkomsten[$pad] = false;

    // Eerst de naam (goedkoop), pas daarna het bestandssysteem: deze functie draait voor elk bestand in het extra scanpad.
    $host = huidigeSiteHostVoorBackups();
    $patroon = '/^site-(?:www\.)?' . preg_quote($host, '/') . '-\d{8}-\d{6}[a-z]{0,6}-[A-Za-z0-9_-]{4,}\.(jpa|jps|zip|j\d{2}|z\d{2})$/i';
    if ($host === '' || !preg_match($patroon, basename($pad), $m) || !is_file($pad) || is_link($pad)) {
        return false;
    }

    // Binnen de website-root nooit: daar is een archief vaak via het web te downloaden.
    $werkelijkPad = @realpath($pad);
    $werkelijkeStart = @realpath($startMap);
    if ($werkelijkPad === false || $werkelijkeStart === false || strpos($werkelijkPad, $werkelijkeStart . '/') === 0) {
        return false;
    }

    // Kop controleren. Bij een gesplitst archief staat de kop in het eerste deel (.j01/.z01) en niet in het
    // slotdeel (.jpa/.jps/.zip); daarom beide proberen, voor elk deel van het archief.
    $basis = substr($pad, 0, -strlen($m[1]));
    $extensie = strtolower($m[1]);
    if ($extensie === 'jps') {
        $geldig = heeftArchiefKop([$basis . 'jps', $basis . 'j01'], 'JPS');
    } elseif ($extensie === 'zip' || $extensie[0] === 'z') {
        $geldig = heeftArchiefKop([$basis . 'zip', $basis . 'z01'], "PK\x03\x04");
    } else {
        // .jpa of .jNN - een gesplitst .jps-archief gebruikt ook .jNN-delen
        $geldig = heeftArchiefKop([$basis . 'jpa', $basis . 'j01'], 'JPA')
            || heeftArchiefKop([$basis . 'jps', $basis . 'j01'], 'JPS');
    }

    if ($geldig) {
        $GLOBALS['herkendeAkeebaArchieven'][$pad] = true;
    }

    return $uitkomsten[$pad] = $geldig;
}

/**
 * Is deze map (buiten de website-root) de uitvoermap van Akeeba Backup voor deze site? Zie de toelichting hierboven.
 */
function isAkeebaUitvoermapVanDezeSite(string $map, string $startMap): bool
{
    if (!is_dir($map) || is_link($map)) {
        return false;
    }
    $items = @scandir($map);
    if ($items === false) {
        return false;
    }

    $aantalArchieven = 0;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $volledig = $map . '/' . $item;
        if (is_dir($volledig)) {
            return false;
        }
        if (isAkeebaBackupArchiefVanDezeSite($volledig, $startMap)) {
            $aantalArchieven++;
            continue;
        }
        if (in_array(strtolower($item), ['index.html', 'index.htm', '.htaccess', 'web.config'], true)) {
            continue;
        }
        // Akeeba's eigen logbestanden: akeeba.backend.log, akeeba.backend.id20261008-101814-123456.log.php ...
        if (preg_match('/^akeeba(?:\.[A-Za-z0-9_-]+)*\.log(?:\.php)?$/i', $item)) {
            if (substr(strtolower($item), -4) !== '.php' || isNietUitvoerbaarPhpDatabestand($volledig)) {
                continue;
            }
        }

        return false; // iets wat Akeeba daar zelf niet neerzet
    }

    if ($aantalArchieven > 0) {
        $GLOBALS['herkendeAkeebaMappen'][$map] = $aantalArchieven;
        return true;
    }

    return false;
}

function checkExtraScanpadTopNiveau($extraRoot, &$rootUnknown, array $negeren, $startMap)
{
    $items = @scandir($extraRoot);
    if (!$items) {
        return;
    }

    // Kanoniek pad van de website-root, om ook een ANDERS GENAAMDE koppeling
    // naar exact dezelfde fysieke locatie te herkennen (bijv. het bekende
    // private_html/public_html-paar bij Vimexx en vergelijkbare
    // hostingpartijen, waarbij de één een symlink is naar de ander). Puur op
    // naam uitsluiten (zoals hierboven bij het aanroepen van deze functie al
    // gebeurt voor de map waarin het scanscript zelf staat) vangt alleen de
    // ene kant van zo'n paar - deze fysieke vergelijking vangt hem sowieso,
    // ongeacht hoe de map heet.
    $werkelijkeStartMap = @realpath($startMap);

    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || in_array($item, $negeren, true)) {
            continue;
        }

        // Zelfde NFS-"silly rename"-herkenning als in checkRootLevel()
        // hierboven - zie de uitgebreide toelichting daar.
        if (preg_match('/^\.nfs[0-9a-f]{20,}$/i', $item)) {
            continue;
        }

        // Gedateerde blacklist-logbestanden (bijv. "blacklist.Apr_07_2025.log")
        // - een bekend, terugkerend patroon van een firewall-/spamfilter-
        // achtige tool die per dag een nieuw logbestand wegschrijft. De
        // datum maakt elke bestandsnaam uniek, dus op patroon herkennen in
        // plaats van als vaste naam op de uitsluitlijst te zetten.
        if (preg_match('/^blacklist\.[A-Za-z]{3}_\d{2}_\d{4}\.log$/i', $item)) {
            continue;
        }

        // Standaard php.ini-configuratiesnippets van de hostingpartij zelf
        // (bijv. "zzzzzzz-pecl.ini") - PHP laadt .ini-bestanden in een
        // configuratiemap alfabetisch, dus de reeks z'en aan het begin
        // zorgt er bewust voor dat dit bestand als laatste wordt ingelezen
        // (en dus voorrang krijgt). Niets met de website zelf te maken.
        // Het aantal z's en de naam na het streepje (welke PHP-extensie
        // het activeert) variëren, dus op patroon herkennen.
        if (preg_match('/^z{3,}-.*\.ini$/i', $item)) {
            continue;
        }

        // .cagefs/.cl.selector zelf niet als "onbekend item" melden (dat
        // weten we inmiddels, en is geen nieuwe informatie meer) - maar
        // WEL, in tegenstelling tot de rest van deze uitzonderingen, laten
        // doorlopen naar de gewone recursieve inhoudscontrole verderop
        // (scanRecursief() met dezelfde $extraRoot): daar is ooit een
        // echte backdoor aangetroffen, dus expliciet NIET via de gedeelde
        // $negeren-lijst uitsluiten (dat zou ook de recursie erin
        // blokkeren) - alleen hier, lokaal in deze functie, overslaan.
        if ($item === '.cagefs' || $item === '.cl.selector') {
            continue;
        }

        // Onzichtbare Unicode-tekens - zie checkRootLevel() voor de
        // uitgebreide toelichting. Hier direct melden (niet overslaan),
        // ook al valt dit buiten de website-root: nog steeds de moeite
        // van het bekijken waard.
        if (bevatOnzichtbareUnicodeTekens($item)) {
            $volledigPadOnzichtbaar = $extraRoot . '/' . $item;
            $rootUnknown[] = [
                'type' => is_dir($volledigPadOnzichtbaar) ? 'map' : 'bestand',
                'naam' => $volledigPadOnzichtbaar,
                'pad' => $volledigPadOnzichtbaar,
                'risico' => 90,
                'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPadOnzichtbaar) ?: time()),
                'reden_override' => 'bestandsnaam bevat onzichtbare Unicode-tekens (zero-width/RTL-override) - een bekende truc om een kwaadaardig bestand te verhullen als iets onschuldigs',
            ];
            continue;
        }

        $volledigPad = $extraRoot . '/' . $item;
        $isMap = is_dir($volledigPad);

        if ($isMap && $werkelijkeStartMap !== false) {
            $werkelijkPadVanMap = @realpath($volledigPad);
            if ($werkelijkPadVanMap !== false && $werkelijkPadVanMap === $werkelijkeStartMap) {
                continue; // fysiek dezelfde map als de website-root, ongeacht de naam hier
            }
        }

        if (!$isMap && strtolower(substr($item, -4)) === '.php') {
            $inhoudVoorVingerafdruk = @file_get_contents($volledigPad, false, null, 0, 4096);
            if ($inhoudVoorVingerafdruk !== false && isEigenScanScriptInhoud($inhoudVoorVingerafdruk)) {
                continue; // eigen scanscript van (mogelijk) een andere monitor-installatie
            }
        }

        // Akeeba Backup-archief van deze site, of de uitvoermap daarvan: niet als onbekend item melden (zie
        // isAkeebaUitvoermapVanDezeSite()). Een losse archief krijgt ook geen rechtencontrole; bij een map blijft de
        // rechtencontrole van de map zelf staan.
        if (!$isMap && isAkeebaBackupArchiefVanDezeSite($volledigPad, $startMap)) {
            continue;
        }
        if ($isMap && isAkeebaUitvoermapVanDezeSite($volledigPad, $startMap)) {
            $rechtenAfwijkingMap = controleerBestandsrechten($volledigPad, true);
            if ($rechtenAfwijkingMap !== null) {
                $rootUnknown[] = $rechtenAfwijkingMap;
            }
            continue;
        }

        $rootUnknown[] = [
            'type' => $isMap ? 'map' : 'bestand',
            'naam' => $volledigPad,
            'pad' => $volledigPad,
            'risico' => $isMap ? 30 : 50,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($volledigPad) ?: time()),
            'grootte' => $isMap ? null : @filesize($volledigPad),
            'reden_override' => 'onbekend item in extra scanpad (' . $extraRoot . ')',
        ];

        // Uitvoerbaar bestand: wordt door scanRecursief() al als KRITIEK gemeld (zie uitvoerbaarBuitenWebsite()), dus
        // hier geen melding "afwijkende rechten" - die zou daar bij het samenvoegen weer in terechtkomen.
        // Sinds 1.43 ook niet bij de naam van een kernelproces: die wordt door scanRecursief() als KRITIEK gemeld.
        $rechtenAfwijking = ((!$isMap && uitvoerbaarBuitenWebsite($volledigPad, $startMap) !== null) || isKernelprocesNaam($item))
            ? null : controleerBestandsrechten($volledigPad, $isMap);
        if ($rechtenAfwijking !== null) {
            $rootUnknown[] = $rechtenAfwijking;
        }
    }
}

// ============================================================================
// CHECK ROOT-LEVEL ONBEKENDE MAPPEN & BESTANDEN
// ============================================================================

/**
 * Eigen uitsluitpatronen per site (site-instellingen, veld "Onbekende items in de website-root niet melden"), bv.
 * "sitemap*.xml" voor een sitemapgenerator die elke nacht zestig nieuwe bestanden in de root schrijft. Werkt alleen op
 * de melding "onbekend item" in de website-root: de inhoud van een map wordt gewoon doorzocht, en een PHP-uitvoerbaar
 * bestand valt er nooit onder (zie checkRootLevel()). Patronen zoals in de bestandsbeheerder: * en ?, hoofdletterongevoelig.
 */
function matchtEigenRootPatroon(string $naam): bool
{
    static $patronen = null;
    if ($patronen === null) {
        $ruw = '__ROOT_NEGEER_PATRONEN__';
        $patronen = ($ruw === '__ROOT' . '_NEGEER_PATRONEN__') ? [] : array_values(array_filter(array_map('trim', explode(',', $ruw))));
    }
    foreach ($patronen as $patroon) {
        if (fnmatch(strtolower($patroon), strtolower($naam))) {
            $GLOBALS['rootNegeerPatroonAantal'] = ($GLOBALS['rootNegeerPatroonAantal'] ?? 0) + 1;
            return true;
        }
    }
    return false;
}

function checkRootLevel($pad, &$rootUnknown, $vertrouwdeMappen, $ignoreerBestanden, $vertrouwdeBestanden, $naamPrefix = '')
{
    $items = @scandir($pad);
    if (!$items) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $volledigPad = $pad . '/' . $item;

        if (is_dir($volledigPad)) {
            if (in_array($item, $vertrouwdeMappen)) {
                continue;
            }

            // Een submap met zowel een eigen configuration.php als een eigen
            // administrator-map is zelf een complete, losstaande Joomla-
            // installatie (bijv. een oude staging-/testkopie die naast de
            // hoofdwebsite is blijven staan) - dat zijn twee kenmerken die
            // niet per ongeluk samen voorkomen, en niet iets dat een
            // geplaatste backdoor zelf zou aanmaken. In dat geval de
            // vertrouwde-Joomla-mappenlijst ook DAARBINNEN toepassen, in
            // plaats van de hele submap (en dus alles daarbinnen) in één
            // klap als "onbekend" te bestempelen.
            $isGenesteJoomlaInstallatie = is_file($volledigPad . '/configuration.php')
                && is_dir($volledigPad . '/administrator');

            if ($isGenesteJoomlaInstallatie) {
                $rootUnknown[] = [
                    'type' => 'map',
                    'naam' => $naamPrefix . $item,
                    'pad' => $volledigPad,
                    'risico' => 10,
                    'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
                    'reden_override' => 'geneste, complete Joomla-installatie herkend (eigen configuration.php + administrator-map) - '
                        . 'wordt hieronder apart, als eigen website-root, verder doorzocht op dezelfde manier als de hoofdwebsite',
                ];
                checkRootLevel($volledigPad, $rootUnknown, $vertrouwdeMappen, $ignoreerBestanden, $vertrouwdeBestanden, $naamPrefix . $item . '/');
                continue;
            }

            // Root-level onbekende map
            if (matchtEigenRootPatroon($naamPrefix . $item)) {
                continue;
            }

            $rootUnknown[] = [
                'type' => 'map',
                'naam' => $naamPrefix . $item,
                'pad' => $volledigPad,
                'risico' => 45,
                'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
            ];
        } else {
            // Root-level bestand

            // Backup-/duplicaatversies van configuration.php lekken dezelfde
            // databasewachtwoorden en geheime sleutel als het echte bestand -
            // apart en met hoog risico melden, los van de generieke
            // "onbekend root-level item"-melding hieronder.
            $configBackupPatronen = [
                '/^configuration[._-]?bak\.php$/i',
                '/^configuration[._-]?old\.php$/i',
                '/^configuration\.php\.(bak|old|orig|save|swp|~)$/i',
                '/^config[._-]?backup\.php$/i',
                '/^configuration\d*\.php\.(txt|bak)$/i',
            ];
            $isConfigBackup = false;
            foreach ($configBackupPatronen as $patroon) {
                if (preg_match($patroon, $item)) {
                    $isConfigBackup = true;
                    break;
                }
            }
            if ($isConfigBackup) {
                $rootUnknown[] = [
                    'type' => 'bestand',
                    'naam' => $naamPrefix . $item,
                    'pad' => $volledigPad,
                    'risico' => 85,
                    'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
                    'grootte' => filesize($volledigPad),
                    'reden_override' => 'BACKUP-/DUPLICAATCONFIGURATIEBESTAND - lekt dezelfde databasewachtwoorden en geheime sleutel als configuration.php. Verwijderen of veiligstellen buiten de website-root.',
                ];
                continue;
            }

            if (!in_array($item, $vertrouwdeBestanden) && !in_array($item, $ignoreerBestanden)
                && !isGoogleVerificatie($item) && !isMyJoomlaChecksum($item)) {
                // NFS-"silly rename"-tijdelijk bestand: ontstaat wanneer een
                // proces een bestand nog open heeft op het moment dat het
                // verwijderd/hernoemd wordt, op een NFS-bestandssysteem
                // (veel hostingpartijen gebruiken dit onder de motorkap voor
                // gedeelde/schaalbare serverclusters). Puur een artefact van
                // de onderliggende serverinfrastructuur, niets met de
                // website zelf te maken, en ruimt zichzelf normaal gesproken
                // op zodra het proces het bestand loslaat. Het hexadecimale
                // deel is elke keer uniek, dus op patroon herkennen in
                // plaats van als exacte naam op de uitsluitlijst te zetten.
                if (preg_match('/^\.nfs[0-9a-f]{20,}$/i', $item)) {
                    continue;
                }

                // Zelfde gedateerde-blacklist-logbestand-herkenning als in
                // checkExtraScanpadTopNiveau() - zie de toelichting daar.
                if (preg_match('/^blacklist\.[A-Za-z]{3}_\d{2}_\d{4}\.log$/i', $item)) {
                    continue;
                }

                // Zelfde php.ini-configuratiesnippet-herkenning (bijv.
                // "zzzzzzz-pecl.ini") als in checkExtraScanpadTopNiveau() -
                // zie de toelichting daar.
                if (preg_match('/^z{3,}-.*\.ini$/i', $item)) {
                    continue;
                }

                // Onzichtbare Unicode-tekens (zero-width/RTL-override) in de
                // bestandsnaam zijn een bekende truc om een kwaadaardig
                // bestand te verhullen als iets onschuldigs - altijd apart
                // en met hoog risico melden, los van de generieke "onbekend
                // bestand"-melding hieronder.
                if (bevatOnzichtbareUnicodeTekens($item)) {
                    $rootUnknown[] = [
                        'type' => 'bestand',
                        'naam' => $naamPrefix . $item,
                        'pad' => $volledigPad,
                        'risico' => 90,
                        'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
                        'grootte' => filesize($volledigPad),
                        'reden_override' => 'bestandsnaam bevat onzichtbare Unicode-tekens (zero-width/RTL-override) - een bekende truc om een kwaadaardig bestand te verhullen als iets onschuldigs',
                    ];
                    continue;
                }

                // Herken ook - los van de bestandsnaam - een scanscript van
                // eenzelfde of een andere monitor-installatie voor deze site
                // (zie isEigenScanScriptInhoud() hierboven), zodat dit niet
                // telkens opnieuw als "onbekend" wordt gemeld en handmatig
                // vertrouwd moet worden na elke herupload/naamswijziging.
                $isEigenScanScript = (strtolower(substr($item, -4)) === '.php')
                    && ($inhoudVoorVingerafdruk = @file_get_contents($volledigPad, false, null, 0, 4096)) !== false
                    && isEigenScanScriptInhoud($inhoudVoorVingerafdruk);

                if ($isEigenScanScript) {
                    continue;
                }

                $isUitvoerbaar = (bool) preg_match('/\.(php\d?|phtml|phar|cgi|pl|sh)$/i', $item);

                // Niet-uitvoerbaar bestand waarvan de naam op inloggegevens
                // wijst (bijv. "ftp gegevens en ww.txt"): in de website-root
                // is zo'n bestand voor iedereen te downloaden die de naam
                // raadt. Bewust vóór het eigen uitsluitpatroon, zodat een
                // breed patroon (bijv. *.txt) dit niet ongemerkt verbergt.
                $inloggegevensSignaal = null;
                if (!$isUitvoerbaar && !is_link($volledigPad)) {
                    if (lijktOpInloggegevensInhoud($volledigPad, $item)) {
                        $inloggegevensSignaal = 'INHOUD LIJKT OP INLOGGEGEVENS';
                    } elseif (isMogelijkInloggegevensBestand($item)) {
                        $inloggegevensSignaal = 'BESTANDSNAAM WIJST OP INLOGGEGEVENS';
                    }
                }
                if ($inloggegevensSignaal !== null) {
                    $rootUnknown[] = [
                        'type' => 'bestand',
                        'naam' => $naamPrefix . $item,
                        'pad' => $volledigPad,
                        'risico' => $inloggegevensSignaal === 'INHOUD LIJKT OP INLOGGEGEVENS' ? 85 : 80,
                        'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
                        'grootte' => filesize($volledigPad),
                        'reden_override' => $inloggegevensSignaal . ' - staat in de website-root en is dus publiek te downloaden. Inhoud controleren, verwijderen (of buiten de website-root bewaren) en bij twijfel de betreffende wachtwoorden wijzigen.',
                    ];
                    continue;
                }

                // Eigen uitsluitpatroon uit de site-instellingen - nooit voor een uitvoerbaar bestand.
                if (!$isUitvoerbaar && matchtEigenRootPatroon($naamPrefix . $item)) {
                    continue;
                }
                $rootUnknown[] = [
                    'type' => 'bestand',
                    'naam' => $naamPrefix . $item,
                    'pad' => $volledigPad,
                    'risico' => $isUitvoerbaar ? 70 : 35,
                    'gewijzigd' => date('Y-m-d H:i', filemtime($volledigPad)),
                    'grootte' => filesize($volledigPad),
                ] + (!$isUitvoerbaar && isHtaccessKopie($item) ? [
                    'reden_override' => 'kopie van een .htaccess - niet zelf gemaakt? Dan heeft iemand op die datum de .htaccess aangepast; vergelijk de twee',
                ] : []);
            }
        }
    }
}

// ============================================================================
// GEÏNSTALLEERDE EXTENSIES UITLEZEN (via de eigen database van de site)
// ============================================================================
//
// Leest configuration.php (staat toch al op de site) om de databasegegevens
// te pakken, en doet daarmee een query op de #__extensions-tabel. Dit geeft
// een volledige, 100% accurate lijst van alles wat geïnstalleerd is, met
// versie-informatie uit de manifest_cache-kolom (JSON). Geen wachtwoorden of
// aparte instellingen nodig - dit werkt met de gegevens die de site toch al
// zelf heeft.

// Update-servers die de monitor CENTRAAL ophaalt (sinds 1.29). Sommige
// update-servers blokkeren verzoeken van websites - bijv. de botbeveiliging
// van SiteGround bij Balbooa, die al aanslaat als tientallen sites in een
// "alles scannen"-ronde vlak na elkaar dezelfde feed opvragen. De monitor
// onthoudt zelf welke servers dat zijn en geeft ze bij het starten van een
// scan mee (?cf=host1,host2). Feeds van die servers vraagt dit script dan
// NIET zelf op: het meldt alleen de feed-URL, en de monitor haalt die feed
// hooguit eens per 12 uur op, voor alle sites tegelijk.
// Zonder parameter (bijv. het scanscript los openen) werkt alles zoals
// voorheen.
function haalCentraleFeedHosts(): array
{
    static $hosts = null;
    if ($hosts !== null) {
        return $hosts;
    }
    $hosts = [];
    foreach (explode(',', (string) ($_GET['cf'] ?? '')) as $host) {
        $host = strtolower(trim($host));
        $host = preg_replace('/^www\./', '', $host);
        if ($host !== '' && preg_match('/^[a-z0-9.-]{1,253}$/', $host) && count($hosts) < 25) {
            $hosts[$host] = true;
        }
    }
    return $hosts;
}

// Sinds 1.29: per feed wijst de monitor hooguit eens per 12 uur ÉÉN site
// aan die de feed van zo'n centrale update-server toch zelf mag ophalen
// (?cfp=code1,code2 - de code is de eerste 12 tekens van de sha256 van de
// feed-URL). Die site stuurt de opgehaalde feed mee naar de monitor, die hem
// daarna voor alle sites gebruikt. Zo krijgt de update-server één gewoon
// verzoek van één Joomla-site, in plaats van tientallen vlak na elkaar.
function isProefFeed(string $url): bool
{
    static $codes = null;
    if ($codes === null) {
        $codes = [];
        foreach (explode(',', (string) ($_GET['cfp'] ?? '')) as $code) {
            $code = strtolower(trim($code));
            if (preg_match('/^[a-f0-9]{12}$/', $code) && count($codes) < 25) {
                $codes[$code] = true;
            }
        }
    }
    return !empty($codes) && isset($codes[substr(hash('sha256', trim($url)), 0, 12)]);
}

function isCentraalOpgehaaldeFeed(string $url): bool
{
    $hosts = haalCentraleFeedHosts();
    if (empty($hosts)) {
        return false;
    }
    if (isProefFeed($url)) {
        return false; // deze site is nu aan de beurt om deze feed zelf op te halen
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $host = preg_replace('/^www\./', '', $host);
    if ($host === '') {
        return false;
    }
    foreach ($hosts as $centraal => $_) {
        if ($host === $centraal || substr($host, -strlen('.' . $centraal)) === '.' . $centraal) {
            return true;
        }
    }
    return false;
}

// cURL-instellingen voor het ophalen van een update-feed, in twee stijlen:
//
//  - 'joomla' (sinds 1.29 de EERSTE keus): precies zoals Joomla's eigen
//    updatecontrole (Extensies > Updaten) een feed opvraagt - met Joomla's
//    eigen User-Agent ("Mozilla/5.0 Joomla!/<versie> Joomla") en verder
//    geen bijzondere headers. Dit script draait op een Joomla-site en
//    vraagt de update-feed van een op die site geïnstalleerde extensie op:
//    dat is letterlijk waar zo'n feed voor bedoeld is, en zo meldt het
//    verzoek zich nu ook.
//
//    Aanleiding: de botbeveiliging van SiteGround (bij Balbooa) weigerde de
//    verzoeken van dit script, terwijl Joomla's eigen updatecontrole op
//    DEZELFDE site en server dezelfde feed gewoon kon openen. Het enige
//    verschil was de afzender: dit script deed zich voor als een
//    Chrome-browser (inclusief Sec-Ch-Ua-/Sec-Fetch-headers) - en een
//    "browser" die zich vervolgens niet als browser gedraagt, is precies wat
//    zo'n beveiliging als bot aanmerkt.
//
//  - 'browser' (de oude aanpak, nu alleen nog als tweede poging bij een
//    gewone fout): browserachtige headers, voor de enkele server die een
//    onbekende User-Agent weigert. NIET gebruikt na een blokkade (captcha,
//    HTTP 403/429): daar helpt opnieuw aankloppen niet.
function feedCurlOpties($timeoutSeconden, $stijl)
{
    $opties = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => $timeoutSeconden,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_ENCODING       => '', // laat curl gzip/deflate/br automatisch decomprimeren
    ];

    if ($stijl === 'joomla') {
        $joomlaVersie = (string) ($GLOBALS['feedJoomlaVersie'] ?? '');
        if (!preg_match('/^[0-9]+(\.[0-9]+){1,3}$/', $joomlaVersie)) {
            $joomlaVersie = '5.0.0';
        }
        $opties[CURLOPT_USERAGENT] = 'Mozilla/5.0 Joomla!/' . $joomlaVersie . ' Joomla';
        return $opties;
    }

    $opties[CURLOPT_USERAGENT] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
    // CURL_HTTP_VERSION_2TLS bestaat pas vanaf libcurl 7.47 (PHP 7.0.7). Op oudere
    // servers (bv. CentOS 7) is de constante niet gedefinieerd en gaf elke aanroep hier een
    // "Use of undefined constant"-waarschuwing (in PHP 8 een fatale fout) - dan gewoon de
    // standaardinstelling van curl gebruiken.
    $opties[CURLOPT_HTTP_VERSION] = defined('CURL_HTTP_VERSION_2TLS') ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_NONE; // moderne browsers gebruiken vrijwel altijd HTTP/2
    $opties[CURLOPT_COOKIEJAR]  = '';
    $opties[CURLOPT_COOKIEFILE] = '';
    $opties[CURLOPT_HTTPHEADER] = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: nl-NL,nl;q=0.9,en-US;q=0.8,en;q=0.7',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: none',
        'Sec-Fetch-User: ?1',
        'Upgrade-Insecure-Requests: 1',
        'Sec-Ch-Ua: "Chromium";v="124", "Google Chrome";v="124", "Not-A.Brand";v="99"',
        'Sec-Ch-Ua-Mobile: ?0',
        'Sec-Ch-Ua-Platform: "Windows"',
    ];

    return $opties;
}

// Is dit antwoord een blokkade door de update-server (captchapagina van een
// botbeveiliging, of HTTP 403/429)? Dan geen tweede poging in een andere stijl.
function isFeedBlokkade($inhoud, $httpCode)
{
    if (in_array((int) $httpCode, [403, 429], true)) {
        return true;
    }
    return is_string($inhoud) && stripos(substr($inhoud, 0, 4000), '/.well-known/sgcaptcha') !== false;
}

// Hulpfunctie: haal een URL op (voor het ophalen van een update-feed).
function haalUrlEenvoudig($url, $timeoutSeconden = 8)
{
    $inhoud = false;
    $httpCode = 0;

    foreach (['joomla', 'browser'] as $stijl) {
        $ch = curl_init($url);
        curl_setopt_array($ch, feedCurlOpties($timeoutSeconden, $stijl));

        $inhoud   = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated

        // Gelukt, of juist geblokkeerd: geen tweede poging.
        $gelukt = $inhoud !== false && $inhoud !== '' && $httpCode >= 200 && $httpCode < 300;
        if ($gelukt || isFeedBlokkade($inhoud, $httpCode)) {
            break;
        }
    }

    // Bewaard voor de herkenning van een blokkade door de update-server
    // (HTTP 403/429), zie de MISLUKT-afhandeling in de extensielus.
    $GLOBALS['laatsteFeedHttpCode'] = (int) $httpCode;

    // Sommige servers (bijv. Balbooa's update-feeds) geven om onduidelijke
    // redenen een andere 2xx-status terug dan 200 (bijv. 202 Accepted),
    // terwijl de geldige inhoud gewoon al in de respons zit. Elke 2xx-status
    // accepteren we daarom als geslaagd, niet alleen precies 200.
    if ($inhoud === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }

    return $inhoud;
}

// Hulpfunctie: haal meerdere URL's tegelijk op (curl_multi), voor de
// opruimronde verderop in dit bestand: als de gewone, sequentiële
// feed-ophaalronde het gedeelde tijdsbudget al heeft opgebruikt vóórdat
// alle geregistreerde update-feeds aan de beurt kwamen, worden de
// resterende feeds in één keer PARALLEL geprobeerd in plaats van (nooit
// meer) na elkaar. Op een structureel trage host - waar élk uitgaand
// verzoek meer tijd kost, niet specifiek één bepaalde feed - bepaalt de
// wachttijd van zo'n parallelle ronde dan de TRAAGSTE ENKELE feed, niet de
// opgetelde tijd van alle resterende feeds samen. Dat voorkomt dat
// steevast dezelfde (bijv. laat-alfabetische) extensies structureel als
// "Onbekend" blijven staan, puur door hun plek in de verwerkingsvolgorde.
//
// Zelfde curl-instellingen als haalUrlEenvoudig() hierboven (user-agent,
// headers, timeout-gedrag), zodat een feed zich hier niet anders gedraagt
// dan in de gewone, sequentiële ronde. Retourneert een array
// [url => inhoud|null], net als haalUrlEenvoudig() maar dan voor meerdere
// URL's ineens.
function haalUrlsParallelEenvoudig(array $urls, int $timeoutSeconden = 10): array
{
    $urls = array_values(array_unique($urls));
    $resultaat = array_fill_keys($urls, null);

    if (empty($urls)) {
        return $resultaat;
    }

    $multiHandle = curl_multi_init();
    $handles = [];

    foreach ($urls as $url) {
        $ch = curl_init($url);
        // Zelfde afzender als Joomla's eigen updatecontrole - zie feedCurlOpties().
        curl_setopt_array($ch, feedCurlOpties($timeoutSeconden, 'joomla'));
        curl_multi_add_handle($multiHandle, $ch);
        $handles[$url] = $ch;
    }

    $actief = null;
    do {
        $status = curl_multi_exec($multiHandle, $actief);
        if ($actief) {
            curl_multi_select($multiHandle, 1.0);
        }
    } while ($actief && $status === CURLM_OK);

    foreach ($handles as $url => $ch) {
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $inhoud   = curl_multi_getcontent($ch);

        // Zelfde 2xx-tolerantie als haalUrlEenvoudig() hierboven (sommige
        // servers geven bijv. 202 Accepted terug met geldige inhoud).
        if ($inhoud !== false && $inhoud !== '' && $httpCode >= 200 && $httpCode < 300) {
            $resultaat[$url] = $inhoud;
        }

        curl_multi_remove_handle($multiHandle, $ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated
    }

    curl_multi_close($multiHandle);

    return $resultaat;
}

// Hulpfunctie: bepaal de hoogste STABIELE versie (geen -dev/-alpha/-beta/-rc)
// uit een update-feed-XML, ongeacht of het een "extension"-bestand
// (<version>1.2.3</version>) of een "collectie"-bestand (version="1.2.3"
// als attribuut) is.
function haalHoogsteStabieleVersieUitXml($xmlInhoud, $huidigeVersie = null, $maxKernversie = null, $element = null)
{
    // Vlag voor de diagnose-toelichting ("feed bevat alleen ontwikkel-
    // versies"). Bewust HELEMAAL bovenaan resetten: de element-zoekroute
    // hieronder kan eerder returnen, en dan zou de vlag van de vorige
    // extensie blijven staan en bij deze extensie ten onrechte getoond worden.
    $GLOBALS['laatsteFeedAlleenOntwikkelversies'] = false;

    // $element (optioneel): het Joomla-element van de extensie zelf (bijv.
    // "pkg_nl-NL"). Sommige update-feeds zijn geen los bestand per
    // extensie, maar een GEDEELDE "collectie"-lijst met tientallen
    // <extension>-regels tegelijk (bijv. Joomla's eigen
    // translationlist_6.xml, met één regel per taal). Zonder dit element
    // zou hieronder domweg de hoogste versie uit de HELE lijst worden
    // gepakt - dus ook van een taal die niets met deze extensie te maken
    // heeft, als die toevallig een ander versienummer heeft. Is $element
    // bekend, dan wordt EERST geprobeerd de versie te vinden die bij
    // precies dát element hoort; alleen als dat niet lukt (bijv. bij een
    // gewoon, niet-gedeeld update-bestand met maar één <extension>), valt
    // dit terug op de oude "hoogste versie uit het hele bestand"-aanpak.
    if ($element !== null && $element !== '') {
        if (preg_match('/<extension\b[^>]*\belement="' . preg_quote($element, '/') . '"[^>]*>/i', $xmlInhoud, $tagMatch)) {
            if (preg_match('/\bversion="([0-9][0-9.]*(?:-[a-zA-Z0-9]+)?)"/', $tagMatch[0], $versionMatch)) {
                $gevondenVersie = $versionMatch[1];
                // Ook bij een direct gevonden element blijft de kernversie-
                // grens hieronder van toepassing (zie de toelichting
                // daarbij) - een vertaalteam kan ook voor het EIGEN element
                // vooruitlopen op een nog niet vrijgegeven kernversie.
                if ($maxKernversie === null || $maxKernversie === '') {
                    return $gevondenVersie;
                }
                $maxDeel = implode('.', array_slice(explode('.', $maxKernversie), 0, 3));
                $kandidaatDeel = implode('.', array_slice(explode('.', $gevondenVersie), 0, 3));
                if (version_compare($kandidaatDeel, $maxDeel, '<=')) {
                    return $gevondenVersie;
                }
                // Anders: doorvallen naar de gewone afhandeling hieronder,
                // die dezelfde grens ook op de rest van de lijst toepast.
            }
        }
    }

    // De XML-declaratie zelf (de kopregel met xml version="1.0") bevat ook een
    // version-attribuut - zonder dit weg te halen telde "1.0" mee als
    // kandidaat, en won die bij een geïnstalleerde 1.x-versie zelfs via de
    // voorkeur voor dezelfde hoofdversie hieronder (sinds 1.29).
    $xmlInhoud = preg_replace('/<\?xml\b[^>]*\?>/i', '', $xmlInhoud);

    $versies = [];

    if (preg_match_all('/version="([0-9][0-9.]*(?:-[a-zA-Z0-9]+)?)"/', $xmlInhoud, $m1)) {
        $versies = array_merge($versies, $m1[1]);
    }

    if (preg_match_all('/<version>\s*([^<\s][^<]*)\s*<\/version>/i', $xmlInhoud, $m2)) {
        $versies = array_merge($versies, $m2[1]);
    }

    $stabiel = array_values(array_filter($versies, function ($v) {
        return !preg_match('/-(dev|alpha|beta|rc)/i', $v);
    }));

    // Feed bevat WEL versieregels, maar uitsluitend ontwikkelversies
    // (-dev/-alpha/-beta/-rc)? Dan is er op dit moment geen nieuwere
    // STABIELE versie beschikbaar dan wat er al draait - Joomla zelf biedt
    // dan ook geen update aan. Een stabiele geïnstalleerde versie geldt dan
    // als nieuwste stabiele versie (status "Up-to-date") in plaats van
    // "Onbekend". Verschijnt er later wél een stabiele versie in de feed,
    // dan is $stabiel niet meer leeg en wordt die gewoon als update gemeld.
    // Bewust NIET bij een lege of onleesbare feed (geen enkele versieregel):
    // dan valt er niets te concluderen en blijft het "Onbekend".
    // Niet bij taalbestanden ($maxKernversie gezet): daar kan $stabiel
    // hieronder ook leeg raken door de kernversiegrens, en dat is iets
    // anders dan een feed met alleen ontwikkelversies.
    if (!empty($versies) && empty($stabiel)
        && ($maxKernversie === null || $maxKernversie === '')
        && $huidigeVersie !== null && $huidigeVersie !== ''
        && !preg_match('/-(dev|alpha|beta|rc)/i', (string) $huidigeVersie)) {
        $GLOBALS['laatsteFeedAlleenOntwikkelversies'] = true;
        return (string) $huidigeVersie;
    }

    // Taalbestanden ontlenen hun versienummer rechtstreeks aan de Joomla-
    // kernversie (bijv. "6.1.3.1" hoort bij Joomla-kern 6.1.3), met een
    // eigen, extra vertaal-buildnummer als vierde onderdeel. Het
    // vertaalteam werkt soms vooruit op een Joomla-kernversie die zelf nog
    // niet is vrijgegeven - zonder deze check zou zo'n taalbestand dan ten
    // onrechte als "beschikbare update" worden aangemerkt, terwijl er voor
    // de bijbehorende Joomla-kernversie nog helemaal niets te installeren
    // valt. Kandidaten waarvan de eerste drie onderdelen (major.minor.patch)
    // hoger liggen dan de daadwerkelijk bekende, uitgebrachte kernversie
    // worden daarom hier weggefilterd, vóórdat er een keuze wordt gemaakt.
    if ($maxKernversie !== null && $maxKernversie !== '') {
        $maxOnderdelen = explode('.', $maxKernversie);
        $maxKernDeel = implode('.', array_slice($maxOnderdelen, 0, 3));

        $stabiel = array_values(array_filter($stabiel, function ($v) use ($maxKernDeel) {
            $kandidaatDeel = implode('.', array_slice(explode('.', $v), 0, 3));
            return version_compare($kandidaatDeel, $maxKernDeel, '<=');
        }));
    }

    if (empty($stabiel)) {
        return null;
    }

    usort($stabiel, function ($a, $b) {
        return version_compare($b, $a);
    });

    // Sommige extensies (met name taalbestanden, die versienummers direct
    // van de Joomla-kernversie overnemen) hebben een update-feed die
    // meerdere hoofdversies tegelijk vermeldt (bijv. zowel 5.x als 6.x,
    // sinds Joomla 6 bestaat). Zonder onderscheid zou dan de hoogste
    // hoofdversie worden gepakt, ook als de site nog op een oudere
    // hoofdversie draait - dat zou ten onrechte een major-upgrade als
    // gewone update voorspiegelen (zie ook groepeerVersiesPerMajor() in
    // versie_vergelijk_functies.php, dezelfde redenering voor Joomla-kern
    // zelf). Is de huidige versie bekend, dan krijgt de hoogste versie
    // BINNEN diezelfde hoofdversie voorrang; alleen als de feed daar
    // niets van bevat, valt dit terug op de hoogste versie totaal (het
    // oude gedrag) - zodat extensies met een normale, ongerelateerde
    // major-versienummering (bijv. een los component van 3.x naar 4.x)
    // gewoon hun update te zien blijven krijgen.
    if ($huidigeVersie !== null && $huidigeVersie !== '') {
        $huidigeMajor = strtok((string) $huidigeVersie, '.');
        if ($huidigeMajor !== false && $huidigeMajor !== '') {
            foreach ($stabiel as $v) {
                if (strtok($v, '.') === $huidigeMajor) {
                    return $v;
                }
            }
        }
    }

    return $stabiel[0];
}

// Let op: favicon-detectie gebeurt NIET meer hier (vanaf de site zelf),
// maar in check_sites.php op de monitor. Een site die zijn eigen publieke
// domeinnaam probeert te benaderen ("self-loopback") wordt door nogal wat
// hostingpartijen geblokkeerd/vertraagd, waardoor vrijwel alle sites op de
// terugval (het Joomla-icoon) uitkwamen - ook als ze prima een eigen
// favicon hadden. De monitor haalt sowieso al de homepage van elke site op
// (voor de website-statuscontrole), en hergebruikt die inhoud nu ook voor
// de favicon-herkenning - geen self-loopback-risico, en geen extra verzoek.

/**
 * Bepaalt de map(pen) op de schijf waar een extensie zijn bestanden heeft
 * staan, op basis van het type/element/folder/client zoals Joomla dat zelf
 * in de #__extensions-tabel bijhoudt. Geeft een lege array terug voor
 * types waar geen eenduidige eigen map bij hoort (bijv. "file"-registraties
 * of pakketten zelf - de ONDERDELEN van een pakket hebben wel gewoon hun
 * eigen mapstructuur, en worden dus via hun eigen rij meegenomen).
 */
/**
 * Sinds 1.44: Joomla's eigen lijst met kernonderdelen (ExtensionHelper::$coreExtensions in
 * libraries/src/Extension/ExtensionHelper.php), statisch uitgelezen - het scanscript start Joomla niet op. Sleutels
 * "type|element|folder|client_id". Nodig omdat een paar kernonderdelen in hun manifest niet "Joomla! Project" als
 * auteur hebben maar de maker van de meegeleverde bibliotheek: de CodeMirror-editor ("Marijn Haverbeke", versie
 * 6.0.0) en TinyMCE ("Tiny Technologies, Inc"). Die werden daardoor als extensie van derden behandeld en in de
 * vergelijking tussen sites gegroepeerd op hun eigen versienummer - en dat blijft bij CodeMirror 6.0.0 terwijl de
 * bestanden per Joomla-release veranderen. Gevolg (november 2026): de enige Joomla 6-site tussen 21 Joomla 5-sites
 * kreeg drie "afwijkende bestanden" in plugins/editors/codemirror. Lege lijst als het bestand ontbreekt (Joomla 3).
 *
 * @return array<string, true>
 */
function haalJoomlaKernExtensieLijst(string $startMap): array
{
    static $cache = [];
    if (isset($cache[$startMap])) {
        return $cache[$startMap];
    }
    $lijst = [];
    $inhoud = @file_get_contents(rtrim($startMap, '/') . '/libraries/src/Extension/ExtensionHelper.php');
    if (is_string($inhoud) && preg_match_all("/\\[\\s*'(\\w+)'\\s*,\\s*'([\\w.\\-]+)'\\s*,\\s*'([\\w\\-]*)'\\s*,\\s*(\\d)\\s*\\]/", $inhoud, $m, PREG_SET_ORDER)) {
        foreach ($m as $treffer) {
            $lijst[strtolower($treffer[1] . '|' . $treffer[2] . '|' . $treffer[3] . '|' . $treffer[4])] = true;
        }
    }
    return $cache[$startMap] = $lijst;
}

/**
 * Bepaalt de geïnstalleerde Joomla-kernversie via libraries/src/Version.php
 * (aanwezig sinds Joomla 4). Wordt gebruikt om kernbestand-hashes per exacte
 * Joomla-versie te groeperen (zie hieronder) - los van, en sneller dan, de
 * aparte manifest-gebaseerde versiecontrole in haal_versies_op.php.
 */
function bepaalJoomlaKernVersieVoorHashing(string $startMap): ?string
{
    $versiePad = $startMap . '/libraries/src/Version.php';
    if (!is_readable($versiePad)) {
        return null;
    }

    $inhoud = @file_get_contents($versiePad);
    if ($inhoud === false) {
        return null;
    }

    if (preg_match('/MAJOR_VERSION\s*=\s*(\d+)/', $inhoud, $mMajor)
        && preg_match('/MINOR_VERSION\s*=\s*(\d+)/', $inhoud, $mMinor)
        && preg_match('/PATCH_VERSION\s*=\s*(\d+)/', $inhoud, $mPatch)
    ) {
        return $mMajor[1] . '.' . $mMinor[1] . '.' . $mPatch[1];
    }

    return null;
}

function bepaalExtensieMappen(array $rij): array
{
    $type = $rij['type'];
    $element = $rij['element'];
    $folder = $rij['folder'] ?? '';
    $isAdmin = ((int) ($rij['client_id'] ?? 0)) === 1;
    $adminPrefix = $isAdmin ? 'administrator/' : '';

    switch ($type) {
        case 'component':
            // Componenten hebben zowel een site- als een admin-map, met
            // dezelfde naam - client_id is bij componenten niet betrouwbaar
            // (staat vaak op 0), dus we nemen gewoon altijd beide mee.
            return [
                'components/' . $element,
                'administrator/components/' . $element,
            ];
        case 'module':
            return [$adminPrefix . 'modules/' . $element];
        case 'plugin':
            $folderNaam = $folder !== '' ? $folder : 'system';
            return ['plugins/' . $folderNaam . '/' . $element];
        case 'template':
            return [$adminPrefix . 'templates/' . $element];
        case 'library':
            return ['libraries/' . $element];
        default:
            return [];
    }
}

/**
 * Hasht (sha256) alle .php-bestanden binnen een map, recursief. Alleen
 * .php-bestanden - dat is waar een eventuele backdoor realistisch in zou
 * zitten, en het houdt de hoeveelheid data die naar de monitor gestuurd
 * moet worden behapbaar (afbeeldingen/taalbestanden/css/js tellen al gauw
 * op tot duizenden extra bestanden per extensie, zonder beveiligingswaarde).
 *
 * $maxBestanden is een harde grens per map, puur als veiligheidsklep tegen
 * extreem grote/ongebruikelijke mappen die de scan onnodig zouden vertragen.
 */
function hashPhpBestandenInMap(string $startMap, string $relatieveMap, int $maxBestanden = 500): array
{
    $volledigePad = rtrim($startMap, '/') . '/' . $relatieveMap;
    if (!is_dir($volledigePad)) {
        return [];
    }

    $hashes = [];

    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($volledigePad, FilesystemIterator::SKIP_DOTS)
        );
    } catch (\Throwable $e) {
        return [];
    }

    foreach ($iterator as $bestand) {
        if (count($hashes) >= $maxBestanden) {
            break;
        }
        if (!$bestand->isFile()) {
            continue;
        }
        if (strtolower(substr($bestand->getFilename(), -4)) !== '.php') {
            continue;
        }

        // Sinds 1.44: hash over de inhoud met genormaliseerde regeleinden (CRLF/CR -> LF). Een bestand dat ooit vanaf
        // Windows of via FTP in ASCII-modus is overgezet, heeft dezelfde code maar andere regeleinden - dat gaf in de
        // vergelijking tussen sites een "afwijkend bestand" waarin elke regel verschilde. Zelfde normalisatie op de
        // monitor voor de officiële Joomla-hashes (kern_integriteit_functies.php).
        $inhoudVoorHash = @file_get_contents($bestand->getPathname());
        if ($inhoudVoorHash === false) {
            continue;
        }
        $hash = hash('sha256', str_replace(["\r\n", "\r"], "\n", $inhoudVoorHash));

        $relatiefPadBestand = $relatieveMap . '/' . substr($bestand->getPathname(), strlen($volledigePad) + 1);
        $relatiefPadBestand = str_replace('\\', '/', $relatiefPadBestand);

        $hashes[$relatiefPadBestand] = $hash;
    }

    return $hashes;
}

/**
 * Fallback voor als Joomla's manifest_cache geen (bruikbaar) versieveld
 * bevat: probeert het eigen XML-manifestbestand van de extensie rechtstreeks
 * op schijf te vinden en uit te lezen. Gebruikt dezelfde mapbepaling als de
 * bestandshash-vergelijking (bepaalExtensieMappen()), en zoekt daarbinnen
 * naar het meest voor de hand liggende manifestbestand op basis van de
 * gangbare Joomla-naamgevingsconventie (bijv. mod_naam/mod_naam.xml).
 */
function haalVersieUitEigenManifestbestand(string $startMap, array $rij): ?string
{
    $mappen = bepaalExtensieMappen($rij);
    if (empty($mappen)) {
        return null;
    }

    $element = strtolower(trim($rij['element'] ?? ''));
    $basisNaam = preg_replace('/^(com|mod|plg|pkg|lib|file)_/', '', $element);

    foreach ($mappen as $relatieveMap) {
        $volledigeMap = rtrim($startMap, '/') . '/' . $relatieveMap;
        if (!is_dir($volledigeMap)) {
            continue;
        }

        $kandidaatBestanden = [
            $element . '.xml',
            $basisNaam . '.xml',
            basename($relatieveMap) . '.xml',
        ];

        foreach (array_unique($kandidaatBestanden) as $bestandsnaam) {
            $pad = $volledigeMap . '/' . $bestandsnaam;
            if (!is_readable($pad)) {
                continue;
            }

            $inhoud = @file_get_contents($pad);
            if ($inhoud === false) {
                continue;
            }

            if (preg_match('/<version>\s*([^<]+?)\s*<\/version>/i', $inhoud, $m)) {
                $gevonden = trim($m[1]);
                if ($gevonden !== '') {
                    return $gevonden;
                }
            }
        }
    }

    return null;
}

/**
 * Haalt alle Super User-accounts op (naam, gebruikersnaam, e-mail,
 * aangemaakt, laatst ingelogd, geblokkeerd) - een compleet overzicht,
 * zodat een stiekem toegevoegde, onbekende beheerdersaccount opvalt bij
 * het doorlopen ervan, ook als die (nog) geen van de bekende
 * aanvallerspatronen gebruikt die scanRogueSuperUsers() hierboven al
 * automatisch herkent. Hergebruikt dezelfde databaseverbinding.
 */
function haalSuperUsers(?array $dbInfo): array
{
    if ($dbInfo === null) {
        return ['fout' => 'Geen databaseverbinding beschikbaar (zie hierboven bij de andere database-gebaseerde checks)'];
    }

    try {
        $pdo = $dbInfo['pdo'];
        $prefix = $dbInfo['prefix'];

        $stmt = $pdo->query("
            SELECT u.name, u.username, u.email, u.registerDate, u.lastvisitDate, u.block
            FROM `{$prefix}users` u
            INNER JOIN `{$prefix}user_usergroup_map` m ON m.user_id = u.id
            INNER JOIN `{$prefix}usergroups` g ON g.id = m.group_id
            WHERE g.title LIKE '%Super%'
            GROUP BY u.id
            ORDER BY u.registerDate DESC
        ");
        return ['beheerders' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    } catch (\Throwable $e) {
        return ['fout' => 'Kon de gebruikerstabellen niet uitlezen: ' . $e->getMessage()];
    }
}

function haalGeinstalleerdeExtensies(?array $dbInfo, string $startMap, int $scriptStartTijd)
{
    if ($dbInfo === null) {
        return ['fout' => 'Geen databaseverbinding beschikbaar (configuration.php niet gevonden/leesbaar, of verbinding mislukt)'];
    }

    $pdoSite = $dbInfo['pdo'];
    $dbPrefix = $dbInfo['prefix'];

    $tabel = $dbPrefix . 'extensions';

    try {
        // Het (Nederlandse) taalbestand krijgt bewust voorrang boven de
        // rest van de lijst - zie ORDER BY hieronder. Bij sites met heel
        // veel extensies kan de tijdslimiet verderop (zie
        // $maxSecondenTotaalBijScriptstart) er anders voor zorgen dat het
        // taalbestand nooit aan de beurt komt vóórdat de tijd op is,
        // waardoor de oude, mogelijk verouderde waarde onbedoeld blijft
        // staan - puur toeval welke extensies daar dan wel/niet de dupe
        // van worden. Door het taalbestand hier gegarandeerd als eerste te
        // verwerken, is dat specifieke, veelvoorkomende geval nooit meer
        // afhankelijk van willekeurige verwerkingsvolgorde.
        $stmt = $pdoSite->query("
            SELECT extension_id, name, type, element, folder, client_id, enabled, manifest_cache, package_id
            FROM `{$tabel}`
            ORDER BY (name LIKE '%language pack%' OR type = 'language') DESC, extension_id ASC
        ");
    } catch (PDOException $e) {
        return ['fout' => 'Kon de extensions-tabel niet uitlezen: ' . $e->getMessage()];
    }

    // ------------------------------------------------------------------
    // Joomla registreert voor elke extensie zelf al de officiële
    // update-locatie (dezelfde info die "Extensions > Update" gebruikt).
    // Die halen we op, zodat we NIET hoeven te gokken naar update-feeds:
    // #__update_sites_extensions koppelt extension_id aan een update-site,
    // #__update_sites bevat de daadwerkelijke feed-URL (location).
    //
    // Bewust GEEN filter op us.enabled: Joomla schakelt een update-locatie
    // zelf automatisch (en vaak onopgemerkt door de sitebeheerder) uit
    // zodra die ooit tijdelijk onbereikbaar was, om te voorkomen dat het
    // zelf een onbereikbare server blijft bestoken. Wij checken maar één
    // keer per scan (geen continu herhaald verkeer), dus die zorg geldt
    // voor ons niet - en is een feed-URL bij ons ook echt onbereikbaar,
    // dan valt dat vanzelf terug op een nette "MISLUKT"-melding hieronder,
    // in plaats van een stille, onzichtbare misser.
    // ------------------------------------------------------------------
    $updateFeedUrls = [];
    $updateSitesFout = null;
    try {
        $updateStmt = $pdoSite->query("
            SELECT use_ext.extension_id, us.location
            FROM `{$dbPrefix}update_sites_extensions` use_ext
            JOIN `{$dbPrefix}update_sites` us ON us.update_site_id = use_ext.update_site_id
        ");
        foreach ($updateStmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
            // Bij meerdere update-sites voor dezelfde extensie: de eerste aanhouden.
            if (!isset($updateFeedUrls[$rij['extension_id']])) {
                $updateFeedUrls[$rij['extension_id']] = $rij['location'];
            }
        }
    } catch (PDOException $e) {
        // Geen kritieke fout: als deze tabellen niet uitleesbaar zijn,
        // gaan we gewoon door zonder automatische versie-check.
        $updateSitesFout = $e->getMessage();
    }

    $diagnose = [
        'update_sites_fout'      => $updateSitesFout,
        'aantal_update_sites'    => count($updateFeedUrls),
        'aantal_derden'          => 0,
        'aantal_met_feed_url'    => 0,
        'aantal_feed_opgehaald'  => 0,
        'aantal_feed_mislukt'    => 0,
        'aantal_feed_centraal'   => 0,
        'geblokkeerde_hosts'     => [],
        'proef_feeds'            => [],
        'aantal_pakket_onderdeel' => 0,
        'feed_details'           => [],
    ];

    $extensies = [];
    $bestandHashesPerGroep = [];
    $totaalGehashteBestanden = 0;
    $maxTotaalBestanden = 6000; // veiligheidsklep: houdt de scan/payload behapbaar op sites met heel veel extensies
    $joomlaKernVersie = bepaalJoomlaKernVersieVoorHashing($startMap);
    // Voor de User-Agent van de feed-verzoeken (zie feedCurlOpties()).
    $GLOBALS['feedJoomlaVersie'] = (string) $joomlaKernVersie;

    // Rauwe Joomla-kernmappen die niet als extensie in #__extensions
    // geregistreerd staan (dus niet via bepaalExtensieMappen() gevonden
    // worden), maar wel nodig zijn voor de kernbestand-integriteits-
    // vergelijking tegen het officiële Joomla-pakket op de monitor (zie
    // kern_integriteit_functies.php). Eenmalig gehasht, niet per
    // extensierij - vandaar hier, vóór de hoofdlus.
    if ($joomlaKernVersie !== null && $totaalGehashteBestanden < $maxTotaalBestanden) {
        $groepSleutel = 'kern_joomla_' . str_replace('.', '_', $joomlaKernVersie);
        $raweKernmappen = ['libraries/src', 'includes', 'api', 'cli'];

        foreach ($raweKernmappen as $map) {
            $hashes = hashPhpBestandenInMap($startMap, $map);
            foreach ($hashes as $pad => $hash) {
                if ($totaalGehashteBestanden >= $maxTotaalBestanden) {
                    break 2;
                }
                $bestandHashesPerGroep[$groepSleutel][$pad] = $hash;
                $totaalGehashteBestanden++;
            }
        }

        // Losse rootbestanden - hashPhpBestandenInMap() werkt per map, dus
        // deze apart afhandelen. Ook de PHP-bestanden direct in libraries/
        // (loader.php, bootstrap.php, cms.php, import.legacy.php ...): die
        // vielen tot nu toe buiten de vergelijking, omdat alleen libraries/src
        // werd gehasht (libraries/vendor in zijn geheel is te groot). Juist
        // libraries/loader.php - bij elke paginaweergave geladen - bleek in
        // september 2026 een geïnjecteerde lader te bevatten die daardoor
        // niet als "afwijkend van het officiële pakket" werd gemeld.
        $losseKernbestanden = ['index.php', 'administrator/index.php'];
        foreach ((@scandir($startMap . '/libraries') ?: []) as $libItem) {
            if (strtolower(substr($libItem, -4)) === '.php' && is_file($startMap . '/libraries/' . $libItem)) {
                $losseKernbestanden[] = 'libraries/' . $libItem;
            }
        }
        foreach ($losseKernbestanden as $relBestand) {
            if ($totaalGehashteBestanden >= $maxTotaalBestanden) {
                break;
            }
            $volledigPad = $startMap . '/' . $relBestand;
            if (is_readable($volledigPad)) {
                // Sinds 1.44 met genormaliseerde regeleinden - zie hashPhpBestandenInMap().
                $losInhoud = @file_get_contents($volledigPad);
                $hash = $losInhoud === false ? false : hash('sha256', str_replace(["\r\n", "\r"], "\n", $losInhoud));
                if ($hash !== false) {
                    $bestandHashesPerGroep[$groepSleutel][$relBestand] = $hash;
                    $totaalGehashteBestanden++;
                }
            }
        }
    }

    // Tijdsbudget voor het ophalen van update-feeds hieronder: bij veel
    // geïnstalleerde extensies (elk een eigen, los HTTP-verzoek) kan dit
    // behoorlijk oplopen, zeker bovenop de tijd die de backdoor-scan
    // hiervoor al heeft gebruikt. $scriptStartTijd (hierboven, vóór de
    // eigenlijke scan gezet) is het gezamenlijke referentiepunt voor de
    // hele scan - hier bewaken we dat er nog voldoende marge overblijft
    // tot de set_time_limit(120) bovenaan dit bestand, zodat er altijd nog
    // tijd is om het resultaat (ook zonder alle feeds) netjes te versturen.
    $maxSecondenTotaalBijScriptstart = 100;
    $tijdslimietBereikt = false;

    // Extensies waarvan de feed-check hieronder is uitgesteld omdat het
    // sequentiële tijdsbudget al op was - deze worden ná de hoofdlus in
    // één keer parallel geprobeerd (zie de opruimronde na deze lus, en de
    // toelichting bij haalUrlsParallelEenvoudig() hierboven).
    $uitgesteldeFeeds = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rij) {
        $versie = null;
        $auteur = null;

        if (!empty($rij['manifest_cache'])) {
            $manifest = json_decode($rij['manifest_cache'], true);
            if (is_array($manifest)) {
                if (!empty($manifest['version'])) {
                    $versie = (string) $manifest['version'];
                }
                if (!empty($manifest['author'])) {
                    $auteur = (string) $manifest['author'];
                }
            }
        }

        // Fallback: Joomla's manifest_cache-kolom is een momentopname die bij
        // installatie/update is vastgelegd - bij sommige extensies is die om
        // uiteenlopende redenen leeg of mist het versieveld, ook al draait de
        // extensie gewoon. In dat geval het eigen XML-manifestbestand van de
        // extensie zelf proberen te lezen (dat staat namelijk gewoon nog op
        // schijf, los van wat Joomla ooit heeft gecachet).
        if ($versie === null) {
            $versie = haalVersieUitEigenManifestbestand($startMap, $rij);
        }

        // Specifiek de officiële auteursnaam die Joomla-kernonderdelen zelf
        // gebruiken ("Joomla! Project"), NIET zomaar elk auteursveld dat
        // toevallig het woord "joomla" bevat - anders worden extensies van
        // bedrijven met "Joomla" in hun eigen merknaam (bijv. RSJoomla!,
        // JoomlaShack, Joomlashine) ten onrechte als kernonderdeel gezien,
        // en daardoor stilzwijgend overgeslagen bij de update-feed-check.
        //
        // UITZONDERING: officiële Joomla-project-extensies die NIET met de
        // kern meekomen maar los verspreid worden met een eigen update-feed
        // buiten joomla.org. Die zeggen in hun manifest óók "Joomla!
        // Project", maar een Joomla-kernupdate werkt ze niet bij - daardoor
        // werd hun update-feed hier voorheen overgeslagen en bleef een
        // beschikbare update onopgemerkt. Echte kernonderdelen hebben óf
        // geen eigen feed, óf een feed op een server van joomla.org.
        // Zelfde regel als isLosVerspreideJoomlaProjectExtensie() in
        // versie_vergelijk_functies.php op de monitor.
        $feedVoorKerncheck = $updateFeedUrls[$rij['extension_id']] ?? null;
        $feedHostVoorKerncheck = $feedVoorKerncheck ? strtolower((string) parse_url($feedVoorKerncheck, PHP_URL_HOST)) : '';
        $isLosVerspreideJoomlaExtensie = $feedHostVoorKerncheck !== ''
            && $feedHostVoorKerncheck !== 'joomla.org'
            && substr($feedHostVoorKerncheck, -strlen('.joomla.org')) !== '.joomla.org';

        $isKern = ($auteur !== null && stripos($auteur, 'joomla! project') !== false && !$isLosVerspreideJoomlaExtensie)
            || ($rij['type'] === 'file' && $rij['element'] === 'joomla');

        // Sinds 1.44: ook kernonderdelen met de maker van een meegeleverde bibliotheek als auteur (CodeMirror, TinyMCE) -
        // zie haalJoomlaKernExtensieLijst(). Alleen voor de bestandshashes: de rest van de scan (update-feeds) blijft
        // ongewijzigd, zodat een kernonderdeel dat los een feed heeft daar niets van merkt.
        $isKernVoorHashes = $isKern || isset(haalJoomlaKernExtensieLijst($startMap)[strtolower(
            $rij['type'] . '|' . $rij['element'] . '|' . ($rij['folder'] ?? '') . '|' . (int) ($rij['client_id'] ?? 0))]);

        if ((int) ($rij['package_id'] ?? 0) > 0) {
            $diagnose['aantal_pakket_onderdeel']++;
        }

        // RSJoomla! (RSForm! Pro en vergelijkbare extensies van deze
        // ontwikkelaar) werkt bij een update het versienummer in de eigen
        // XML van de losse pakketonderdelen (plugins e.d.) niet bij - die
        // blijft voor altijd op de installatieversie staan (bijv. "1.0.0"),
        // ook als het pakket als geheel allang op een veel nieuwere versie
        // zit. Voor extensies die onderdeel zijn van een pakket (package_id
        // > 0) én van deze ontwikkelaar zijn, dus niet los op verouderd-
        // zijn controleren - alleen het pakket zelf (dat wél een correct
        // versienummer bijhoudt) telt dan mee.
        $isRsJoomlaPakketOnderdeel = (int) ($rij['package_id'] ?? 0) > 0
            && $auteur !== null && stripos($auteur, 'rsjoomla') !== false;

        // Alleen voor extensies van derden de nieuwste versie ophalen -
        // voor Joomla-kernonderdelen is dat niet relevant (die volgen we
        // apart via de Joomla-versie zelf).
        $nieuwsteVersie = null;
        $updateFeedUrl  = $updateFeedUrls[$rij['extension_id']] ?? null;

        // Taalbestanden ontlenen hun versienummer aan de Joomla-kernversie
        // zelf - zie de toelichting bij haalHoogsteStabieleVersieUitXml()
        // hierboven. Voor andere extensietypes is dit niet van toepassing
        // (die hebben een eigen, onafhankelijke versienummering). Joomla
        // registreert een taalbestand niet altijd als type 'language' -
        // vaak (zoals bij het Nederlandse taalbestand) als type 'package'
        // met "language pack" in de naam, dus op beide signalen
        // controleren.
        //
        // Als bovengrens gebruiken we de Joomla-KERNVERSIE VAN DEZE SITE
        // ZELF ($joomlaKernVersie, hierboven al rechtstreeks uit de
        // bestanden van de site gehaald) - niet een apart bijgehouden
        // "laatst bekende" lijst (die extra, foutgevoelige gegevensstroom
        // bleek in de praktijk niet betrouwbaar genoeg). Zolang een
        // taalbestand-update niet verder vooruitloopt dan de kernversie
        // die hier al daadwerkelijk draait, is er niets dat op een nog
        // niet vrijgegeven Joomla-versie zou kunnen wijzen.
        //
        // Bewust HIER al bepaald (i.p.v. pas ná een geslaagde feed-ophaal
        // zoals voorheen): de opruimronde ná deze lus heeft dit ook nodig
        // voor extensies die hieronder nog geen kans hebben gehad.
        $isTaalbestand = $rij['type'] === 'language'
            || stripos((string) $rij['name'], 'language pack') !== false;
        $maxKernversieVoorDitItem = $isTaalbestand ? $joomlaKernVersie : null;

        if (!$isKern && !$isRsJoomlaPakketOnderdeel) {
            $diagnose['aantal_derden']++;

            // Feed van een update-server die de monitor centraal ophaalt
            // (zie haalCentraleFeedHosts()): hier niet zelf opvragen. De
            // feed-URL gaat wél gewoon mee naar de monitor ('update_feed_url'
            // hieronder blijft ongemoeid). Taalbestanden nooit: die hebben
            // de kernversie van déze site als grens nodig.
            $ophaalUrl = $updateFeedUrl;
            if ($updateFeedUrl && !$isTaalbestand && isCentraalOpgehaaldeFeed($updateFeedUrl)) {
                $ophaalUrl = null;
                $diagnose['aantal_met_feed_url']++;
                $diagnose['aantal_feed_centraal']++;
                $diagnose['feed_details'][] = "CENTRAAL: {$rij['name']} - niet vanaf deze site opgevraagd, de monitor haalt deze feed zelf op (de update-server blokkeert verzoeken van websites) (feed: $updateFeedUrl)";
            }

            if ($ophaalUrl && !$tijdslimietBereikt && (time() - $scriptStartTijd) > $maxSecondenTotaalBijScriptstart) {
                // Tijdslimiet voor de SEQUENTIËLE ronde bereikt: geen nieuwe
                // feeds meer één-voor-één ophalen. In plaats van deze en
                // alle volgende extensies definitief op "onbekend" te laten
                // staan (zoals voorheen), belanden ze hieronder in de
                // wachtrij voor de parallelle opruimronde ná deze lus - op
                // een trage host is vaak nog wél tijd voor één gezamenlijke
                // parallelle poging, ook al is er geen tijd meer voor nog
                // meer sequentiële, na-elkaar-uitgevoerde verzoeken.
                $tijdslimietBereikt = true;
            }

            if ($ophaalUrl && !$tijdslimietBereikt) {
                $diagnose['aantal_met_feed_url']++;

                $feedInhoud = haalUrlEenvoudig($updateFeedUrl);
                if ($feedInhoud !== null) {
                    $nieuwsteVersie = haalHoogsteStabieleVersieUitXml($feedInhoud, $versie, $maxKernversieVoorDitItem, $rij['element'] ?? null);
                }

                // Proefsite voor deze feed (zie isProefFeed()): de opgehaalde
                // feed meesturen naar de monitor, zodat alle andere sites met
                // dezelfde feed hem niet zelf hoeven op te vragen.
                $isProef = !$isTaalbestand && isProefFeed($updateFeedUrl);
                if ($isProef && $nieuwsteVersie !== null && strlen($feedInhoud) <= 512 * 1024) {
                    $diagnose['proef_feeds'][$updateFeedUrl] = $feedInhoud;
                }

                if ($nieuwsteVersie !== null) {
                    $diagnose['aantal_feed_opgehaald']++;
                    $grensToelichting = $isTaalbestand
                        ? (' [taalbestand, kernversiegrens (van deze site): ' . ($maxKernversieVoorDitItem ?? 'ONBEKEND - geen grens toegepast') . ']')
                        : '';
                    if (!empty($GLOBALS['laatsteFeedAlleenOntwikkelversies'])) {
                        $grensToelichting .= ' [feed bevat alleen ontwikkelversies - geen nieuwere stabiele versie, geïnstalleerde versie aangehouden]';
                    }
                    $diagnose['feed_details'][] = ($isProef ? 'OK (namens de monitor opgehaald, geldt voor alle sites)' : 'OK') . ": {$rij['name']} => $nieuwsteVersie (feed: $updateFeedUrl)" . $grensToelichting;
                } else {
                    $diagnose['aantal_feed_mislukt']++;
                    // Taalbestanden doen niet mee aan de terugval via de
                    // monitor (versie gebonden aan de kernversie van deze site).
                    $terugvalTekst = $isTaalbestand ? '' : ' - de monitor probeert deze feed zelf op te halen';
                    $httpCodeFeed = (int) ($GLOBALS['laatsteFeedHttpCode'] ?? 0);
                    $isCaptcha = $feedInhoud !== null && stripos(substr($feedInhoud, 0, 4000), '/.well-known/sgcaptcha') !== false;
                    // Blokkeert de update-server deze site (captcha, of HTTP
                    // 403/429)? Dan de server doorgeven aan de monitor: die
                    // haalt feeds van deze server voortaan centraal op, en
                    // geeft hem bij volgende scans mee als "niet zelf
                    // opvragen" (zie haalCentraleFeedHosts()).
                    if (!$isTaalbestand && ($isCaptcha || ($feedInhoud === null && in_array($httpCodeFeed, [403, 429], true)))) {
                        $geblokkeerdeHost = preg_replace('/^www\./', '', strtolower((string) parse_url($updateFeedUrl, PHP_URL_HOST)));
                        if ($geblokkeerdeHost !== '') {
                            $diagnose['geblokkeerde_hosts'][$geblokkeerdeHost] = true;
                        }
                    }
                    if ($feedInhoud === null) {
                        $reden = 'kon niet opgehaald worden (' . ($httpCodeFeed > 0 ? "HTTP $httpCodeFeed" : 'netwerkfout') . ')' . $terugvalTekst;
                    } elseif ($isCaptcha) {
                        // De update-server stuurt een captchapagina van
                        // SiteGround's botbeveiliging in plaats van de feed:
                        // het IP-adres van deze server wordt daar (tijdelijk)
                        // geblokkeerd. De monitor probeert deze feed daarom
                        // zelf nog een keer, vanaf zijn eigen server (zie
                        // feed_terugval_functies.php op de monitor).
                        $reden = 'geblokkeerd door de botbeveiliging van de update-server (captchapagina in plaats van de feed)' . $terugvalTekst;
                    } else {
                        $fragment = substr(preg_replace('/\s+/', ' ', trim($feedInhoud)), 0, 300);
                        $reden = "opgehaald, maar geen versienummer gevonden - eerste 300 tekens: \"$fragment\"" . $terugvalTekst;
                    }
                    $diagnose['feed_details'][] = ($isProef ? 'MISLUKT (namens de monitor geprobeerd)' : 'MISLUKT') . ": {$rij['name']} - $reden (feed: $updateFeedUrl)";
                }
            } elseif ($ophaalUrl && $tijdslimietBereikt) {
                $diagnose['aantal_met_feed_url']++;

                // In de wachtrij voor de opruimronde. 'index' is de positie
                // waarop dit onderdeel hieronder in $extensies terechtkomt
                // (exact één push per lus-iteratie, zie het einde van deze
                // foreach) - zo kan de opruimronde ná de lus het resultaat
                // alsnog op de juiste plek invullen zonder de hele lijst
                // opnieuw te hoeven doorzoeken.
                $uitgesteldeFeeds[] = [
                    'index'                    => count($extensies),
                    'naam'                     => $rij['name'],
                    'url'                      => $updateFeedUrl,
                    'huidige_versie'           => $versie,
                    'element'                  => $rij['element'] ?? null,
                    'is_taalbestand'           => $isTaalbestand,
                    'max_kernversie_voor_item' => $maxKernversieVoorDitItem,
                ];
            }

            // Bestandshashes verzamelen (alleen voor extensies van derden -
            // de Joomla-kern zelf wordt hieronder apart, maar op dezelfde
            // manier, afgedekt). Alleen zinvol als er ook een versienummer
            // bekend is: de vergelijking tussen sites gebeurt namelijk per
            // exact dezelfde extensie+versie, dus zonder versienummer is
            // niets te vergelijken.
            if ($versie !== null && $totaalGehashteBestanden < $maxTotaalBestanden && !$tijdslimietBereikt) {
                if ((time() - $scriptStartTijd) > $maxSecondenTotaalBijScriptstart) {
                    $tijdslimietBereikt = true;
                }
            }

            // Sinds 1.44: een kernonderdeel met een andere auteur (CodeMirror, TinyMCE) hoort bij de kern-groep, niet bij
            // een groep op zijn eigen versienummer - zie haalJoomlaKernExtensieLijst().
            if ($isKernVoorHashes && $joomlaKernVersie !== null && $totaalGehashteBestanden < $maxTotaalBestanden && !$tijdslimietBereikt) {
                $kernGroep = 'kern_joomla_' . str_replace('.', '_', $joomlaKernVersie);
                foreach (bepaalExtensieMappen($rij) as $map) {
                    foreach (hashPhpBestandenInMap($startMap, $map) as $pad => $hash) {
                        if ($totaalGehashteBestanden >= $maxTotaalBestanden) {
                            break 2;
                        }
                        $bestandHashesPerGroep[$kernGroep][$pad] = $hash;
                        $totaalGehashteBestanden++;
                    }
                }
            }

            if ($versie !== null && $totaalGehashteBestanden < $maxTotaalBestanden && !$tijdslimietBereikt && !$isKernVoorHashes) {
                $mappen = bepaalExtensieMappen($rij);
                if (!empty($mappen)) {
                    // Sinds 1.44: groeperen op het versienummer uit het XML-manifest OP SCHIJF, niet op Joomla's
                    // manifest_cache. Die cache wordt alleen bij een installatie via Joomla bijgewerkt; werkt een
                    // extensie zichzelf (of onderdelen van zichzelf) bij buiten Joomla's installer om, of loopt een
                    // update half mis, dan staan er nieuwe bestanden onder een oud versienummer - en werden twee
                    // sites met écht verschillende versies als "zelfde versie" vergeleken. De bestanden op schijf
                    // horen bij het manifest op schijf. Geen manifest gevonden: terugvallen op de cache.
                    $versieVoorHashes = haalVersieUitEigenManifestbestand($startMap, $rij) ?? $versie;
                    $groepSleutel = strtolower($rij['type'] . '_' . $rij['element'] . '_' . $versieVoorHashes);

                    foreach ($mappen as $map) {
                        $hashes = hashPhpBestandenInMap($startMap, $map);
                        foreach ($hashes as $pad => $hash) {
                            if ($totaalGehashteBestanden >= $maxTotaalBestanden) {
                                break 2;
                            }
                            $bestandHashesPerGroep[$groepSleutel][$pad] = $hash;
                            $totaalGehashteBestanden++;
                        }
                    }
                }
            }
        } elseif ($joomlaKernVersie !== null && $totaalGehashteBestanden < $maxTotaalBestanden) {
            // Joomla-kernonderdeel: net als bij extensies van derden hashen,
            // maar gegroepeerd op de Joomla-kernversie zelf (niet op een los
            // versienummer per onderdeel - kernonderdelen horen altijd
            // allemaal bij dezelfde Joomla-release) - zo werkt dezelfde
            // meerderheids-vergelijking tussen sites ook voor de Joomla-kern
            // zelf, niet alleen voor extensies van derden.
            $mappen = bepaalExtensieMappen($rij);
            if (!empty($mappen)) {
                $groepSleutel = 'kern_joomla_' . str_replace('.', '_', $joomlaKernVersie);

                foreach ($mappen as $map) {
                    $hashes = hashPhpBestandenInMap($startMap, $map);
                    foreach ($hashes as $pad => $hash) {
                        if ($totaalGehashteBestanden >= $maxTotaalBestanden) {
                            break 2;
                        }
                        $bestandHashesPerGroep[$groepSleutel][$pad] = $hash;
                        $totaalGehashteBestanden++;
                    }
                }
            }
        }

        $extensies[] = [
            'extension_id'     => (int) $rij['extension_id'],
            'naam'             => $rij['name'],
            'type'             => $rij['type'],
            'element'          => $rij['element'],
            'folder'           => $rij['folder'],
            'client'           => ((int) $rij['client_id'] === 1) ? 'administrator' : 'site',
            'enabled'          => (int) $rij['enabled'] === 1,
            'versie'           => $versie,
            'auteur'           => $auteur,
            'update_feed_url'  => $updateFeedUrl,
            'nieuwste_versie'  => $nieuwsteVersie,
            'package_id'       => (int) ($rij['package_id'] ?? 0),
        ];
    }

    // Opruimronde: alle extensies die hierboven in de wachtrij zijn beland
    // omdat het sequentiële tijdsbudget al op was, in één keer PARALLEL
    // proberen (zie haalUrlsParallelEenvoudig() hierboven) - mits er nog
    // voldoende marge over is tot de set_time_limit(120) bovenaan dit
    // bestand. 8 seconden marge gereserveerd voor de rest van het script
    // (o.a. het versturen van het resultaat naar de monitor); minimaal 5
    // seconden nodig om de moeite waard te zijn, anders gewoon overslaan.
    $secondenOverVoorOpruimronde = 120 - (time() - $scriptStartTijd) - 8;
    $opruimResultaten = [];

    if (!empty($uitgesteldeFeeds) && $secondenOverVoorOpruimronde >= 5) {
        $opruimTimeout = (int) min(12, max(5, $secondenOverVoorOpruimronde));
        $opruimUrls = array_column($uitgesteldeFeeds, 'url');
        $opruimResultaten = haalUrlsParallelEenvoudig($opruimUrls, $opruimTimeout);
    }

    foreach ($uitgesteldeFeeds as $item) {
        $feedInhoud = $opruimResultaten[$item['url']] ?? null;
        $nieuwsteVersieOpgeruimd = null;

        if ($feedInhoud !== null) {
            $nieuwsteVersieOpgeruimd = haalHoogsteStabieleVersieUitXml(
                $feedInhoud,
                $item['huidige_versie'],
                $item['max_kernversie_voor_item'],
                $item['element']
            );
        }

        if ($nieuwsteVersieOpgeruimd !== null) {
            $extensies[$item['index']]['nieuwste_versie'] = $nieuwsteVersieOpgeruimd;
            $diagnose['aantal_feed_opgehaald']++;
            $grensToelichting = $item['is_taalbestand']
                ? (' [taalbestand, kernversiegrens (van deze site): ' . ($item['max_kernversie_voor_item'] ?? 'ONBEKEND - geen grens toegepast') . ']')
                : '';
            $diagnose['feed_details'][] = "OK (opruimronde): {$item['naam']} => $nieuwsteVersieOpgeruimd (feed: {$item['url']})" . $grensToelichting;
        } else {
            $diagnose['aantal_feed_mislukt']++;
            $reden = empty($opruimResultaten)
                ? 'onvoldoende tijd meer over voor de parallelle opruimronde'
                : 'ook in de parallelle opruimronde niet gelukt (netwerk-/HTTP-fout of geen versienummer gevonden)';
            $diagnose['feed_details'][] = "MISLUKT (opruimronde): {$item['naam']} - $reden (feed: {$item['url']})";
        }
    }

    return [
        'extensies' => $extensies,
        'diagnose' => $diagnose,
        'bestand_hashes' => $bestandHashesPerGroep,
    ];
}



// ============================================================================
// ZELF-BIJWERKEN - VÓÓR de eigenlijke scan
// ============================================================================
// Bewust vóór de scan (in plaats van erna, zoals voorheen): zo gebruikt een
// scan die een update tegenkomt de nieuwe code ook meteen voor zichzelf, in
// plaats van pas bij de eerstvolgende scan. PHP kan zijn eigen, al ingelezen
// functies echter niet "heropladen" binnen hetzelfde proces - daarom wordt,
// uitsluitend wanneer er daadwerkelijk een update is weggeschreven, dit
// scanscript hierna één keer helemaal opnieuw aangeroepen als verse, losse
// HTTP-aanvraag (nu dus wél met de nieuwe code), en wordt de uitvoer daarvan
// simpelweg doorgegeven - dat voelt voor de monitor (en voor jou) gewoon als
// één enkele, doorlopende scan aan.
//
// Staat bewust ná het beheersysteem hierboven (Bekijk/Quarantaine/Blokkeer/
// Verwijder): die acties verwachten een schone JSON-respons en eindigen
// altijd zelf met exit(), dus dit codepad wordt daarbij nooit bereikt.
// Wordt uitsluitend door dit script zelf gezet (zie hieronder), bij zo'n
// herhaalde aanroep ná een update - voorkomt een oneindige lus in het (zeer
// onwaarschijnlijke) geval dat de hash-vergelijking na het bijwerken
// onverhoopt toch weer "verschillend" blijft aangeven.
$ditIsEenZelfherhaling = ($_SERVER['HTTP_X_MONITOR_ZELF_HERHALING'] ?? '') === '1';

$scriptMapVoorLog = trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
$domein = ($_SERVER['HTTP_HOST'] ?? 'onbekend') . ($scriptMapVoorLog !== '' ? '/' . $scriptMapVoorLog : '');

// Eerste regel van de ruwe uitvoer: welke site dit is. Wie de uitvoer in een teksteditor plakt en opslaat, krijgt zo
// meteen een herkenbare bestandsnaam voorgesteld. Niet bij de herhaalde aanroep na een update: die uitvoer komt onder
// de kop van de eerste aanroep te staan.
if (!$ditIsEenZelfherhaling) {
    echo "Ruwe scan " . $domein . " " . date('Y-m-d H.i') . "\n";
}
echo "=== ZELF-BIJWERKEN ===\n";

if ($ditIsEenZelfherhaling) {
    echo "✓ Draait al met de zojuist bijgewerkte versie.\n";
} else {
    $zelfBijgewerkt = probeerZelfBijTeWerken($domein);

    if ($zelfBijgewerkt) {
        $herhaalUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? ('/' . basename(__FILE__)));

        $herhaalOpties = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            // Net zo belangrijk als CURLOPT_FOLLOWLOCATION zelf: zonder deze
            // optie zet curl een POST-verzoek bij een omleiding (bijv. een
            // www/non-www- of http/https-omleiding op deze site) standaard
            // stilzwijgend om in een kale GET - waardoor de POST-gegevens die
            // hieronder juist bewust worden doorgegeven, alsnog verloren
            // zouden gaan. Waarde 7 = blijft een POST bij alle drie de
            // omleidingscodes waarbij dat kan spelen (301, 302 en 303).
            CURLOPT_POSTREDIR => 7,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => ['X-Monitor-Zelf-Herhaling: 1', 'Cache-Control: no-cache', 'Pragma: no-cache'],
        ];

        // Was het oorspronkelijke verzoek een POST (bv. een beheeractie
        // zoals quarantaine/verwijder, verstuurd door de monitor
        // via site_beheer_actie.php)? Dan die POST-velden hier ONGEWIJZIGD
        // meesturen naar de herhaalde aanroep. Zonder dit werd een POST-
        // verzoek stilzwijgend een kale GET, waardoor - specifiek wanneer
        // het NOG NIET bijgewerkte scanscript de meegestuurde actie nog
        // niet kende - de herhaalde aanroep na de zelf-update geen JSON-
        // antwoord op de bedoelde actie teruggaf, maar in plaats daarvan
        // gewoon een volledige, normale scan uitvoerde (en dús geen JSON,
        // met een verwarrende foutmelding in de monitor tot gevolg). Bij
        // elke nieuwe beheeractie die ooit wordt toegevoegd, zou de eerste
        // aanroep tegen een nog verouderd scanscript anders steeds op
        // dezelfde manier mislukken.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !empty($_POST)) {
            $herhaalOpties[CURLOPT_POST] = true;
            $herhaalOpties[CURLOPT_POSTFIELDS] = http_build_query($_POST);
        }

        $ch = curl_init($herhaalUrl);
        curl_setopt_array($ch, $herhaalOpties);
        $herhaalAntwoord = curl_exec($ch);
        $herhaalFout = curl_error($ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated

        if ($herhaalAntwoord !== false && $herhaalAntwoord !== '') {
            echo $herhaalAntwoord;
        } else {
            echo "⚠️  Kon na het bijwerken niet meteen opnieuw scannen met de nieuwe versie ({$herhaalFout}) - de eerstvolgende scan gebruikt hem sowieso.\n";
        }
        exit;
    }
}

/**
 * Eén scan tegelijk per hostingaccount (sinds 1.37). De monitor start alle sites tegelijk (start_scan.php,
 * curl_multi). Staan twee sites op hetzelfde hostingaccount, dan delen hun scans de CPU-/IO-limiet van dat
 * account (bij CloudLinux de LVE), en scannen ze allebei ook nog het accountdeel (extra scanpad). Elk krijgt
 * dan ongeveer de helft van de snelheid en loopt tegen de tijdsgrens van de bestandsscan aan - terwijl elk
 * afzonderlijk ruim op tijd klaar is (aanleiding oktober 2026: twee subdomeinen op één account, bij elke
 * nachtscan onvolledig, handmatig los steeds volledig; met twee tabbladen tegelijk te reproduceren).
 *
 * Daarom wacht een scan hier op een slot (flock) in de tijdelijke map van PHP, per gebruiker (uid). Onder
 * CageFS heeft elk account zijn eigen tijdelijke map; op een server zonder CageFS onderscheidt de uid in de
 * bestandsnaam de accounts. Het slot geldt tot het einde van dit verzoek (PHP geeft het dan vanzelf vrij).
 *
 * Nooit blokkerend: lukt het slot niet (tijdelijke map niet bruikbaar), of is het na $maxWachtSeconden nog
 * steeds bezet, dan start de scan gewoon, zoals voorheen, met een regel in de uitvoer.
 *
 * @return array{handle: resource|null, melding: string}
 */
function wachtOpAccountScanSlot(int $maxWachtSeconden): array
{
    $resultaat = ['handle' => null, 'melding' => ''];

    $uid = function_exists('posix_geteuid') ? (int) @posix_geteuid() : (int) @getmyuid();
    $tmpMap = rtrim((string) @sys_get_temp_dir(), '/\\');
    if ($tmpMap === '' || !@is_dir($tmpMap) || !@is_writable($tmpMap)) {
        $resultaat['melding'] = 'Account-scanslot: niet beschikbaar (tijdelijke map van PHP niet beschrijfbaar) - scan start meteen.';
        return $resultaat;
    }

    $handle = @fopen($tmpMap . '/jvnl-monitor-scanslot-' . $uid . '.lock', 'c');
    if ($handle === false) {
        $resultaat['melding'] = 'Account-scanslot: niet beschikbaar (slotbestand niet te openen) - scan start meteen.';
        return $resultaat;
    }

    $start = microtime(true);
    while (!@flock($handle, LOCK_EX | LOCK_NB)) {
        $gewacht = microtime(true) - $start;
        if ($gewacht >= $maxWachtSeconden) {
            @fclose($handle);
            $resultaat['melding'] = sprintf('Account-scanslot: na %d s nog steeds bezet door een andere scan op dit hostingaccount - '
                . 'scan start toch, en kan daardoor de tijdsgrens raken.', (int) round($gewacht));
            return $resultaat;
        }
        usleep(500000);
    }

    $resultaat['handle'] = $handle;
    $gewacht = microtime(true) - $start;
    if ($gewacht >= 1) {
        $resultaat['melding'] = sprintf('Account-scanslot: %d s gewacht tot een andere scan op hetzelfde hostingaccount klaar was.', (int) round($gewacht));
    }

    return $resultaat;
}

// Sinds 1.49: een terugvalbestand van een niet-uitgebrachte testversie (bevat een volledig scanresultaat, onder een
// vaste naam in de webroot) opruimen. Deze versie maakt zo'n bestand nooit aan.
if (is_file($beheerMap . '/terugval_resultaat.txt')) {
    @unlink($beheerMap . '/terugval_resultaat.txt');
}

echo "=== JOOMLA BACKDOOR-SCAN (v10) ===\n";
echo "Domein: " . $domein . "\n";
// De map die daadwerkelijk wordt gescand (kanoniek pad). Alle paden in de
// resultaten (bv. "/images/foto.gif") zijn relatief aan deze map - handig om te
// controleren of je via FTP wel in dezelfde map kijkt als waar de scan draait.
echo "Scanmap: " . $startMap . "\n";
// PHP-versie waarmee de website (en dus ook dit scanscript, dat in dezelfde
// map staat) wordt uitgevoerd - wordt ook naar de monitor gestuurd.
echo "PHP-versie: " . PHP_VERSION . "\n";
echo "Start: " . date('Y-m-d H:i:s') . "\n";
// De monitor stuurt bij elke aanroep een unieke code mee (?nc=...) en controleert dat die hier terugkomt:
// alleen dan is dit antwoord echt door een nu uitgevoerde scan geschreven, en niet uit een cache gehaald.
$verversCode = isset($_GET['nc']) ? substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $_GET['nc']), 0, 32) : '';
if ($verversCode !== '') {
    echo "Ververs-code: " . $verversCode . "\n";
}

// Wachten op een eventuele andere scan op hetzelfde hostingaccount (zie wachtOpAccountScanSlot()). De monitor
// verbreekt de verbinding al na 30 seconden; de scan moet dan gewoon doorlopen en zijn resultaat zelf naar de
// monitor sturen. Daarna de tijdslimiet opnieuw zetten, zodat het wachten niet van de scantijd afgaat. De
// tijdsgrens van de bestandsscan zelf begint pas bij de eerste map te lopen, dus ook na het wachten.
@ignore_user_abort(true);
$accountScanSlot = wachtOpAccountScanSlot(90);
if ($accountScanSlot['melding'] !== '') {
    echo $accountScanSlot['melding'] . "\n";
}
@set_time_limit(120);

// Vóór het eigenlijke scannen begint: de tmp-map alvast automatisch legen.
// Deze map is vaak juist de plek waar kortstondige, verdachte bestanden
// terechtkomen - door hem stelselmatig bij elke scan al leeg te maken
// blijft hij schoon zonder dat daar een handmatige actie voor nodig is.
// Niet fataal bij mislukken (bijv. een rechtenprobleem): de rest van de
// scan gaat gewoon door, alleen deze regel meldt het resultaat.
$tmpLegingResultaat = legeTmpMapAutomatisch($startMap);
if ($tmpLegingResultaat['succes']) {
    echo "tmp-map geleegd: {$tmpLegingResultaat['aantal_verwijderd']} item(en) verwijderd";
    if ($tmpLegingResultaat['aantal_mislukt'] > 0) {
        echo ", {$tmpLegingResultaat['aantal_mislukt']} mislukt (mogelijk een rechtenprobleem)";
    }
    echo ".\n";
} else {
    echo "tmp-map legen overgeslagen: {$tmpLegingResultaat['foutmelding']}\n";
}

echo "Scanning...\n\n";

$startTime = time();

// Scan root level
checkRootLevel($startMap, $rootLevelUnknown, $vertrouwdeRootMappen, $ignoreerBestanden, $vertrouwdeRootBestanden);

// Inhoudsgeheugen laden (zie inhoudsgeheugenStart()) - vóór de eerste scanRecursief()-aanroep, ook die voor de
// tussenniveaus en het extra scanpad verderop gebruiken het.
inhoudsgeheugenStart($beheerMap);

// Scan alles voor backdoors + verdachte .htaccess-bestanden
scanRecursief($startMap, $backdoorVondsten, $htaccessVondsten, $mogelijkLegitiem, $ignoreerBestanden, $startMap);

// ----------------------------------------------------------------------
// Cloaking-detectie op de twee Joomla-kernbestanden (index.php en
// administrator/index.php) - zie detecteerCloakingInKernbestand()
// hierboven voor de uitleg. Deze twee bestanden zijn zo core-Joomla dat ze
// nooit zelf user-agents zouden moeten checken of externe inhoud ophalen;
// scanRecursief() hierboven scant deze bestanden weliswaar ook al op
// backdoor-patronen, maar deze combinatie-check is een aanvullend,
// specifiek signaal dat daar los van staat.
// ----------------------------------------------------------------------
foreach (['index.php', 'administrator/index.php'] as $kernbestandRelatief) {
    $kernbestandPad = $startMap . '/' . $kernbestandRelatief;
    if (!is_file($kernbestandPad) || !is_readable($kernbestandPad)) {
        continue;
    }
    $kernbestandInhoud = @file_get_contents($kernbestandPad);
    if ($kernbestandInhoud === false) {
        continue;
    }
    $cloakingMelding = detecteerCloakingInKernbestand($kernbestandInhoud);
    if ($cloakingMelding !== null) {
        $rootLevelUnknown[] = [
            'type' => 'bestand',
            'naam' => $kernbestandRelatief,
            'pad' => $kernbestandPad,
            'risico' => 95,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($kernbestandPad) ?: time()),
            'grootte' => @filesize($kernbestandPad),
            'reden_override' => $cloakingMelding,
        ];
    }
}

// Massaal-hernoemen-detectie - zie vindMassaleHernoeming() hierboven.
vindMassaleHernoeming($startMap, $rootLevelUnknown);

// Massale-upload-detectie (verschillende namen/extensies, identieke
// bestandsgrootte) - zie vindMassaleUpload() hierboven.
vindMassaleUpload($startMap, $rootLevelUnknown);

// ─────────────────────────────────────────────────────────────────────────────
// Optioneel: een extra map BUITEN de website-root meescannen (bijv. een
// losse back-upmap die naast public_html staat - let op: tmp/logs zitten
// al gewoon binnen de root en worden dus al door de gewone scan gedekt).
// Alleen actief als dit per site is ingesteld (zie site-instellingen op de monitor).
// Wordt bewust niet automatisch geactiveerd - vereist een expliciet
// ingesteld pad. Als de hostingpartij open_basedir gebruikt, wordt dat
// hieronder netjes opgevangen (geen crash, gewoon een duidelijke melding).
// ─────────────────────────────────────────────────────────────────────────────
// Wordt ALTIJD overgeslagen binnen het extra scanpad, ongeacht wat de
// gebruiker zelf heeft ingevuld - dit zijn herkenbare, standaard mappen/
// bestanden van de hostingpartij zelf (cPanel/CloudLinux/DirectAdmin e.d.),
// nooit onderdeel van de website, en zonder deze lijst zou automatisch
// meescannen tot aan de accountroot een onbegrijpelijke berg meldingen
// opleveren voordat ze ooit bij het uitsluitveld uitkomen.
$standaardExtraScanpadNegeren = [
    // BEWUST NIET in deze lijst: .cagefs en .cl.selector. Dat zijn weliswaar
    // ook standaard CloudLinux-systeemmappen, maar er is in de praktijk
    // (forumcase gipje/Vimexx, augustus 2026) een echte backdoor
    // aangetroffen in .cl.selector/filefuns.php en verdachte bestanden in
    // .cagefs/tmp - precies de aanleiding om deze "boven de root scannen"-
    // functie te bouwen. Deze mappen zijn vaak wereld-schrijfbaar en worden
    // zelden gecontroleerd, dus juist een populaire plek voor aanvallers om
    // een webshell te dumpen. Ze dus toch overslaan zou de functie voor
    // exact dat scenario nutteloos maken - ze worden daarom gewoon normaal
    // meegescand op verdachte inhoud.
    '.php', '.pki', '.ssh', '.cpanel',
    '.imunify_patch_id', '.myimunify_id', 'Maildir', 'imap', 'etc',
    'tmp', 'logs', 'ssl', 'domains',
    // Bij Vimexx (en vergelijkbare hostingpartijen) staat het hoofddomein
    // van het account rechtstreeks in "public_html" op de accountroot,
    // terwijl overige (addon-)domeinen in "domains/" terechtkomen - een
    // eigen, complete website dus, net als de sites binnen "domains"
    // hierboven, en om dezelfde reden hier uitgesloten: die wordt (voor
    // zover gemonitord) al apart en volledig via zijn eigen monitor-item
    // gescand.
    'public_html',
    // Standaard shell-/accountbestanden die letterlijk elk Linux-account
    // krijgt (uit /etc/skel) - geen onderdeel van de website, nooit een
    // aanwijzing voor iets verdachts.
    '.bash_logout', '.bash_profile', '.bashrc', '.bash_history', '.viminfo', '.lesshst',
    // Virtueel, per-account "nep"-bestand dat CloudLinux's CageFS aanmaakt -
    // niet het echte systeembrede /etc/shadow. (CageFS zelf, .cagefs, wordt
    // bewust NIET overgeslagen - zie de toelichting hieronder.)
    '.shadow',
    // Standaard cPanel-hostingtools: Softaculous (1-klik-installer),
    // SpamAssassin (spamfilter, komt standaard mee met cPanel-e-mail) en
    // CloudLinux's eigen WordPress-optimalisatie/monitoringmodule - alle
    // drie onderdeel van de serverlaag/het hostingaccount, nooit van de
    // website zelf.
    '.softaculous', '.spamassassin', '.clwpos',
    // Softaculous SitePad (de website-bouwer van dezelfde partij als
    // Softaculous hierboven) bewaart versies/back-ups van sitebouwer-data
    // in .appdata; automatische, periodieke hostingback-ups staan vaak in
    // een herkenbaar benoemde map als application_backups. Beide puur
    // hostingtool-gegenereerd, geen onderdeel van de website zelf.
    '.appdata', 'application_backups',
    // E-mailinfrastructuur van het hostingaccount: Dovecot's "mdbox"-
    // mailopslag (een alternatief voor het bekendere Maildir-formaat, dat
    // al hierboven staat) en Pyzor (spamherkenning, vergelijkbaar met
    // .spamassassin/.razor) - geen van beide onderdeel van de website.
    'mdbox', '.pyzor',
    // Accountbrede prullenbak van de bestandsbeheerder van de
    // hostingpartij (vergelijkbaar bij meerdere partijen aangetroffen).
    '.trash',
    // Standaard webmap voor domeinvalidatie (bijv. Let's Encrypt/ACME) -
    // hoort bij vrijwel elke moderne website, niet Joomla-specifiek en
    // geen onderdeel van de website-inhoud zelf.
    '.well-known',
    // Standaard uitvoermap van de Akeeba Backup-extensie (com_akeebabackup)
    // voor back-uparchieven (.jpa) en bijbehorende logbestanden.
    'akeeba-backup',
    // Algemene, veelvoorkomende back-upmapnamen (los van een specifieke
    // extensie/tool).
    'backups', 'softaculous_backups',
    // Standaardlocatie van de VirtueMart-webshopextensie voor eigen
    // bestanden buiten de website-root.
    'vmfiles',
    // Firefox-profielmap - ontstaat door tools die zelf een Firefox-
    // achtige weergave-engine gebruiken (bijv. voor schermafbeeldingen of
    // PDF-generatie op de server), geen onderdeel van de website.
    '.mozilla',
    // Vaste, terugkerende companion-mapnamen bij een "/data/www/domeinnaam/"-
    // hostingstructuur (een alternatief voor de gebruikelijke
    // "/home/gebruiker/"-indeling): back-up, niet-publiek toegankelijke
    // bestanden, statistieken (bijv. AWStats) en tijdelijke bestanden.
    'bu', 'private', 'statsdata', 'temp',
    // Vermoedelijk gerelateerd aan Softaculous SitePad (zie ook .appdata
    // hierboven) - een losse cachebestandsnaam van dezelfde tool.
    '.spbldr_localStorage',
];
$extraScanPadNegerenRuw = '__EXTRA_SCAN_PAD_NEGEREN__';
$extraScanPadNegerenEigen = array_filter(array_map('trim', explode(',', $extraScanPadNegerenRuw)));
$extraScanPadNegeren = array_values(array_unique(array_merge($standaardExtraScanpadNegeren, $extraScanPadNegerenEigen)));
$extraScanMelding = null;

// $extraScanRootAbsoluut, $extraScanNiveauGebruikt en $extraScanIngeschakeld
// zijn al helemaal boven in dit bestand berekend (vóór de beheeracties),
// via automatische detectie op basis van eigenaarschap - hier gewoon
// hergebruiken, geen tweede keer detecteren.
if (!$extraScanIngeschakeld) {
    $extraScanMelding = null; // uitgeschakeld voor deze site - niets te melden
} elseif ($extraScanRootAbsoluut === null) {
    $extraScanMelding = 'Automatische detectie vond geen bruikbare map boven de website-root (de bovenliggende map hoort al niet meer bij dit hostingaccount, of is niet leesbaar).';
} else {
    // De submap van de website zelf (bijv. "public_html") altijd uitsluiten
    // van het extra scanpad: die wordt namelijk al helemaal apart, volledig
    // en met de eigen, uitgebreide backdoor-detectie gescand via de
    // hoofdscan hierboven. Zonder deze uitsluiting zou dezelfde website-
    // inhoud een tweede keer (en minder grondig - alleen backdoor-/
    // rechtencontrole, geen bestandsvergelijking e.d.) worden meegescand
    // via dit extra scanpad, met als zichtbaar gevolg dat de website-eigen
    // map zelf als "onbekend item" werd gerapporteerd.
    $eigenSubmapNaam = null;
    if (strpos($startMap, $extraScanRootAbsoluut . DIRECTORY_SEPARATOR) === 0) {
        $relatiefPad = ltrim(substr($startMap, strlen($extraScanRootAbsoluut)), '/');
        $eigenSubmapNaam = explode('/', $relatiefPad)[0] ?? null;
    }
    if ($eigenSubmapNaam !== null && $eigenSubmapNaam !== '') {
        $extraScanPadNegeren[] = $eigenSubmapNaam;
        $extraScanPadNegeren = array_values(array_unique($extraScanPadNegeren));
    }

    // Ook ANDERE, volledig losstaande Joomla-installaties op het topniveau
    // van het extra scanpad herkennen (bijv. bij een gedeeld hostingaccount
    // met meerdere sites direct naast elkaar in dezelfde accountroot, zoals
    // bij Strato) - dezelfde signatuur (eigen configuration.php + eigen
    // administrator-map) als bij de geneste-Joomla-herkenning in
    // checkRootLevel() hierboven, maar dan hier toegepast op het extra
    // scanpad zelf, zodat zo'n andere site niet in zijn geheel (elk
    // bestand apart) als "onbekend"/"afwijkende rechten" wordt gemeld.
    $anderJoomlaMappen = [];
    $topNiveauItems = @scandir($extraScanRootAbsoluut);
    if ($topNiveauItems) {
        foreach ($topNiveauItems as $topItem) {
            if ($topItem === '.' || $topItem === '..' || in_array($topItem, $extraScanPadNegeren, true)) {
                continue;
            }
            $topItemPad = $extraScanRootAbsoluut . '/' . $topItem;
            if (is_dir($topItemPad) && is_file($topItemPad . '/configuration.php') && is_dir($topItemPad . '/administrator')) {
                $anderJoomlaMappen[] = $topItem;
                $rootLevelUnknown[] = [
                    'type' => 'map',
                    'naam' => $topItem,
                    'pad' => $topItemPad,
                    'risico' => 10,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($topItemPad) ?: time()),
                    'reden_override' => 'andere, volledig losstaande Joomla-installatie herkend in het extra scanpad '
                        . '(eigen configuration.php + administrator-map) - wordt daarom niet in zijn geheel als onbekend gemeld',
                ];
            }
        }
    }
    if (!empty($anderJoomlaMappen)) {
        $extraScanPadNegeren = array_values(array_unique(array_merge($extraScanPadNegeren, $anderJoomlaMappen)));
    }

    // De extra-scanpad-root ZELF kan er ook als een Joomla-installatie
    // uitzien (i.p.v. dat zo'n andere site netjes in een eigen submap
    // staat) - bijv. bij Strato, waar meerdere sites op hetzelfde account
    // hun bestanden los naast elkaar in dezelfde accountroot hebben staan.
    // In dat geval zijn "administrator", "components", "modules" e.d. op
    // dit niveau helemaal geen onbekende mappen, maar gewoon de normale
    // Joomla-kernstructuur van die andere site - dezelfde vertrouwde-
    // mappenlijst gebruiken als bij de website die we aan het scannen zijn
    // (welke exact daarvan is, is op dit niveau niet meer te herleiden -
    // maar dat hoeft ook niet, aangezien die andere site zelf, voor zover
    // gemonitord, sowieso apart en volledig gescand wordt).
    if (is_file($extraScanRootAbsoluut . '/configuration.php') && is_dir($extraScanRootAbsoluut . '/administrator')) {
        $extraScanPadNegeren = array_values(array_unique(array_merge($extraScanPadNegeren, $vertrouwdeRootMappen, $vertrouwdeRootBestanden)));
        $rootLevelUnknown[] = [
            'type' => 'map',
            'naam' => '(accountroot zelf)',
            'pad' => $extraScanRootAbsoluut,
            'risico' => 10,
            'gewijzigd' => date('Y-m-d H:i', @filemtime($extraScanRootAbsoluut) ?: time()),
            'reden_override' => 'de accountroot zelf blijkt (ook) een complete Joomla-installatie te zijn van een andere site op '
                . 'hetzelfde hostingaccount (eigen configuration.php + administrator-map, los naast deze website) - de standaard '
                . 'Joomla-kernmappen én -rootbestanden op dit niveau worden daarom niet als onbekend gemeld',
        ];
    }

    $aantalVoorExtraScan = count($backdoorVondsten) + count($htaccessVondsten);

    // Tussenliggende niveaus tussen de accountroot en de website-root. Bij DirectAdmin staat de website in
    // domains/<domein>/public_html: hierboven wordt op het topniveau het complete pad naar de eigen site
    // ("domains") uitgesloten, waardoor de losse bestanden in domains/ en in domains/<domein>/ nooit werden
    // bekeken. Juist daar stonden (oktober 2026) een backdoor en een kwaadaardige .htaccess, één map boven
    // public_html. Daarom elk tussenliggend niveau apart scannen, zonder de keten naar de website zelf:
    // - een map "domains" (container van alle sites op het account): alleen de losse bestanden erin,
    //   de submappen zijn andere sites en worden via hun eigen monitor-item gescand;
    // - overige tussenliggende mappen (bv. de domeinmap): alles behalve de volgende stap naar de website
    //   en de standaard-uitsluitlijst (public_html, logs, tmp ...). private_html valt af via de realpath-
    //   controle in scanRecursief() (symlink naar public_html).
    // Geen rechtencontrole hier: DirectAdmin-mappen als stats/awstats hebben eigen, afwijkende rechten.
    if ($eigenSubmapNaam !== null && $eigenSubmapNaam !== '') {
        $ketenDelen = explode('/', ltrim(substr($startMap, strlen($extraScanRootAbsoluut)), '/'));
        $tussenPad = $extraScanRootAbsoluut;
        $geenRechtencontrole = null;
        // Staat de site in een SUBMAP van de webroot (bv. domains/<domein>/public_html/cuppen, met een tweede site in
        // public_html/clabbers), dan is public_html zelf ook een tussenniveau. Dat is gewone, publieke webinhoud en geen
        // map van het hostingaccount: geen melding "PHP buiten de website-root" of "ongebruikelijke .htaccess" (wel de
        // gewone inhoudscontrole). Herkend aan de gebruikelijke webrootnamen of aan DOCUMENT_ROOT; alles daaronder telt
        // ook als webinhoud. Aanleiding: valse meldingen voor public_html/index.php en .htaccess bij zo'n opzet.
        $webrootNamen = ['public_html', 'private_html', 'httpdocs', 'htdocs', 'www', 'web', 'html', 'public'];
        $documentRootEcht = !empty($_SERVER['DOCUMENT_ROOT']) ? @realpath($_SERVER['DOCUMENT_ROOT']) : false;
        $binnenWebroot = false;
        for ($i = 0; $i < count($ketenDelen) - 1; $i++) {
            $tussenPad .= '/' . $ketenDelen[$i];
            $volgendeStap = $ketenDelen[$i + 1];
            if (!@is_dir($tussenPad) || !@is_readable($tussenPad)) {
                break;
            }
            $binnenWebroot = $binnenWebroot
                || in_array(strtolower(basename($tussenPad)), $webrootNamen, true)
                || ($documentRootEcht !== false && @realpath($tussenPad) === $documentRootEcht);
            $tussenItems = @scandir($tussenPad) ?: [];
            if (strtolower(basename($tussenPad)) === 'domains') {
                $tussenNegeren = array_values(array_filter($tussenItems, function ($it) use ($tussenPad) {
                    return $it !== '.' && $it !== '..' && is_dir($tussenPad . '/' . $it);
                }));
            } else {
                $tussenNegeren = array_values(array_unique(array_merge($extraScanPadNegeren, [$volgendeStap])));
            }
            // Andere, losstaande Joomla-installaties op dit niveau (eigen configuration.php + administrator-map) niet
            // meescannen: die horen bij een eigen monitor-item. Zonder dit werd bij twee sites naast elkaar in
            // public_html de complete andere site onder deze site meegescand.
            // Een koppeling naar de eigen keten (bv. private_html als symlink naar public_html) wordt stil overgeslagen.
            $andereSites = [];
            $volgendeStapEcht = @realpath($tussenPad . '/' . $volgendeStap);
            foreach ($tussenItems as $tussenItem) {
                $sub = $tussenPad . '/' . $tussenItem;
                if ($tussenItem === '.' || $tussenItem === '..' || $tussenItem === $volgendeStap || !@is_dir($sub)) {
                    continue;
                }
                if ($volgendeStapEcht !== false && @realpath($sub) === $volgendeStapEcht) {
                    $tussenNegeren[] = $tussenItem;
                } elseif (is_file($sub . '/configuration.php') && is_dir($sub . '/administrator')) {
                    $andereSites[] = $tussenItem;
                }
            }
            $tussenNegeren = array_values(array_unique(array_merge($tussenNegeren, $andereSites)));
            // Losse bestanden op dit niveau rechtstreeks controleren, BUITEN het gedeelde scanbudget van scanRecursief()
            // om: het zijn er maar een handvol, en juist hier stonden de backdoor en de .htaccess. Op een grote site
            // was dat budget (aantal items / tijd) al op voordat dit niveau aan de beurt kwam, waardoor de .htaccess
            // stil werd overgeslagen. Submappen (stats, awstats, public_ftp ...) gaan wel via scanRecursief(),
            // met alle losse bestanden van dit niveau op de negeerlijst zodat niets dubbel wordt gemeld.
            $tussenBestanden = [];
            foreach ($tussenItems as $tussenItem) {
                if ($tussenItem !== '.' && $tussenItem !== '..' && @is_file($tussenPad . '/' . $tussenItem)) {
                    $tussenBestanden[] = $tussenItem;
                }
            }
            // In de ruwe scanuitvoer: welke losse bestanden op dit niveau gezien zijn, met grootte en of PHP ze kan lezen.
            $tussenOverzicht = [];
            foreach ($tussenBestanden as $tussenItem) {
                $tb = $tussenPad . '/' . $tussenItem;
                $tussenOverzicht[] = $tussenItem . ' (' . (int) @filesize($tb) . ' b, ' . substr(sprintf('%o', (int) @fileperms($tb)), -4)
                    . (@is_readable($tb) ? '' : ', NIET LEESBAAR') . ')';
            }
            echo 'Tussenniveau ' . $tussenPad . ($binnenWebroot ? ' (webroot)' : '') . ': '
                . (empty($tussenOverzicht) ? 'geen losse bestanden' : implode(', ', $tussenOverzicht))
                . (empty($andereSites) ? '' : '; andere Joomla-installatie(s) overgeslagen: ' . implode(', ', $andereSites)) . "\n";

            foreach ($tussenBestanden as $tussenItem) {
                $tussenBestand = $tussenPad . '/' . $tussenItem;
                // Uitvoerbaar bestand of gsocket-signatuur (zie uitvoerbaarBuitenWebsite()) - los van de bestandsnaam.
                // Binnen een webroot (site in een submap van public_html) is dit gewone website-inhoud: daar niet.
                if (!$binnenWebroot && !meldUitvoerbaarBuitenWebsite($tussenBestand, $startMap, $backdoorVondsten)
                    && !isPhpUitvoerbareExtensie($tussenItem)) {
                    meldGsocketSignatuur($tussenBestand, $startMap, $backdoorVondsten);
                }
                if (isPhpUitvoerbareExtensie($tussenItem)) {
                    scanPhpVoorBackdoors($tussenBestand, $backdoorVondsten, $mogelijkLegitiem, $ignoreerBestanden);
                } elseif (strtolower($tussenItem) === '.htaccess') {
                    scanHtaccessVoorMalware($tussenBestand, $htaccessVondsten, $startMap, $binnenWebroot);
                } elseif (strtolower($tussenItem) === 'php.ini' || strtolower($tussenItem) === '.user.ini') {
                    scanPhpIniVoorVerzwakkingen($tussenBestand, $backdoorVondsten, $startMap);
                }
            }
            scanRecursief($tussenPad, $backdoorVondsten, $htaccessVondsten, $mogelijkLegitiem, $ignoreerBestanden, $startMap, 0,
                array_values(array_unique(array_merge($tussenNegeren, $tussenBestanden))), $geenRechtencontrole);

            // Elk los PHP-bestand op zo'n tussenniveau melden, ongeacht inhoud: de hostingpartij en Joomla zetten
            // daar nooit PHP neer. Vangt ook (sterk) geobfusceerde backdoors die geen inhoudspatroon raken.
            // Niet in een webroot (zie hierboven): daar is een index.php of ander PHP-bestand normaal.
            if ($binnenWebroot) {
                continue;
            }
            $alGemeld = array_column($backdoorVondsten, 'bestandspad');
            foreach ($tussenItems as $tussenItem) {
                $tussenBestand = $tussenPad . '/' . $tussenItem;
                if ($tussenItem === '.' || $tussenItem === '..' || !@is_file($tussenBestand)
                    || !isPhpUitvoerbareExtensie($tussenItem) || in_array($tussenBestand, $alGemeld, true)) {
                    continue;
                }
                $legeIndex = isLegeIndexPhp($tussenBestand);
                $backdoorVondsten[] = [
                    'naam' => $tussenBestand,
                    'reden' => $legeIndex
                        ? 'TER INFO: leeg index.php (0 bytes) buiten de website-root, in een map van het hostingaccount ("' . $tussenPad . '") - '
                            . 'kan niets uitvoeren, geen achterdeur; wel ongebruikelijk op deze plek'
                        : 'PHP-bestand buiten de website-root, in een map van het hostingaccount ("' . $tussenPad . '") - de '
                            . 'hostingpartij en Joomla zetten daar geen PHP neer; vrijwel zeker een achtergelaten backdoor, VERDACHT',
                    'risico' => $legeIndex ? 30 : 80,
                    'bestandspad' => $tussenBestand,
                    'gewijzigd' => date('Y-m-d H:i', @filemtime($tussenBestand) ?: time()),
                    'grootte' => (int) @filesize($tussenBestand),
                ];
            }
        }
    }


    // Rechtenafwijkingen op het topniveau zelf (checkExtraScanpadTopNiveau()) meetellen in de melding hieronder -
    // die telde voorheen alleen de afwijkingen diéper in het extra scanpad, en gaf daardoor "0 afwijkende rechten"
    // terwijl er in de lijst wel een stond.
    $telRechtenAfwijkingen = function (array $items): int {
        return count(array_filter($items, function ($item) {
            return strpos((string) ($item['reden_override'] ?? ''), 'Afwijkende rechten') === 0;
        }));
    };
    $rechtenTopNiveauVoor = $telRechtenAfwijkingen($rootLevelUnknown);
    checkExtraScanpadTopNiveau($extraScanRootAbsoluut, $rootLevelUnknown, $extraScanPadNegeren, $startMap);
    $rechtenTopNiveau = $telRechtenAfwijkingen($rootLevelUnknown) - $rechtenTopNiveauVoor;

    $rechtenAfwijkingenExtra = [];
    scanRecursief($extraScanRootAbsoluut, $backdoorVondsten, $htaccessVondsten, $mogelijkLegitiem, $ignoreerBestanden, $startMap, 0, $extraScanPadNegeren, $rechtenAfwijkingenExtra);
    foreach ($rechtenAfwijkingenExtra as $afwijking) {
        $rootLevelUnknown[] = $afwijking;
    }

    // Los PHP-bestand direct in de accountroot: zelfde regel als op de tussenniveaus hierboven (de hostingpartij en
    // Joomla zetten daar nooit PHP neer). Werd tot nu toe alleen als "onbekend item" (risico 50) gemeld. Niet als de
    // accountroot zelf een webroot of een Joomla-installatie is: dan staan de kernbestanden al op de negeerlijst, en
    // is PHP daar normaal.
    $accountrootIsWebroot = in_array(strtolower(basename($extraScanRootAbsoluut)), ['public_html', 'private_html', 'httpdocs', 'htdocs', 'www', 'web', 'html', 'public'], true)
        || (!empty($_SERVER['DOCUMENT_ROOT']) && @realpath($_SERVER['DOCUMENT_ROOT']) === @realpath($extraScanRootAbsoluut))
        || (is_file($extraScanRootAbsoluut . '/configuration.php') && is_dir($extraScanRootAbsoluut . '/administrator'));
    if (!$accountrootIsWebroot) {
        $alGemeld = array_column($backdoorVondsten, 'bestandspad');
        foreach (@scandir($extraScanRootAbsoluut) ?: [] as $rootItem) {
            $rootBestand = $extraScanRootAbsoluut . '/' . $rootItem;
            if ($rootItem === '.' || $rootItem === '..' || in_array($rootItem, $extraScanPadNegeren, true) || !@is_file($rootBestand)
                || !isPhpUitvoerbareExtensie($rootItem) || in_array($rootBestand, $alGemeld, true)) {
                continue;
            }
            $legeIndex = isLegeIndexPhp($rootBestand);
            $backdoorVondsten[] = [
                'naam' => $rootBestand,
                'reden' => $legeIndex
                    ? 'TER INFO: leeg index.php (0 bytes) direct in de accountroot ("' . $extraScanRootAbsoluut . '") - kan niets uitvoeren, '
                        . 'geen achterdeur; wel ongebruikelijk op deze plek'
                    : 'PHP-bestand direct in de accountroot ("' . $extraScanRootAbsoluut . '") - de hostingpartij en Joomla zetten daar geen '
                        . 'PHP neer; een achtergelaten backdoor of een vergeten eigen script (bv. een eenmalig herstelscript). Controleren en '
                        . 'verwijderen, VERDACHT',
                'risico' => $legeIndex ? 30 : 80,
                'bestandspad' => $rootBestand,
                'gewijzigd' => date('Y-m-d H:i', @filemtime($rootBestand) ?: time()),
                'grootte' => (int) @filesize($rootBestand),
            ];
            // Niet daarnaast nog als "onbekend item" in de lijst.
            $rootLevelUnknown = array_values(array_filter($rootLevelUnknown, fn($r) => ($r['pad'] ?? '') !== $rootBestand));
        }
    }

    $aantalNaExtraScan = count($backdoorVondsten) + count($htaccessVondsten);
    $extraScanMelding = "Extra map \"$extraScanRootAbsoluut\" meegescand ($extraScanNiveauGebruikt niveau(s) boven de website-root, automatisch bepaald: "
        . ($aantalNaExtraScan - $aantalVoorExtraScan) . " extra vondst(en) daar gevonden, "
        . (count($rechtenAfwijkingenExtra) + $rechtenTopNiveau) . " afwijkende rechten gesignaleerd)."
        . ' Standaard overgeslagen: ' . implode(', ', $standaardExtraScanpadNegeren) . '.'
        . (!empty($extraScanPadNegerenEigen) ? ' Zelf ook overgeslagen: ' . implode(', ', $extraScanPadNegerenEigen) . '.' : '');

    // Herkend statistiekenscript van de hostingpartij (zie isAwstatsScriptVanHost()): niet gemeld, wel vermeld.
    foreach ($GLOBALS['herkendeAwstatsScripts'] ?? [] as $awPad => $awHoe) {
        $extraScanMelding .= ' Herkend als AWStats-script van de hostingpartij (niet gemeld als uitvoerbaar bestand): ' . $awPad . ' - ' . $awHoe . '.';
    }
    foreach ($GLOBALS['nietHerkendeAwstatsScripts'] ?? [] as $awPad => $awWaarom) {
        $extraScanMelding .= ' NIET herkend als AWStats-script (wel gemeld): ' . $awPad . ' - ' . $awWaarom . '.';
    }

    // Herkende Akeeba Backup-archieven van deze site (zie isAkeebaBackupArchiefVanDezeSite()): niet gemeld, wel vermeld.
    $herkendeArchieven = array_keys($GLOBALS['herkendeAkeebaArchieven'] ?? []);
    if (!empty($herkendeArchieven)) {
        $herkendeMappen = array_keys($GLOBALS['herkendeAkeebaMappen'] ?? []);
        $extraScanMelding .= ' Herkend als Akeeba Backup-archief van deze site (niet gemeld): ' . count($herkendeArchieven) . ' bestand(en)'
            . (!empty($herkendeMappen) ? ', in uitvoermap ' . implode(', ', $herkendeMappen) : '') . '.';
    }
}

// Scanbudget van scanRecursief() op (zie daar: maximaal aantal items / seconden voor de hele scan)? Dan is een deel
// van de bestanden niet bekeken. Voorheen gebeurde dat stil, waardoor een onvolledige scan er volledig uitzag
// (aanleiding oktober 2026: een kwaadaardige .htaccess boven public_html werd op een grote site zo overgeslagen).

// Eerst het inhoudsgeheugen wegschrijven: alle scanRecursief()-aanroepen zijn nu klaar. Ook na een onvolledige scan,
// want juist dan zorgt het geheugen ervoor dat de volgende scan verder komt.
inhoudsgeheugenBewaar(empty($GLOBALS['scanBudgetOp']));
echo 'Inhoudsgeheugen: ' . number_format($inhoudsgeheugen['overgeslagen'], 0, ',', '.') . ' bestand(en) ongewijzigd sinds een eerdere controle (niet opnieuw ingelezen), '
    . number_format($inhoudsgeheugen['gecontroleerd'], 0, ',', '.') . ' op inhoud gecontroleerd in '
    . number_format($inhoudsgeheugen['seconden'], 1, ',', '.') . ' s'
    . ($inhoudsgeheugen['melding'] !== '' ? ' - ' . $inhoudsgeheugen['melding'] : '') . ".\n";
if (!empty($GLOBALS['rootNegeerPatroonAantal'])) {
    echo 'Volgens de site-instellingen niet als onbekend gemeld: ' . number_format($GLOBALS['rootNegeerPatroonAantal'], 0, ',', '.')
        . " item(s) in de website-root.\n";
}
if (!empty($GLOBALS['scanVreemdeMappenOvergeslagen'])) {
    echo 'Buiten de website overgeslagen: ' . number_format($GLOBALS['scanVreemdeMappenOvergeslagen'], 0, ',', '.')
        . " map(pen) die niet van dit hostingaccount zijn en waarin het account niet kan schrijven (bv. systeemkopieën van PHP in .cagefs).\n";
}

if (!empty($GLOBALS['scanBudgetOp'])) {
    // Percentage in een vaste vorm ("38% van de bestanden bekeken", of "hoogstens 38% ..."), zodat de monitor het uit
    // de reden kan halen en op de monitorpagina "Scan afgerond voor 38%" kan tonen in plaats van "1 verdacht" - zie
    // haalScanVoortgangUitItems() in verdacht_functies.php. Die tekst dus niet aanpassen zonder die functie mee te nemen.
    $scanVoortgang = bepaalScanVoortgang();
    $voortgangTekst = ($scanVoortgang['bovengrens'] ? 'hoogstens ' : '') . $scanVoortgang['procent'] . '% van de bestanden bekeken';
    $rootLevelUnknown[] = [
        // Type 'cluster' (verzamelmelding): geen beheeracties als Quarantaine/Verwijder in de monitor; naam zonder
        // haakjes, zie de toelichting bij vindMassaleUpload().
        'type' => 'cluster',
        'naam' => 'SCAN ONVOLLEDIG - scanbudget bereikt',
        'pad' => (string) $GLOBALS['scanBudgetOp'],
        'risico' => 50,
        'gewijzigd' => date('Y-m-d H:i'),
        'reden_override' => 'SCAN ONVOLLEDIG - ' . $voortgangTekst . ' - '
            . ($GLOBALS['scanBudgetReden'] ?? 'het maximale aantal bestanden of de maximale scantijd') . ' is bereikt; de bestandsscan is gestopt bij "'
            . str_replace($startMap, '', (string) $GLOBALS['scanBudgetOp']) . '". Alles daarna (op deze plek en verderop in de scanvolgorde) '
            . 'is niet op verdachte inhoud gecontroleerd. De volgende scan leest bestanden die sinds deze scan niet zijn gewijzigd niet opnieuw '
            . 'in en komt daardoor verder; meestal is de melding na een of twee nieuwe scans verdwenen. Blijft hij staan, ruim dan onnodige '
            . 'bestanden op, of sluit grote mappen buiten de website uit via de site-instellingen.',
    ];
    echo "⚠️ Scanbudget bereikt (" . ($GLOBALS['scanBudgetReden'] ?? '?') . "): bestandsscan gestopt bij " . $GLOBALS['scanBudgetOp'] . " - resultaat onvolledig.\n";
    echo 'Voortgang bestandsscan: ' . ($scanVoortgang['bovengrens'] ? 'hoogstens ' : '') . $scanVoortgang['procent'] . '% ('
        . number_format($scanVoortgang['verwerkt'], 0, ',', '.') . ' items bekeken, '
        . ($scanVoortgang['bovengrens'] ? 'minstens ' : '') . number_format($scanVoortgang['resterend'], 0, ',', '.') . ' blijven liggen'
        . ($scanVoortgang['bovengrens'] ? '; het tellen van de rest is na ' . SCAN_TELBUDGET_SECONDEN . ' seconden gestopt' : '') . ").\n";
}

// Kernbestand-integriteitscontrole: code vóór Joomla's _JEXEC-bootstrap
// is vrijwel altijd een teken van een actief gecompromitteerd kernbestand.
$kernEntryPoints = ['index.php', 'administrator/index.php', 'api/index.php', 'includes/app.php'];
foreach ($kernEntryPoints as $relEntry) {
    $absEntry = $startMap . '/' . $relEntry;
    if (!is_file($absEntry) || !is_readable($absEntry)) {
        continue;
    }
    $entryInhoud = @file_get_contents($absEntry);
    if ($entryInhoud === false) {
        continue;
    }
    $kernProbleem = checkKernIntegriteit($entryInhoud);
    if ($kernProbleem !== null) {
        $backdoorVondsten[] = [
            'naam' => '/' . $relEntry,
            'reden' => $kernProbleem,
            'risico' => 100,
            'bestandspad' => $absEntry,
            'gewijzigd' => date('Y-m-d H:i', filemtime($absEntry)),
            'grootte' => strlen($entryInhoud),
        ];
    }
}

// administrator/defines.php: Joomla laadt dit bestand (net als defines.php in de root) automatisch vóór al het
// andere, als het bestaat. Het zit niet in het Joomla-pakket en wordt bijna nooit legitiem gebruikt; het is wel
// precies wat de "aqua"-achterdeur neerzet (bundle_harden_nonwp). De root-variant meldt checkRootLevel() al als
// onbekend PHP-bestand; deze variant zit een niveau dieper en viel daar dus buiten.
$adminDefines = $startMap . '/administrator/defines.php';
if (is_file($adminDefines)) {
    $backdoorVondsten[] = [
        'naam' => '/administrator/defines.php',
        'reden' => 'administrator/defines.php aanwezig - wordt door Joomla automatisch geladen vóór al het andere, hoort niet bij het Joomla-pakket '
            . 'en wordt zelden legitiem gebruikt. Bekijk de inhoud; niet zelf aangemaakt? Verwijderen, VERDACHT',
        'risico' => 75,
        'bestandspad' => $adminDefines,
        'gewijzigd' => date('Y-m-d H:i', @filemtime($adminDefines) ?: time()),
        'grootte' => (int) @filesize($adminDefines),
    ];
}

// Crontab en opstartbestanden van de shell van het account (zie scanAccountPersistentie()) - ook als het extra scanpad
// uit staat: de crontab hoort bij het account, niet bij een map. De homemap: volgens het systeem, volgens HOME, en de
// map van het extra scanpad (bij veel hostingpartijen dezelfde).
$homeKandidaten = [];
if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
    $pwInfo = @posix_getpwuid(posix_geteuid());
    if (is_array($pwInfo) && !empty($pwInfo['dir'])) {
        $homeKandidaten[] = $pwInfo['dir'];
    }
}
if (getenv('HOME')) {
    $homeKandidaten[] = getenv('HOME');
}
if (!empty($extraScanRootAbsoluut)) {
    $homeKandidaten[] = $extraScanRootAbsoluut;
}
try {
    scanAccountPersistentie(array_values(array_unique($homeKandidaten)), $backdoorVondsten);
} catch (\Throwable $e) {
    echo 'Crontab/opstartbestanden: controle mislukt (' . $e->getMessage() . ")\n";
}

// Meldingen over hetzelfde bestand (inhoudspatroon, cloaking, kernintegriteit) tot één vondst samenvoegen.
voegDubbeleVondstenSamen($backdoorVondsten, $rootLevelUnknown);

// Elke vondst over een los bestand een inhoud-vingerafdruk meegeven, zodat de monitor een ongewijzigd bestand
// herkent als ongewijzigd - ook als alleen de wijzigingsdatum is versprongen. Zie voegInhoudVingerafdrukkenToe().
$aantalVingerafdrukken = 0;
voegInhoudVingerafdrukkenToe($backdoorVondsten, $aantalVingerafdrukken);
voegInhoudVingerafdrukkenToe($htaccessVondsten, $aantalVingerafdrukken);
voegInhoudVingerafdrukkenToe($rootLevelUnknown, $aantalVingerafdrukken);

// Database-gebaseerde checks (verdachte Super Users, ontmaskeringsteksten in
// templatestijlen) - gebruikt configuration.php voor een eigen, alleen-lezen
// databaseverbinding. Wordt netjes overgeslagen als dat om wat voor reden
// dan ook niet lukt (bijv. afwijkende serverconfiguratie).
$databaseVondsten = [];
// Geen Joomla-installatie meer op deze plek (bv. omgezet naar een statische pagina): geen configuration.php én geen
// administrator-map. Bewust beide: alleen een ontbrekende of onleesbare configuration.php (bv. hernoemd bij een hack,
// of een rechtenprobleem) is géén reden om de Joomla-gegevens van de site op de monitor te wissen. De monitor maakt
// bij deze vlag de Joomla-versie en de extensielijst van de site leeg (zie ontvang_scan.php), in plaats van de
// laatst bekende Joomla-gegevens te laten staan.
$geenJoomla = !file_exists($startMap . '/configuration.php') && !is_dir($startMap . '/administrator');
$geenJoomlaTekst = 'Geen Joomla-installatie gevonden (geen configuration.php en geen administrator-map)';
$dbVerbinding = verbindMetJoomlaDatabase($startMap);
scanRogueSuperUsers($dbVerbinding, $databaseVondsten);
scanTemplateDefacement($dbVerbinding, $databaseVondsten);
scanJceProfielen($dbVerbinding, $databaseVondsten);

// Compleet Super Users-overzicht (naam/gebruikersnaam/e-mail/aangemaakt/
// laatst ingelogd/geblokkeerd) - aanvullend op scanRogueSuperUsers()
// hierboven, die alleen automatisch AL BEKENDE aanvallerspatronen meldt.
$superUsersResultaat = haalSuperUsers($dbVerbinding);

// Geïnstalleerde extensies uitlezen via de eigen database van de site
$extensieResultaat = haalGeinstalleerdeExtensies($dbVerbinding, $startMap, $startTime);

// Bij een site zonder Joomla een duidelijke melding in plaats van "geen databaseverbinding".
if ($geenJoomla) {
    $superUsersResultaat = ['fout' => $geenJoomlaTekst];
    $extensieResultaat = ['fout' => $geenJoomlaTekst];
}

$duration = time() - $startTime;

echo "\n=== RESULTATEN ===\n";
echo "Tijd: {$duration}s\n";
echo "Backdoors gevonden: " . count($backdoorVondsten) . "\n";
echo "Verdachte .htaccess-bestanden: " . count($htaccessVondsten) . "\n";
echo "Mogelijk legitieme verdubbelde mapnamen (ter info): " . count($mogelijkLegitiem) . "\n";
echo "Root-level onbekende mappen: " . count($rootLevelUnknown) . "\n";
echo "Database-gebaseerde vondsten (Super Users/defacement): " . count($databaseVondsten) . "\n";
if ($extraScanMelding !== null) {
    echo "Extra scanpad: $extraScanMelding\n";
}
echo "\n";

// BACKDOORS
if (!empty($backdoorVondsten)) {
    echo ">>> ❌ KRITIEK - BACKDOORS GEVONDEN:\n\n";
    foreach ($backdoorVondsten as $v) {
        echo "❌ " . $v['naam'] . "\n";
        echo "   Reden: {$v['reden']}\n";
        echo "   Grootte: {$v['grootte']} bytes\n";
        echo "   Gewijzigd: {$v['gewijzigd']}\n";
        if (!empty($v['inhoud_hash'])) {
            echo "   Inhoud-vingerafdruk: {$v['inhoud_hash']}\n";
        }
        echo "   [VERWIJDEREN!]\n\n";
    }
} else {
    echo "✅ Geen backdoor-patronen gevonden!\n\n";
}

// VERDACHTE .HTACCESS-BESTANDEN
if (!empty($htaccessVondsten)) {
    echo ">>> ❌ KRITIEK - VERDACHTE .HTACCESS-BESTANDEN:\n\n";
    foreach ($htaccessVondsten as $v) {
        echo "❌ " . $v['naam'] . "\n";
        echo "   Reden: {$v['reden']}\n";
        echo "   Grootte: {$v['grootte']} bytes\n";
        echo "   Gewijzigd: {$v['gewijzigd']}\n";
        if (!empty($v['inhoud_hash'])) {
            echo "   Inhoud-vingerafdruk: {$v['inhoud_hash']}\n";
        }
        echo "   [CONTROLEREN / VERWIJDEREN!]\n\n";
    }
} else {
    echo "✅ Geen verdachte .htaccess-bestanden gevonden!\n\n";
}

// MOGELIJK LEGITIEME VERDUBBELDE MAPNAMEN (extensie/library-naamgeving)
if (!empty($mogelijkLegitiem)) {
    echo "ℹ️  TER INFO - waarschijnlijk legitieme extensie/library-naamgeving (geen actie nodig, tenzij de datum afwijkt):\n\n";
    foreach ($mogelijkLegitiem as $v) {
        echo "   " . $v['naam'] . " (" . $v['grootte'] . " bytes, gewijzigd " . $v['gewijzigd'] . ")\n";
    }
    echo "\n";
}

// ROOT-LEVEL ONBEKENDE MAPPEN & BESTANDEN
if (!empty($rootLevelUnknown)) {
    echo ">>> ⚠️  WAARSCHUWING - Root-level onbekende items:\n\n";
    foreach ($rootLevelUnknown as $item) {
        if ($item['type'] === 'map') {
            $naamMetSlash = (strpos($item['naam'], '/') === 0 ? $item['naam'] : '/' . $item['naam']) . '/';
            echo "  ⚠️  [map] " . $naamMetSlash . "\n";
            echo "       Gewijzigd: {$item['gewijzigd']}\n";
        } else {
            $grootte = isset($item['grootte']) ? ' (' . number_format($item['grootte']) . ' bytes)' : '';
            echo "  ⚠️  [file] " . $item['naam'] . "{$grootte}\n";
            echo "       Gewijzigd: {$item['gewijzigd']}\n";
            if (!empty($item['inhoud_hash'])) {
                echo "       Inhoud-vingerafdruk: {$item['inhoud_hash']}\n";
            }
        }
        // De reden meeprinten: zonder dit leek bv. een rechtenafwijking op een bestand dat al als "onbekend item"
        // in de lijst stond op een dubbele vermelding van hetzelfde bestand.
        if (!empty($item['reden_override'])) {
            echo "       Reden: {$item['reden_override']}\n";
        }
    }
    echo "\n";
} else {
    echo "✅ Geen onbekende root-level items!\n\n";
}

// SUPER USERS
echo "=== SUPER USERS ===\n";
if (isset($superUsersResultaat['fout'])) {
    echo "❌ Kon Super Users niet ophalen: " . $superUsersResultaat['fout'] . "\n\n";
} else {
    $beheerdersLijst = $superUsersResultaat['beheerders'] ?? [];
    echo "Aantal Super Users: " . count($beheerdersLijst) . "\n";
    foreach ($beheerdersLijst as $beheerder) {
        $geblokkeerdTekst = ((int) ($beheerder['block'] ?? 0)) === 1 ? ' [GEBLOKKEERD]' : '';
        $laatsteLogin = $beheerder['lastvisitDate'] ?: 'nooit ingelogd';
        echo "- {$beheerder['name']} ({$beheerder['username']}, {$beheerder['email']}) - "
            . "aangemaakt: {$beheerder['registerDate']}, laatst ingelogd: {$laatsteLogin}{$geblokkeerdTekst}\n";
    }
    echo "\n";
}

// EXTENSIES
echo "=== GEÏNSTALLEERDE EXTENSIES ===\n";
if (isset($extensieResultaat['fout'])) {
    echo "❌ Kon extensielijst niet ophalen: " . $extensieResultaat['fout'] . "\n\n";
} else {
    $d = $extensieResultaat['diagnose'] ?? [];
    $aantalGehashteGroepen = count($extensieResultaat['bestand_hashes'] ?? []);
    $aantalGehashteBestanden = array_sum(array_map('count', $extensieResultaat['bestand_hashes'] ?? []));
    echo "Aantal gevonden: " . count($extensieResultaat['extensies']) . "\n";
    echo "Waarvan van derden (niet-Joomla-kern): " . ($d['aantal_derden'] ?? '?') . "\n";
    echo "Waarvan onderdeel van een pakket (package_id > 0): " . ($d['aantal_pakket_onderdeel'] ?? '?') . "\n";
    echo "Extensiebestanden gehasht t.b.v. vergelijking tussen sites: $aantalGehashteBestanden bestand(en) in $aantalGehashteGroepen extensie(s)\n";
    if (!empty($d['update_sites_fout'])) {
        echo "❌ Kon #__update_sites niet uitlezen: " . $d['update_sites_fout'] . "\n";
    } else {
        echo "Update-locaties gevonden in Joomla zelf (#__update_sites): " . ($d['aantal_update_sites'] ?? '?') . "\n";
        echo "Extensies van derden MET een geregistreerde update-locatie: " . ($d['aantal_met_feed_url'] ?? '?') . "\n";
        echo "  - waarvan nieuwste versie succesvol opgehaald: " . ($d['aantal_feed_opgehaald'] ?? '?') . "\n";
        echo "  - waarvan het ophalen mislukte: " . ($d['aantal_feed_mislukt'] ?? '?') . "\n";
        if (!empty($d['aantal_feed_centraal'])) {
            echo "  - waarvan centraal door de monitor opgehaald: " . $d['aantal_feed_centraal'] . "\n";
        }
        if (!empty($d['feed_details'])) {
            echo "  Details per extensie:\n";
            foreach ($d['feed_details'] as $detailRegel) {
                echo "    - $detailRegel\n";
            }
        }
    }
    echo "\n";
}

// ============================================================================
// MONITOR STUREN
// ============================================================================

$payload = [
    'geheime_code' => $geheimeCode,
    'domein' => $domein,
    'backdoors' => $backdoorVondsten,
    'htaccess_verdacht' => $htaccessVondsten,
    'mogelijk_legitiem' => $mogelijkLegitiem,
    'root_unknown' => $rootLevelUnknown,
    'database_verdacht' => $databaseVondsten,
    'geinstalleerde_extensies' => $extensieResultaat['extensies'] ?? null,
    'super_users' => $superUsersResultaat['beheerders'] ?? null,
    'super_users_fout' => $superUsersResultaat['fout'] ?? null,
    'php_versie' => PHP_VERSION,
    'extensies_fout' => $extensieResultaat['fout'] ?? null,
    // Sinds 1.37: de monitor wist dan de Joomla-versie en de extensielijst van deze site (zie $geenJoomla).
    'geen_joomla' => $geenJoomla,
    'extensie_bestand_hashes' => $extensieResultaat['bestand_hashes'] ?? null,
    'feed_geblokkeerde_hosts' => array_keys($extensieResultaat['diagnose']['geblokkeerde_hosts'] ?? []),
    'feed_proef_inhoud' => $extensieResultaat['diagnose']['proef_feeds'] ?? [],
    'extra_scan_pad_info' => !$extraScanIngeschakeld
        ? null
        : ($extraScanRootAbsoluut !== null
            ? "$extraScanNiveauGebruikt niveau(s) boven de website-root: $extraScanRootAbsoluut"
            : 'Geen bruikbare map gevonden boven de website-root.'),
    'scan_type' => 'scan_v11',
];

echo "=== MONITOR ===\n";

/**
 * Stuurt één keer het scanresultaat (JSON) naar de monitor en geeft naast het
 * antwoord ook de technische details terug (curl-fout, HTTP-code, tijdsduur,
 * aantal verzonden bytes) - zodat een mislukte verzending niet meer alleen als
 * "curl-fout" te zien is, maar ook WAAROM.
 *
 * - "Expect:" leeg: curl stuurt bij een grote POST standaard eerst
 *   "Expect: 100-continue" en wacht dan op toestemming. Sommige proxy's/firewalls
 *   beantwoorden dat nooit, met een time-out of afgebroken verbinding tot gevolg.
 * - HTTP/1.1 expliciet: het scanresultaat is een enkele, grote POST - HTTP/2 heeft
 *   daar geen voordeel en is bij oude libcurl-versies een extra bron van problemen.
 * - Gecodeerd verstuurd (gzip + base64, als application/octet-stream) in plaats
 *   van als leesbare JSON: een webapplicatie-firewall (ModSecurity) op de
 *   monitorserver ontleedt een application/json-body en weigert die bij meer dan
 *   1000 JSON-sleutels ("JSON parsing error: More than 1000 JSON keys") - bij een
 *   grote site met veel extensies of vondsten gebeurt dat al snel. Daarnaast
 *   bevat het resultaat backdoor-omschrijvingen (eval, base64_decode, ...) die
 *   een firewall in leesbare vorm voor een aanval aanziet. De monitor herkent
 *   het formaat aan de header X-Monitor-Codering en accepteert ook nog gewone
 *   JSON van oudere scanscripts.
 */
function stuurScanresultaatNaarMonitor(string $json, int $maxSeconden): array
{
    $codering = 'base64';
    $lichaam = $json;
    if (function_exists('gzencode')) {
        $gecomprimeerd = @gzencode($json, 6);
        if ($gecomprimeerd !== false) {
            $lichaam = $gecomprimeerd;
            $codering = 'gzip+base64';
        }
    }
    $lichaam = base64_encode($lichaam);

    return doeMonitorVerzoek('__MONITOR_BASIS_URL__/ontvang_scan.php', [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $lichaam,
        CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'X-Monitor-Codering: ' . $codering, 'Expect:'],
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $maxSeconden,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
}

/**
 * Verzoeken van dit scanscript naar zijn eigen monitor (scanresultaat en controle op een nieuwe versie).
 *
 * Sinds 1.49: eerst op de gewone manier (IPv6 als site en monitor dat allebei hebben, anders IPv4). Wordt het
 * verzoek via IPv6 geweigerd of komt er geen bruikbaar antwoord, dan volgt één poging via IPv4.
 *
 * Geschiedenis: 1.48 stuurde altijd eerst via IPv4, omdat Imunify op de server van één monitor IPv6-adressen soms
 * op "even controleren" zette (een "One moment, please"-pagina in plaats van ontvang_scan.php). Maar een andere
 * hostingpartij begrenst verzoeken via IPv4 tot ongeveer 1 per 2 seconden per IP-adres (met een blokkade van een
 * uur, HTTP 429), terwijl IPv6 daar niet begrensd is. Alle sites op een server delen één IPv4-adres, dus via IPv4
 * kwamen daar de resultaten van "Scan en check sites" niet meer aan. Met deze volgorde werken beide.
 *
 * Een poging telt als mislukt bij een curl-fout, een HTTP-status buiten 200-299, of een antwoord dat een
 * HTML-pagina is: de monitor zelf antwoordt altijd met platte tekst of JSON, een HTML-pagina komt dus van een
 * beveiliging ertussen.
 *
 * @return array{antwoord: string|false, errno: int, fout: string, http: int, seconden: float, ip: string, lokaal_ip: string, eerdere_poging: string}
 */
function doeMonitorVerzoek(string $url, array $opties): array
{
    $pogingen = defined('CURLOPT_IPRESOLVE') ? [CURL_IPRESOLVE_WHATEVER, CURL_IPRESOLVE_V4] : [null];
    $resultaat = [];
    $eerderePoging = '';
    foreach ($pogingen as $ipResolve) {
        $ch = curl_init($url);
        curl_setopt_array($ch, $opties);
        if ($ipResolve !== null) {
            curl_setopt($ch, CURLOPT_IPRESOLVE, $ipResolve);
        }
        $antwoord = curl_exec($ch);
        $resultaat = [
            'antwoord' => $antwoord,
            'errno' => curl_errno($ch),
            'fout' => curl_error($ch),
            'http' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'seconden' => round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME), 1),
            // Sinds 1.49: via welk adres het verzoek liep (zie de regel "Verbinding:" in het blok "=== MONITOR ===").
            'ip' => (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP),
            'lokaal_ip' => (string) curl_getinfo($ch, CURLINFO_LOCAL_IP),
            'eerdere_poging' => $eerderePoging,
        ];
        if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated

        $wasIpv6 = strpos($resultaat['ip'], ':') !== false;
        $begin = ltrim(substr((string) $antwoord, 0, 500));
        $isHtmlPagina = $begin !== '' && ($begin[0] === '<' || stripos($begin, '<html') !== false);
        $mislukt = $resultaat['errno'] !== 0 || $resultaat['http'] < 200 || $resultaat['http'] >= 300 || $isHtmlPagina;

        // Alleen een tweede poging (via IPv4) als de eerste via IPv6 liep en mislukte. Liep de eerste al via IPv4,
        // dan levert een tweede poging niets op en telt hij bij een begrenzing alleen extra mee.
        if ($ipResolve !== CURL_IPRESOLVE_WHATEVER || !$wasIpv6 || !$mislukt) {
            break;
        }
        $eerderePoging = 'na mislukte poging via IPv6: '
            . ($resultaat['errno'] !== 0 ? "curl-fout {$resultaat['errno']}"
                : "HTTP {$resultaat['http']}" . ($isHtmlPagina ? ', HTML-pagina in plaats van antwoord monitor' : ''));
    }
    return $resultaat;
}

// json_encode() geeft false (en dus een LEGE POST-body, met een verwarrende
// "ongeldige geheime code" van de monitor als gevolg) zodra één bestandsnaam of
// foutmelding ongeldige UTF-8 bevat - bij aangevallen sites niet ondenkbaar, want
// aanvallers geven bestanden nogal eens rare namen. Ongeldige bytes worden dan
// vervangen in plaats van het hele resultaat te verliezen.
$jsonOpties = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
$payloadJson = json_encode($payload, $jsonOpties);
if ($payloadJson === false) {
    echo "⚠️  Scanresultaat kon niet volledig als JSON worden opgebouwd (" . json_last_error_msg() . ") - verzonden met gedeeltelijke inhoud.\n";
    $payloadJson = json_encode($payload, $jsonOpties | JSON_PARTIAL_OUTPUT_ON_ERROR);
}
echo "Resultaat: " . number_format(strlen((string) $payloadJson) / 1024, 0, ',', '.') . " KB\n";

// Tijdsbudget: de monitor moet bij een grote site honderden extensies en
// duizenden bestand-hashes verwerken - dat duurt langer dan de 15 seconden die
// hier voorheen als vaste limiet stonden. Bij een mislukte verzending één
// nieuwe poging, zolang er nog ruim tijd over is.
$verstrekenSindsStart = time() - $startTime;
$eersteTimeout = max(20, min(60, 100 - $verstrekenSindsStart));
$monitorPoging = stuurScanresultaatNaarMonitor((string) $payloadJson, $eersteTimeout);

if ($monitorPoging['antwoord'] === false && (time() - $startTime) < 95) {
    echo "⚠️  Verzenden mislukt (curl-fout {$monitorPoging['errno']}: {$monitorPoging['fout']}, na {$monitorPoging['seconden']} s) - nieuwe poging...\n";
    sleep(2);
    $tweedeTimeout = max(20, min(40, 110 - (time() - $startTime)));
    $monitorPoging = stuurScanresultaatNaarMonitor((string) $payloadJson, $tweedeTimeout);
}

$antwoord = $monitorPoging['antwoord'];
$httpCode = $monitorPoging['http'];

// Sinds 1.49: via welk adres het verzoek liep. Houdt een firewall of botbeveiliging op de server van de monitor het
// verzoek tegen, dan is dit het adres (en de IP-versie) dat de hostingpartij van de monitor moet vrijgeven. Het
// uitgaande adres van een server kan afwijken van het adres van de website zelf (zoals in het hostingoverzicht).
if (($monitorPoging['ip'] ?? '') !== '') {
    echo 'Verbinding: ' . (strpos($monitorPoging['ip'], ':') !== false ? 'IPv6' : 'IPv4')
        . (($monitorPoging['lokaal_ip'] ?? '') !== '' ? ", vanaf {$monitorPoging['lokaal_ip']}" : '')
        . " naar {$monitorPoging['ip']}"
        . (($monitorPoging['eerdere_poging'] ?? '') !== '' ? " ({$monitorPoging['eerdere_poging']})" : '') . "\n";
}

if ($antwoord === false) {
    echo "❌ FOUT: kon monitor niet bereiken (curl-fout {$monitorPoging['errno']}: {$monitorPoging['fout']}, na {$monitorPoging['seconden']} s)\n";
    echo "    Het scanresultaat is dus NIET aangekomen - de monitor toont nog de gegevens van de vorige geslaagde scan.\n";
} elseif ($httpCode !== 200) {
    echo "❌ FOUT: monitor gaf HTTP {$httpCode} terug\n";
    echo "    Antwoord: {$antwoord}\n";
} elseif (stripos($antwoord, 'OK:') === 0) {
    // Eerst op "OK:" aan het begin controleren: het antwoord kan daarna nog regels met "Waarschuwing:" bevatten
    // (bv. over de extensielijst) terwijl het scanresultaat zelf wél is opgeslagen. Voorheen won de controle op
    // "waarschuwing" ergens in het antwoord, met de onjuiste melding "Domein niet in monitor-database" tot gevolg.
    echo "Naar monitor gestuurd ✓\n";
    echo "    Antwoord: {$antwoord}\n";
} elseif (stripos($antwoord, 'geen site gevonden') !== false) {
    echo "ℹ️  Domein niet in monitor-database\n";
    echo "    Antwoord: {$antwoord}\n";
    echo "    (Scan gegevens worden NIET opgeslagen op monitor)\n";
} else {
    echo "⚠️  Onverwacht antwoord van monitor:\n";
    echo "    {$antwoord}\n";
}

// ============================================================================
// Hulpfuncties voor het zelf-bijwerken (aangeroepen vanaf het begin van dit
// bestand, zie de toelichting daar)
// ============================================================================
/**
 * Vraagt de monitor of er een nieuwere versie van dit scanscript
 * beschikbaar is (eerst alleen een hash, om onnodig dataverkeer te
 * voorkomen), en haalt bij een verschil de volledige, nieuwe inhoud op om
 * zichzelf mee te overschrijven. Schrijft altijd eerst naar een tijdelijk
 * bestand en hernoemt dat pas naar de eigen bestandsnaam (rename() is op
 * vrijwel elk bestandssysteem atomisch) - zo kan een afgebroken verzoek
 * nooit een half geschreven, kapot scanscript achterlaten.
 *
 * @return bool true als er daadwerkelijk een nieuwere versie is
 *              weggeschreven, anders false (geen update nodig, of de
 *              update is om wat voor reden dan ook mislukt).
 */
function probeerZelfBijTeWerken(string $domein): bool
{
    $payloadBasis = [
        'geheime_code' => '__GEHEIME_CODE__',
        'domein' => $domein,
    ];

    $hashAntwoord = doeZelfBijwerkVerzoek(array_merge($payloadBasis, ['actie' => 'hash']));
    if ($hashAntwoord === null || !($hashAntwoord['succes'] ?? false)) {
        echo "ℹ️  Kon niet controleren of er een update beschikbaar is"
            . (isset($hashAntwoord['foutmelding']) ? " ({$hashAntwoord['foutmelding']})" : '') . ".\n";
        return false;
    }

    $eigenInhoud = @file_get_contents(__FILE__);
    if ($eigenInhoud === false) {
        echo "⚠️  Kon eigen bestandsinhoud niet lezen om te vergelijken.\n";
        return false;
    }
    $eigenHash = hash('sha256', $eigenInhoud);

    if ($hashAntwoord['hash'] === $eigenHash) {
        echo "✓ Scanscript is al up-to-date, geen actie nodig.\n";
        return false;
    }

    echo "Nieuwere versie gevonden - ophalen en zelf bijwerken...\n";

    $inhoudAntwoord = doeZelfBijwerkVerzoek(array_merge($payloadBasis, ['actie' => 'inhoud']));
    if ($inhoudAntwoord === null || !($inhoudAntwoord['succes'] ?? false) || empty($inhoudAntwoord['inhoud'])) {
        echo "❌ Kon de nieuwe inhoud niet ophalen"
            . (isset($inhoudAntwoord['foutmelding']) ? " ({$inhoudAntwoord['foutmelding']})" : '') . ".\n";
        return false;
    }

    $nieuweInhoud = $inhoudAntwoord['inhoud'];

    // Voor de zekerheid: nooit zomaar iets wegschrijven dat niet op een
    // geldig PHP-scanscript lijkt (bijv. bij een onverwacht/leeg antwoord).
    if (strpos($nieuweInhoud, '<?php') !== 0 || strlen($nieuweInhoud) < 1000) {
        echo "❌ De ontvangen inhoud lijkt niet op een geldig scanscript - zelf-update overgeslagen uit voorzorg.\n";
        return false;
    }

    $tijdelijkPad = __FILE__ . '.nieuw-' . uniqid();
    if (@file_put_contents($tijdelijkPad, $nieuweInhoud) === false) {
        echo "❌ Kon de nieuwe versie niet wegschrijven (controleer de schrijfrechten van deze map).\n";
        return false;
    }

    // Dezelfde bestandsrechten als het huidige bestand overnemen, anders
    // kan het nieuwe bestand na de rename() met te ruime/te krappe rechten
    // achterblijven.
    $huidigeRechten = @fileperms(__FILE__);
    if ($huidigeRechten !== false) {
        @chmod($tijdelijkPad, $huidigeRechten & 0777);
    }

    if (@rename($tijdelijkPad, __FILE__)) {
        // Zonder dit expliciet ongeldig te maken, kan PHP (afhankelijk van de
        // OPcache-instellingen van de hostingpartij, bijv. een hoge
        // opcache.revalidate_freq) de OUDE, al gecompileerde versie van dit
        // bestand blijven uitvoeren - ook na deze rename() - waardoor het
        // lijkt alsof een update niet is doorgekomen, terwijl het bestand op
        // schijf allang is bijgewerkt.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(__FILE__, true);
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        echo "✅ Scanscript succesvol zelf bijgewerkt (geen FTP/SFTP nodig geweest).\n";
        return true;
    }

    @unlink($tijdelijkPad);
    echo "❌ Nieuwe versie kon niet worden geactiveerd (rename mislukt) - controleer de schrijfrechten van deze map.\n";
    return false;
}

/**
 * @return array{succes: bool, hash?: string, inhoud?: string, foutmelding?: string}|null
 */
function doeZelfBijwerkVerzoek(array $payload): ?array
{
    $antwoord = doeMonitorVerzoek('__MONITOR_BASIS_URL__/haal_scanscript_update.php', [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
    ])['antwoord'];

    if ($antwoord === false) {
        return null;
    }

    $data = json_decode($antwoord, true);
    return is_array($data) ? $data : null;
}