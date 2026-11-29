<?php
// site_beheer_actie.php
//
// Stuurt een beheeractie (bekijk/quarantaine/blokkeer/verwijder/herstel/
// definitief/prullenbak_legen/status) door naar scan-en-check-website.php
// op de site zelf, en verwerkt het antwoord. Wordt aangeroepen vanuit
// beveiliging.php, met de site_id + geheime code van de monitor als
// authenticatie naar de gebruiker toe - de site zelf wordt vervolgens
// aangesproken met de (versleuteld opgeslagen) geheime scancode, exact
// zoals bij een normale scan.
//
// Bij een geslaagde quarantaine/blokkeer/verwijder-actie wordt de
// betreffende vondst meteen uit de opgeslagen scanresultaten van deze site
// verwijderd, zodat het beveiligingsrapport direct klopt - zonder op de
// volgende volledige scan te hoeven wachten.

require_once 'sessie_start.php';
if (!isset($_SESSION['ingelogd'])) {
    header("Location: login.php");
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit;
}
require_once 'config.php';
require_once 'csrf_functies.php';
require_once 'instellingen_functies.php';
require_once 'verdacht_functies.php';

vereistGeldigCsrfToken();

header('Content-Type: application/json; charset=utf-8');

$siteId = isset($_POST['site_id']) ? (int) $_POST['site_id'] : 0;
$actie  = $_POST['actie'] ?? '';
$toegestaneActies = ['status', 'bekijk', 'quarantaine', 'blokkeer', 'verwijder', 'herstel', 'definitief', 'prullenbak_legen', 'rechten_herstellen'];

if ($siteId <= 0 || !in_array($actie, $toegestaneActies, true)) {
    echo json_encode(['succes' => false, 'foutmelding' => 'Ongeldige aanvraag.']);
    exit;
}

$stmt = $pdo->prepare("SELECT domein, scan_bestandsnaam, url_subpad FROM sites WHERE id = ?");
$stmt->execute([$siteId]);
$site = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$site) {
    echo json_encode(['succes' => false, 'foutmelding' => 'Site niet gevonden.']);
    exit;
}

$geheimeCode = ontsleutelWaarde(haalInstelling($pdo, 'geheime_code', ''));

$body = [
    'geheime_code' => $geheimeCode,
    'actie' => $actie,
];
// Alleen de relevante velden meesturen, afhankelijk van de actie.
//
// Het pad gaat base64-gecodeerd mee als "pad_b64" (sinds 1.37): een leesbaar
// pad als ".../.htaccess" in de POST werd door de firewall van de
// hostingpartij (ModSecurity/Imunify360) geweigerd - zie sessie_start.php.
// Scanscripts van vóór 1.37 kennen "pad_b64" nog niet; die herkennen we aan
// het ontbreken van de X-Monitor-Padcodering-header in het antwoord, en dan
// wordt het verzoek hieronder nog één keer met het gewone "pad" gedaan.
$padOrigineel = null;
if (in_array($actie, ['bekijk', 'quarantaine', 'blokkeer', 'verwijder', 'rechten_herstellen'], true)) {
    $padOrigineel = (string) ($_POST['pad'] ?? '');
    $body['pad_b64'] = base64_encode($padOrigineel);
}
if (in_array($actie, ['herstel', 'definitief'], true)) {
    $body['id'] = $_POST['id'] ?? '';
}

$scanBestandsnaam = bepaalScanBestandsnaam($site);
$url = bepaalSiteUrl($site, $scanBestandsnaam);

/**
 * Stuurt het beheerverzoek naar het scanscript op de site en geeft de
 * ruwe respons + curl-metadata terug (geen JSON-decodering hier, dat
 * gebeurt door de aanroeper).
 */
function verstuurBeheerVerzoek(string $url, array $body): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        // Zonder deze drie volgt curl een 301/302-omleiding (bijv. http naar
        // https, of een www/non-www-omleiding) helemaal niet - het beheer-
        // verzoek kwam dan nooit bij het echte scanscript aan, maar bij de
        // omleidingspagina zelf ("301 Moved Permanently..."), wat precies de
        // verwarrende "Onverwacht antwoord (HTTP 301)"-melding veroorzaakte.
        // CURLOPT_POSTREDIR is daarbij net zo belangrijk als FOLLOWLOCATION
        // zelf: zonder die optie zet curl een POST bij een omleiding
        // standaard stilzwijgend om in een kale GET, waardoor de geheime
        // code en de actie (bv. "quarantaine") alsnog verloren zouden gaan,
        // ook al wordt de omleiding dan wél gevolgd. Waarde 7 = de omleiding
        // blijft een POST bij alle drie de omleidingscodes waarbij dat kan
        // spelen (301, 302 en 303).
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_POSTREDIR => 7,
    ]);
    // Bijhouden of het scanscript "pad_b64" begrijpt (zie hierboven).
    $kentPadCodering = false;
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $regel) use (&$kentPadCodering) {
        if (stripos($regel, 'X-Monitor-Padcodering:') === 0) {
            $kentPadCodering = true;
        }
        return strlen($regel);
    });
    $antwoord = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlFout = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (PHP_VERSION_ID < 80000) { curl_close($ch); } // sinds PHP 8.0 zonder effect, in 8.5 deprecated

    return ['antwoord' => $antwoord, 'curl_errno' => $curlErrno, 'curl_fout' => $curlFout, 'http_code' => $httpCode, 'kent_padcodering' => $kentPadCodering];
}

$poging = verstuurBeheerVerzoek($url, $body);

// Scanscript van vóór 1.37 (kent "pad_b64" niet): nog één keer met het
// leesbare pad. Zonder geldig pad doet zo'n scanscript niets (veiligPad()
// weigert een leeg pad), dus de eerste poging heeft geen schade gedaan.
// Verdwijnt vanzelf zodra het scanscript zichzelf bij de volgende scan heeft
// bijgewerkt.
if ($padOrigineel !== null && $poging['curl_errno'] === 0 && !$poging['kent_padcodering']) {
    $bodyOud = $body;
    unset($bodyOud['pad_b64']);
    $bodyOud['pad'] = $padOrigineel;
    $body = $bodyOud; // ook voor de eventuele ZELF-BIJWERKEN-herhaling hieronder
    $poging = verstuurBeheerVerzoek($url, $body);
}

if ($poging['curl_errno'] !== 0) {
    echo json_encode(['succes' => false, 'foutmelding' => "Kon de site niet bereiken: {$poging['curl_fout']}"]);
    exit;
}

$resultaat = json_decode($poging['antwoord'], true);

// Stille herhaalpoging bij een lopend zelf-bijwerkmoment op de site: als
// het scanscript daar de meegestuurde actie nog niet kende (bv. een net
// uitgerolde, nieuwe actie), werkt het zichzelf eerst bij en
// stuurt het als platte tekst (met "ZELF-BIJWERKEN" erin) een verslag van
// dát proces terug, in plaats van het JSON-antwoord dat wij verwachten -
// de herhaalde aanroep die het scanscript intern al deed, gebruikte
// namelijk nog de op dat moment lopende (oude) code, die de oorspronkelijke
// POST-gegevens niet kon doorgeven (zie de toelichting in scan_template.php
// zelf, bij ZELF-BIJWERKEN).
//
// WIJ, hier in site_beheer_actie.php, hoeven zelf nergens op bij te werken
// - dus kunnen we het exacte verzoek gewoon nog één keer overdoen. Die
// tweede aanroep raakt gegarandeerd de inmiddels bijgewerkte code op de
// site, en levert dus meteen het juiste JSON-antwoord - zonder dat de
// gebruiker eerst een verwarrende foutmelding te zien krijgt en de knop
// zelf nog een keer moet indrukken.
if (!is_array($resultaat) && stripos((string) $poging['antwoord'], 'ZELF-BIJWERKEN') !== false) {
    $herhaaldePoging = verstuurBeheerVerzoek($url, $body);
    if ($herhaaldePoging['curl_errno'] === 0) {
        $herhaaldResultaat = json_decode($herhaaldePoging['antwoord'], true);
        if (is_array($herhaaldResultaat)) {
            $poging = $herhaaldePoging;
            $resultaat = $herhaaldResultaat;
        }
    }
}

$antwoord = $poging['antwoord'];
$httpCode = $poging['http_code'];

if (!is_array($resultaat)) {
    $ruweRespons = trim((string) $antwoord);
    $ruweRespons = strip_tags($ruweRespons); // HTML-opmaak van een eventuele foutpagina (WAF/Apache) weghalen, alleen de leesbare tekst overhouden
    $ruweRespons = preg_replace('/\s+/', ' ', $ruweRespons);
    $fragment = $ruweRespons !== '' ? substr($ruweRespons, 0, 200) : '(lege respons)';

    // "Request forbidden by administrative rules" is de vaste, herkenbare
    // tekst van mod_security - een firewall die hostingpartijen zelf op
    // serverniveau instellen. Dat verzoek wordt dan al geblokkeerd vóórdat
    // het bij Joomla of ons eigen scanscript aankomt - geen instelling die
    // wij vanuit de monitor kunnen omzeilen, dus hier krijgt de gebruiker
    // meteen gerichte uitleg i.p.v. de generieke "onverwacht antwoord"-tekst.
    if ($httpCode === 403 && stripos($ruweRespons, 'administrative rules') !== false) {
        echo json_encode([
            'succes' => false,
            'foutmelding' => 'Deze actie werd geblokkeerd door mod_security - een firewall die de hostingpartij zelf op '
                . 'serverniveau heeft ingesteld, los van deze monitor of van Joomla. Dit is geen instelling die we '
                . 'vanuit hier kunnen omzeilen. Neem contact op met de hostingpartij van deze site en vraag of ze een '
                . "uitzondering kunnen maken voor POST-verzoeken naar {$scanBestandsnaam}. Tot die tijd kun je "
                . 'dit bestand gewoon handmatig via FTP verwijderen.',
        ]);
        exit;
    }

    // "406 Not Acceptable - An appropriate representation of the requested resource could not be found on this
    // server" is de standaardtekst van Apache bij een blokkade door een webapplicatie-firewall (mod_security, bv. de
    // Comodo-regels op cPanel-hosting): die gebruikt vaak status 406 in plaats van 403. Bij "Bekijk" gebeurt dat soms
    // om de INHOUD van het bestand zelf (verdachte JavaScript/PHP in het antwoord) - dan is de vraag "staat het
    // scanscript daar nog in de meest recente versie?" juist misleidend, want het scanscript deed zijn werk.
    if ($httpCode === 406) {
        echo json_encode([
            'succes' => false,
            'foutmelding' => 'Deze actie werd geblokkeerd met HTTP 406 (Not Acceptable) - vrijwel altijd een webapplicatie-firewall '
                . '(mod_security) van de hostingpartij, los van deze monitor en van Joomla. Bij "Bekijk" gebeurt dat soms om de INHOUD '
                . 'van het bestand zelf (bijvoorbeeld verdachte JavaScript of PHP-code in het antwoord). Bekijk het bestand dan via '
                . 'FTP, of vraag de hostingpartij om een uitzondering voor POST-verzoeken naar ' . $scanBestandsnaam . '. '
                . 'Het scanscript zelf is in dat geval niet ontbrekend of verouderd.',
        ]);
        exit;
    }

    echo json_encode([
        'succes' => false,
        'foutmelding' => "Onverwacht antwoord van de site (HTTP $httpCode). Staat {$scanBestandsnaam} daar nog in de meest recente versie? "
            . "Ontvangen inhoud: \"$fragment\"",
    ]);
    exit;
}

// Bij een geslaagde quarantaine/blokkeer/verwijder-actie: de vondst meteen
// uit de opgeslagen scanresultaten van deze site verwijderen, zodat het
// beveiligingsrapport direct klopt.
if (!empty($resultaat['succes']) && in_array($actie, ['quarantaine', 'blokkeer', 'verwijder'], true) && !empty($resultaat['naam'])) {
    verwijderVondstUitOpslag($pdo, $siteId, $resultaat['naam']);
}

echo json_encode($resultaat);
