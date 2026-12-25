<?php
/**
 * Batterie-Heimspeicher (BMS) - Speicheransicht ohne LoxBerry-Anmeldung, nur lesend.
 *
 *   /plugins/<ordner>/ansicht.php?token=<ANSICHTSTOKEN>[&nr=N][&zeitraum=6h|24h|3t|7t][&aktualisieren=0|30..3600][&lang=de|en]
 *
 * Fuer den Webseitenbaustein der Loxone App. Ab Werk aus (ansicht_ein); eigenes Token (ansicht_token), nicht das
 * Aktionstoken. Legt nichts an und schreibt nichts; nur ein abgewiesener Aufruf bei eingeschalteter Seite kommt
 * gebremst ins Protokoll, und nur, wenn Daten- und Protokollordner schon bestehen.
 */
require_once __DIR__ . '/eingaben.php';
eingaben_pruefen();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
require_once __DIR__ . '/bm_lib.php';
bm_nur_lesen(true);
require_once __DIR__ . '/bm_ansicht.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function bm_as_get($name)
{
    return (isset($_GET[$name]) && is_string($_GET[$name])) ? $_GET[$name] : null;
}

function bm_as_log($grund)
{
    $p = bm_paths();
    if (!is_dir($p['datadir']) || !is_dir($p['logdir'])) {
        return;
    }
    $von = isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/[^0-9a-fA-F:.]/', '', (string) $_SERVER['REMOTE_ADDR']) : '';
    bm_log_gebremst('as_' . $grund . '_' . $von,
        'Speicheransicht: Aufruf von ' . ($von === '' ? '?' : $von) . ' abgewiesen - ' . $grund, 3600);
}

function bm_as_kopf($titel, $sekunden)
{
    echo "<!DOCTYPE html>\n<html lang=\"" . bm_e(bm_sprache()) . "\">\n<head>\n<meta charset=\"utf-8\">\n"
       . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
       . "<meta name=\"robots\" content=\"noindex, nofollow\">\n";
    if ($sekunden > 0) {
        echo '<meta http-equiv="refresh" content="' . (int) $sekunden . "\">\n";
    }
    echo '<title>' . bm_e($titel) . "</title>\n";
    ?>
<style>
body { margin: 0; padding: 8px; background: #fff; }
.sm-wrap { max-width: 980px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap, .sm-wrap *, .sm-tabs, .sm-tabs * { text-shadow: none !important; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; }
.sm-hilfe { font-size: 0.85em; color: #555; margin: 4px 0 0; max-width: 640px; }
.sm-tbl { border-collapse: collapse; width: 100%; margin: 8px 0; font-size: 0.9em; }
.sm-tbl th, .sm-tbl td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
.sm-tbl th { background: #eef3e6; font-weight: 600; }
.sm-breit { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; }
.sm-breit .sm-tbl { margin: 0; min-width: 760px; }
.sm-kacheln { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0; }
.sm-kachel { border: 1px solid #ddd; border-radius: 10px; padding: 10px 14px; min-width: 130px; }
.sm-kachel b { display: block; font-size: 1.35em; color: #33691e; }
.sm-hinweis { border: 1px solid #cfe3b0; background: #f2f8ea; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
</style>
</head>
<body>
<?php
}

function bm_as_abweisen($code, $schluessel)
{
    http_response_code($code);
    bm_as_kopf('Batterie-Heimspeicher (BMS)', 0);
    echo '<div class="sm-wrap"><div class="sm-warnung"><p lang="de">' . bm_e(bm_t('ANSICHTSEITE.' . $schluessel, 'de'))
       . '</p><p lang="en">' . bm_e(bm_t('ANSICHTSEITE.' . $schluessel, 'en')) . "</p></div></div>\n</body>\n</html>\n";
    exit;
}

$bm_lang = bm_as_get('lang');
if ($bm_lang === 'de' || $bm_lang === 'en') {
    bm_sprache($bm_lang);
} elseif (bm_paths()['home'] !== '') {
    $bm_gen = bm_json_lesen(bm_paths()['home'] . '/config/system/general.json');
    if (isset($bm_gen['Base']['Lang']) && is_string($bm_gen['Base']['Lang'])) {
        bm_sprache(strtolower(substr($bm_gen['Base']['Lang'], 0, 2)) === 'de' ? 'de' : 'en');
    }
    unset($bm_gen);
}

$bm_cfg = bm_config();
if (!bm_ansicht_an($bm_cfg)) {
    bm_as_abweisen(403, 'AB_AUS');
}
$bm_soll = (isset($bm_cfg['ansicht_token']) && is_string($bm_cfg['ansicht_token'])
            && bm_token_gueltig($bm_cfg['ansicht_token'])) ? $bm_cfg['ansicht_token'] : '';
if ($bm_soll === '') {
    bm_as_log('kein_token_eingerichtet');
    bm_as_abweisen(403, 'AB_TOKEN');
}
$bm_ist = bm_as_get('token');
if ($bm_ist === null || $bm_ist === '') {
    bm_as_log('token_fehlt');
    bm_as_abweisen(403, 'AB_TOKEN');
}
if (!hash_equals($bm_soll, $bm_ist)) {
    bm_as_log('token_falsch');
    bm_as_abweisen(403, 'AB_TOKEN');
}

$bm_nur = null;
if (isset($_GET['nr'])) {
    $bm_nr_roh = bm_as_get('nr');
    if ($bm_nr_roh === null || !preg_match('/^[0-9]{1,2}\z/', $bm_nr_roh)) {
        bm_as_abweisen(400, 'AB_NR');
    }
    $bm_nur = (int) $bm_nr_roh;
}

$bm_hinweise = array();
$bm_sek = 60;
if (isset($_GET['aktualisieren'])) {
    $bm_ak = bm_as_get('aktualisieren');
    if ($bm_ak === '0') {
        $bm_sek = 0;
    } elseif ($bm_ak !== null && preg_match('/^[0-9]{2,4}\z/', $bm_ak) && (int) $bm_ak >= 30 && (int) $bm_ak <= 3600) {
        $bm_sek = (int) $bm_ak;
    } else {
        $bm_hinweise[] = bm_t('ANSICHTSEITE.AKT_UNBEKANNT');
    }
}

$bm_werte = bm_werte();
if ($bm_nur !== null) {
    if (!isset($bm_werte[$bm_nur]) && !isset($bm_werte[(string) $bm_nur])) {
        bm_as_abweisen(404, 'AB_SPEICHER');
    }
    $bm_werte = array($bm_nur => isset($bm_werte[$bm_nur]) ? $bm_werte[$bm_nur] : $bm_werte[(string) $bm_nur]);
}

list($bm_az, $bm_az_hinweis) = bm_ansicht_zeitraum(isset($_GET['zeitraum']) ? $_GET['zeitraum'] : null,
    (int) $bm_cfg['verlauf_tage']);
if ($bm_az_hinweis !== '') {
    $bm_hinweise[] = $bm_az_hinweis;
}

bm_as_kopf(bm_t('ANSICHT.H_TITEL'), $bm_sek);
?>
<div class="sm-wrap" data-bm-ansicht="1">
<h2><?= bm_e(bm_t('ANSICHT.H_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bm_e(sprintf(bm_t('ANSICHTSEITE.STAND'), date('d.m.Y H:i:s'))) ?>
<?= bm_e($bm_sek > 0 ? sprintf(bm_t('ANSICHTSEITE.AKT_AN'), $bm_sek) : bm_t('ANSICHTSEITE.AKT_AUS')) ?></p>
<?php foreach ($bm_hinweise as $bm_h) { ?>
<div class="sm-warnung"><?= bm_e($bm_h) ?></div>
<?php } ?>
<?php if (!$bm_werte) { ?>
<p class="sm-hilfe"><?= bm_e(bm_t('ANSICHT.KEIN_ABBILD')) ?></p>
<?php } ?>
<?php foreach ($bm_werte as $bm_nr => $bm_w) {
    echo bm_ansicht_html((int) $bm_nr, is_array($bm_w) ? $bm_w : array(), $bm_cfg, $bm_az, true);
} ?>
</div>
</body>
</html>
