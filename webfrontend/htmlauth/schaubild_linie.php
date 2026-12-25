<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
$bm_bild_ort = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
if (!function_exists('bm_config')) { require_once $bm_bild_ort . '/bm_lib.php'; }
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }
if (!function_exists('bm_ansicht_ort')) { require_once $bm_bild_ort . '/bm_ansicht.php'; }

if (!function_exists('bm_schaubild')) {

function bm_schaubild_adresse($aktion, $nr, $mehr, array $c)
{
    return !is_string($c['aktionstoken']) || trim($c['aktionstoken']) === '' ? ''
        : 'http://' . bm_hostname() . '/plugins/' . bm_paths()['plugin'] . '/index.php?token=' . rawurlencode($c['aktionstoken']) . '&aktion=' . $aktion . '&geraet=' . (int) $nr . $mehr . '&von=loxone';
}

/** Nimmt dieser Speicher ueberhaupt Schreibbefehle an? */
function bm_schaubild_steuerbar(array $g)
{
    $p = bm_profil($g['profil']);
    return $g['transport'] !== 'pylontech_rs485' && is_array($p) && empty($p['steuerung_gesperrt']) && !empty($p['steuerung']['laden']['schritte']);
}

function bm_schaubild_drift(array $p)
{
    $d = array_filter($p[10], 'is_numeric');
    return $d ? max($d) : $p[3];
}

/** Je Zelle der Abstand zum Mittel; bei sehr vielen Zellen je Modul die am weitesten entfernte. */
function bm_schaubild_zellen(array $kw, $schwelle, array $L)
{
    $aus = array();
    $eng = $kw['n'] > 160;
    foreach ($kw['module'] as $m => $md) {
        $weit = null;
        foreach ($md['zellen'] as $z => $mv) {
            $d = $mv - $kw['mittel'];
            $ort = array($md['turm'], $m, $z);
            $b = array('name' => $eng || $z === array_keys($md['zellen'])[0] ? bm_ansicht_modulname($md['turm'], $m, $kw['mehrere']) : (string) $z, 'text' => bm_ansicht_ort($ort, $kw['mehrere']) . ' (' . schaubild_mit($mv, array('einheit' => 'mV'), $L) . ')',
                'wert' => round($d, 1), 'art' => abs($d) > $schwelle / 2 ? 'schlecht' : (abs($d) > $schwelle / 4 ? 'warn' : 'gut'), 'jetzt' => $ort === $kw['min_ort']);
            if (!$eng) { $aus[] = $b; }
            elseif ($weit === null || $b['jetzt'] || (!$weit['jetzt'] && abs($b['wert']) > abs($weit['wert']))) { $weit = $b; }
        }
        if ($weit !== null) { $aus[] = $weit; }
    }
    return $aus;
}

function bm_schaubild()
{
    $vor = bm_nur_lesen();
    bm_nur_lesen(true);
    try { return bm_schaubild_bauen(); } finally { bm_nur_lesen($vor); }
}

function bm_schaubild_bauen()
{
    $L = bm_schaubild_linie();
    $c = bm_config();
    $l = bm_loxone();
    $werte = bm_werte();
    $stand = isset($l['ts']) && (int) $l['ts'] > 0 ? (int) $l['ts'] : null;
    $bis = time();
    $von = $bis - 86400;
    $schwelle = (int) $c['drift_warnung'];
    $luecke = max(600, 4 * (int) $c['intervall']);
    $geraete = bm_geraete();
    $ringe = array();
    $zellen = array();
    $spannung = array();
    $drift = array();
    $soc = array();
    $karten = array();
    $regler = array();
    foreach ($geraete as $nr => $g) {
        $e = isset($werte[$nr]) && is_array($werte[$nr]) ? $werte[$nr] : array();
        $z = function ($k) use ($e) { return isset($e[$k]) && is_numeric($e[$k]) ? $e[$k] + 0 : null; };
        $ok = !empty($e['ok']);
        $p = $z('PBAT');
        $lage = !$e ? bm_t('BILD.OHNE') : (!$ok ? bm_t('BILD.STILL') : ($p === null ? '' : ($p > 20 ? sprintf(bm_t('BILD.LAEDT'), schaubild_mit($p, array('einheit' => 'W'), $L)) : ($p < -20 ? sprintf(bm_t('BILD.ENTLAEDT'), schaubild_mit(-$p, array('einheit' => 'W'), $L)) : bm_t('BILD.RUHT')))));
        $dl = bm_drift_lage($e, $schwelle);
        $kw = bm_zellen_kennwerte(isset($e['module']) ? $e['module'] : array(), isset($e['tuerme']) ? $e['tuerme'] : array(), isset($e['tuerme_n']) ? $e['tuerme_n'] : 0);
        if ($e) {
            $s = $z('SOC');
            $ringe[] = array('name' => $g['name'], 'wert' => $s, 'einheit' => '%', 'min' => 0, 'max' => 100, 'unter' => $lage, 'art' => $s === null || !$ok ? 'grau' : ($s <= (int) $c['soc_min'] ? 'warn' : 'gut'),
                'marken' => array(array('name' => bm_t('BILD.SOC_MIN'), 'wert' => (int) $c['soc_min']), array('name' => bm_t('BILD.SOC_MAX'), 'wert' => (int) $c['soc_max'])));
            if ($dl['mv'] !== null) {
                $ringe[] = array('name' => sprintf(bm_t('BILD.DRIFT_VON'), $g['name']), 'wert' => $dl['mv'], 'einheit' => 'mV', 'min' => 0, 'max' => max(2 * $schwelle, 1.2 * $dl['mv']), 'unter' => $dl['ueber'] ? bm_t('BILD.UEBER') : bm_t('BILD.UNTER'),
                    'art' => $dl['ueber'] ? 'schlecht' : ($dl['mv'] > $schwelle / 2 ? 'warn' : 'gut'), 'marken' => array(array('name' => bm_t('BILD.WARNUNG'), 'wert' => $schwelle)));
            }
        }
        if ($kw['n'] > 0 && count($zellen) < 4) {
            $zellen[] = array('art' => 'balken', 'id' => 'zellen_' . $nr, 'titel' => sprintf(bm_t('BILD.T_ZELLEN'), $g['name']), 'einheit' => 'mV', 'stellen' => 1,
                'text' => sprintf(bm_t('BILD.X_ZELLEN'), bm_ansicht_ort($kw['min_ort'], $kw['mehrere']), schaubild_mit($kw['min'], array('einheit' => 'mV'), $L), schaubild_mit($kw['mittel'] - $kw['min'], array('einheit' => 'mV', 'stellen' => 1), $L), schaubild_mit($kw['mittel'], array('einheit' => 'mV'), $L)),
                'balken' => bm_schaubild_zellen($kw, $schwelle, $L));
        }
        $v = bm_verlauf_spanne($nr, $von, $bis);
        $d = array();
        $q = array();
        $u = array(array(), array(), array());
        foreach ($v as $x) {
            $q[] = array($x[0], $x[1]);
            $d[] = array($x[0], bm_schaubild_drift($x));
            foreach (array(7, 8, 9) as $i => $k) { $u[$i][] = array($x[0], $x[$k]); }
        }
        if ($q) { $soc[] = array('name' => $g['name'], 'punkte' => $q); }
        if (array_filter(array_column($d, 1), 'is_numeric')) { $drift[] = array('name' => $g['name'], 'punkte' => $d); }
        if (count($spannung) < 2 && array_filter(array_column($u[0], 1), 'is_numeric')) {
            $r = array();
            foreach (array('BILD.NIEDRIG', 'BILD.MITTEL', 'BILD.HOCH') as $i => $k) { if (array_filter(array_column($u[$i], 1), 'is_numeric')) { $r[] = array('name' => bm_t($k), 'punkte' => $u[$i]); } }
            $spannung[] = array('art' => 'verlauf', 'id' => 'spannung_' . $nr, 'titel' => sprintf(bm_t('BILD.T_SPANNUNG'), $g['name']), 'einheit' => 'mV', 'von' => $von, 'bis' => $bis, 'luecke' => $luecke, 'reihen' => $r);
        }

        $neu = array();
        if (bm_schaubild_steuerbar($g)) {
            $b = $nr > 1 ? $nr . '/' : '';
            if (count($geraete) <= 2) {
                foreach (array('laden' => 'max_laden', 'entladen' => 'max_entladen') as $a => $k) {
                    $hoch = (int) $g[$k] > 0 ? (int) $g[$k] : 30000;
                    $neu[] = array('id' => $a . '_' . $nr, 'name' => bm_t('BEFEHL.K_' . strtoupper($a)), 'befehl' => $b . $a, 'min' => 0, 'max' => $hoch, 'anfang' => min(500, $hoch), 'schritt' => $hoch > 10000 ? 100 : 50, 'einheit' => 'W', 'rueckmeldung' => false,
                        'hilfe' => sprintf(bm_t('BILD.H_ZWANG'), (int) $c['totmann']), 'frage' => sprintf(bm_t($a === 'laden' ? 'BILD.F_LADEN' : 'BILD.F_ENTLADEN'), $g['name']), 'http' => bm_schaubild_adresse($a, $nr, '&watt={w}', $c));
                }
                $neu[] = array('id' => 'sperren_' . $nr, 'name' => bm_t('BEFEHL.K_SPERREN'), 'befehl' => $b . 'sperren', 'rueckmeldung' => false, 'frage' => sprintf(bm_t('BILD.F_SPERREN'), $g['name']), 'http' => bm_schaubild_adresse('sperren', $nr, '', $c));
            }
            $neu[] = array('id' => 'automatik_' . $nr, 'name' => bm_t('BEFEHL.K_AUTOMATIK'), 'befehl' => $b . 'automatik', 'rueckmeldung' => false, 'http' => bm_schaubild_adresse('automatik', $nr, '', $c));
        }
        $karte = array();
        foreach (array('SOH' => array('%', 0), 'TMAX' => array('°C', 1), 'ZYKLEN' => array('', 0), 'RESTKWH' => array('kWh', 1)) as $k => $f) { if ($z($k) !== null) { $karte[] = array(bm_t('BILD.K_' . $k), schaubild_mit($z($k), array('einheit' => $f[0], 'stellen' => $f[1]), $L)); } }
        if ($kw['min_ort'] !== null) { $karte[] = array(bm_t('BILD.SCHWACH'), bm_ansicht_ort($kw['min_ort'], $kw['mehrere'])); }
        $karten[] = array('name' => $g['name'], 'text' => $lage, 'lage' => !$e ? 'weg' : (!$ok ? 'fehler' : ($z('ALARM') ? 'warn' : ($p !== null && abs($p) > 20 ? 'an' : 'aus'))), 'werte' => $karte, 'regler' => array_column($neu, 'id'));
        $regler = array_merge($regler, $neu);
    }
    $regler[] = array('id' => 'abruf', 'name' => bm_t('BEFEHL.K_ABRUF'), 'befehl' => 'abruf', 'rueckmeldung' => false, 'http' => bm_schaubild_adresse('abruf', 1, '', $c));
    foreach (array('soc_min' => '%', 'soc_max' => '%', 'drift_warnung' => 'mV') as $k => $e) {
        $gr = bm_wert_grenzen()[$k];
        $regler[] = array('id' => $k, 'name' => bm_t('BILD.R_' . strtoupper($k)), 'einstellung' => true, 'art' => 'ganz', 'min' => $gr[0], 'max' => $e === 'mV' ? min($gr[1], max(300, 2 * $schwelle)) : $gr[1], 'einheit' => $e, 'wert' => (int) $c[$k], 'hilfe' => bm_t('BILD.H_' . strtoupper($k)));
    }

    return array('stand' => $stand, 'alt_ab' => bm_ok_grenze($c), 'regler' => $regler, 'teile' => array_merge(
        array(array('art' => 'ring', 'id' => 'stand', 'titel' => bm_t('BILD.T_RING'), 'ringe' => $ringe, 'leer' => bm_t('BILD.LEER'))),
        $zellen ? $zellen : array(array('art' => 'balken', 'id' => 'zellen', 'titel' => bm_t('BILD.T_ZELLEN_LEER'), 'balken' => array(), 'leer' => bm_t('BILD.LEER_ZELLEN'))),
        array(array('art' => 'verlauf', 'id' => 'drift', 'titel' => bm_t('BILD.T_DRIFT'), 'text' => bm_t('BILD.X_DRIFT'), 'einheit' => 'mV', 'min' => 0, 'von' => $von, 'bis' => $bis, 'luecke' => $luecke, 'reihen' => $drift, 'leer' => bm_t('BILD.LEER_VERLAUF'),
            'linien' => array(array('name' => bm_t('BILD.WARNUNG'), 'wert' => $schwelle, 'art' => 'warn', 'regler' => 'drift_warnung')))),
        $spannung,
        array(array('art' => 'verlauf', 'id' => 'soc', 'titel' => bm_t('BILD.T_SOC'), 'einheit' => '%', 'min' => 0, 'max' => 100, 'von' => $von, 'bis' => $bis, 'luecke' => $luecke, 'reihen' => $soc, 'leer' => bm_t('BILD.LEER_VERLAUF'),
                'linien' => array(array('name' => bm_t('BILD.SOC_MIN'), 'wert' => (int) $c['soc_min'], 'art' => 'warn', 'regler' => 'soc_min'), array('name' => bm_t('BILD.SOC_MAX'), 'wert' => (int) $c['soc_max'], 'art' => 'warn', 'regler' => 'soc_max'))),
            array('art' => 'karten', 'id' => 'speicher', 'titel' => bm_t('BILD.T_KARTEN'), 'karten' => $karten, 'leer' => bm_t('BILD.LEER')))));
}

function bm_schaubild_speichern($block)
{
    $c = bm_config();
    $c['schaubild'] = $block;
    return bm_config_speichern($c) ? true : sprintf(strip_tags(bm_t('EINST.FEHLER_SPEICHERN')), basename(bm_paths()['config']));
}

function bm_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('soc_min', 'soc_max', 'drift_warnung'), true)) { return sprintf(bm_t('EINST.FEHLER_ZAHL'), $id); }
    $g = bm_wert_pruefen($id, $wert);
    if ($g !== '') { return $g; }
    $c = bm_config();
    $c[$id] = (int) $wert;
    if ((int) $c['soc_min'] >= (int) $c['soc_max']) { return bm_t('EINST.FEHLER_SOC_FENSTER'); }
    if (!bm_config_speichern($c)) { return sprintf(strip_tags(bm_t('EINST.FEHLER_SPEICHERN')), basename(bm_paths()['config'])); }
    bm_log('Schaubild: ' . $id . ' auf ' . (int) $wert . ' gestellt.');
    return true;
}

function bm_schaubild_befehle()
{
    $f = dirname(__DIR__, 2) . '/bin/befehle_zuordnung.php';
    $p = bm_paths();
    if (basename(dirname(__DIR__)) === 'plugins') { $f = $p['home'] . '/bin/plugins/' . $p['plugin'] . '/befehle_zuordnung.php'; }
    if (!is_file($f)) { return array(); }
    $z = require $f;
    $tun = function ($a, $nr) {
        return function ($w, $t) use ($a, $nr) {
            return bm_befehl_quittung(bm_befehl_annehmen(array('aktion' => $a, 'geraet' => $nr) + ($a === 'laden' || $a === 'entladen' ? array('watt' => (string) (int) $w) : array()), 'schaubild', 'web'));
        };
    };
    foreach (bm_geraete() as $nr => $g) {
        foreach (array('laden', 'entladen', 'sperren', 'automatik') as $a) { $z['befehle'][($nr > 1 ? $nr . '/' : '') . $a] = array('tun' => $tun($a, $nr)) + $z['befehle'][$a]; }
    }
    $z['befehle']['abruf']['tun'] = $tun('abruf', 1);
    return $z;
}

/** Dieselben Grenzen, die der Dienst vor dem Schreiben prueft, als Satz. */
function bm_schaubild_sperre($befehl, $wert)
{
    $vor = bm_nur_lesen();
    bm_nur_lesen(true);
    try {
        list($nr, $a) = strpos($befehl, '/') === false ? array(1, $befehl) : explode('/', $befehl, 2);
        $c = bm_config();
        $watt = $a === 'laden' || $a === 'entladen' ? (int) $wert : 0;
        $setzt = $a === 'sperren' || $watt > 0;
        $g = $a === 'abruf' ? array() : bm_geraet($nr);
        $s = array();
        if ($g === null) { return sprintf(bm_t('DIENST.GERAET_UNBEKANNT'), (int) $nr); }
        if ($setzt) {
            if (empty($c['steuerung_ein'])) { $s[] = bm_t('DIENST.STEUERUNG_GLOBAL_AUS'); }
            if (empty($g['schreiben'])) { $s[] = sprintf(bm_t('DIENST.STEUERUNG_GERAET_AUS'), $g['name']); }
            list($aktiv, $erlaubt) = bm_wache_sperre_urteil(bm_wache_einstellungen($c), 'schaubild', bm_wache_absender(), bm_wache_rolle('schaubild', false));
            if ($aktiv && !$erlaubt) { $s[] = bm_t('BILD.S_WACHE'); }
        }
        if ($watt > 0) {
            $grenze = (int) $g[$a === 'laden' ? 'max_laden' : 'max_entladen'];
            if ($grenze > 0 && $watt > $grenze) { $s[] = sprintf(bm_t('DIENST.WATT_ZU_GROSS'), $watt, $grenze, $g['name']); }
            $werte = bm_werte();
            $e = isset($werte[(int) $nr]) && is_array($werte[(int) $nr]) ? $werte[(int) $nr] : array();
            $soc = isset($e['SOC']) && is_numeric($e['SOC']) ? $e['SOC'] : null;
            if ($soc !== null && $a === 'laden' && $soc >= (int) $c['soc_max']) { $s[] = sprintf(bm_t('DIENST.SOC_ZU_HOCH'), $soc, (int) $c['soc_max']); }
            if ($soc !== null && $a === 'entladen' && $soc <= (int) $c['soc_min']) { $s[] = sprintf(bm_t('DIENST.SOC_ZU_NIEDRIG'), $soc, (int) $c['soc_min']); }
            list($code, $satz) = bm_temp_schutz($a, $e, $c, bm_temp_frisch($e, $c));
            if ($code !== '') { $s[] = $satz; }
        }
        if (bm_dienst_pid() === 0) { $s[] = bm_t('TEST.M_DIENST_LAEUFT_NICHT'); }
        return trim(strip_tags(implode(' ', $s)));
    } finally { bm_nur_lesen($vor); }
}

function bm_schaubild_linie()
{
    return array(
        't' => 'bm_t',
        'titel' => 'Batterie-Heimspeicher (BMS)',
        'bild' => 'bm_schaubild',
        'cfg' => 'bm_config',
        'speichern' => 'bm_schaubild_speichern',
        'einstellen' => 'bm_schaubild_einstellen',
        'befehle' => 'bm_schaubild_befehle',
        'sperre' => 'bm_schaubild_sperre',
    );
}

}
return bm_schaubild_linie();
