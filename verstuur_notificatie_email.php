<?php
// verstuur_notificatie_email.php
//
// Stelt op basis van de e-mailinstellingen (Configuratie > E-mail) één
// gecombineerde notificatiemail samen over alle sites, en verstuurt die
// alleen als er ook daadwerkelijk iets te melden is. Wordt als laatste stap
// aangeroepen ná "Scan en check sites" (zowel de knop op de monitorpagina
// als de cronjob), zodat alle gegevens (website/SSL/Joomla/extensies/
// beveiliging) vers zijn.

error_reporting(E_ALL);
ini_set('display_errors', 1);
// Stelt de samenvatting op basis van ALLE sites tegelijk samen - zelfde
// reden als bij de vorige twee stappen om de tijds-/geheugenlimiet te
// verruimen.
@set_time_limit(120);
@ini_set('memory_limit', '256M');

require_once 'config.php';
require_once 'endpoint_beveiliging.php';
require_once 'instellingen_functies.php';
require_once 'verdacht_functies.php';
require_once 'versie_vergelijk_functies.php';

function instellingIsAan(?string $waarde): bool
{
    return $waarde === '1';
}

$instellingen = haalAlleInstellingen($pdo);

$alleenBijCron = instellingIsAan($instellingen['email_alleen_bij_cron'] ?? '0');

if ($alleenBijCron && !$EINDPUNT_VIA_CRON) {
    echo "E-mail overgeslagen: instelling 'alleen bij cronjob' staat aan, en dit is handmatig via de monitorpagina gestart.\n";
    exit;
}

$websiteAan      = instellingIsAan($instellingen['email_website_status_enabled'] ?? '0');
$websiteCriteria = array_filter(explode(',', $instellingen['email_website_criteria'] ?? ''));
$joomlaAan       = instellingIsAan($instellingen['email_joomla_enabled'] ?? '0');
$extensiesAan    = instellingIsAan($instellingen['email_extensies_enabled'] ?? '0');
$sslAan          = instellingIsAan($instellingen['email_ssl_enabled'] ?? '0');
$beveiligingAan  = instellingIsAan($instellingen['email_beveiliging_enabled'] ?? '0');

if (!$websiteAan && !$joomlaAan && !$extensiesAan && !$sslAan && !$beveiligingAan) {
    echo "E-mailnotificaties staan volledig uit in de instellingen - er is niets verstuurd.\n";
    exit;
}

// "Websites van anderen" tellen bewust niet mee in deze mail - die is
// bedoeld om te laten zien welke EIGEN sites aandacht nodig hebben, en
// zou anders onnodig rommelig worden door sites die je expliciet niet
// per se up-to-date/schoon hoeft te houden.
//
// Sinds 1.43 kunnen sites van anderen er optioneel bij, maar dan alleen met
// beveiligingsmeldingen (instelling "email_anderen_beveiliging"): bij sites
// die je opschoont of in de gaten houdt wil je wél weten als er iets
// verdachts opduikt of de scan niet meer start, maar updates/SSL zijn daar
// niet jouw zaak.
$anderenBeveiliging = $beveiligingAan && instellingIsAan($instellingen['email_anderen_beveiliging'] ?? '0');
$sites = $pdo->query("SELECT * FROM sites WHERE categorie = 'eigen'"
    . ($anderenBeveiliging ? " OR categorie = 'anderen'" : '')
    . " ORDER BY categorie = 'anderen', domein ASC")->fetchAll(PDO::FETCH_ASSOC);

$catalogus                   = haalExtensieCatalogus($pdo);
$nieuwsteVersies              = haalNieuwsteVersies($pdo);
$alleGeinstalleerdeExtensies  = haalAlleGeinstalleerdeExtensies($pdo);
$alleDerdePartijSamenvatting  = haalAlleDerdePartijSamenvatting($pdo);
$alleVertrouwdeHashes         = haalAlleVertrouwdeHashes($pdo);

$meldingenPerSite = [];

foreach ($sites as $site) {
    $regels = [];
    $isEigen = ($site['categorie'] ?? 'eigen') !== 'anderen';

    // 1. Website status (online/offline)
    if ($websiteAan && $isEigen) {
        $class  = $site['live_website_class'] ?? '';
        $status = $site['live_website_status'] ?? '';

        $criteriumType = null;
        if ($class === 'rood' && strpos($status, 'HTTP') === false) {
            $criteriumType = 'geen_verbinding';
        } elseif ($class === 'rood' && strpos($status, 'HTTP') !== false) {
            $criteriumType = 'http_fout';
        } elseif ($class === 'oranje') {
            $criteriumType = 'verdacht';
        }

        if ($criteriumType !== null && in_array($criteriumType, $websiteCriteria, true)) {
            $regels[] = "Website: $status";
        }
    }

    // 2. Joomla-versie
    if ($joomlaAan && $isEigen) {
        $huidig   = $site['joomla_versie'] ?? null;
        $major    = bepaalMajorVersie($huidig);
        $nieuwste = $major !== null ? ($nieuwsteVersies['joomla_' . $major] ?? null) : null;

        if (isUpToDate($huidig, $nieuwste) === false) {
            $regels[] = ["Joomla: $huidig → nieuwste $nieuwste beschikbaar", bepaalAdminActieUrl($site, 'option=com_joomlaupdate'), 'bijwerken'];
        }
    }

    // 3. Extensies (catalogus + volledige derde-partij-lijst samen)
    if ($extensiesAan && $isEigen) {
        $geinstalleerd = $alleGeinstalleerdeExtensies[$site['id']] ?? [];
        $statussen     = bepaalExtensieStatussen($geinstalleerd, $catalogus, $nieuwsteVersies);
        $catalogusNietUpToDate = count($statussen['niet_up_to_date']);

        $derdePartij = $alleDerdePartijSamenvatting[$site['id']] ?? ['totaal' => 0, 'niet_up_to_date' => 0];

        $totaalNietUpToDate = $catalogusNietUpToDate + $derdePartij['niet_up_to_date'];

        if ($totaalNietUpToDate > 0) {
            $regels[] = ["Extensies - Niet up-to-date: $totaalNietUpToDate", bepaalAdminActieUrl($site, 'option=com_installer&view=update'), 'updates'];
        }
    }

    // 4. SSL-status (alleen verlopen certificaten)
    if ($sslAan && $isEigen) {
        if (($site['live_ssl_class'] ?? '') === 'ssl-rood') {
            $regels[] = "SSL: certificaat verlopen";
        }
    }

    // 5. Beveiliging (verdachte, niet-vertrouwde bestanden)
    if ($beveiligingAan) {
        $items         = parseVerdachtDetails($site['verdacht_details'] ?? '');
        // "SCAN ONVOLLEDIG" niet als verdacht bestand tellen, maar als eigen regel melden.
        $scanVoortgang = haalScanVoortgangUitItems($items);
        $vertrouwd     = $alleVertrouwdeHashes[$site['id']] ?? [];
        $nietVertrouwd = 0;

        foreach ($items as $item) {
            if (!isset($vertrouwd[$item['hash']])) {
                $nietVertrouwd++;
            }
        }

        if ($nietVertrouwd > 0) {
            $regels[] = "Beveiliging - Verdachte bestand(en): $nietVertrouwd";
        }
        if ($scanVoortgang !== null) {
            $regels[] = "Beveiliging - " . scanVoortgangTekst($scanVoortgang) . " (niet alle bestanden gecontroleerd)";
        }
        // Sinds 1.43: scanscript kon niet gestart worden - het beveiligingsresultaat hierboven is dan niet vers.
        if (!empty($site['scan_start_fout'])) {
            $kort = preg_match('/\(HTTP (\d+)\)/', $site['scan_start_fout'], $m) ? "HTTP {$m[1]}" : 'fout';
            $sinds = !empty($site['scan_start_fout_sinds']) ? ' sinds ' . date('d-m-Y H:i', strtotime($site['scan_start_fout_sinds'])) : '';
            $regels[] = "Beveiliging - Scan kon niet gestart worden ($kort)$sinds, resultaat is van een eerdere scan";
        } elseif (!empty($site['scan_aankomst_fout'])) {
            // Sinds 1.47: scan wel gestart, maar het resultaat kwam niet bij de monitor aan.
            $sinds = !empty($site['scan_aankomst_fout_sinds']) ? ' sinds ' . date('d-m-Y H:i', strtotime($site['scan_aankomst_fout_sinds'])) : '';
            $regels[] = "Beveiliging - Scanresultaat niet aangekomen$sinds (" . $site['scan_aankomst_fout'] . "), resultaat is van een eerdere scan";
        }
    }

    if (!empty($regels)) {
        $meldingenPerSite[$site['domein']] = $regels;
    }
}

if (empty($meldingenPerSite)) {
    echo "Geen meldingen op basis van de huidige instellingen - er is geen e-mail verstuurd.\n";
    exit;
}

$naar       = haalInstelling($pdo, 'notificatie_email', '');
$monitorUrl = rtrim(haalInstelling($pdo, 'monitor_basis_url', ''), '/');

if ($naar === '') {
    echo "Waarschuwing: geen notificatie-e-mailadres ingesteld bij Configuratie - er is niets verstuurd.\n";
    exit;
}

$aantalSites = count($meldingenPerSite);
$onderwerp   = "⚠️ $aantalSites site(s) met een melding in monitor";

/**
 * Bouwt, net als op de monitorpagina zelf, de adminpad-URL op basis van het
 * (versleutelde) admin_pad-veld van de site - met "administrator" als
 * terugval als er niets is ingevuld.
 */
function bouwAdminUrl(array $site): string
{
    $adminPad = trim(ontsleutelWaarde($site['admin_pad'] ?? ''), '/');
    if ($adminPad === '') {
        $adminPad = 'administrator';
    }
    return bepaalSiteUrl($site, $adminPad);
}

// $sites is al eerder in dit script opgehaald (met SELECT *), dus favicon_url
// en admin_pad staan er al in - alleen even koppelen op domeinnaam.
$sitesPerDomein = [];
foreach ($sites as $site) {
    $sitesPerDomein[$site['domein']] = $site;
}

$regelsHtml = '';
foreach ($meldingenPerSite as $domein => $regels) {
    $site = $sitesPerDomein[$domein] ?? ['domein' => $domein];
    $faviconUrl = !empty($site['favicon_url']) ? $site['favicon_url'] : 'https://www.joomla.org/favicon.ico';
    $adminUrl   = bouwAdminUrl($site);
    $websiteUrl = bepaalSiteUrl($site) . '/';

    $puntenHtml = '';
    foreach ($regels as $regel) {
        // Sinds 1.43 kan een regel een link naar de backend van de site hebben: [tekst, url, linktekst].
        if (is_array($regel)) {
            [$tekst, $url, $linkTekst] = $regel;
            $puntenHtml .= '<li style="margin: 0 0 4px 0; color: #333333;">' . htmlspecialchars($tekst)
                . ' - <a href="' . htmlspecialchars($url) . '" style="color: #1f6fa8;">' . htmlspecialchars($linkTekst) . '</a></li>';
        } else {
            $puntenHtml .= '<li style="margin: 0 0 4px 0; color: #333333;">' . htmlspecialchars($regel) . '</li>';
        }
    }

    $regelsHtml .= '
    <tr>
        <td style="padding: 14px 0; border-bottom: 1px solid #e5e5e5;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="vertical-align: middle; padding-right: 8px;">
                        <a href="' . htmlspecialchars($websiteUrl) . '" style="text-decoration: none;">
                            <img src="' . htmlspecialchars($faviconUrl) . '" width="20" height="20" alt="" style="display: block; border: 0; border-radius: 3px;">
                        </a>
                    </td>
                    <td style="vertical-align: middle;">
                        <a href="' . htmlspecialchars($adminUrl) . '" style="color: #1f6fa8; font-weight: bold; font-size: 15px; text-decoration: none;">' . htmlspecialchars($domein) . '</a>' . ((($site['categorie'] ?? 'eigen') === 'anderen') ? ' <span style="color: #888888; font-size: 12px;">(anderen)</span>' : '') . '
                    </td>
                </tr>
            </table>
            <ul style="margin: 8px 0 0 0; padding-left: 20px; font-size: 13px;">' . $puntenHtml . '</ul>
        </td>
    </tr>';
}

$inhoud = '<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin: 0; padding: 0; background: #f5f5f5; font-family: Arial, sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background: #f5f5f5; padding: 20px 0;">
<tr>
<td align="center">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="background: #ffffff; border-radius: 8px; overflow: hidden;">
        <tr>
            <td style="background: #333333; color: #ffffff; padding: 16px 24px; font-size: 16px; font-weight: bold;">
                ⚠️ ' . $aantalSites . ' site(s) met een melding
            </td>
        </tr>
        <tr>
            <td style="padding: 0 24px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $regelsHtml . '
                </table>
            </td>
        </tr>
        <tr>
            <td style="padding: 20px 24px; font-size: 12px; color: #888888;">
                <a href="' . htmlspecialchars($monitorUrl) . '/index.php" style="color: #1f6fa8;">Bekijk de volledige monitor</a>
            </td>
        </tr>
    </table>
</td>
</tr>
</table>
</body>
</html>';

$afzenderNaam = trim($instellingen['email_afzendernaam'] ?? '');
if ($afzenderNaam === '') {
    $afzenderNaam = 'Mijn Websites Monitor';
}

$headers  = "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: text/html; charset=utf-8\r\n";
$headers .= "Content-Transfer-Encoding: 8bit\r\n";
// Niet-ASCII-tekens (bijv. accenten) moeten volgens de mailstandaard
// gecodeerd worden in de header - mb_encode_mimeheader doet dat, en
// laat platte ASCII-namen gewoon ongewijzigd.
$afzenderNaamGecodeerd = mb_encode_mimeheader($afzenderNaam, 'UTF-8', 'B');
$headers .= "From: $afzenderNaamGecodeerd <$naar>\r\n";

// Het onderwerp bevat een emoji (⚠️) en moet daarom, net als de
// afzendernaam hierboven, RFC 2047-gecodeerd worden - anders wordt de
// mail door spamfilters gemarkeerd (SUBJECT_NEEDS_ENCODING).
$onderwerpGecodeerd = mb_encode_mimeheader($onderwerp, 'UTF-8', 'B');

mail($naar, $onderwerpGecodeerd, $inhoud, $headers);

echo "OK: e-mail verstuurd naar $naar voor $aantalSites site(s).\n";