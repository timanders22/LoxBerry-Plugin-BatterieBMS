<?php
/**
 * Batterie-Heimspeicher (BMS) - Speicheransicht im Reiter Test (0.9.59, Anregung GitHub-Issue #6)
 *
 * Kopfzahlen, Zellbild, Spannungsfenster je Modul, Verlauf und Tabelle aller Module eines Speichers, als SVG und
 * HTML aus dem Abbild (loxone.json) und den Tagesdateien des Verlaufs. Liest nur, schreibt nichts, fragt den
 * Speicher nicht. Seit 0.9.60 unter webfrontend/html/, weil auch ansicht.php (ohne Anmeldung) sie braucht.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit;
}

define('BM_ANSICHT_LUECKE', 900);

/** Zeitraeume: Schluessel => array(Sekunden, mindestens noetige Aufbewahrung in Tagen). */
function bm_ansicht_zeitraeume()
{
    return array('6h' => array(21600, 1), '24h' => array(86400, 1), '3t' => array(259200, 3),
                 '7t' => array(604800, 7));
}

/** Rueckgabe array(Zeitraum, Hinweis). Ein unbekannter oder zu langer Wunsch wird abgewiesen und genannt. */
function bm_ansicht_zeitraum($wunsch, $tage)
{
    $alle = bm_ansicht_zeitraeume();
    if ($wunsch === null) {
        return array('24h', '');
    }
    if (!is_string($wunsch) || !isset($alle[$wunsch])) {
        $zeig = is_string($wunsch) ? substr(preg_replace('/[^\x20-\x7E]/', '?', $wunsch), 0, 20) : '?';
        return array('24h', sprintf(bm_t('ANSICHT.ZEITRAUM_UNBEKANNT'), $zeig));
    }
    if ((int) $tage < $alle[$wunsch][1]) {
        return array('24h', sprintf(bm_t('ANSICHT.ZEITRAUM_ZU_LANG'), bm_t('ANSICHT.Z_' . strtoupper($wunsch)),
            (int) $tage));
    }
    return array($wunsch, '');
}

function bm_ansicht_zahl($v, $nk = 0)
{
    if ($v === null || !is_numeric($v)) {
        return "\xE2\x80\x93";
    }
    $s = number_format((float) $v, (int) $nk, bm_sprache() === 'de' ? ',' : '.', '');
    return preg_match('/^-0([.,]0+)?$/', $s) ? substr($s, 1) : $s;
}

function bm_ansicht_vz($v, $nk = 0)
{
    if ($v === null || !is_numeric($v)) {
        return "\xE2\x80\x93";
    }
    $s = bm_ansicht_zahl($v, $nk);
    return (strpos($s, '-') !== 0 && preg_match('/[1-9]/', $s)) ? '+' . $s : $s;
}

function bm_ansicht_dauer($s)
{
    $s = max(0, (int) $s);
    if ($s < 120) {
        return sprintf(bm_t('ANSICHT.DAUER_S'), $s);
    }
    if ($s < 7200) {
        return sprintf(bm_t('ANSICHT.DAUER_MIN'), (int) round($s / 60));
    }
    if ($s < 172800) {
        return sprintf(bm_t('ANSICHT.DAUER_H'), (int) round($s / 3600));
    }
    return sprintf(bm_t('ANSICHT.DAUER_T'), (int) round($s / 86400));
}

function bm_ansicht_modulname($turm, $m, $mehrere)
{
    if (!$mehrere) {
        return sprintf(bm_t('ANSICHT.KURZ_M'), (int) $m);
    }
    return $turm > 0 ? sprintf(bm_t('ANSICHT.KURZ_TM'), (int) $turm, (int) $m) : sprintf(bm_t('ANSICHT.KURZ_M'), (int) $m);
}

function bm_ansicht_ort($ort, $mehrere)
{
    if (!is_array($ort)) {
        return "\xE2\x80\x93";
    }
    $s = sprintf(bm_t('ANSICHT.ORT_MODUL_ZELLE'), (int) $ort[1], (int) $ort[2]);
    if ($mehrere) {
        $s = ($ort[0] > 0 ? sprintf(bm_t('ANSICHT.ORT_TURM'), (int) $ort[0]) : bm_t('ANSICHT.TURM_UNBEKANNT')) . ', ' . $s;
    }
    return $s;
}

/** Farbe der Abweichung $d (mV) auf der symmetrischen Skala +-$s: darunter orange, daneben hell, darueber grau. */
function bm_ansicht_farbe($d, $s)
{
    $a = ($s > 0) ? max(-1.0, min(1.0, $d / $s)) : 0.0;
    $mitte = array(241, 248, 233);
    $ziel = ($a < 0) ? array(224, 98, 13) : array(84, 110, 122);
    $k = abs($a);
    return sprintf('#%02x%02x%02x', (int) round($mitte[0] + ($ziel[0] - $mitte[0]) * $k),
        (int) round($mitte[1] + ($ziel[1] - $mitte[1]) * $k), (int) round($mitte[2] + ($ziel[2] - $mitte[2]) * $k));
}

function bm_ansicht_stufe($wert, $mindest)
{
    foreach (array(1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000) as $s) {
        if ($s >= $mindest && $s >= $wert) {
            return $s;
        }
    }
    return (int) ceil($wert);
}

/** Achse von $lo bis $hi in runden Schritten: array(unten, oben, schritt). */
function bm_ansicht_achse($lo, $hi, $teile = 4)
{
    if ($hi <= $lo) {
        $hi = $lo + 1;
    }
    $schritt = bm_ansicht_stufe(($hi - $lo) / max(1, $teile), 1);
    return array(floor($lo / $schritt) * $schritt, ceil($hi / $schritt) * $schritt, $schritt);
}

function bm_ansicht_kann_zellen(array $e)
{
    if (isset($e['transport']) && $e['transport'] === 'pylontech_rs485') {
        return true;
    }
    return isset($e['profil']) && bm_profil_kennt_tuerme(bm_profil((string) $e['profil']));
}

function bm_ansicht_kachel($titel, $wert, $hilfe, $klasse = '')
{
    return '<div class="sm-kachel">' . bm_e($titel) . '<b' . ($klasse !== '' ? ' class="' . $klasse . '"' : '')
        . '>' . bm_e($wert) . '</b><span class="sm-hilfe">' . bm_e($hilfe) . '</span></div>';
}

function bm_ansicht_urteil($mv, $schwelle)
{
    if ($mv === null || !is_numeric($mv)) {
        return '';
    }
    return $mv > $schwelle ? 'sm-aus' : 'sm-an';
}

/** Das auffaelligste Modul: groesste Spanne, bei Gleichstand die groessere Abweichung seines Mittels. */
function bm_ansicht_auffaellig(array $kw)
{
    $wahl = null;
    foreach ($kw['module'] as $md) {
        if ($md['n'] < 1) {
            continue;
        }
        $abw = abs($md['mittel'] - $kw['mittel']);
        if ($wahl === null || $md['spanne'] > $wahl['spanne']
            || ($md['spanne'] == $wahl['spanne'] && $abw > abs($wahl['mittel'] - $kw['mittel']))) {
            $wahl = $md;
        }
    }
    return $wahl;
}

function bm_ansicht_kopf(array $e, array $kw, array $cfg, $kann)
{
    $schwelle = max(1, (int) (isset($cfg['drift_warnung']) ? $cfg['drift_warnung'] : 50));
    $tz = isset($e['tuerme_n']) ? (int) $e['tuerme_n'] : 0;
    $f = function ($k) use ($e) {
        return (isset($e[$k]) && is_numeric($e[$k])) ? $e[$k] + 0 : null;
    };
    $h = '<div class="sm-kacheln">';
    $uz = $f('UZDIFF');
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_DRIFT'), $uz === null ? "\xE2\x80\x93" : bm_ansicht_zahl($uz) . ' mV',
        $tz >= 2 ? bm_t('ANSICHT.H_DRIFT_GEMISCHT') : sprintf(bm_t('ANSICHT.H_SCHWELLE'), $schwelle),
        $tz >= 2 ? '' : bm_ansicht_urteil($uz, $schwelle));
    for ($t = 1; $tz >= 2 && $t <= min($tz, BM_TUERME_HOECHSTENS); $t++) {
        $d = (isset($e['tuerme'][$t]['uzdiff']) && is_numeric($e['tuerme'][$t]['uzdiff'])) ? $e['tuerme'][$t]['uzdiff'] : null;
        $h .= bm_ansicht_kachel(sprintf(bm_t('ANSICHT.K_DRIFT_TURM'), $t),
            $d === null ? "\xE2\x80\x93" : bm_ansicht_zahl($d) . ' mV', sprintf(bm_t('ANSICHT.H_SCHWELLE'), $schwelle),
            bm_ansicht_urteil($d, $schwelle));
    }
    $mehr = $kw['mehrere'];
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_HOECHSTE'), $kw['max'] === null ? "\xE2\x80\x93" : bm_ansicht_zahl($kw['max']) . ' mV',
        bm_ansicht_ort($kw['max_ort'], $mehr));
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_NIEDRIGSTE'), $kw['min'] === null ? "\xE2\x80\x93" : bm_ansicht_zahl($kw['min']) . ' mV',
        bm_ansicht_ort($kw['min_ort'], $mehr));
    $au = ($kw['n'] > 0) ? bm_ansicht_auffaellig($kw) : null;
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_AUFFAELLIG'),
        $au === null ? "\xE2\x80\x93" : bm_ansicht_modulname($au['turm'], $au['nr'], $mehr),
        $au === null ? bm_t('ANSICHT.H_KEINE_ZELLEN') : sprintf(bm_t('ANSICHT.H_AUFFAELLIG'), bm_ansicht_zahl($au['spanne']),
            bm_ansicht_vz($au['mittel'] - $kw['mittel'], 1)));
    $soc = $f('SOC');
    $h .= bm_ansicht_kachel(bm_t('ALLG.SOC'), $soc === null ? "\xE2\x80\x93" : bm_ansicht_zahl($soc, 1) . ' %',
        $f('SOH') === null ? '' : bm_t('ALLG.SOH') . ' ' . bm_ansicht_zahl($f('SOH')) . ' %');
    $pb = $f('PBAT');
    $h .= bm_ansicht_kachel(bm_t('ALLG.LEISTUNG'), $pb === null ? "\xE2\x80\x93" : bm_ansicht_zahl($pb) . ' W',
        bm_t('ANSICHT.H_LEISTUNG'));
    $tmin = $f('TMIN');
    $tmax = $f('TMAX');
    $tw = ($tmin === null && $tmax === null) ? "\xE2\x80\x93"
        : (($tmin !== null && $tmax !== null && $tmin != $tmax) ? bm_ansicht_zahl($tmin) . "\xE2\x80\x93" . bm_ansicht_zahl($tmax)
        : bm_ansicht_zahl($tmax !== null ? $tmax : $tmin)) . " \xC2\xB0C";
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_TEMPERATUR'), $tw, bm_t('ANSICHT.H_TEMPERATUR'));
    $ok = isset($e['ok_ts']) ? (int) $e['ok_ts'] : 0;
    $zt = isset($e['zell_ts']) ? (int) $e['zell_ts'] : 0;
    $alt = $ok > 0 ? time() - $ok : -1;
    $hilfe = $ok > 0 ? date('d.m.Y H:i:s', $ok) : bm_t('ALLG.NIE');
    if ($kann) {
        $hilfe .= ' ' . ($zt > 0 ? sprintf(bm_t('ANSICHT.H_ZELLALTER'), bm_ansicht_dauer(time() - $zt))
            : bm_t('ANSICHT.H_ZELLALTER_NIE'));
    }
    $h .= bm_ansicht_kachel(bm_t('ANSICHT.K_ALTER'), $alt < 0 ? "\xE2\x80\x93" : bm_ansicht_dauer($alt), $hilfe,
        $alt < 0 ? '' : ($alt > bm_ok_grenze($cfg) ? 'sm-aus' : 'sm-an'));
    return $h . '</div>';
}

function bm_ansicht_svg_kopf($w, $h)
{
    return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;max-width:' . $w
        . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;border-radius:8px;"'
        . ' xmlns="http://www.w3.org/2000/svg">';
}

function bm_ansicht_text($x, $y, $text, $groesse = 10, $farbe = '#555', $anker = 'start', $zusatz = '')
{
    return '<text x="' . round($x, 1) . '" y="' . round($y, 1) . '" font-size="' . $groesse . '" fill="' . $farbe
        . '" text-anchor="' . $anker . '"' . $zusatz . '>' . bm_e($text) . '</text>';
}

/** Die Zeilen des Zellbilds und des Spannungsfensters: Turmkopf, Modul oder Luecke, in Turm- und Modulfolge. */
function bm_ansicht_zeilen(array $kw)
{
    $zeilen = array();
    foreach ($kw['tuerme'] as $t => $tw) {
        if ($kw['mehrere']) {
            $zeilen[] = array('art' => 'turm', 'turm' => $t, 'tw' => $tw);
        }
        $nummern = $tw['module'];
        sort($nummern);
        $vorige = $kw['mehrere'] ? null : 0;
        foreach ($nummern as $m) {
            if ($vorige !== null) {
                for ($l = $vorige + 1; $l < $m; $l++) {
                    $zeilen[] = array('art' => 'luecke', 'turm' => $t, 'nr' => $l);
                }
            }
            $zeilen[] = array('art' => 'modul', 'turm' => $t, 'md' => $kw['module'][$m]);
            $vorige = $m;
        }
    }
    return $zeilen;
}

function bm_ansicht_zellbild_svg(array $kw, $id)
{
    $abw = 0;
    foreach ($kw['module'] as $md) {
        foreach ($md['zellen'] as $mv) {
            $abw = max($abw, abs($mv - $kw['mittel']));
        }
    }
    $s = bm_ansicht_stufe($abw, 5);
    $ncol = max(1, (int) $kw['zellen_hoechstens']);
    $w = 720;
    $cx = 62;
    $cb = 420;
    $gap = 2;
    $bw = min(32, ($cb - ($ncol - 1) * $gap) / $ncol);
    $rh = 24;
    $bh = 20;
    $sx = $cx + $ncol * ($bw + $gap) + 10;
    $innen = '';
    $y = 8;
    foreach (bm_ansicht_zeilen($kw) as $z) {
        if ($z['art'] === 'turm') {
            $tw = $z['tw'];
            $titel = $z['turm'] > 0 ? sprintf(bm_t('ANSICHT.ORT_TURM'), $z['turm']) : bm_t('ANSICHT.TURM_UNBEKANNT');
            $innen .= bm_ansicht_text(4, $y + 13, $titel . ': ' . sprintf(bm_t('ANSICHT.ZB_TURM'),
                bm_ansicht_zahl($tw['drift']), bm_ansicht_zahl($tw['mittel'], 1)), 10.5, '#33691e', 'start', ' font-weight="700"');
            $y += 20;
            continue;
        }
        $mname = bm_ansicht_modulname($z['turm'], $z['art'] === 'modul' ? $z['md']['nr'] : $z['nr'], $kw['mehrere']);
        $innen .= bm_ansicht_text(4, $y + 14, $mname, 10, '#555');
        if ($z['art'] === 'luecke' || $z['md']['n'] < 1) {
            $innen .= '<rect x="' . $cx . '" y="' . $y . '" width="' . round($ncol * ($bw + $gap) - $gap, 1) . '" height="' . $bh
                . '" fill="#eeeeee" stroke="#cccccc" stroke-dasharray="3 2" rx="2"/>';
            $innen .= bm_ansicht_text($cx + 8, $y + 14, bm_t('ANSICHT.MODUL_OHNE_ZELLEN'), 9.5, '#888');
            $y += $rh;
            continue;
        }
        $md = $z['md'];
        for ($c = 1; $c <= $ncol; $c++) {
            $x = round($cx + ($c - 1) * ($bw + $gap), 1);
            if (!isset($md['zellen'][$c])) {
                $innen .= '<rect x="' . $x . '" y="' . $y . '" width="' . round($bw, 1) . '" height="' . $bh
                    . '" fill="#eeeeee" stroke="#cccccc" stroke-dasharray="2 2" rx="2"><title>'
                    . bm_e($mname . ', ' . sprintf(bm_t('ANSICHT.ZELLE_OHNE_WERT'), $c)) . '</title></rect>';
                continue;
            }
            $mv = $md['zellen'][$c];
            $d = $mv - $kw['mittel'];
            $rand = '';
            if ($c === $md['min_zelle'] && $md['spanne'] > 0) {
                $rand = ' stroke="#b84f0a" stroke-width="2.5"';
            } elseif ($c === $md['max_zelle'] && $md['spanne'] > 0) {
                $rand = ' stroke="#263238" stroke-width="2.5"';
            }
            $innen .= '<rect x="' . $x . '" y="' . $y . '" width="' . round($bw, 1) . '" height="' . $bh . '" fill="'
                . bm_ansicht_farbe($d, $s) . '"' . $rand . ' rx="2"><title>'
                . bm_e($mname . ', ' . sprintf(bm_t('ANSICHT.ZELLE_TITEL'), $c, bm_ansicht_zahl($mv), bm_ansicht_vz($d, 1)))
                . '</title></rect>';
            if ($bw >= 22) {
                $innen .= bm_ansicht_text($x + $bw / 2, $y + 13.5, bm_ansicht_zahl($mv), $bw >= 26 ? 8 : 7,
                    abs($d) / $s > 0.55 ? '#ffffff' : '#333333', 'middle');
            }
        }
        $temp = ($md['tmin'] === null && $md['tmax'] === null) ? "\xE2\x80\x93"
            : (($md['tmin'] !== null && $md['tmax'] !== null && $md['tmin'] != $md['tmax'])
                ? bm_ansicht_zahl($md['tmin']) . "\xE2\x80\x93" . bm_ansicht_zahl($md['tmax'])
                : bm_ansicht_zahl($md['tmax'] !== null ? $md['tmax'] : $md['tmin']));
        $innen .= bm_ansicht_text($sx, $y + 14, sprintf(bm_t('ANSICHT.ZB_MODUL'), bm_ansicht_zahl($md['spanne']),
            bm_ansicht_zahl($md['mittel'], 1), $temp), 9.5, '#444');
        $y += $rh;
    }
    $y += 8;
    $gid = 'bm-skala-' . preg_replace('/[^a-z0-9-]/', '', strtolower((string) $id));
    $innen .= '<defs><linearGradient id="' . $gid . '" x1="0" x2="1" y1="0" y2="0">'
        . '<stop offset="0" stop-color="' . bm_ansicht_farbe(-$s, $s) . '"/>'
        . '<stop offset="0.5" stop-color="' . bm_ansicht_farbe(0, $s) . '"/>'
        . '<stop offset="1" stop-color="' . bm_ansicht_farbe($s, $s) . '"/></linearGradient></defs>';
    $innen .= bm_ansicht_text(4, $y + 11, bm_t('ANSICHT.SKALA'), 9.5, '#555');
    $innen .= '<rect x="' . $cx . '" y="' . $y . '" width="200" height="12" fill="url(#' . $gid . ')" stroke="#cccccc"/>';
    $innen .= bm_ansicht_text($cx, $y + 24, bm_ansicht_vz(-$s) . ' mV', 9, '#555');
    $innen .= bm_ansicht_text($cx + 100, $y + 24, '0', 9, '#555', 'middle');
    $innen .= bm_ansicht_text($cx + 200, $y + 24, bm_ansicht_vz($s) . ' mV', 9, '#555', 'end');
    $innen .= '<rect x="' . ($cx + 230) . '" y="' . $y . '" width="14" height="12" fill="#ffffff" stroke="#b84f0a" stroke-width="2.5"/>';
    $innen .= bm_ansicht_text($cx + 250, $y + 10, bm_t('ANSICHT.MARKE_MIN'), 9.5, '#555');
    $innen .= '<rect x="' . ($cx + 230) . '" y="' . ($y + 16) . '" width="14" height="12" fill="#ffffff" stroke="#263238" stroke-width="2.5"/>';
    $innen .= bm_ansicht_text($cx + 250, $y + 26, bm_t('ANSICHT.MARKE_MAX'), 9.5, '#555');
    $y += 36;
    return bm_ansicht_svg_kopf($w, $y) . $innen . '</svg>';
}

function bm_ansicht_fenster_svg(array $kw)
{
    $pad = max(2, ($kw['max'] - $kw['min']) * 0.08);
    list($lo, $hi, $schritt) = bm_ansicht_achse($kw['min'] - $pad, $kw['max'] + $pad, 5);
    $w = 720;
    $x0 = 62;
    $pw = $w - $x0 - 16;
    $xv = function ($mv) use ($lo, $hi, $x0, $pw) {
        return round($x0 + $pw * ($mv - $lo) / max(1, $hi - $lo), 1);
    };
    $zeilen = bm_ansicht_zeilen($kw);
    $y0 = 20;
    $y = $y0;
    $innen = '';
    foreach ($zeilen as $z) {
        if ($z['art'] === 'turm') {
            $innen .= bm_ansicht_text(4, $y + 11, $z['turm'] > 0 ? sprintf(bm_t('ANSICHT.ORT_TURM'), $z['turm'])
                : bm_t('ANSICHT.TURM_UNBEKANNT'), 10, '#33691e', 'start', ' font-weight="700"');
            $y += 16;
            continue;
        }
        $mname = bm_ansicht_modulname($z['turm'], $z['art'] === 'modul' ? $z['md']['nr'] : $z['nr'], $kw['mehrere']);
        $innen .= bm_ansicht_text(4, $y + 11, $mname, 10, '#555');
        if ($z['art'] === 'luecke' || $z['md']['n'] < 1) {
            $innen .= bm_ansicht_text($x0 + 4, $y + 11, bm_t('ANSICHT.MODUL_OHNE_ZELLEN'), 9, '#888');
            $y += 16;
            continue;
        }
        $md = $z['md'];
        $xa = $xv($md['min']);
        $xb = max($xa + 2, $xv($md['max']));
        $innen .= '<rect x="' . $xa . '" y="' . ($y + 3) . '" width="' . round($xb - $xa, 1) . '" height="9" fill="#cfe3b0"'
            . ' stroke="#6dac20" rx="2"><title>' . bm_e($mname . ': ' . sprintf(bm_t('ANSICHT.FENSTER_TITEL'),
            bm_ansicht_zahl($md['min']), bm_ansicht_zahl($md['max']), bm_ansicht_zahl($md['mittel'], 1))) . '</title></rect>';
        $xm = $xv($md['mittel']);
        $innen .= '<line x1="' . $xm . '" y1="' . ($y + 1) . '" x2="' . $xm . '" y2="' . ($y + 14)
            . '" stroke="#33691e" stroke-width="2"/>';
        $y += 16;
    }
    $gitter = '';
    for ($v = $lo; $v <= $hi + 0.001; $v += $schritt) {
        $x = $xv($v);
        $gitter .= '<line x1="' . $x . '" y1="' . ($y0 - 4) . '" x2="' . $x . '" y2="' . $y . '" stroke="#e5e5e5" stroke-width="1"/>';
        $gitter .= bm_ansicht_text($x, $y0 - 7, bm_ansicht_zahl($v), 9, '#999', 'middle');
    }
    $xs = $xv($kw['mittel']);
    $innen .= '<line x1="' . $xs . '" y1="' . ($y0 - 4) . '" x2="' . $xs . '" y2="' . $y
        . '" stroke="#e0620d" stroke-width="1.5" stroke-dasharray="4 3"/>';
    $y += 6;
    $innen .= '<rect x="' . $x0 . '" y="' . $y . '" width="22" height="9" fill="#cfe3b0" stroke="#6dac20" rx="2"/>';
    $innen .= bm_ansicht_text($x0 + 28, $y + 8, bm_t('ANSICHT.FENSTER_BALKEN'), 9.5, '#555');
    $innen .= '<line x1="' . ($x0 + 250) . '" y1="' . ($y - 1) . '" x2="' . ($x0 + 250) . '" y2="' . ($y + 11)
        . '" stroke="#33691e" stroke-width="2"/>';
    $innen .= bm_ansicht_text($x0 + 258, $y + 8, bm_t('ANSICHT.FENSTER_STRICH'), 9.5, '#555');
    $innen .= '<line x1="' . ($x0 + 420) . '" y1="' . ($y - 1) . '" x2="' . ($x0 + 420) . '" y2="' . ($y + 11)
        . '" stroke="#e0620d" stroke-width="1.5" stroke-dasharray="4 3"/>';
    $innen .= bm_ansicht_text($x0 + 428, $y + 8, sprintf(bm_t('ANSICHT.FENSTER_LINIE'), bm_ansicht_zahl($kw['mittel'], 1)),
        9.5, '#555');
    $y += 18;
    return bm_ansicht_svg_kopf($w, $y) . $gitter . $innen . '</svg>';
}

/**
 * Liniendiagramm ueber die Zeit. $reihen: je array('name', 'farbe', 'punkte' => array(array(ts, wert)), 'dick').
 * $opt: 'achse' => array(unten, oben, schritt) fest, 'einheit', 'schwellen' => array(array(wert, farbe, text)).
 * Zwischen zwei Punkten, die mehr als BM_ANSICHT_LUECKE Sekunden auseinanderliegen, bricht die Linie ab.
 */
function bm_ansicht_linien_svg(array $reihen, $von, $bis, array $opt)
{
    $w = 720;
    $h = isset($opt['hoehe']) ? (int) $opt['hoehe'] : 170;
    $x0 = 48;
    $y0 = 24;
    $pw = $w - $x0 - 12;
    $ph = $h - $y0 - 22;
    $werte = array();
    foreach ($reihen as $r) {
        foreach ($r['punkte'] as $pt) {
            $werte[] = $pt[1];
        }
    }
    $svg = bm_ansicht_svg_kopf($w, $h);
    if (!$werte) {
        return $svg . bm_ansicht_text($x0 + $pw / 2, $y0 + $ph / 2, bm_t('ANSICHT.KEINE_PUNKTE'), 11, '#aaa', 'middle') . '</svg>';
    }
    $schwellen = isset($opt['schwellen']) ? $opt['schwellen'] : array();
    if (isset($opt['achse'])) {
        list($lo, $hi, $schritt) = $opt['achse'];
    } else {
        $alle = $werte;
        foreach ($schwellen as $sw) {
            $alle[] = $sw[0];
        }
        $lo = min($alle);
        $hi = max($alle);
        if (!empty($opt['ab_null'])) {
            $lo = min(0, $lo);
            $hi = $hi * 1.1;
        } else {
            $rand = max(2, ($hi - $lo) * 0.1);
            $lo -= $rand;
            $hi += $rand;
        }
        list($lo, $hi, $schritt) = bm_ansicht_achse($lo, $hi, 4);
    }
    $dt = max(1, $bis - $von);
    $xv = function ($ts) use ($von, $dt, $x0, $pw) {
        return round($x0 + $pw * ($ts - $von) / $dt, 1);
    };
    $yv = function ($v) use ($lo, $hi, $y0, $ph) {
        return round($y0 + $ph - $ph * (max($lo, min($hi, $v)) - $lo) / max(0.000001, $hi - $lo), 1);
    };
    $einheit = isset($opt['einheit']) ? $opt['einheit'] : '';
    for ($v = $lo; $v <= $hi + 0.000001; $v += $schritt) {
        $y = $yv($v);
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . ($x0 + $pw) . '" y2="' . $y . '" stroke="#e5e5e5" stroke-width="1"/>';
        $svg .= bm_ansicht_text($x0 - 5, $y + 3, bm_ansicht_zahl($v) . ($einheit !== '' ? ' ' . $einheit : ''), 9, '#999', 'end');
    }
    $schritt_x = $dt <= 21600 ? 3600 : ($dt <= 86400 ? 10800 : ($dt <= 259200 ? 43200 : 86400));
    $t = mktime(0, 0, 0, (int) date('n', $von), (int) date('j', $von), (int) date('Y', $von));
    for ($i = 0; $i < 200 && $t <= $bis; $i++) {
        if ($t >= $von) {
            $x = $xv($t);
            $mitternacht = date('H:i', $t) === '00:00';
            $svg .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . ($y0 + $ph) . '" stroke="'
                . ($mitternacht ? '#d5d5d5' : '#eeeeee') . '" stroke-width="1"/>';
            $svg .= bm_ansicht_text($x, $h - 7, $mitternacht ? date('d.m.', $t) : date('H:i', $t), 9, '#999', 'middle');
        }
        $t = ($schritt_x === 86400)
            ? mktime(0, 0, 0, (int) date('n', $t), (int) date('j', $t) + 1, (int) date('Y', $t)) : $t + $schritt_x;
    }
    foreach ($schwellen as $sw) {
        if ($sw[0] < $lo || $sw[0] > $hi) {
            continue;
        }
        $y = $yv($sw[0]);
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . ($x0 + $pw) . '" y2="' . $y . '" stroke="' . $sw[1]
            . '" stroke-width="1.5" stroke-dasharray="6 4"/>';
        $svg .= bm_ansicht_text($x0 + $pw - 4, $y - 3, $sw[2], 9, $sw[1], 'end');
    }
    $lx = $x0;
    foreach ($reihen as $r) {
        $teile = array();
        $teil = array();
        $vorher = null;
        foreach ($r['punkte'] as $pt) {
            if ($vorher !== null && $pt[0] - $vorher > BM_ANSICHT_LUECKE) {
                $teile[] = $teil;
                $teil = array();
            }
            $teil[] = $xv($pt[0]) . ',' . $yv($pt[1]);
            $vorher = $pt[0];
        }
        if ($teil) {
            $teile[] = $teil;
        }
        $dick = isset($r['dick']) ? $r['dick'] : 1.8;
        foreach ($teile as $teil) {
            if (count($teil) === 1) {
                $xy = explode(',', $teil[0]);
                $svg .= '<circle cx="' . $xy[0] . '" cy="' . $xy[1] . '" r="2" fill="' . $r['farbe'] . '"/>';
            } else {
                $svg .= '<polyline points="' . implode(' ', $teil) . '" fill="none" stroke="' . $r['farbe']
                    . '" stroke-width="' . $dick . '" stroke-linejoin="round"/>';
            }
        }
        $name = $r['name'] . ($r['punkte'] ? '' : ' (' . bm_t('ANSICHT.REIHE_LEER') . ')');
        $svg .= '<rect x="' . $lx . '" y="9" width="12" height="4" fill="' . $r['farbe'] . '"/>';
        $svg .= bm_ansicht_text($lx + 16, 14, $name, 9.5, '#555');
        $lx += 30 + 5.6 * strlen(preg_replace('/[\x80-\xBF]/', '', (string) $name));
    }
    return $svg . '</svg>';
}

function bm_ansicht_zeitwahl($nr, $zeitraum, $tage, $offen = false)
{
    $teile = array();
    foreach (bm_ansicht_zeitraeume() as $k => $z) {
        $text = bm_t('ANSICHT.Z_' . strtoupper($k));
        if ((int) $tage < $z[1]) {
            $teile[] = '<span style="color:#999;" title="' . bm_e(sprintf(bm_t('ANSICHT.Z_GESPERRT'), $z[1])) . '">'
                . bm_e($text) . '</span>';
        } elseif ($k === $zeitraum) {
            $teile[] = '<b>' . bm_e($text) . '</b>';
        } elseif ($offen) {
            $teile[] = bm_e($text);
        } else {
            $teile[] = '<a href="index.php?form=test&amp;zeitraum=' . bm_e($k) . '#bm-ansicht-' . (int) $nr . '">'
                . bm_e($text) . '</a>';
        }
    }
    return '<div class="sm-hilfe">' . bm_e(bm_t('ANSICHT.ZEITRAUM')) . ' ' . implode(' &middot; ', $teile) . '</div>';
}

function bm_ansicht_verlauf_html($nr, array $e, array $cfg, $zeitraum, $offen = false)
{
    $alle = bm_ansicht_zeitraeume();
    $bis = time();
    $von = $bis - $alle[$zeitraum][0];
    $pkt = bm_verlauf_spanne($nr, $von, $bis);
    $tz = isset($e['tuerme_n']) ? (int) $e['tuerme_n'] : 0;
    $schwelle = max(1, (int) (isset($cfg['drift_warnung']) ? $cfg['drift_warnung'] : 50));
    $farben = array('#546e7a', '#e0620d', '#8e24aa', '#1e88e5', '#6d4c41', '#00897b', '#c0a000', '#d81b60');
    $reihe = function ($i) use ($pkt) {
        $aus = array();
        foreach ($pkt as $pt) {
            $v = is_array($i) ? (isset($pt[10][$i[0]]) ? $pt[10][$i[0]] : null) : $pt[$i];
            if ($v !== null) {
                $aus[] = array($pt[0], $v);
            }
        }
        return $aus;
    };
    $drift = array(array('name' => bm_t('ANSICHT.R_SPEICHER'), 'farbe' => '#33691e', 'punkte' => $reihe(3), 'dick' => 2.2));
    for ($t = 1; $tz >= 2 && $t <= min($tz, BM_TUERME_HOECHSTENS); $t++) {
        $drift[] = array('name' => sprintf(bm_t('ANSICHT.ORT_TURM'), $t), 'farbe' => $farben[($t - 1) % count($farben)],
                         'punkte' => $reihe(array($t)));
    }
    $schwellen = array(array($schwelle, '#b00000', sprintf(bm_t('ANSICHT.L_WARN'), $schwelle)));
    if (!empty($cfg['ausgleich_ein']) && isset($cfg['ausgleich_start_mv'])) {
        $schwellen[] = array((int) $cfg['ausgleich_start_mv'], '#546e7a',
            sprintf(bm_t('ANSICHT.L_AUSGLEICH'), (int) $cfg['ausgleich_start_mv']));
    }
    $h = bm_ansicht_zeitwahl($nr, $zeitraum, isset($cfg['verlauf_tage']) ? (int) $cfg['verlauf_tage'] : 1, $offen);
    $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ANSICHT.V_DRIFT')) . '</b></p>';
    $h .= bm_ansicht_linien_svg($drift, $von, $bis, array('einheit' => 'mV', 'schwellen' => $schwellen, 'ab_null' => 1));
    if ($tz >= 2) {
        $h .= '<div class="sm-hilfe">' . bm_e(bm_t('ANSICHT.V_DRIFT_TUERME')) . '</div>';
    }
    $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ANSICHT.V_ZELLEN')) . '</b></p>';
    $h .= bm_ansicht_linien_svg(array(
        array('name' => bm_t('ANSICHT.R_HOECHSTE'), 'farbe' => '#546e7a', 'punkte' => $reihe(9)),
        array('name' => bm_t('ANSICHT.R_MITTEL'), 'farbe' => '#6dac20', 'punkte' => $reihe(8)),
        array('name' => bm_t('ANSICHT.R_NIEDRIGSTE'), 'farbe' => '#e0620d', 'punkte' => $reihe(7)),
    ), $von, $bis, array('einheit' => 'mV'));
    $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ALLG.SOC')) . '</b></p>';
    $h .= bm_ansicht_linien_svg(array(
        array('name' => bm_t('ALLG.SOC'), 'farbe' => '#6dac20', 'punkte' => $reihe(1)),
    ), $von, $bis, array('einheit' => '%', 'achse' => array(0, 100, 25), 'hoehe' => 130));
    $ohne = 0;
    foreach ($pkt as $pt) {
        if ($pt[7] === null && $pt[9] === null) {
            $ohne++;
        }
    }
    $hinweis = sprintf(bm_t('ANSICHT.V_HINWEIS'), count($pkt), (int) (BM_ANSICHT_LUECKE / 60));
    if ($ohne > 0) {
        $hinweis .= ' ' . sprintf(bm_t('ANSICHT.V_ALT'), $ohne);
    }
    return $h . '<div class="sm-hilfe">' . bm_e($hinweis) . '</div>';
}

function bm_ansicht_tabelle(array $kw)
{
    $mehr = $kw['mehrere'];
    $h = '<div class="sm-breit"><table class="sm-tbl"><tr>';
    if ($mehr) {
        $h .= '<th>' . bm_e(bm_t('TEST.T_TURM')) . '</th>';
    }
    foreach (array('TEST.T_MODUL', 'ANSICHT.T_ZELLEN', 'ANSICHT.T_NIEDRIGSTE', 'ANSICHT.T_HOECHSTE', 'ANSICHT.T_SPANNE',
                   'ANSICHT.T_MITTEL', 'ANSICHT.T_ABW', 'ANSICHT.T_TEMP') as $k) {
        $h .= '<th>' . bm_e(bm_t($k)) . '</th>';
    }
    $h .= '</tr>';
    foreach (bm_ansicht_zeilen($kw) as $z) {
        if ($z['art'] === 'turm') {
            continue;
        }
        $h .= '<tr>';
        if ($mehr) {
            $h .= '<td>' . ($z['turm'] > 0 ? (int) $z['turm'] : '?') . '</td>';
        }
        if ($z['art'] === 'luecke' || $z['md']['n'] < 1) {
            $h .= '<td>' . (int) ($z['art'] === 'luecke' ? $z['nr'] : $z['md']['nr']) . '</td><td colspan="7">'
                . bm_e(bm_t('ANSICHT.MODUL_OHNE_ZELLEN')) . '</td></tr>';
            continue;
        }
        $md = $z['md'];
        $temp = ($md['tmin'] === null && $md['tmax'] === null) ? "\xE2\x80\x93"
            : bm_ansicht_zahl($md['tmin']) . ' / ' . bm_ansicht_zahl($md['tmax']) . " \xC2\xB0C";
        $h .= '<td>' . (int) $md['nr'] . '</td><td>' . (int) $md['n'] . '</td>'
            . '<td>' . bm_e(bm_ansicht_zahl($md['min']) . ' mV (' . sprintf(bm_t('ANSICHT.ZELLE_NR'), $md['min_zelle']) . ')') . '</td>'
            . '<td>' . bm_e(bm_ansicht_zahl($md['max']) . ' mV (' . sprintf(bm_t('ANSICHT.ZELLE_NR'), $md['max_zelle']) . ')') . '</td>'
            . '<td>' . bm_e(bm_ansicht_zahl($md['spanne']) . ' mV') . '</td>'
            . '<td>' . bm_e(bm_ansicht_zahl($md['mittel'], 1) . ' mV') . '</td>'
            . '<td>' . bm_e(bm_ansicht_vz($md['mittel'] - $kw['mittel'], 1) . ' mV') . '</td>'
            . '<td>' . bm_e($temp) . '</td></tr>';
    }
    return $h . '</table></div>';
}

/** Die ganze Ansicht eines Speichers. $offen (ansicht.php ohne Anmeldung): keine Verweise, kein Fehlertext des
 *  Abrufs - er kann Adresse und Port des Geraets nennen. */
function bm_ansicht_html($nr, array $e, array $cfg, $zeitraum, $offen = false)
{
    $tz = isset($e['tuerme_n']) ? (int) $e['tuerme_n'] : 0;
    $kw = bm_zellen_kennwerte(isset($e['module']) ? $e['module'] : array(),
        isset($e['tuerme']) ? $e['tuerme'] : array(), $tz);
    $kann = bm_ansicht_kann_zellen($e);
    $h = '<h3 id="bm-ansicht-' . (int) $nr . '">' . bm_e(isset($e['name']) ? (string) $e['name'] : '')
        . ' (' . bm_e(bm_t('ALLG.SPEICHER_EINZ')) . ' ' . (int) $nr . ')</h3>';
    if ($offen && empty($e['ok']) && isset($e['fehlertext']) && (string) $e['fehlertext'] !== '') {
        $h .= '<div class="sm-warnung">' . bm_e(bm_t('ANSICHTSEITE.ABRUF_FEHLER')) . '</div>';
    } elseif (empty($e['ok']) && isset($e['fehlertext']) && (string) $e['fehlertext'] !== '') {
        $h .= '<div class="sm-warnung">' . bm_e(sprintf(bm_t('ANSICHT.ABRUF_FEHLER'), (string) $e['fehlertext'])) . '</div>';
    }
    $h .= bm_ansicht_kopf($e, $kw, $cfg, $kann);
    if ($kw['n'] > 0) {
        $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ANSICHT.ZELLBILD')) . '</b></p>';
        $h .= bm_ansicht_zellbild_svg($kw, 'g' . (int) $nr);
        $h .= '<div class="sm-hilfe">' . bm_e(bm_t('ANSICHT.ZELLBILD_HILFE')) . '</div>';
        $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ANSICHT.FENSTER')) . '</b></p>';
        $h .= bm_ansicht_fenster_svg($kw);
    } else {
        $h .= '<div class="sm-hinweis">' . bm_e($kann
            ? sprintf(bm_t('ANSICHT.NOCH_KEINE_ZELLEN'), (int) (isset($cfg['zelltakt']) ? $cfg['zelltakt'] : 300))
            : bm_t('ANSICHT.OHNE_ZELLABFRAGE')) . '</div>';
    }
    $h .= bm_ansicht_verlauf_html($nr, $e, $cfg, $zeitraum, $offen);
    if ($kw['n'] > 0) {
        $h .= '<p style="margin:10px 0 2px;"><b>' . bm_e(bm_t('ANSICHT.TABELLE')) . '</b></p>';
        $h .= bm_ansicht_tabelle($kw);
    }
    return $h;
}
