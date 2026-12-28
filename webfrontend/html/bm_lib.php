<?php
require_once __DIR__ . '/sprachausgabe.php';     // Stamm, fuer die Vorgaben der Sprachansagen schon beim ersten Lesen der Konfiguration
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.57)
require_once __DIR__ . '/sicherung.php';         // gemeinsames Sicherungsmodul (seit 0.9.51)
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.57, Regeln/07)
require_once __DIR__ . '/gesund.php';
/**
 * Batterie-Heimspeicher (BMS) - gemeinsame Bibliothek
 *
 * Liegt unter webfrontend/html/, weil der Miniserver-Endpunkt sie ebenso
 * braucht wie die Oberflaeche und der Dienst. So gibt es EINE Datei statt
 * dreier Kopien, die auseinanderlaufen (Hausregel: vor dem Anlegen einer
 * Bibliothek nachsehen, ob es schon eine gibt - in BEIDEN Zweigen).
 *
 * ---------------------------------------------------------------------------
 * Worum es geht
 * ---------------------------------------------------------------------------
 * Wechselrichter lassen sich meist per Modbus auslesen - der Speicher dahinter
 * aber nur so weit, wie der Wechselrichter ihn durchreicht. Zellspannungen,
 * Zelltemperaturen, Zyklenzahl und der Gesundheitszustand (SoH) bleiben dabei
 * regelmaessig aussen vor. Dieses Plugin spricht deshalb, wo es geht, das
 * Batterie-Management-System (BMS) unmittelbar an.
 *
 * Drei Uebertragungswege, weil die Hersteller drei verschiedene Wege gehen:
 *
 *   modbus_tcp       Modbus TCP mit MBAP-Kopf, Port 502.
 *                    Huawei LUNA2000 ueber den SUN2000-Wechselrichter.
 *
 *   modbus_rtu_tcp   Modbus RTU (Adresse + PDU + CRC16) in einem TCP-Strom,
 *                    OHNE MBAP-Kopf. Das ist kein Schoenheitsfehler, sondern
 *                    genau das, was die BYD-BCU auf Port 8080 spricht.
 *
 *   pylontech_rs485  Kein Modbus. Ein zeilenbasiertes ASCII-Protokoll ueber
 *                    RS485, Rahmen zwischen '~' und CR.
 *
 * ---------------------------------------------------------------------------
 * Herkunft der Registerangaben
 * ---------------------------------------------------------------------------
 * Jedes eingebaute Profil traegt ein Feld 'quelle' und ein Feld 'stand'.
 * 'stand' ist entweder
 *
 *   'dokumentiert'  - die Adresse steht in einer benannten, oeffentlich
 *                     nachlesbaren Quelle, die unter 'quelle' genannt ist;
 *   'unbestaetigt'  - die Adresse ist im Umlauf, aber hier NICHT gegen ein
 *                     Geraet gemessen worden.
 *
 * Die Oberflaeche zeigt diesen Stand ungeschoent an. Das ist Absicht: eine
 * Zahl, die niemand gemessen hat, darf nicht aussehen wie eine, die jemand
 * gemessen hat (Hausregel aus der LoxoneIcons-Sitzung).
 *
 * Praefix 'bm_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

if (!function_exists('bm_e')) {
    function bm_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json enthaelt - der
 * dritte Nachweis wie in bin/dienst.sh (Regeln/06, "Eine Wurzelsuche ueber
 * config/plugins und data/plugins trifft auf einem Pruefrechner das Laufwerk
 * selbst"). Bis 0.9.27 genuegten config/plugins und webfrontend: ein
 * ausgepacktes Archiv in einem fremden Baum mit diesen beiden Ordnern nahm
 * ihn als Wurzel, und "bms_dienst.php --einmal" legte dort 13 Eintraege unter
 * data/plugins/html/ an (in WSL gemessen, Pruefung-BatterieBMS-0.9.28,
 * Fall T8). Findet sich nichts, ist das Ergebnis leer; die Aufrufer arbeiten
 * dann im eigenen Ordner (bm_paths(), Archivmodus).
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die LoxBerry-Wurzel fuer bm_paths(), in dieser Reihenfolge:
 *   1. $LBHOMEDIR, wenn darunter config/plugins und data/plugins liegen.
 *      general.json wird hier NICHT verlangt: die Pruefkette setzt
 *      LBHOMEDIR auf eine Attrappe (Werkzeuge/lb), die nur so aussieht.
 *   2. lb_wurzel_ermitteln() - aufwaerts, mit general.json.
 *   3. sonst leer. Dahinter steht KEIN fester Standardort mehr.
 * Bis 0.9.27 galt jedes vorhandene Verzeichnis in $LBHOMEDIR als Wurzel, und
 * fand die Suche nichts, folgte /home/loxberry/loxberry - Regeln/06: ohne
 * brauchbare Wurzel warnen statt vollziehen (Bauart ZendureSolarFlow 0.9.26,
 * zd_lbhome()). */
function bm_lbhome()
{
    $home = getenv('LBHOMEDIR');
    if ($home && is_dir($home . '/config/plugins') && is_dir($home . '/data/plugins')) {
        return rtrim($home, '/');
    }
    return lb_wurzel_ermitteln();
}

function bm_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = bm_lbhome();
    // Der Pluginordner ergibt sich aus dem Ablageort dieser Datei. Der
    // MD5-Schluessel aus der plugindatabase.json wird bewusst NICHT benutzt -
    // er wird aus Autorenname, E-Mail und Plugin-Name gebildet und aendert
    // sich bei jedem Fork.
    $dir = basename(dirname(__FILE__));
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und hat Vorrang; von
     * ihr zaehlt nur der letzte Pfadteil, und Namen, die nachweislich kein
     * Pluginordner sind, gelten dort nicht. Der feste Name greift nur da, wo
     * der abgeleitete kein Pluginordner sein KANN - aus dem ausgepackten
     * Archiv heraus heisst er "html". Bis 0.9.27 fiel die Ermittlung auch
     * dann auf "batteriebms" zurueck, wenn nur config/plugins/<ordner> noch
     * fehlte (Bauart Spotpreis-Tibber 0.9.19, tb_paths()). */
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '/', 'html', 'bin', 'plugins'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif (in_array($dir, array('', '.', '/', 'html', 'bin', 'plugins'), true)) {
        $dir = 'batteriebms';
    }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek
     * dort installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>,
     * physisch verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich
     * nennt ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge und
     * die Deinstallation). Sonst ist das ein ausgepacktes Archiv oder ein
     * Pruefordner: alles bleibt in dessen eigenem Ordner, der Dienst steigt
     * aus (bm_keine_wurzel_abbruch() in bin/bms_dienst.php), und die Knoepfe
     * fassen den Dienst der Anlage nicht an (bm_dienst()).
     *
     * Bis 0.9.27 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel
     * und den festen Namen "batteriebms" - Konfiguration, Aktionstoken,
     * Warteschlange und Dienst der Anlage; mit $LBHOMEDIR allein, wie es am
     * Geraet in /etc/environment steht, ebenso. In WSL gemessen
     * (Pruefung-BatterieBMS-0.9.28, Faelle T9, T10, T12): der Knopf "Dienst
     * anhalten" eines ausgepackten Archivs hielt den Dienst der Anlage an. */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) {
            $home = '';
        }
    }
    if ($home !== '') {
        $p = array(
            'home'      => $home,
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/batteriebms.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/batteriebms.log',
            'archiv'    => '',
        );
    } else {
        /* Keine Wurzel oder Archivmodus: neben dem Plugin arbeiten, nie an
         * der Laufwerkswurzel. */
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'      => '',
            'plugin'    => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/batteriebms.json',
            'sicherung' => $basis . '/config/batteriebms.backup.json',
            'datadir'   => $basis . '/data',
            'bindir'    => $basis . '/bin',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/batteriebms.log',
            // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
            // liegt (Archivmodus) - fuer die Meldung; sonst leer.
            'archiv'    => $gefunden,
        );
    }
    return $p;
}

/* ==================================================================
 * Die einheitlichen Messgroessen
 *
 * Jedes Profil bildet seine Register auf DIESE Namen ab. Dadurch sieht die
 * Loxone-Seite bei jedem Hersteller gleich aus - der Anwender baut seine
 * Bausteine einmal und kann den Speicher spaeter tauschen.
 *
 * Ein Wert, den ein Geraet nicht liefert, bleibt null. Er wird NIE zu 0
 * gemacht: eine 0 waere eine stille Falschaussage, und genau die ist die
 * schlimmste Art von Fehler.
 * ================================================================== */
function bm_status_felder()
{
    return array(
        'SOC'      => array('%',   'BM_FELD.SOC',      0,    100),
        'SOH'      => array('%',   'BM_FELD.SOH',      0,    100),
        'UBAT'     => array('V',   'BM_FELD.UBAT',     0,    1000),
        'IBAT'     => array('A',   'BM_FELD.IBAT',     -600, 600),
        'PBAT'     => array('W',   'BM_FELD.PBAT',     -30000, 30000),
        'TMAX'     => array('°C', 'BM_FELD.TMAX',     -40,  100),
        'TMIN'     => array('°C', 'BM_FELD.TMIN',     -40,  100),
        'UZMAX'    => array('V',   'BM_FELD.UZMAX',    0,    5),
        'UZMIN'    => array('V',   'BM_FELD.UZMIN',    0,    5),
        'UZDIFF'   => array('mV',  'BM_FELD.UZDIFF',   0,    2000),
        'ZYKLEN'   => array('',    'BM_FELD.ZYKLEN',   0,    20000),
        'KAPAZ'    => array('kWh', 'BM_FELD.KAPAZ',    0,    500),
        'MODULE'   => array('',    'BM_FELD.MODULE',   0,    64),
        'ZELLEN'   => array('',    'BM_FELD.ZELLEN',   0,    1024),
        'FEHLER'   => array('',    'BM_FELD.FEHLER',   0,    65535),
        'WARNUNG'  => array('',    'BM_FELD.WARNUNG',  0,    65535),
        'LADENMAX' => array('W',   'BM_FELD.LADENMAX', 0,    30000),
        'ENTLMAX'  => array('W',   'BM_FELD.ENTLMAX',  0,    30000),
        'MODUS'    => array('',    'BM_FELD.MODUS',    0,    10),
        'ALTER'    => array('s',   'BM_FELD.ALTER',    0,    86400),
        'OK'       => array('',    'BM_FELD.OK',       0,    1),
        /* Ab hier neu in 0.9.8. Neue Groessen werden IMMER hinten
         * angehaengt - siehe den Hinweis zur Suchreihenfolge in
         * webfrontend/html/index.php. Keiner der neuen Namen enthaelt einen
         * bestehenden als Anfangsstueck mit Gleichheitszeichen. */
        'UZMINMOD'   => array('',    'BM_FELD.UZMINMOD',   0, 64),
        'UZMINZELLE' => array('',    'BM_FELD.UZMINZELLE', 0, 64),
        'RESTKWH'    => array('kWh', 'BM_FELD.RESTKWH',    0, 500),
        'RESTZEIT'   => array('min', 'BM_FELD.RESTZEIT',   0, 6000),
        'ALARM'      => array('',    'BM_FELD.ALARM',      0, 1),
        /* Neu in 0.9.16, wieder hinten angehaengt. TBAT ist die Temperatur,
         * die das BMS fuer den Speicher als Ganzes meldet - neben TMAX/TMIN,
         * die die hoechste und niedrigste ZELLtemperatur fuehren. Der Name
         * enthaelt keinen bestehenden als Anfangsstueck, und der Suchtext
         * traegt ohnehin das fuehrende Semikolon. */
        'TBAT'       => array('°C', 'BM_FELD.TBAT',       -40, 100),
        /* Neu in 0.9.48 (Issue #3), wieder hinten angehaengt: die seit
         * Inbetriebnahme geladene und entladene Energie, wie das BMS sie
         * zaehlt. Obergrenze 10 000 000 kWh = groesste KAPAZ (500 kWh) mal
         * groesste ZYKLEN (20000); ein vertauschtes Wortpaar (bei BYD 348 GWh)
         * faellt damit als unplausibel heraus. Keiner der Namen enthaelt
         * einen bestehenden als Anfangs- oder Endstueck vor dem "=". */
        'EGELADEN'   => array('kWh', 'BM_FELD.EGELADEN',    0, 10000000),
        'EENTLADEN'  => array('kWh', 'BM_FELD.EENTLADEN',   0, 10000000),
    );
}

/* ==================================================================
 * Mehrere Tuerme an einer BCU (Issue #1/#4, 0.9.48)
 *
 * Eine BYD-BCU fuehrt bis zu mehrere parallele Tuerme; die Zelldaten jedes
 * Turms holt eine eigene Anforderung mit dem BMS-Index 1..n (bm_zellen_byd()
 * in bin/bms_dienst.php). Wie viele Tuerme es sind, steht beim Speicher im
 * Feld "Anzahl Tuerme" (Schluessel "tuerme" der Geraetezeile). Leer oder 1
 * heisst: wie bis 0.9.47 nur Index 1, keine Turmwerte - bestehende Anlagen
 * merken nichts. Erst ab 2 werden die Tuerme nacheinander gelesen, die Module
 * fortlaufend nummeriert (Turm 1: 1-7, Turm 2: 8-14 ...) und je Turm
 * Ladezustand, Gesundheitszustand, Modulzahl und Zelldrift ausgegeben -
 * unter neuen Namen (TURMnSOC ..., geraetN/turm/T/soc ...), die bestehenden
 * behalten ihre Bedeutung.
 *
 * Hoechstens 8: so weit reicht MODULE (0..64) bei 8 Modulen je Turm. Wie
 * viele Tuerme eine BCU tatsaechlich fuehren kann, ist hier nicht gemessen.
 * ================================================================== */
define('BM_TUERME_HOECHSTENS', 8);

/** Kennt das Profil die BYD-Zellabfrage (und damit Tuerme)? */
function bm_profil_kennt_tuerme($pr)
{
    return is_array($pr) && isset($pr['zellen']['verfahren']) && $pr['zellen']['verfahren'] === 'byd_bms';
}

/**
 * Den Wert "Anzahl Tuerme" einer Geraetezeile beurteilen. Rueckgabe: '' in
 * Ordnung (auch: Schluessel fehlt oder leer = Vorgabe 1), sonst der Grund.
 * $pr ist das Profil der Zeile oder null (dann wird nur die Zahl geprueft).
 * Ein Wert ueber 1 bei einem Profil ohne Turmabfrage wird abgewiesen, nicht
 * still uebergangen.
 */
function bm_tuerme_grund($w, $pr = null)
{
    if ($w === null || $w === '') {
        return '';
    }
    if (is_array($w) || is_bool($w) || is_float($w)
        || preg_match('/^[0-9]{1,2}\z/', (string) $w) !== 1
        || (int) $w < 1 || (int) $w > BM_TUERME_HOECHSTENS) {
        return 'zahl';
    }
    if ((int) $w > 1 && $pr !== null && !bm_profil_kennt_tuerme($pr)) {
        return 'profil';
    }
    return '';
}

/** Die Zahl der Tuerme, die der Dienst liest: 1 (Vorgabe, auch bei einem unzulaessigen Wert) bis 8. */
function bm_tuerme_zahl(array $g)
{
    $w = isset($g['tuerme']) ? $g['tuerme'] : '';
    return ($w !== '' && bm_tuerme_grund($w) === '') ? (int) $w : 1;
}

/**
 * Die Felder je Turm fuer die Statuszeile, die Vorlage und den Reiter
 * "Einbindung in Loxone" - fuer n >= 2 Tuerme, sonst leer. Aufbau wie
 * bm_status_felder(), dazu [4] Turmnummer und [5] Schluessel im Abbild.
 */
function bm_turm_felder($n)
{
    $aus = array();
    $n = (int) $n;
    if ($n < 2) {
        return $aus;
    }
    for ($t = 1; $t <= min($n, BM_TUERME_HOECHSTENS); $t++) {
        $aus['TURM' . $t . 'SOC']    = array('%',  'BM_FELD.TURM_SOC',    0, 100,  $t, 'soc');
        $aus['TURM' . $t . 'SOH']    = array('%',  'BM_FELD.TURM_SOH',    0, 100,  $t, 'soh');
        $aus['TURM' . $t . 'MODULE'] = array('',   'BM_FELD.TURM_MODULE', 0, 64,   $t, 'module');
        $aus['TURM' . $t . 'UZDIFF'] = array('mV', 'BM_FELD.TURM_UZDIFF', 0, 2000, $t, 'uzdiff');
    }
    /* 0.9.50 (Issue #5): Energie geladen und entladen je Turm, in kWh wie EGELADEN/EENTLADEN (dieselben Grenzen).
     * GANZ HINTEN nach allen Turmfeldern von 0.9.48 - die Statuszeile bleibt bis TURMnUZDIFF wortgleich mit 0.9.49.
     * Kein Name enthaelt einen bestehenden als Anfangsstueck vor dem "=" (der Suchtext traegt das Semikolon). */
    for ($t = 1; $t <= min($n, BM_TUERME_HOECHSTENS); $t++) {
        $aus['TURM' . $t . 'EGELADEN']  = array('kWh', 'BM_FELD.TURM_EGELADEN',  0, 10000000, $t, 'egeladen');
        $aus['TURM' . $t . 'EENTLADEN'] = array('kWh', 'BM_FELD.TURM_EENTLADEN', 0, 10000000, $t, 'eentladen');
    }
    return $aus;
}

/** Ein Wert fuer eine Antwortzeile: Zahl, oder ein Strich statt einer erfundenen 0 (Loxone behaelt dann den letzten Wert). */
function bm_wert_zeile($v)
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return '-';
    }
    return (string) (0 + $v);
}

/**
 * Die Statuszeile eines Speichers (aktion=status) - seit 0.9.48 hier statt in
 * webfrontend/html/index.php, damit der Selbsttest sie bauen und die
 * Suchtexte der Vorlage an ihr zaehlen kann. Bis TBAT/SOLLART wortgleich mit
 * 0.9.47; neu sind EGELADEN/EENTLADEN (aus bm_status_felder()) und, nur bei
 * zwei und mehr Tuermen, die Turmfelder GANZ HINTEN nach SOLLART.
 * $alter: ALTER der Antwort (schon gekappt), $ok: OK der Zeile (0/1).
 */
function bm_statuszeile(array $g, $alter, $ok)
{
    $teile = array('BMS');
    foreach (bm_status_felder() as $feld => $unbenutzt) {
        if ($feld === 'ALTER') {
            $teile[] = 'ALTER=' . $alter;
            continue;
        }
        if ($feld === 'OK') {
            $teile[] = 'OK=' . (int) $ok;
            continue;
        }
        $teile[] = $feld . '=' . bm_wert_zeile(isset($g[$feld]) ? $g[$feld] : null);
    }
    /* Wie bis 0.9.47 im Endpunkt: ein Eintrag ohne 'sollwert' (Ausfallpause) ergibt "SOLL=" und
     * "SOLLALTER=0" - nicht schoen, aber an dieser Zeile haengen bestehende Anlagen. */
    $soll = isset($g['sollwert']) ? $g['sollwert'] : null;
    $teile[] = 'SOLL=' . ($soll !== '' ? str_replace(';', '_', (string) $soll) : 'automatik');
    $teile[] = 'SOLLALTER=' . (int) (isset($g['sollwert_alter']) ? $g['sollwert_alter'] : 0);
    $teile[] = 'SOLLART=' . bm_sollart($soll);
    $tz = isset($g['tuerme_n']) ? (int) $g['tuerme_n'] : 0;
    foreach (bm_turm_felder($tz) as $feld => $info) {
        $td = isset($g['tuerme'][$info[4]]) && is_array($g['tuerme'][$info[4]]) ? $g['tuerme'][$info[4]] : array();
        $teile[] = $feld . '=' . bm_wert_zeile(isset($td[$info[5]]) ? $td[$info[5]] : null);
    }
    return implode(';', $teile);
}

/** Die Turmfelder eines eingerichteten Speichers (leer ohne Turmabfrage oder bei einem Turm). */
function bm_turm_felder_geraet($nummer)
{
    $g = bm_geraet($nummer);
    if ($g === null || !bm_profil_kennt_tuerme(bm_profil($g['profil']))) {
        return array();
    }
    return bm_turm_felder((int) $g['tuerme']);
}

/**
 * 0.9.50: der Stand eines Turmfeldes. Nur die Energie je Turm hat einen eigenen (Profil, zellen ->
 * turm_energie_stand; fehlt er, gilt 'unbestaetigt'); fuer alle anderen Turmfelder ''.
 */
function bm_turm_feld_stand($pr, $schluessel)
{
    if (!in_array($schluessel, array('egeladen', 'eentladen'), true)) {
        return '';
    }
    if (is_array($pr) && isset($pr['zellen']['turm_energie_stand'])
        && in_array($pr['zellen']['turm_energie_stand'], array('dokumentiert', 'unbestaetigt', 'gemessen'), true)) {
        return $pr['zellen']['turm_energie_stand'];
    }
    return 'unbestaetigt';
}

/**
 * Der Stand eines einzelnen Feldes: ein Feld darf im Profil einen eigenen
 * 'stand' tragen (dokumentiert | unbestaetigt | gemessen), sonst gilt der des
 * Profils. Anlass 0.9.48: EENTLADEN bei BYD - Adresse und Wortfolge stehen in
 * zwei Quellen, die Ablesung des Melders hatte keinen Vergleichswert dafuer.
 * Seit 0.9.50 'gemessen': an einer Anlage abgelesen, dazu wahlweise 'beleg'
 * (woran, bm_feld_beleg()). Ein Profil als Ganzes kennt weiter nur die zwei
 * Staende dokumentiert und unbestaetigt.
 */
function bm_feld_stand($pr, $feld)
{
    if (is_array($pr) && isset($pr['felder'][$feld]['stand'])
        && in_array($pr['felder'][$feld]['stand'], array('dokumentiert', 'unbestaetigt', 'gemessen'), true)) {
        return $pr['felder'][$feld]['stand'];
    }
    return (is_array($pr) && isset($pr['stand'])) ? (string) $pr['stand'] : 'unbestaetigt';
}

/** Die Felder eines Profils, deren Stand 'unbestaetigt' ist, obwohl das Profil 'dokumentiert' ist. */
function bm_felder_unbestaetigt($pr)
{
    $aus = array();
    if (!is_array($pr) || !isset($pr['felder']) || !is_array($pr['felder'])) {
        return $aus;
    }
    foreach ($pr['felder'] as $feld => $fd) {
        if (is_array($fd) && isset($fd['stand']) && $fd['stand'] === 'unbestaetigt'
            && isset($pr['stand']) && $pr['stand'] === 'dokumentiert') {
            $aus[] = (string) $feld;
        }
    }
    return $aus;
}

/** 0.9.50: woran ein Feld mit Stand 'gemessen' gemessen wurde (Profil, 'beleg'), sonst ''. */
function bm_feld_beleg($pr, $feld)
{
    if (bm_feld_stand($pr, $feld) === 'gemessen' && isset($pr['felder'][$feld]['beleg'])
        && is_string($pr['felder'][$feld]['beleg'])) {
        return $pr['felder'][$feld]['beleg'];
    }
    return '';
}

/** 0.9.50: die Felder eines Profils mit eigenem Stand 'gemessen', je "FELD (Beleg)". */
function bm_felder_an_anlage_gemessen($pr)
{
    $aus = array();
    if (!is_array($pr) || !isset($pr['felder']) || !is_array($pr['felder'])) {
        return $aus;
    }
    foreach ($pr['felder'] as $feld => $fd) {
        if (is_array($fd) && isset($fd['stand']) && $fd['stand'] === 'gemessen') {
            $bm_b = bm_feld_beleg($pr, $feld);
            $aus[] = (string) $feld . ($bm_b !== '' ? ' (' . $bm_b . ')' : '');
        }
    }
    return $aus;
}

/* ==================================================================
 * Eingebaute Geraeteprofile
 *
 * Aufbau eines Profils:
 *   name        Klartext fuer die Oberflaeche
 *   transport   modbus_tcp | modbus_rtu_tcp | pylontech_rs485
 *   port        Vorgabe-Port (TCP) - der Anwender kann ihn ueberschreiben
 *   unit        Vorgabe-Geraeteadresse (Modbus Slave / Unit ID)
 *   stand       dokumentiert | unbestaetigt   (siehe Kopf der Datei)
 *   quelle      Wo die Adressen herkommen. Pflicht.
 *   bloecke     Zusammenhaengende Leseanforderungen: fc, start, anzahl
 *   felder      Abbildung Messgroesse -> Register
 *   zellen      Verfahren fuer die Zelldaten (oder leer)
 *   steuerung   Schreibbefehle (oder leer, wenn das Geraet keine kennt)
 *
 * Registerbeschreibung:
 *   reg     Registeradresse
 *   typ     u16 | s16 | u32 | s32 | f32 | u16hi | u16lo
 *   faktor  Multiplikator auf den Rohwert
 *   nk      Nachkommastellen der Ausgabe
 *   wort    bei u32, s32 und f32: 'hoch' (High Word zuerst, Vorgabe)
 *           oder 'nieder'
 *
 * Bis 0.9.6 stand hier zusaetzlich 'ascii'. Diesen Typ hat bm_wert_aus() nie
 * gekannt: ein Profil mit typ=ascii fiel durch alle Zweige und bekam den
 * rohen Registerwert mal Faktor - also eine Zahl, die aussieht wie ein
 * Messwert. Ein Zeichenkettentyp passt auch nicht in dieses Geruest, denn
 * jede Messgroesse traegt Einheit und Grenzen. Der Eintrag ist deshalb
 * entfernt und nicht nachgebaut worden.
 *
 * Neu ist 'f32': IEEE 754 mit einfacher Genauigkeit ueber zwei Register. Das
 * sprechen viele Wechselrichter und BMS-Gateways; ohne diesen Typ liess sich
 * ein solches Geraet mit einem eigenen Profil nicht auslesen.
 * ================================================================== */
function bm_profile_eingebaut()
{
    return array(

        /* -----------------------------------------------------------------
         * BYD Battery-Box Premium HVS / HVM / LVS / LVL
         *
         * Die BCU (Battery Control Unit) spricht Modbus RTU in einem TCP-Strom
         * auf 192.168.16.254:8080, Unit ID 1. Die Adresse 192.168.16.254 ist
         * fest im Geraet vergeben und liegt NICHT im Heimnetz - dorthin muss
         * eine statische Route zeigen. Das steht so im Reiter Einstellungen.
         *
         * WICHTIG: Die BCU laesst nur EINE Verbindung gleichzeitig zu. Laeuft
         * die Windows-Software 'BE Connect Plus' oder ein Node-RED-Ablauf, so
         * bekommt dieses Plugin keine Antwort - und umgekehrt.
         * ----------------------------------------------------------------- */
        'byd_battery_box' => array(
            'name'      => 'BYD Battery-Box Premium (HVS, HVM, LVS, LVL)',
            'transport' => 'modbus_rtu_tcp',
            'port'      => 8080,
            'unit'      => 1,
            'ip'        => '192.168.16.254',
            'stand'     => 'dokumentiert',
            'quelle'    => 'github.com/sarnau/BYD-Battery-Box-Infos (Read_Modbus.py) und '
                         . 'github.com/christianh17/ioBroker.bydhvs (main.js, docs/'
                         . 'byd-hexstructure.md); beides Rueckbau aus mitgeschnittener '
                         . 'Kommunikation, KEIN Herstellerdokument. Die Zuordnung Byte zu '
                         . 'Register ist an der Anfragezeile 01030500001984cc belegt (FC 3, ab 0x0500, 25 Register).',
            'hinweis'   => 'BM_PROFIL.H_BYD',
            'bloecke'   => array(
                array('fc' => 3, 'start' => 0x0000, 'anzahl' => 0x13),
                array('fc' => 3, 'start' => 0x0500, 'anzahl' => 25),
            ),
            'felder' => array(
                'SOC'    => array('reg' => 0x0500, 'typ' => 'u16', 'faktor' => 1,    'nk' => 0),
                'UZMAX'  => array('reg' => 0x0501, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2),
                'UZMIN'  => array('reg' => 0x0502, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2),
                'SOH'    => array('reg' => 0x0503, 'typ' => 'u16', 'faktor' => 1,    'nk' => 0),
                'IBAT'   => array('reg' => 0x0504, 'typ' => 's16', 'faktor' => 0.1,  'nk' => 1),
                'UBAT'   => array('reg' => 0x0505, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2),
                /* Temperaturen sind VORZEICHENBEHAFTET. Bis 0.9.15 standen
                 * sie hier als u16 - bei Frost meldete TMIN dann 65531 statt
                 * -5, und der Uebertemperaturalarm feuerte genau verkehrt
                 * herum. Belegt an drei unabhaengigen Stellen: das
                 * HVS-Datenblatt gibt den Betrieb bis -10 Grad C an (negative
                 * Zelltemperaturen sind also Normalbetrieb), ioBroker.bydhvs
                 * liest beide Register ausdruecklich als int16 signed, und
                 * bm_status_felder() nennt selbst den Bereich -40 bis 100.
                 * sarnaus Skript wandelt hier nicht um - es behauptet aber
                 * auch nichts Gegenteiliges, es druckt den Rohwert. Fuer
                 * 0 bis 32767 ist s16 bitgleich mit u16; die Umstellung
                 * aendert also nur den Frostfall. */
                'TMAX'   => array('reg' => 0x0506, 'typ' => 's16', 'faktor' => 1,    'nk' => 0),
                'TMIN'   => array('reg' => 0x0507, 'typ' => 's16', 'faktor' => 1,    'nk' => 0),
                'TBAT'   => array('reg' => 0x0508, 'typ' => 's16', 'faktor' => 1,    'nk' => 0),
                'FEHLER' => array('reg' => 0x050D, 'typ' => 'u16', 'faktor' => 1,    'nk' => 0),
                /* VORBEHALT (B37, 05.09.2026): ob 0x0511 wirklich ein
                 * Zyklenzaehler ist, ist NICHT geklaert. Die beiden einzigen
                 * Quellen widersprechen sich: sarnau nennt 0x0511 'Charge
                 * Cycles' (u16), ioBroker.bydhvs liest 0x0511/0x0512 als EIN
                 * u32 geteilt durch 10 und nennt es 'chargeTotal' in kWh -
                 * und die dortige Protokollmitschrift sagt fuer dasselbe Byte
                 * 37 ebenfalls 'Total charge of the system'. Trifft das zu,
                 * liest dieses Feld das HOHE Wort eines Energiezaehlers: es
                 * bliebe jahrelang 0 und stiege dann je 6553,6 kWh Durchsatz
                 * um 1 - was einem Zyklenzaehler zum Verwechseln aehnlich
                 * sieht. Entschieden wird das an EINER Ablesung: ist 0x0512
                 * ungleich 0, ist ZYKLEN Unsinn. Bis dahin bleibt das Feld
                 * unveraendert stehen - eine stille Umdeutung waere schlimmer
                 * als der Vorbehalt.
                 *
                 * ENTSCHIEDEN (0.9.45, Issue #3 vom 08.11.2026): an einer
                 * HVM mit 3 Tuermen (57,96 kWh) stand 0x0511 an einem Tag
                 * bei 52412 bis 52491 und stieg NUR waehrend des Ladens, um
                 * 79 Einheiten - als 0,1 kWh gelesen 7,9 kWh, als Zyklen
                 * unmoeglich. Das ist der Energiezaehler aus ioBroker.bydhvs,
                 * nicht der Zyklenzaehler. ZYKLEN wird deshalb bei BYD nicht
                 * mehr geliefert: bei kleinen Anlagen lag der Zaehlerstand
                 * unter 20000 und ging als Zyklenzahl durch. Ob und wie die
                 * geladene Energie ein eigenes Feld bekommt, entscheidet der
                 * Hausherr (neues Feld, nicht umgedeutetes altes). */
                'MODULE' => array('reg' => 0x0010, 'typ' => 'u16', 'faktor' => 1,    'nk' => 0,
                                  'maske' => 0x000F),
                /* NEU 0.9.48 (Issue #3): die Energiezaehler als eigene Felder.
                 * u32 aus zwei Registern, das UNTERE Wort zuerst (0x0511 nieder,
                 * 0x0512 hoch), Faktor 0,1 kWh - so lesen ioBroker.bydhvs
                 * (main.js: buf2int32US(byteArray, 37) / 10, lib/methods.js setzt
                 * das zweite Wort als oberes) und redpomodoro/byd_battery_box
                 * (bydboxclient.py: regs[17:19] UINT32 word_order little * 0,1).
                 * Ablesung des Melders (HVM, 3 Tuerme, 11.11.2026 23:25): 0x0511 =
                 * 53095, 0x0512 = 3 ergibt 24970,3 kWh gegen 25,25 MWh "Energie in
                 * Batterie gespeichert" in Fronius Solar.web seit Inbetriebnahme
                 * (98,9 %). Oberes Wort zuerst ergaebe 347 963 392,3 kWh, Faktor 1
                 * 249,7 MWh (989 %), Faktor 0,01 2,5 MWh (9,9 %) - nur EINE Deutung
                 * liegt in der Naehe. Der Vergleichswert ist auf der Seite des
                 * Wechselrichters gezaehlt, nicht im BMS, und es ist EIN Geraet.
                 * EENTLADEN (0x0513/0x0514, 22325,2 kWh) steht in denselben Quellen,
                 * hat aber KEINEN Vergleichswert - deshalb mit eigenem Stand
                 * 'unbestaetigt' (bm_feld_stand()). Plausibel ist er (89,4 % des
                 * geladenen), gemessen gegen eine zweite Anzeige nicht.
                 *
                 * 0.9.50 (Issue #3, Rueckmeldung vom 12.11.2026): an einer BYD HVM
                 * stimmten EGELADEN und EENTLADEN mit den Rohregistern ueberein -
                 * Wortfolge und Faktor sind damit an einer Anlage gemessen, beide
                 * Felder tragen den Stand 'gemessen' mit Beleg. Gegen Fronius
                 * Solar.web lag die geladene Energie bei 98,9 %, die entladene bei
                 * 93,6 % der dort bezogenen; woher der Unterschied beim Entladen
                 * kommt, ist nicht geklaert. */
                'EGELADEN'  => array('reg' => 0x0511, 'typ' => 'u32', 'wort' => 'nieder',
                                     'faktor' => 0.1, 'nk' => 1, 'stand' => 'gemessen',
                                     'beleg' => 'BYD HVM, 12.11.2026'),
                'EENTLADEN' => array('reg' => 0x0513, 'typ' => 'u32', 'wort' => 'nieder',
                                     'faktor' => 0.1, 'nk' => 1, 'stand' => 'gemessen',
                                     'beleg' => 'BYD HVM, 12.11.2026'),
            ),
            // Leistung ist kein eigenes Register: Strom mal Ausgangsspannung.
            // 0x0510 ist die Ausgangsspannung in 0.01 V.
            'rechnung' => array(
                'PBAT' => array('art' => 'produkt', 'a' => 0x0504, 'a_typ' => 's16', 'a_faktor' => 0.1,
                                'b' => 0x0510, 'b_typ' => 'u16', 'b_faktor' => 0.01, 'nk' => 0),
            ),
            'zellen' => array(
                'verfahren'   => 'byd_bms',
                'anforderung' => 0x0550,   // hierhin [BMS-Index, 0x8100] schreiben
                'antwort'     => 0x0551,   // hier auf 0x8801 warten
                'daten'       => 0x0558,   // 5 x 0x41 Register lesen, je das erste verwerfen
                'blockgroesse' => 0x41,
                'bloecke'     => 5,
                'zellen_ab'   => 48,       // Data[48 + Modul*16 + Zelle] = mV
                'zellen_je_modul' => 16,
                'temp_ab'     => 177,      // Data[177 + Modul*4 + i], zwei Werte je Wort
                'temp_je_modul' => 4,
                /* NEU 0.9.48 (Issue #4): Ladezustand und Gesundheitszustand des
                 * Turms stehen im ersten Block, der ohnehin gelesen wird - Data[24]
                 * int16 x 0,1 % und Data[25] int16 ganze %, gezaehlt NACH dem
                 * Verwerfen der Laengenworte, also auf derselben Zaehlung wie
                 * zellen_ab. Quellen: redpomodoro/byd_battery_box, bydboxclient.py,
                 * update_bms_status_data (regs[25] und regs[26] samt Laengenwort);
                 * ioBroker.bydhvs, docs/byd-hexstructure.md "Tower basic information"
                 * (Byte 53 und 55; Byte 101 = Zelle 1 = Data[48], dieselbe Zaehlung).
                 * Gegengerechnet an der Ablesung des Melders: 25,6/35,7/22,4 % und
                 * 91/97/97 % - die Mittel 27,9 % und 95 % treffen 0x0500 = 28 % und
                 * 0x0503 = 95 % derselben Ablesung (drei gleich grosse Tuerme). */
                'turm_soc'        => 24,
                'turm_soc_faktor' => 0.1,
                'turm_soh'        => 25,
                /* NEU 0.9.50 (Issue #5): Energie geladen und entladen des Turms,
                 * ebenfalls im ersten Block - Data[14] (unteres Wort) mit Data[15]
                 * (oberes Wort) und Data[16] mit Data[17], u32, 1 Wh je Einheit,
                 * gezaehlt NACH dem Verwerfen der Laengenworte wie zellen_ab.
                 * Quellen, am 12.11.2026 im Quelltext gelesen: redpomodoro/
                 * byd_battery_box, bydboxclient.py, update_bms_status_data
                 * (regs[15:17] und regs[17:19] samt Laengenwort, UINT32 mit
                 * word_order 'little' - extmodbusclient.py dreht dafuer die
                 * Registerfolge um -, mal 0,001 kWh); ioBroker.bydhvs, docs/
                 * byd-hexstructure.md "Tower basic information" (Byte 33 und 37,
                 * int32 unsigned, SF 1000) und main.js decodePacket5 (buf2int32US,
                 * lib/methods.js: das zweite Wort ist das obere). An einer Anlage
                 * NICHT gemessen - deshalb turm_energie_stand 'unbestaetigt'. */
                'turm_egeladen'       => 14,
                'turm_eentladen'      => 16,
                'turm_energie_faktor' => 0.001,
                'turm_energie_stand'  => 'unbestaetigt',
            ),
            // Die BCU nimmt keine Lade- oder Entladebefehle entgegen. Das ist
            // keine Luecke dieses Plugins: die Regie hat der Wechselrichter.
            'steuerung' => array(),
        ),

        /* -----------------------------------------------------------------
         * Huawei LUNA2000 ueber den SUN2000-Wechselrichter
         *
         * Es gibt keinen unmittelbaren Zugang zum BMS. Der Wechselrichter
         * reicht die Speicherwerte auf seinem Modbus durch - ueber den Smart
         * Dongle auf Port 502, im WLAN-Zugangspunkt des Wechselrichters auf
         * Port 6607 beziehungsweise 502 je nach Firmware.
         *
         * Die Speicherregister ab 37760 sind in den 'Solar Inverter Modbus
         * Interface Definitions' beschrieben. Die Register der einzelnen
         * Batteriepakete ab 38200 sind im Umlauf, hier aber NICHT gegen ein
         * Geraet gemessen - deshalb stehen sie in einem eigenen Profil mit
         * dem Stand 'unbestaetigt'.
         * ----------------------------------------------------------------- */
        'huawei_luna2000' => array(
            'name'      => 'Huawei LUNA2000 (ueber SUN2000, Grunddaten)',
            'transport' => 'modbus_tcp',
            'port'      => 502,
            'unit'      => 1,
            'stand'     => 'dokumentiert',
            'quelle'    => 'Solar Inverter Modbus Interface Definitions (Huawei); '
                         . 'gegengelesen an github.com/wlcrs/huawei-solar-lib',
            'hinweis'   => 'BM_PROFIL.H_HUAWEI',
            // 0.9.43 (BM-1): die Zeile H_HUAWEI nennt auch die Sperre des Steuerns.
            'bloecke'   => array(
                array('fc' => 3, 'start' => 37760, 'anzahl' => 30),
            ),
            'felder' => array(
                'SOC'   => array('reg' => 37760, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1),
                'MODUS' => array('reg' => 37762, 'typ' => 'u16', 'faktor' => 1,   'nk' => 0),
                'PBAT'  => array('reg' => 37765, 'typ' => 's32', 'faktor' => 1,   'nk' => 0),
                'UBAT'  => array('reg' => 37763, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1),
            ),
            'rechnung' => array(),
            'zellen'   => array(),
            /* 0.9.43 (BM-1, Entscheidung Hausherr 05.11.2026): STEUERN GESPERRT, bis es am Geraet gemessen ist.
             *
             * Bis 0.9.42 standen hier 47086=2 mit 47075 (laden) bzw. 47077 (entladen) und 47086=0 (automatik). Gegengelesen
             * an wlcrs/huawei-solar-lib ist 47075/47077 nur die HOECHSTLEISTUNG und 47086=2 Eigenverbrauch: kein Zwang,
             * das Plugin meldete trotzdem OK. "sperren" schrieb 47077=0, und automatik (47086=0 = ADAPTIVE) stellte die
             * Hoechstleistungen nicht zurueck: der Speicher entlud danach nicht mehr, obwohl "Automatik" gemeldet wurde.
             * Moeglicher Neubau: Zwangsregister 47100/47247/47249; Modus und Hoechstleistungen duerfen dabei nicht
             * veraendert zurueckbleiben. Wer gemessen hat, hinterlegt die Schritte in einem eigenen Profil (JSON).
             * Lesen ist davon nicht betroffen. Ein offener Zwang aus einer alten Fassung: bm_steuern() nimmt ihn ohne
             * Schreibbefehl zurueck und sagt, was von Hand zu pruefen ist. */
            'steuerung_stand' => 'gesperrt',
            'steuerung_gesperrt' => 1,
            'steuerung' => array(),
        ),

        /* -----------------------------------------------------------------
         * Huawei LUNA2000 - Batteriepaket 1
         *
         * BERICHTIGT am 05.09.2026. Bis 0.9.15 stand hier eine Adressliste,
         * von der genau EIN Feld stimmte (SOC). UBAT las den Betriebszustand,
         * IBAT las den SOC, SOH las mitten in die Firmware-Zeichenkette
         * (38210, 15 Register), TMAX las den Strom, TMIN das hohe Wort eines
         * 32-Bit-Energiezaehlers, und UZMAX/UZMIN lasen reservierte Register.
         * Der Speicher haette Zahlen geliefert - falsche.
         *
         * Die Adressen stehen jetzt so, wie sie das Herstellerdokument
         * (Solar Inverter Modbus Interface Definitions, SUN2000MA
         * V100R001C00SPC166, Tabelle 3-2) fuehrt; nachgemessen an
         * github.com/wlcrs/huawei-solar-lib, src/huawei_solar/registers.py,
         * Zweig v2, Zeilen 1208-1216 und 1262-1263.
         *
         * ZWEI BLOECKE, das ist kein Versehen: die Temperaturen der Pakete
         * von Speichereinheit 1 liegen bei 38452/38453 - also HINTER den
         * Paketdaten der zweiten Speichereinheit. Ein Block ab 38228 erreicht
         * sie nicht.
         *
         * Zellspannungen gibt es in diesem Adressraum NICHT. UZMAX/UZMIN sind
         * deshalb ersatzlos entfallen, und ein Paket-SOH ist ebenfalls nicht
         * dokumentiert. Lieber vier richtige Groessen als acht, von denen
         * sieben erfunden sind.
         *
         * Paketabstand 42 Register (38200 / 38242 / 38284), Temperaturabstand
         * 2 (38452 / 38454 / 38456) - wer Paket 2 oder 3 braucht, legt sich
         * ein eigenes Profil mit diesen Abstaenden an.
         *
         * NICHT gemessen: ob ein Wechselrichter OHNE zweite Speichereinheit
         * den Block ab 38452 ueberhaupt beantwortet. Es ist kein Geraet
         * angeschlossen.
         * ----------------------------------------------------------------- */
        'huawei_luna2000_pakete' => array(
            'name'      => 'Huawei LUNA2000 - Batteriepaket 1',
            'transport' => 'modbus_tcp',
            'port'      => 502,
            'unit'      => 1,
            'stand'     => 'dokumentiert',
            'quelle'    => 'Solar Inverter Modbus Interface Definitions (Huawei), '
                         . 'SUN2000MA V100R001C00SPC166, Tabelle 3-2; gegengelesen an '
                         . 'github.com/wlcrs/huawei-solar-lib (registers.py, Zweig v2). '
                         . 'An keinem Geraet gemessen.',
            'hinweis'   => 'BM_PROFIL.H_HUAWEI_PAKETE',
            'bloecke'   => array(
                array('fc' => 3, 'start' => 38228, 'anzahl' => 9),
                array('fc' => 3, 'start' => 38452, 'anzahl' => 2),
            ),
            'felder' => array(
                'SOC'    => array('reg' => 38229, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1),
                'UBAT'   => array('reg' => 38235, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1),
                'IBAT'   => array('reg' => 38236, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1),
                // 38233/38234, hohes Wort zuerst - die Vorgabe von bm_wert_aus().
                'PBAT'   => array('reg' => 38233, 'typ' => 's32', 'faktor' => 1,   'nk' => 0),
                'TMAX'   => array('reg' => 38452, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1),
                'TMIN'   => array('reg' => 38453, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1),
            ),
            'rechnung'  => array(),
            'zellen'    => array(),
            'steuerung' => array(),
        ),

        /* -----------------------------------------------------------------
         * Pylontech US2000 / US3000 / US5000 / Force
         *
         * Kein Modbus. Der Konsolenanschluss spricht ein zeilenbasiertes
         * ASCII-Protokoll ueber RS485, 115200 8N1 (aeltere Fassungen 9600).
         *
         * Rahmen:  ~ VER(2) ADR(2) CID1(2) CID2(2) LENID(4) INFO CHKSUM(4) CR
         * VER = 20, CID1 = 46. Alle Felder als Hex-ZIFFERN, nicht als Bytes.
         *
         * CID2 = 42  Analogwerte je Modul: Zellspannungen, Temperaturen,
         *            Strom, Spannung, Rest- und Gesamtkapazitaet, Zyklen
         * CID2 = 47  Systemgrenzen
         * CID2 = 92  Lade-/Entladevorgaben und Statusflags
         * CID2 = 93  Seriennummer eines Moduls
         *
         * Ein SoH-Register gibt es nicht. Der Gesundheitszustand ergibt sich
         * aus Gesamtkapazitaet geteilt durch Nennkapazitaet; die Nennkapazitaet
         * traegt der Anwender ein. Ohne diese Angabe bleibt SOH leer, statt
         * eine Zahl zu erfinden.
         * ----------------------------------------------------------------- */
        'pylontech_konsole' => array(
            'name'      => 'Pylontech US2000/US3000/US5000/Force (RS485-Konsole)',
            'transport' => 'pylontech_rs485',
            'port'      => 0,
            'unit'      => 2,
            'geraetedatei' => '/dev/ttyUSB0',
            'baud'      => 115200,
            'stand'     => 'dokumentiert',
            'quelle'    => 'RS485-protocol-pylon-low-voltage V3.3 (2018-08-21); '
                         . 'gegengelesen an github.com/Frankkkkk/python-pylontech',
            'hinweis'   => 'BM_PROFIL.H_PYLONTECH',
            'bloecke'   => array(),
            'felder'    => array(),
            'rechnung'  => array(),
            'zellen'    => array('verfahren' => 'pylontech'),
            'steuerung' => array(),
        ),

        /* -----------------------------------------------------------------
         * Sungrow SBR ueber einen SH-Hybridwechselrichter (Gruppe 31, 0.9.38)
         *
         * UNGEPRUEFT AM GERAET. Quelle: Sungrow "Communication Protocol of
         * Residential Hybrid Inverter" V1.1.11 (2025-11-17). Alle Zahlen hier
         * sind PROTOKOLLADRESSEN = Dokumentadresse minus 1 (Abschnitt 1.2,
         * Punkt 4.1). Gelesen nur mit FC 4 (Tabelle 3 "Running Information"
         * kennt nur 0x04). U32/S32 "little-endian for double-word" -> wort
         * nieder. "Nicht verfuegbar" ist 0xFFFF (U16) bzw. 0x7FFF (S16,
         * Punkt 4.5) - deshalb 'leer'.
         *   UBAT 13019 u16 x0,1 V | SOC 13022 u16 x0,1 % | SOH 13023 u16 x0,1 %
         *   TBAT 13024 s16 x0,1 Grad (Pack - KEIN TMIN/TMAX im Dokument; der
         *        Temperaturschutz greift ueber TBAT)
         *   PBAT 5213 s32 x1 W, wort nieder ("recommended instead of 13022";
         *        Richtung nicht beschrieben - Schalter "Vorzeichen" am Geraet
         *        pruefen)
         *   IBAT 5630 s16 x0,1 A
         * 5213 und 5630 sind optional (N5): nicht jedes Modell beantwortet sie.
         * Schreiben (Abschnitt 3.2/3.5, eindeutig belegt): 13049 EMS-Modus
         * (2 = Zwang, 0 = Eigenverbrauch), 13050 Befehl (0xAA laden, 0xBB
         * entladen, 0xCC Stop), 13051 Leistung in W. "sperren" bleibt die
         * Hausregel "entladen mit 0 W" (N11: ob "Discharge 0 W" am Geraet
         * dasselbe tut wie 0xCC, ist ungemessen). NICHT uebernommen: externer
         * EMS-Herzschlag 13079/13080 (stuende die Totmannzeit doppelt), Max-/
         * Min-SOC (nicht eindeutig zuzuordnen), 33047/33048.
         * Das Dokument traegt einen Weitergabevermerk - hier stehen nur
         * Registernummern und die Fassung, kein Abdruck.
         * ----------------------------------------------------------------- */
        'sungrow_sbr' => array(
            'name'      => 'Sungrow SBR (ueber SH-Hybridwechselrichter, Modbus-TCP)',
            'transport' => 'modbus_tcp',
            'port'      => 502,
            'unit'      => 1,
            'stand'     => 'unbestaetigt',
            'quelle'    => 'Sungrow Communication Protocol of Residential Hybrid Inverter V1.1.11 (2025-11-17), '
                         . 'Tabelle 3 (FC 4) und Abschnitte 3.2/3.5; Protokolladressen = Dokument minus 1. '
                         . 'An keinem Geraet gemessen.',
            'hinweis'   => 'BM_PROFIL.H_SUNGROW',
            'bloecke'   => array(
                array('fc' => 4, 'start' => 13019, 'anzahl' => 6),
                array('fc' => 4, 'start' => 5213, 'anzahl' => 2, 'optional' => true),
                array('fc' => 4, 'start' => 5630, 'anzahl' => 1, 'optional' => true),
            ),
            'felder' => array(
                'UBAT' => array('reg' => 13019, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 65535),
                'SOC'  => array('reg' => 13022, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 65535),
                'SOH'  => array('reg' => 13023, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 65535),
                'TBAT' => array('reg' => 13024, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 32767),
                'PBAT' => array('reg' => 5213, 'typ' => 's32', 'faktor' => 1, 'nk' => 0, 'wort' => 'nieder',
                                'leer' => 2147483647),
                'IBAT' => array('reg' => 5630, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 32767),
            ),
            'rechnung'  => array(),
            'zellen'    => array(),
            'steuerung_stand' => 'unbestaetigt',
            'steuerung' => array(
                'laden' => array(
                    'text' => 'BM_STEUER.SG_LADEN',
                    'schritte' => array(
                        array('reg' => 13049, 'typ' => 'u16', 'wert' => 2),
                        array('reg' => 13050, 'typ' => 'u16', 'wert' => 0xAA),
                        array('reg' => 13051, 'typ' => 'u16', 'wert' => '@watt'),
                    ),
                ),
                'entladen' => array(
                    'text' => 'BM_STEUER.SG_ENTLADEN',
                    'schritte' => array(
                        array('reg' => 13049, 'typ' => 'u16', 'wert' => 2),
                        array('reg' => 13050, 'typ' => 'u16', 'wert' => 0xBB),
                        array('reg' => 13051, 'typ' => 'u16', 'wert' => '@watt'),
                    ),
                ),
                'automatik' => array(
                    'text' => 'BM_STEUER.SG_AUTOMATIK',
                    'schritte' => array(
                        array('reg' => 13049, 'typ' => 'u16', 'wert' => 0),
                        array('reg' => 13050, 'typ' => 'u16', 'wert' => 0xCC),
                    ),
                ),
            ),
        ),

        /* -----------------------------------------------------------------
         * Victron GX - Batteriedienst (z. B. Pylontech ueber CAN), Gruppe 31
         *
         * UNGEPRUEFT AM GERAET. Quelle: Victron CCGX-Modbus-TCP-register-list
         * Rev 55 (github.com/victronenergy/dbus_modbustcp, attributes.csv),
         * Dienst com.victronenergy.battery. Unit-ID: bevorzugt 225 (CAN-bus
         * BMS, /DeviceInstance 512); seit Venus 2.60 werden Unit-IDs je Anlage
         * vergeben - am GX unter Settings -> Integrations -> Modbus TCP server
         * -> Available services ablesen. FC 3 und FC 4 antworten gleich.
         *   PBAT 258 s16 x1 W (Victron: positiv = laden - am Geraet bestaetigen)
         *   UBAT 259 u16 x0,01 V | IBAT 261 s16 x0,1 A | TBAT 262 s16 x0,1 Grad
         *   SOC 266 u16 x0,1 % | SOH 304 u16 x0,1 % | TMIN 318 / TMAX 319 s16
         *   x0,1 Grad | UZMIN 1290 / UZMAX 1291 u16 x0,01 V
         * Fuer einen ungueltigen dbus-Wert liefert der GX 0 (mappings.cpp) -
         * deshalb 'leer' => 0 bei SOH, TMIN, TMAX, UZMIN, UZMAX (dort ist 0
         * physikalisch unmoeglich bzw. bedeutungslos; SOC, PBAT, IBAT 0 sind
         * echte Werte). 304, 318 und 1290 sind optionale Bloecke (N5).
         * KEINE Schreibbefehle: die GX-Liste kennt keinen Batterie-Sollwert in
         * W; ESS regelt ueber den Netz-Sollwert - eine andere Regelgroesse
         * (Entscheidung 4: Schreiben nur, wo eindeutig belegt).
         * Pylontech DIREKT (RS485-Konsole) bleibt das Profil pylontech_konsole.
         * ----------------------------------------------------------------- */
        'victron_gx' => array(
            'name'      => 'Victron GX - Batterie (z. B. Pylontech ueber CAN, Modbus-TCP)',
            'transport' => 'modbus_tcp',
            'port'      => 502,
            'unit'      => 225,
            'stand'     => 'unbestaetigt',
            'quelle'    => 'Victron CCGX-Modbus-TCP-register-list Rev 55 (github.com/victronenergy/dbus_modbustcp, '
                         . 'attributes.csv), Dienst com.victronenergy.battery. An keinem Geraet gemessen.',
            'hinweis'   => 'BM_PROFIL.H_VICTRON',
            'bloecke'   => array(
                array('fc' => 3, 'start' => 258, 'anzahl' => 9),
                array('fc' => 3, 'start' => 304, 'anzahl' => 1, 'optional' => true),
                array('fc' => 3, 'start' => 318, 'anzahl' => 2, 'optional' => true),
                array('fc' => 3, 'start' => 1290, 'anzahl' => 2, 'optional' => true),
            ),
            'felder' => array(
                'PBAT'  => array('reg' => 258, 'typ' => 's16', 'faktor' => 1, 'nk' => 0),
                'UBAT'  => array('reg' => 259, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2),
                'IBAT'  => array('reg' => 261, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1),
                'TBAT'  => array('reg' => 262, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1),
                'SOC'   => array('reg' => 266, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1),
                'SOH'   => array('reg' => 304, 'typ' => 'u16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 0),
                'TMIN'  => array('reg' => 318, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 0),
                'TMAX'  => array('reg' => 319, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1, 'leer' => 0),
                'UZMIN' => array('reg' => 1290, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2, 'leer' => 0),
                'UZMAX' => array('reg' => 1291, 'typ' => 'u16', 'faktor' => 0.01, 'nk' => 2, 'leer' => 0),
            ),
            'rechnung'  => array(),
            'zellen'    => array(),
            'steuerung' => array(),
        ),

        /* -----------------------------------------------------------------
         * Freies Modbus-Profil
         *
         * Vorlage zum Herunterladen und Anpassen. Ein eigenes Profil ist eine
         * JSON-Datei im Ordner data/plugins/<ordner>/profile/ und braucht
         * KEINE Aenderung am Quelltext.
         * ----------------------------------------------------------------- */
        'generisch' => array(
            'name'      => 'Frei einstellbares Modbus-Profil',
            'transport' => 'modbus_tcp',
            'port'      => 502,
            'unit'      => 1,
            'stand'     => 'dokumentiert',
            'quelle'    => 'Vorlage - die Adressen traegt der Anwender ein.',
            'hinweis'   => 'BM_PROFIL.H_GENERISCH',
            'bloecke'   => array(
                array('fc' => 3, 'start' => 0, 'anzahl' => 10),
            ),
            'felder' => array(
                'SOC' => array('reg' => 0, 'typ' => 'u16', 'faktor' => 1, 'nk' => 0),
            ),
            'rechnung'  => array(),
            'zellen'    => array(),
            'steuerung' => array(),
        ),
    );
}

/**
 * Alle Profile: eingebaute plus eigene aus data/.../profile/*.json
 *
 * Eine eigene Datei mit demselben Schluessel ersetzt das eingebaute Profil
 * vollstaendig. Das ist gewollt: wer ein Profil korrigiert, will nicht mit
 * einer halb ueberschriebenen Mischung dastehen.
 */
/**
 * Liest ein Profil zwei verschiedene Messgroessen aus DEMSELBEN Register?
 *
 * Anlass (B14, 04.09.2026): im Paketprofil von Huawei standen IBAT und SOC
 * beide auf 38229. Hoechstens eine der beiden Zahlen konnte stimmen, und
 * beide gingen ohne Vorbehalt nach Loxone und MQTT. Ein Stand
 * 'unbestaetigt' deckt eine ungemessene Adresse ab - einen inneren
 * Widerspruch deckt er nicht.
 *
 * Gezaehlt wird nur der Leseblock 'felder'; 'rechnung' darf dieselben
 * Register benutzen (das ist dort der Sinn: PBAT entsteht bei BYD aus Strom
 * und Ausgangsspannung). Register verschiedener BREITE, die sich
 * ueberlappen, faengt diese Pruefung bewusst nicht - dafuer braeuchte es
 * die Breite je Typ, und dieser Fall ist im Bestand nicht aufgetreten.
 *
 * Rueckgabe: Liste von Texten, je einer Doppelbelegung. Leer heisst sauber.
 */
function bm_profil_doppelregister(array $pr)
{
    $gesehen = array();
    $funde = array();
    foreach ((array) (isset($pr['felder']) ? $pr['felder'] : array()) as $name => $feld) {
        if (!is_array($feld) || !isset($feld['reg'])) {
            continue;
        }
        $reg = (int) $feld['reg'];
        if (isset($gesehen[$reg])) {
            $funde[] = $gesehen[$reg] . ' und ' . $name . ' lesen beide Register ' . $reg;
        } else {
            $gesehen[$reg] = $name;
        }
    }
    return $funde;
}

function bm_profile()
{
    static $alle = null;
    if ($alle !== null) {
        return $alle;
    }
    $alle = bm_profile_eingebaut();
    foreach ($alle as $k => $v) {
        // Anwendersichtbar, also uebersetzt - bis 0.9.15 stand hier
        // fest Deutsch, und es erschien auch in der englischen Oberflaeche.
        $alle[$k]['herkunft'] = bm_t('EINST.HERKUNFT_EINGEBAUT');
    }
    $ordner = bm_paths()['datadir'] . '/profile';
    if (is_dir($ordner)) {
        foreach ((array) glob($ordner . '/*.json') as $datei) {
            $schluessel = preg_replace('/[^a-z0-9_]/', '', strtolower(basename($datei, '.json')));
            if ($schluessel === '') {
                continue;
            }
            $d = json_decode((string) @file_get_contents($datei), true);
            if (!is_array($d) || !isset($d['transport'])) {
                // Eine unlesbare Profildatei ist ein Fehler, kein leeres
                // Profil. Sie wird gemeldet und uebergangen, nicht ergaenzt.
                bm_log_gebremst('profil_' . $schluessel,
                    'Profildatei nicht lesbar oder ohne Feld transport, uebergangen: ' . $datei);
                continue;
            }
            $d['herkunft'] = bm_t('EINST.HERKUNFT_DATEI');
            $d['datei'] = $datei;
            if (!isset($d['name'])) {
                $d['name'] = $schluessel;
            }
            if (!isset($d['stand'])) {
                $d['stand'] = 'unbestaetigt';
            }
            if (!isset($d['quelle'])) {
                $d['quelle'] = basename($datei);
            }
            foreach (array('bloecke', 'felder', 'rechnung', 'zellen', 'steuerung') as $f) {
                if (!isset($d[$f]) || !is_array($d[$f])) {
                    $d[$f] = array();
                }
            }
            $alle[$schluessel] = $d;
        }
    }
    return $alle;
}

/** 0.9.43 (BM-1): Die Namen der eingerichteten Speicher, deren Profil das Steuern sperrt. */
function bm_geraete_steuern_gesperrt()
{
    $namen = array();
    foreach (bm_geraete() as $g) {
        $pr = bm_profil($g['profil']);
        if ($pr !== null && !empty($pr['steuerung_gesperrt'])) { $namen[] = (string) $g['name']; }
    }
    return $namen;
}

function bm_profil($schluessel)
{
    $alle = bm_profile();
    return isset($alle[$schluessel]) ? $alle[$schluessel] : null;
}

function bm_transporte()
{
    return array('modbus_tcp', 'modbus_rtu_tcp', 'pylontech_rs485');
}

/* ==================================================================
 * Konfiguration
 * ================================================================== */

function bm_vorgaben()
{
    return bm_ansage_vorgaben() + array(
        'geraete'        => array(),
        'intervall'      => 30,     // Sekunden zwischen zwei Abrufen
        'zelltakt'       => 300,    // Sekunden zwischen zwei Zelldaten-Abrufen
        /* Gruppe 31 (E-E5): Neuinstallation an - Werte ueber das MQTT-Gateway V2 sind die Hausform. Eine
         * eingerichtete Datei ohne den Schluessel liest bm_config() als 0 (Lese-Regel), ein Update aendert
         * also nichts; preupgrade.sh nennt den Stand. */
        'mqtt_ein'       => 1,
        'mqtt_topic'     => 'batteriebms',
        'steuerung_ein'  => 0,
        'soc_min'        => 10,     // untere Grenze fuer erzwungenes Entladen
        'soc_max'        => 95,     // obere Grenze fuer erzwungenes Laden
        'totmann'        => 300,    // Sekunden ohne neuen Sollwert bis Automatik
        'schreibbremse'  => 20,     // Sekunden zwischen zwei Schreibbefehlen je Geraet
        'verlauf_tage'   => 14,
        'aktionstoken'   => '',
        'wartezeit'      => 8,
        'zeitueberschreitung' => 4, // Sekunden je Modbus-Anforderung
        'drift_warnung'  => 50,     // mV Zellspannungsdrift, ab der gewarnt wird
        // Grenzen fuer den Sammelmerker. Das sind EINSTELLUNGEN, keine
        // Messwerte: 45 Grad entspricht der Schwelle, die auch die
        // Baustein-Liste im Reiter Loxone vorschlaegt, 0 Grad der Grenze,
        // unterhalb derer ein Lithiumspeicher nicht geladen werden soll.
        'temp_max'       => 45,
        'temp_min'       => 0,
        // Mitschnitt des Datenverkehrs: Unixzeit, BIS zu der er laeuft.
        // 0 heisst aus - und ab Werk ist er aus.
        'mitschnitt_bis' => 0,
        // EVCC. Aus, bis es jemand einschaltet - es sind zusaetzliche Themen,
        // und wer EVCC nicht benutzt, soll sie nicht im Broker stehen haben.
        'evcc_ein'       => 0,
        'evcc_geraet'    => 1,      // welcher Speicher EVCC als Hausspeicher gilt
        'evcc_ladewatt'  => 0,      // Leistung fuer Betriebsart 3, 0 = watt ist Pflicht
        /* M3 (Durchgang 29.09.2026): das zuletzt verlassene Themenpraefix.
         * Beim Praefixwechsel und beim Abschalten von MQTT werden die
         * zurueckbehaltenen Themen darunter sofort geleert; der UDP-Eingang
         * des Gateways verwirft aber unter Last. Die Deinstallation leert
         * deshalb dieses Praefix ein zweites Mal. Leer heisst: kein anderes
         * Praefix war je in Gebrauch. Kein Schalter, keine Wirkung auf den
         * Betrieb - nur ein Vermerk. */
        'mqtt_praefix_alt' => '',
        /* Energie-1 C1 (Entscheidung Nr. 25): die Schreiber-Wache meldet ab
         * Werk (aendert am Haus nichts) und sperrt ab Werk nicht. Fuehrung ab
         * Werk "beide": Loxone und EVCC duerfen schalten, wie bis 0.9.33.
         * Kopf der Funktionen: "Schreiber-Wache" weiter unten. */
        'wache_ein'         => 1,       // mehrere Schreiber im Fenster melden
        'wache_fenster_min' => 15,      // Fenster in Minuten (1..120)
        'wache_lb_melden'   => 0,       // neue Runde zusaetzlich als LoxBerry-Meldung
        'wache_sperren_ein' => 0,       // fremde Schreiber mit 409 abweisen
        'wache_erlaubt'     => '',      // erlaubte Schreiber: Kennung, Adresse oder beides
        'fuehrung'          => 'beide', // beide | loxone | evcc
        /* Gruppe 31 (0.9.38, Entwurf 2.8): alle neuen Schalter ab Werk aus.
         * befehle_mqtt_ein: Befehlsbruecke 1.0.1 (wirkt nur mit mqtt_ein UND steuerung_ein fuer eingreifende
         * Befehle). endpunkt_ein: Lesezweig des HTTP-Endpunkts fuer Loxone - Neuinstallation 0, bestehende
         * Anlagen 1 (Lese-Regel in bm_config() und postupgrade.sh). spotladen_*: Spotpreis-Laden im Plugin
         * (Abnehmer haus/strompreis, Grenze in ENDPREIS ct/kWh). ausgleich_*: Ausgleichsladen auf 100 % bei
         * hoher Zelldrift. Eine Sicherung ohne diese Schluessel behaelt den geltenden Wert (N12). */
        'befehle_mqtt_ein'    => 0,
        'endpunkt_ein'        => 0,
        'spotladen_ein'       => 0,
        'spotladen_geraet'    => 1,
        'spotladen_grenze_ct' => 25,     // Endpreis ct/kWh brutto - nicht der Boersenanteil
        'spotladen_rang'      => 3,      // 0 = aus; sonst nur in den k guenstigsten Stunden
        'spotladen_ziel'      => 80,     // Ziel-Ladezustand in Prozent
        'spotladen_watt'      => 0,      // Ladeleistung - Pflicht (0 = nicht eingestellt)
        'ausgleich_ein'       => 0,
        'ausgleich_start_mv'  => 80,     // Zelldrift, ab der ausgeloest wird
        'ausgleich_rueck_mv'  => 30,     // Rueckkehrschwelle
        'ausgleich_watt'      => 0,      // Ladeleistung - Pflicht
        'ausgleich_max_min'   => 240,    // Hoechstdauer in Minuten
        'ausgleich_abstand_tage' => 7,   // fruehestens wieder nach
        /* 0.9.60: Speicheransicht ohne Anmeldung (ansicht.php), ab Werk aus; eigenes Token, erzeugt in
         * bm_config_speichern(), sobald der Schluessel in der Datei fehlt. */
        'ansicht_ein'         => 0,
        'ansicht_token'       => '',
        'schaubild'           => schaubild_vorgaben(),
    );
}

/**
 * Die zulaessigen Bereiche der Einstellungen - an EINER Stelle.
 *
 * Anlass (B01, 04.09.2026): dieselbe Tabelle stand nur im Speichern-Zweig der
 * Oberflaeche. Das Zurueckspielen einer Sicherung pruefte keinen einzigen
 * Wert. Gemessen: eine Datei mit intervall = "nicht; eine Zahl" und
 * soc_max = 9999 wurde uebernommen - und soc_max = 9999 legt die Ladeschranke
 * still, weil bms_dienst.php gegen genau diesen Wert prueft.
 */
function bm_wert_grenzen()
{
    return array(
        'intervall'           => array(5, 3600),
        'zelltakt'            => array(30, 86400),
        'schreibbremse'       => array(0, 600),
        'totmann'             => array(0, 3600),
        'soc_min'             => array(0, 100),
        'soc_max'             => array(0, 100),
        'verlauf_tage'        => array(1, 365),
        'wartezeit'           => array(0, 30),
        'zeitueberschreitung' => array(1, 30),
        'drift_warnung'       => array(1, 2000),
        'temp_max'            => array(0, 100),
        'temp_min'            => array(-30, 30),   // Gruppe 31 (E3): Kaeltegrenze auch unter 0 Grad
        'evcc_geraet'         => array(1, 99),
        'evcc_ladewatt'       => array(0, 30000),
        'wache_fenster_min'   => array(1, 120),    // Energie-1 C1
        // Gruppe 31 (Entwurf 2.6.3 und 7.4)
        'spotladen_geraet'    => array(1, 99),
        'spotladen_grenze_ct' => array(-20, 100),
        'spotladen_rang'      => array(0, 48),
        'spotladen_ziel'      => array(20, 100),
        'spotladen_watt'      => array(0, 30000),
        'ausgleich_start_mv'  => array(20, 500),
        'ausgleich_rueck_mv'  => array(5, 490),
        'ausgleich_watt'      => array(0, 30000),
        'ausgleich_max_min'   => array(30, 720),
        'ausgleich_abstand_tage' => array(1, 60),
    );
}

/**
 * Einen einzelnen Wert beurteilen. Rueckgabe: '' heisst in Ordnung, sonst
 * der Grund im Klartext.
 *
 * Benutzt vom Speichern-Zweig UND vom Zurueckspielen - das ist der Sinn.
 *
 * Die Muster enden auf \z, nicht auf $: in PCRE passt $ auch vor einem
 * Zeilenumbruch am Ende. Bis 0.9.25 nahm das Zurueckspielen deshalb
 * "aktionstoken": "abc123\n" an, und jede in Loxone eingetragene Adresse
 * war danach stumm ungueltig (gemessen 24.09.2026 unter PHP 7.4 und 8.4;
 * zuerst an AWM-Abfuhr 1.4.10). Die Zahlengrenzen oben trimmen mit Absicht.
 */
function bm_wert_pruefen($schluessel, $wert)
{
    $bm_aw = bm_ansage_wert($schluessel, $wert);     // 0.9.40
    if ($bm_aw !== null) { return $bm_aw ? '' : bm_ansage_warum((string) $schluessel, $wert); }
    $grenzen = bm_wert_grenzen();
    if (isset($grenzen[$schluessel])) {
        if (is_array($wert) || is_object($wert) || is_bool($wert) || $wert === null) {
            return sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
        }
        // Gruppe 31 (E3): ein Minus nur bei Schluesseln mit negativer Untergrenze (temp_min, Preisgrenze).
        $bm_muster = ($grenzen[$schluessel][0] < 0) ? '/^-?[0-9]+$/' : '/^[0-9]+$/';
        if (preg_match($bm_muster, trim((string) $wert)) !== 1) {
            return sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
        }
        $z = (int) $wert;
        if ($z < $grenzen[$schluessel][0] || $z > $grenzen[$schluessel][1]) {
            return sprintf(bm_t('EINST.FEHLER_BEREICH'), $schluessel,
                $grenzen[$schluessel][0], $grenzen[$schluessel][1]);
        }
        return '';
    }
    switch ($schluessel) {
        case 'mqtt_ein':
        case 'steuerung_ein':
        case 'evcc_ein':
        case 'befehle_mqtt_ein':   // Gruppe 31
        case 'endpunkt_ein':
        case 'spotladen_ein':
        case 'ausgleich_ein':
        case 'ansicht_ein':
            return in_array((string) $wert, array('0', '1'), true)
                ? '' : sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
        case 'mitschnitt_bis':
            return (is_int($wert) || preg_match('/^[0-9]{1,12}\z/', (string) $wert) === 1)
                ? '' : sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
        case 'mqtt_topic':
            /* O7: auch kein Schraegstrich am Rand - das Formular weist ihn ab,
             * statt ihn abzuschneiden; dieselbe Beurteilung gilt hier. */
            return (is_string($wert)
                    && preg_match('#^[A-Za-z0-9_\-]([A-Za-z0-9_/\-]{0,62}[A-Za-z0-9_\-])?\z#', $wert) === 1)
                ? '' : bm_t('EINST.FEHLER_TOPIC');
        case 'mqtt_praefix_alt':
            return ($wert === '' || (is_string($wert)
                    && preg_match('#^[A-Za-z0-9_\-]([A-Za-z0-9_/\-]{0,62}[A-Za-z0-9_\-])?\z#', $wert) === 1))
                ? '' : bm_t('EINST.FEHLER_TOPIC');
        case 'aktionstoken':
            /* C9 (Durchgang 29.09.2026): zugelassen ist eine Zeichenkette aus
             * 1 bis 64 Zeichen (Buchstaben, Ziffern, Punkt, Bindestrich, Unterstrich) - dieselbe Beurteilung wie in
             * bm_token() und in der Selbstheilung (bm_token_gueltig()). Bis
             * 0.9.29 galt {0,64} mit _.- : "Array" und ein Token aus einem
             * einzigen Zeichen gingen durch, und ein erratbares Token stand
             * danach in jeder Adresse (gemessen, Befund R[array]). Die LEERE
             * Zeichenkette bleibt zulaessig - 'kein Token gesichert' ist
             * keine unzulaessige Angabe, sondern eine Lage (das Zurueckspielen
             * behaelt dann das bisherige). Eine Liste bekommt ihren eigenen
             * Satz: bis 0.9.29 hiess es dort "muss eine ganze Zahl sein". */
            if (!is_string($wert)) {
                return bm_t('EINST.FEHLER_TOKEN_LISTE');
            }
            return ($wert === '' || bm_token_gueltig($wert))
                ? '' : bm_t('EINST.FEHLER_TOKEN_MUSTER');
        case 'ansicht_token':
            if (!is_string($wert)) {
                return bm_t('ANSICHTSEITE.FEHLER_TOKEN_LISTE');
            }
            return ($wert === '' || bm_token_gueltig($wert))
                ? '' : bm_t('ANSICHTSEITE.FEHLER_TOKEN_MUSTER');
        case 'wache_ein':
        case 'wache_sperren_ein':
        case 'wache_lb_melden':
            /* Energie-1 C1: eine Liste ist keine 0/1 - ohne die Warnung, die
             * (string) auf einer Liste unter PHP 8 ausgaebe. */
            return bm_wache_wert_ok($schluessel, $wert) ? '' : sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
        case 'wache_erlaubt':
            // Energie-1 C1: dieselbe Zerlegung wie der Endpunkt (bm_wache_liste()).
            if (!is_string($wert) || strlen($wert) > 512) {
                return bm_t('EINST.FEHLER_WACHE_LISTE_FORM');
            }
            list(, $bm_wf) = bm_wache_liste($wert);
            return $bm_wf ? sprintf(bm_t('EINST.FEHLER_WACHE_LISTE'), implode(', ', array_slice($bm_wf, 0, 4))) : '';
        case 'fuehrung':
            return bm_wache_wert_ok('fuehrung', $wert) ? '' : bm_t('EINST.FEHLER_FUEHRUNG');
        case 'schaubild':
            return implode(' ', array_map(function ($x) { return schaubild_t($x, array('t' => 'bm_t')); }, schaubild_block_pruefen($wert)));
        case 'geraete':
            return is_array($wert) ? '' : sprintf(bm_t('EINST.FEHLER_ZAHL'), $schluessel);
    }
    return '';
}

/**
 * Eine Geraetezeile beurteilen - dieselbe Beurteilung wie im Formular.
 *
 * Anlass (B04): das Muster fuer die Geraetedatei stand nur im
 * Speichern-Zweig. Gemessen: '/dev/../etc/passwd', '/etc/passwd' und ein
 * Geraetename mit Zeilenumbruch gingen durch bm_geraete() glatt durch,
 * waehrend das Formular alle drei abwies. Der Wert landet in
 * bm_seriell_einstellen() und bm_pyl_befehl().
 */
function bm_geraetedatei_taugt($dev)
{
    $dev = (string) $dev;
    return preg_match('#^/dev/[A-Za-z0-9_/\-\.]{1,60}\z#', $dev) === 1
        && strpos($dev, '..') === false;
}

/* C10/O2/O7 (Durchgang 29.09.2026): die Werte einer Geraetezeile an EINER
 * Stelle beurteilt - vom Formular, vom Zurueckspielen, von bm_geraete() (dem
 * Dienst) und von der Anzeige der Tabelle. Bis 0.9.29 las der Dienst
 * !empty($g['schreiben']) - "nein" gab das Schreiben frei -, waehrend die
 * Seite "Ja" nur bei '1' zeigte. */
if (!defined('BM_NAME_HOECHSTENS')) {
    define('BM_NAME_HOECHSTENS', 64);   // Zeichen; gewaehlt, nicht gemessen
}

/** Ein Geraetename: Text, hoechstens BM_NAME_HOECHSTENS Zeichen, ohne
 *  Steuerzeichen und ohne Anfuehrungszeichen (abgewiesen, nicht entfernt). */
function bm_geraetename_taugt($name)
{
    if (!is_string($name)) {
        return false;
    }
    return preg_match('/^[^\x00-\x1F\x7F"\']{0,' . (int) BM_NAME_HOECHSTENS . '}\z/u', $name) === 1;
}

/** Steht das Schreiben fuer diese Zeile frei? Nur die ganze Zahl 1 oder der
 *  Text "1" - alles andere heisst nein (geschlossen). */
function bm_schreiben_an($wert)
{
    return ($wert === 1 || $wert === '1') ? 1 : 0;
}

/** Vorzeichen einer Zeile: -1 nur bei -1 oder "-1", sonst die Hausvorgabe 1. */
function bm_vorzeichen_wert($wert)
{
    return ($wert === -1 || $wert === '-1') ? -1 : 1;
}

/**
 * Taugt ein Aktionstoken? (C9, Durchgang 29.09.2026)
 *
 * Eine Zeichenkette aus 1 bis 64 Zeichen (Buchstaben, Ziffern, Punkt, Bindestrich, Unterstrich). Das Plugin selbst
 * wuerfelt 24 Zeichen aus Kleinbuchstaben und Ziffern (bm_token_erzeugen()).
 * Bis 0.9.29 wurde ein Token nur mit (string) gewandelt: eine Liste in der
 * Konfiguration oder der Zweitschrift wurde zu "Array", und der Endpunkt
 * nahm danach token=Array an (gemessen, Befund E13 und heilung_liste.php).
 */
function bm_token_gueltig($t)
{
    return is_string($t) && preg_match('/^[A-Za-z0-9_.\-]{1,64}\z/', $t) === 1;
}

/**
 * Eine Datei unteilbar schreiben, Rechte VOR dem Inhalt (C11).
 *
 * Nebendatei mit Prozessnummer und Zufall, erst leer anlegen und schuetzen,
 * dann fuellen, dann umbenennen. Verglichen wird mit der vollen Laenge: eine
 * kurze Schreibung ist genauso kaputt wie keine (Regeln/03, "atomar
 * schreiben"). Rueckgabe true nur, wenn die Datei vollstaendig dasteht.
 */
function bm_datei_schreiben($pfad, $inhalt, $rechte = 0600)
{
    $inhalt = (string) $inhalt;
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $tmp = $pfad . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    $fh = @fopen($tmp, 'c');
    if ($fh === false) {
        return false;
    }
    fclose($fh);
    @chmod($tmp, $rechte);
    if (@file_put_contents($tmp, $inhalt) !== strlen($inhalt)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    @chmod($pfad, $rechte);
    return true;
}

/**
 * O1 (Durchgang 29.09.2026): Einmalmeldung fuer Post/Redirect/Get, Bauart
 * AudiConnect 0.9.22. Jeder POST der Oberflaeche endet mit 303; was er zu
 * melden hat, liegt bis zum naechsten GET (hoechstens 120 s) in einer Datei
 * mit 0600 im Datenordner und wird beim Lesen geloescht. Bis 0.9.29 wurde die
 * Antwort direkt gezeichnet - ein Neuladen schickte den POST noch einmal
 * (gemessen: "Neues Token" dreimal = drei Tokens).
 */
function bm_einmal_schreiben(array $daten)
{
    $p = bm_paths();
    if ($p['datadir'] === '' || !is_dir($p['datadir'])) {
        return false;
    }
    $daten['zeit'] = time();
    $js = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($js) && bm_datei_schreiben($p['datadir'] . '/einmalmeldung.json', $js, 0600);
}

/**
 * Ein Profil beurteilen - EINE Quelle fuer das Hochladen eines Profils und
 * fuer die eigenen Profile in einer Sicherung (O10). Rueckgabe: Liste der
 * Beanstandungen (bereits fuer HTML maskiert), leer = taugt.
 * Wortgleich aus dem Handler profil_import der Oberflaeche herausgezogen.
 */
function bm_profil_pruefen($pr)
{
    $bean = array();
    if (!is_array($pr)) {
        return array(bm_t('EINST.FEHLER_PROFIL_JSON'));
    }
    if (!isset($pr['transport']) || !is_string($pr['transport'])
        || !in_array((string) $pr['transport'], bm_transporte(), true)) {
        $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_TRANSPORT'), implode(', ', bm_transporte()));
    }
    foreach (array('name', 'quelle', 'stand') as $pflicht) {
        if (!isset($pr[$pflicht]) || !is_string($pr[$pflicht]) || trim($pr[$pflicht]) === '') {
            $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_PFLICHT'), $pflicht);
        }
    }
    if (isset($pr['stand']) && !in_array($pr['stand'], array('dokumentiert', 'unbestaetigt'), true)) {
        $bean[] = bm_t('EINST.FEHLER_PROFIL_STAND');
    }
    /* 0.9.48: ein Feld darf einen eigenen Stand tragen (bm_feld_stand()) - dokumentiert oder unbestaetigt, seit
     * 0.9.50 auch gemessen; dazu wahlweise 'beleg', woran gemessen wurde (Text, 1 bis 80 Zeichen). */
    foreach ((array) (isset($pr['felder']) ? $pr['felder'] : array()) as $fn => $fd) {
        if (is_array($fd) && array_key_exists('stand', $fd)
            && !in_array($fd['stand'], array('dokumentiert', 'unbestaetigt', 'gemessen'), true)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_FELD_STAND'), bm_e((string) $fn));
        }
        if (is_array($fd) && array_key_exists('beleg', $fd)
            && (!is_string($fd['beleg']) || trim($fd['beleg']) === ''
                || (function_exists('mb_strlen') ? mb_strlen($fd['beleg'], 'UTF-8') : strlen($fd['beleg'])) > 80)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_FELD_BELEG'), bm_e((string) $fn));
        }
    }
    $typen = array('u16', 's16', 'u32', 's32', 'f32', 'u16hi', 'u16lo');
    foreach (array('felder', 'rechnung') as $ab) {
        foreach ((array) (isset($pr[$ab]) ? $pr[$ab] : array()) as $fn => $fd) {
            if (is_array($fd) && isset($fd['typ'])
                && !in_array((string) $fd['typ'], $typen, true)) {
                $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_TYP'),
                    bm_e((string) $fn), bm_e((string) $fd['typ']), implode(', ', $typen));
            }
        }
    }
    /* Gruppe 31 (N4/N5): 'leer' ist eine Zahl oder eine Liste von Zahlen, 'optional' an einem Leseblock
     * true oder false. */
    foreach (array('felder', 'rechnung') as $ab) {
        foreach ((array) (isset($pr[$ab]) ? $pr[$ab] : array()) as $fn => $fd) {
            if (!is_array($fd) || !isset($fd['leer'])) {
                continue;
            }
            foreach ((array) $fd['leer'] as $bm_l) {
                if (!is_int($bm_l) && !(is_string($bm_l) && preg_match('/^[0-9]{1,10}\z/', $bm_l))) {
                    $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_LEER'), bm_e((string) $fn));
                    break;
                }
            }
        }
    }
    foreach ((array) (isset($pr['bloecke']) ? $pr['bloecke'] : array()) as $bm_b) {
        if (is_array($bm_b) && isset($bm_b['optional']) && !is_bool($bm_b['optional'])) {
            $bean[] = bm_t('EINST.FEHLER_PROFIL_OPTIONAL');
            break;
        }
    }
    foreach (bm_profil_doppelregister($pr) as $dr) {
        $bean[] = bm_e($dr);
    }
    $erlaubt = bm_status_felder();
    foreach (array('felder', 'rechnung') as $ab) {
        foreach ((array) (isset($pr[$ab]) ? $pr[$ab] : array()) as $f => $u) {
            if (!isset($erlaubt[$f])) {
                $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL_FELD'), bm_e($f), $ab);
            }
        }
    }
    return $bean;
}

function bm_einmal_lesen()
{
    $f = bm_paths()['datadir'] . '/einmalmeldung.json';
    if (!is_file($f)) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) {
        return null;
    }
    $aus = array();
    foreach (array('meldungen', 'fehler', 'warnungen') as $k) {   // Gruppe 31: warnungen (gelb, B13)
        $aus[$k] = array();
        if (isset($d[$k]) && is_array($d[$k])) {
            foreach ($d[$k] as $m) {
                if (is_string($m)) {
                    $aus[$k][] = $m;
                }
            }
        }
    }
    $aus['test'] = (isset($d['test']) && is_string($d['test'])) ? $d['test'] : '';
    $aus['tab'] = (isset($d['tab']) && is_string($d['tab'])) ? $d['tab'] : '';
    // X-2: die abgewiesenen Eingaben eines Formulars (bm_eingaben_sammeln()).
    $aus['eingaben'] = (isset($d['eingaben']) && is_array($d['eingaben'])) ? $d['eingaben'] : null;
    return $aus;
}

/* ==================================================================
 * X-2 (Regeln/04, Hausregel seit 30.09.2026): nach einer Beanstandung
 * stehen die eingetippten Werte wieder im Formular.
 *
 * Seit der Umleitung nach jedem POST (O1) zeigte der GET nach einer
 * Beanstandung die GESPEICHERTEN Werte - wer drei Felder richtig und eines
 * falsch eingab, tippte alle vier neu. Jetzt reisen die Felder des einen
 * beanstandeten Formulars mit der Einmalmeldung (0600, Datenordner,
 * hoechstens 120 s, beim GET gelesen und geloescht) und werden beim GET
 * eingefuellt; das beanstandete Feld traegt die Klasse sm-beanstandet.
 * Nur nach einer Beanstandung - nach erfolgreichem Speichern zeigt der GET
 * die gespeicherten Werte. Ein Wert, der kein UTF-8 ist oder laenger als
 * 256 Byte, reist nicht mit (dann steht der gespeicherte Wert da).
 * Geheimnisse stehen in keinem dieser Formulare.
 * ================================================================== */
function bm_eingabe_felder($form)
{
    $leer = array('skalar' => array(), 'haken' => array(), 'zeilen' => array());
    $felder = array(
        'speichern' => array(
            'skalar' => array('intervall', 'zelltakt', 'zeitueberschreitung', 'drift_warnung',
                              'verlauf_tage', 'temp_max', 'temp_min', 'totmann', 'soc_min', 'soc_max',
                              'schreibbremse', 'wartezeit', 'evcc_geraet', 'evcc_ladewatt',
                              'wache_fenster_min', 'wache_erlaubt', 'fuehrung',
                              // Gruppe 31: Spotpreis-Laden im Plugin und Ausgleichsladen
                              'spotladen_geraet', 'spotladen_grenze_ct', 'spotladen_rang', 'spotladen_ziel',
                              'spotladen_watt', 'ausgleich_start_mv', 'ausgleich_rueck_mv', 'ausgleich_watt',
                              'ausgleich_max_min', 'ausgleich_abstand_tage'),
            'haken'  => array('steuerung_ein', 'evcc_ein', 'wache_ein', 'wache_lb_melden',
                              'wache_sperren_ein', 'spotladen_ein', 'ausgleich_ein', 'ansicht_ein'),
            'zeilen' => array('g_name', 'g_profil', 'g_ip', 'g_port', 'g_unit', 'g_dev', 'g_baud',
                              'g_nennkapaz', 'g_max_laden', 'g_max_entladen', 'g_vorzeichen',
                              'g_schreiben', 'g_tuerme')),
        'mqtt'      => array('skalar' => array('mqtt_topic'), 'haken' => array('mqtt_ein', 'befehle_mqtt_ein'),
                             'zeilen' => array()),
        'trocken'   => array('skalar' => array('test_geraet', 'test_watt'), 'haken' => array(),
                             'zeilen' => array()),
    );
    return isset($felder[$form]) ? $felder[$form] : $leer;
}

/** X-2: nur Text, hoechstens 256 Byte, gueltiges UTF-8 - sonst null. */
function bm_eingabe_text($w)
{
    return (is_string($w) && strlen($w) <= 256 && preg_match('//u', $w) === 1) ? $w : null;
}

/** X-2: die Felder des beanstandeten Formulars fuer die Einmalmeldung.
 *  $falsch: beanstandete Felder, 'feld' oder 'feld.zeile' (0-basiert). */
function bm_eingaben_sammeln($form, array $post, array $falsch)
{
    $f = bm_eingabe_felder($form);
    $werte = array();
    foreach ($f['skalar'] as $k) {
        $t = isset($post[$k]) ? bm_eingabe_text($post[$k]) : null;
        if ($t !== null) {
            $werte[$k] = $t;
        }
    }
    foreach ($f['haken'] as $k) {
        $werte[$k] = isset($post[$k]) ? '1' : '0';
    }
    foreach ($f['zeilen'] as $k) {
        $liste = (isset($post[$k]) && is_array($post[$k])) ? array_values($post[$k]) : array();
        $werte[$k] = array();
        for ($i = 0; $i < 6; $i++) {
            $t = isset($liste[$i]) ? bm_eingabe_text($liste[$i]) : null;
            $werte[$k][$i] = ($t === null) ? '' : $t;
        }
    }
    $mark = array();
    foreach ($falsch as $m) {
        if (is_string($m) && !in_array($m, $mark, true)) {
            $mark[] = $m;
        }
    }
    return array('form' => (string) $form, 'werte' => $werte, 'falsch' => $mark);
}

/** X-2: beim GET die mitgereisten Eingaben setzen (Argument) bzw. abfragen
 *  (ohne Argument). Was nicht die erwartete Form hat, gilt als keine. */
function bm_eingaben($setzen = null)
{
    static $e = null;
    if ($setzen !== null) {
        $e = (is_array($setzen) && isset($setzen['form'], $setzen['werte'], $setzen['falsch'])
              && is_string($setzen['form']) && is_array($setzen['werte'])
              && is_array($setzen['falsch'])) ? $setzen : null;
    }
    return $e;
}

/** X-2: der Wert eines Feldes - eingetippt (nach einer Beanstandung dieses
 *  Formulars) oder gespeichert. $zeile: Zeile der Speichertabelle. */
function bm_eingabe($form, $feld, $gespeichert, $zeile = null)
{
    $e = bm_eingaben();
    if ($e === null || $e['form'] !== $form || !isset($e['werte'][$feld])) {
        return $gespeichert;
    }
    $w = $e['werte'][$feld];
    if ($zeile !== null) {
        $w = (is_array($w) && isset($w[(int) $zeile])) ? $w[(int) $zeile] : null;
    }
    return is_string($w) ? $w : $gespeichert;
}

/** X-2: Klasse fuer das beanstandete Feld (rot umrandet), sonst leer. */
function bm_markierung($form, $feld, $zeile = null)
{
    $e = bm_eingaben();
    if ($e === null || $e['form'] !== $form) {
        return '';
    }
    $n = ($zeile === null) ? (string) $feld : $feld . '.' . (int) $zeile;
    return in_array($n, $e['falsch'], true) ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}

function bm_json_lesen($pfad)
{
    if (!is_file($pfad)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * Erst in eine Nebendatei, dann umbenennen - so liest niemand eine halb
 * geschriebene Datei.
 *
 * Der Name der Nebendatei traegt seit 0.9.1 die Prozessnummer und einen
 * Zufallsanteil. Vorher hiess sie schlicht <datei>.tmp, und die ist NICHT
 * eindeutig: der Dienst schreibt loxone.json im Takt, die Oberflaeche kann
 * im selben Augenblick speichern. Beide schrieben dann in dieselbe
 * Nebendatei, und was am Ende umbenannt wurde, war eine Mischung aus zwei
 * JSON-Dokumenten - also keines.
 *
 * Warum das Ergebnis von json_encode geprueft wird: bei ungueltigem UTF-8
 * liefert es false, und file_put_contents macht daraus eine LEERE Datei -
 * mit Rueckgabe 0, also nicht false. Die Pruefung 'geschrieben === false'
 * greift dann nie, und der Verlust wird als Erfolg gemeldet.
 */
function bm_json_schreiben($pfad, $daten, $rechte = null, $melden = true)
{
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        /* 0.9.45: $melden = false nur fuer die absichtliche Probe des Selbsttests (bms_dienst.php, Pruefung 4).
         * Bis 0.9.44 schrieb jeder Selbsttestlauf "selbsttest.json liess sich nicht als JSON schreiben" ins
         * Protokoll - eine Fehlerzeile fuer etwas, das gerade gelingen sollte. */
        if (!$melden) { return false; }
        // Nicht still scheitern. Ein einzelnes ungueltiges Byte - etwa aus
        // der Ausgabe von stty in einer Nicht-UTF-8-Umgebung - liesse sonst
        // das Abbild fuer Loxone auf ewig auf dem alten Stand stehen, ohne
        // dass irgendwo etwas davon zu lesen waere.
        bm_log_gebremst('json_' . basename($pfad),
            'Die Datei ' . basename($pfad) . ' liess sich nicht als JSON schreiben: '
            . json_last_error_msg() . '. Der bisherige Inhalt bleibt unveraendert.', 600);
        return false;
    }
    $tmp = $pfad . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    /* B33: Rechte VOR dem Inhalt. Bis 0.9.15 wurde erst geschrieben und dann
     * chmod gerufen - dazwischen lag ein Fenster, in dem das Aktionstoken fuer
     * jeden lokalen Benutzer lesbar war. Der Kommentar ueber bm_merkwort()
     * stellt genau diese Regel auf; der Code hielt sie an drei Stellen nicht.
     * Erst leer anlegen, dann schuetzen, dann fuellen. */
    if ($rechte !== null) {
        $fh = @fopen($tmp, 'c');
        if ($fh === false) {
            return false;
        }
        fclose($fh);
        @chmod($tmp, $rechte);
    }
    if (@file_put_contents($tmp, $json) !== strlen($json)) {
        @unlink($tmp);
        return false;
    }
    if ($rechte !== null) {
        @chmod($tmp, $rechte);
    }
    if (!@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Liegengebliebene Nebendateien wegraeumen.
 *
 * Ein zur Unzeit abgeschossener Prozess hinterlaesst eine .tmp.*-Datei. Eine
 * einzelne stoert nicht, tausend schon.
 */
function bm_tmp_aufraeumen($ordner, $alter = 3600)
{
    foreach ((array) glob($ordner . '/*.tmp.*') as $t) {
        if (is_file($t) && (time() - filemtime($t)) > $alter) {
            @unlink($t);
        }
    }
}

/**
 * Prozessweite Schreibsperre fuer den unangemeldeten Bereich.
 *
 * Anlass (B03, 04.09.2026): webfrontend/html/index.php ruft bm_config() VOR
 * der Tokenpruefung. Die Selbstheilung darin legte den Konfigurationsordner
 * an und spielte die Zweitschrift zurueck - ein Aufruf OHNE Token genuegte,
 * gemessen. Wer die Konfiguration loescht, um das Plugin stillzulegen, hatte
 * sie danach samt altem Aktionstoken zurueck.
 *
 * Warum eine Sperre und kein Parameter: bm_config() wird auch mittelbar
 * gerufen - ueber bm_geraete(), bm_werte(), bm_token(). Ein Parameter an
 * EINER Aufrufstelle waere von jedem inneren Aufrufer wieder aufgehoben. Die
 * Sperre gilt fuer den ganzen Prozess und wird in der ersten Zeile des
 * Endpunkts gesetzt.
 */
function bm_nur_lesen($setzen = null)
{
    static $an = false;
    if ($setzen !== null) {
        $an = (bool) $setzen;
    }
    return $an;
}

/**
 * Der ZUERST festgestellte Zustand der Konfiguration.
 *
 * Anlass (B02): die Selbstheilung beseitigt den Schaden im selben
 * Seitenaufruf. Eine Pruefzeile, die danach fragt, sieht eine heile Datei und
 * meldet 'in Ordnung' - der Bediener erfaehrt nie, dass etwas war. Der erste
 * Befund wird deshalb festgehalten und von einem spaeteren 'ok' NICHT
 * ueberschrieben.
 *
 * Werte: ok | fehlt | leer | kaputt | aus der Zweitschrift |
 *        kaputt ohne Zweitschrift
 */
function bm_konfig_lage($setzen = null)
{
    static $lage = null;
    if ($setzen !== null && $lage === null) {
        $lage = (string) $setzen;
    }
    return $lage === null ? 'ok' : $lage;
}

/**
 * Taugt eine Zeichenkette als Konfiguration MIT Geheimnis?
 *
 * Die Selbstheilung entscheidet nach INHALT, nicht nach Form. Eine halb
 * geschriebene Datei ist weder leer noch '{}': bis 0.9.15 wurde sie deshalb
 * nicht geheilt, bm_json_lesen() gab stumm ein leeres Feld zurueck, das
 * Aktionstoken war fort, die Oberflaeche wuerfelte ein neues - und
 * bm_config_speichern() kopierte es ueber die Zweitschrift. Gemessen am
 * 04.09.2026: nach EINEM Oeffnen der Oberflaeche waren Konfiguration und
 * Zweitschrift auf Werkseinstellung, ohne eine Zeile im Protokoll.
 */
function bm_konfig_taugt($roh)
{
    $roh = trim((string) $roh);
    if (in_array($roh, array('', '{}', '[]'), true)) {
        return false;
    }
    $d = json_decode($roh, true);
    /* C9: das Token muss taugen, nicht nur "nicht leer" sein. Eine
     * Zweitschrift mit dem Token als Liste galt bis 0.9.29 als heilbar -
     * (string) machte "Array" daraus, und danach nahm der Endpunkt
     * token=Array an (gemessen, heilung_liste.php). */
    return is_array($d) && isset($d['aktionstoken'])
        && bm_token_gueltig($d['aktionstoken']);
}

function bm_config()
{
    $p = bm_paths();
    $darf = !bm_nur_lesen();
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';

    if ($roh === '') {
        $zustand = is_file($p['config']) ? 'leer' : 'fehlt';
    } elseif ($roh === '{}' || $roh === '[]') {
        $zustand = 'leer';
    } elseif (is_array(json_decode($roh, true))) {
        $zustand = 'ok';
    } else {
        $zustand = 'kaputt';
    }

    if ($zustand !== 'ok') {
        $sicher = is_file($p['sicherung'])
            ? trim((string) @file_get_contents($p['sicherung'])) : '';
        $heilbar = bm_konfig_taugt($sicher);

        if ($zustand === 'kaputt') {
            /* Eine beschaedigte Datei wird NICHT ueberschrieben, sondern zur
             * Seite gelegt. Sie ist das einzige, was von den Einstellungen
             * noch da ist, wenn auch die Zweitschrift nichts taugt. */
            if ($darf && !is_file($p['config'] . '.kaputt')) {
                // C11: Rechte vor dem Inhalt - copy() legte mit der umask an
                // (0644 in WSL gemessen), und das Token war kurz lesbar.
                bm_datei_schreiben($p['config'] . '.kaputt', (string) @file_get_contents($p['config']), 0600);
            }
            bm_log_gebremst('kaputt', 'Die Konfiguration ' . basename($p['config'])
                . ' ist kein gueltiges JSON. Eine Abschrift liegt als '
                . basename($p['config']) . '.kaputt daneben. '
                . ($heilbar ? 'Der Stand wird aus der Zweitschrift wiederhergestellt.'
                            : 'Die Zweitschrift traegt kein Aktionstoken - es gibt '
                            . 'nichts wiederherzustellen. Alle Adressen im Miniserver '
                            . 'muessen nach dem naechsten Speichern neu uebernommen werden.'),
                3600);
        }

        if ($heilbar && $darf) {
            @mkdir($p['configdir'], 0775, true);
            // C11: Rechte vor dem Inhalt, volle Laenge geprueft (bis 0.9.29
            // copy() und danach chmod).
            if (bm_datei_schreiben($p['config'], $sicher, 0600)) {
                bm_konfig_lage('aus der Zweitschrift');
                $roh = $sicher;
                $zustand = 'ok';
            }
        } elseif ($zustand === 'kaputt') {
            bm_konfig_lage($heilbar ? 'kaputt' : 'kaputt ohne Zweitschrift');
        } else {
            bm_konfig_lage($zustand);
        }
    }
    bm_konfig_lage($zustand === 'ok' ? 'ok' : $zustand);

    $d = bm_bestand_lese_regel(json_decode($roh, true));
    $cfg = array_merge(bm_vorgaben(), is_array($d) ? $d : array());
    // Die EVCC-Felder werden hier begrenzt und nicht erst beim Benutzen: sie
    // koennen auch aus einer von Hand bearbeiteten Datei kommen.
    $cfg['evcc_ein']      = empty($cfg['evcc_ein']) ? 0 : 1;
    $cfg['evcc_geraet']   = max(1, min(99, (int) $cfg['evcc_geraet']));
    $cfg['evcc_ladewatt'] = max(0, min(30000, (int) $cfg['evcc_ladewatt']));
    // Gruppe 31: die neuen Haken tragen 0 oder 1, die Zahlen bleiben in ihren Grenzen.
    foreach (bm_haken_g31() as $bm_hk) {
        $cfg[$bm_hk] = empty($cfg[$bm_hk]) ? 0 : 1;
    }
    foreach (array('spotladen_geraet', 'spotladen_grenze_ct', 'spotladen_rang', 'spotladen_ziel',
                   'spotladen_watt', 'ausgleich_start_mv', 'ausgleich_rueck_mv', 'ausgleich_watt',
                   'ausgleich_max_min', 'ausgleich_abstand_tage') as $bm_zk) {
        $bm_gr = bm_wert_grenzen()[$bm_zk];
        $cfg[$bm_zk] = max($bm_gr[0], min($bm_gr[1], (int) $cfg[$bm_zk]));
    }
    return $cfg;
}

/**
 * Gruppe 31 (E-E13, E-E5): Lese-Regel fuer den Bestand - eine eingerichtete Datei ohne endpunkt_ein
 * behaelt den HTTP-Lesezweig (1), ohne mqtt_ein bleibt MQTT aus (0, wie vor 0.9.38). Keine Datei oder
 * "{}" (Neuinstallation): die Vorgaben. Seit 0.9.47 eine eigene Funktion, weil bm_config() und
 * bm_config_vervollstaendigen() sie beide brauchen - an EINER Stelle.
 */
function bm_bestand_lese_regel($d)
{
    if (is_array($d) && $d) {
        $bm_eingerichtet = bm_endpunkt_lese_regel(array_diff_key($d, array('endpunkt_ein' => 1)));
        if (!array_key_exists('mqtt_ein', $d) && !empty($bm_eingerichtet['endpunkt_ein'])) {
            $d['mqtt_ein'] = 0;
        }
        $d = bm_endpunkt_lese_regel($d);
    }
    return $d;
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (11.11.2026),
 *  damit json_encode() sie als {} und nicht als [] schreibt - oben wie verschachtelt, auch unter fremden
 *  Schluesseln. Nur fuer bm_config_vervollstaendigen(); das Speichern im Formular bleibt, wie es ist.
 *  Bauart Bewaesserung 0.9.56 (bw_json_leere_objekte()). */
function bm_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = bm_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = bm_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/* ==================================================================
 * Lade-Beanstandungen (0.9.57; Regeln/05, Sicherungsmodul 1.3.0)
 *
 * bm_config() bringt eine von Hand verbogene Datei fuer den Betrieb in ihre Grenzen (EVCC, Spotpreis-Laden,
 * Ausgleichsladen, Haken 0/1). Das bleibt - aber jede solche Ersetzung wird gemeldet (Reiter Test rot, Seite gelb,
 * einmal ins Protokoll) und nie in die Datei zurueckgeschrieben; ebenso jeder gespeicherte Wert, den die Pruefung der
 * Sicherung (bm_wert_pruefen(), bm_sicherung_quer()) abweisen wuerde.
 * ================================================================== */

/** Die rohen Werte von batteriebms.json (ohne jede Normierung), null = keine lesbare Datei. Schreibt nichts. */
function bm_lade_roh()
{
    $p = bm_paths();
    clearstatcache(true, $p['config']);
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $d = ($roh !== '' && $roh[0] === '{') ? json_decode($roh, true) : null;
    return is_array($d) ? $d : null;
}

/** Die Beschreibung fuer die Lade-Beanstandungen; geheim sind die Sprechtoken (aktionstoken und der Teil profile
 *  immer). $maskiert = false fuer Vergleich und Schreiben; Seite und Reiter Test geben die Saetze unmaskiert aus und
 *  nehmen deshalb die maskierte Form. */
function bm_lade_b($maskiert = true)
{
    $b = bm_sicherung_beschreibung();
    $b['geheim'] = array_merge($b['geheim'], array_map(function ($n) { return 'tts.' . $n; }, ansage_geheim()));
    $b['e'] = $maskiert ? 'bm_e' : function ($s) { return (string) $s; };
    return $b;
}

/** Der verwendete Stand mit dem Sprachblock, wie er im Betrieb gilt (ein ungueltiger als 'aus'). */
function bm_lade_verwendet($cfg = null)
{
    if (!is_array($cfg)) { $cfg = bm_config(); }
    if (is_array($cfg) && array_key_exists('tts', $cfg)) { $cfg['tts'] = bm_tts($cfg); }
    return $cfg;
}

/** Die Lade-Beanstandungen: rohe Dateiwerte gegen den verwendeten Stand ($cfg, sonst bm_config()). */
function bm_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = bm_lade_roh();
    if ($d === null) { return array(); }
    return sicherung_lade_beanstandungen(bm_lade_b($maskiert), $d, bm_lade_verwendet($cfg));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function bm_lade_behalten(array $cfg)
{
    $d = bm_lade_roh();
    if ($d === null) { return $cfg; }
    $v = bm_lade_verwendet();
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(bm_lade_b(false), $d, $v));
    return $cfg;
}

/** Dienst (bin/bms_dienst.php, beim Start): fehlende Einstellungen eintragen, dann die Lade-Beanstandungen einmal
 *  melden. Rueckgabe wie bm_config_vervollstaendigen(). */
function bm_dienst_pflege()
{
    $r = bm_config_vervollstaendigen();
    bm_lade_melden(bm_lade_beanstandungen());     // Kennung D
    return $r;
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function bm_lade_melden(array $beanst)
{
    $d = bm_paths()['datadir'];
    if ($d === '' || (!is_dir($d) && !@mkdir($d, 0775, true))) { return; }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        bm_log(sicherung_lade_protokollzeile($beanst));
    }
}

/**
 * Fehlende Schluessel EINMAL mit ihrer Vorgabe in die Datei schreiben (seit 0.9.47).
 *
 * Regeln/05 ("Die Konfiguration wird vervollstaendigt, nicht nur ergaenzt"),
 * Bauform Docker NG 1.3.7. Bis 0.9.46 ergaenzte bm_config() fehlende
 * Schluessel nur im Speicher; in die Datei kamen sie erst beim naechsten
 * Speichern im Formular. Aufgerufen beim Dienststart (bin/bms_dienst.php),
 * vor dem ersten Lesen der Konfiguration.
 *
 * - Nur an einer Datei, die bm_konfig_taugt() besteht (JSON-Objekt mit
 *   tauglichem Aktionstoken). Eine fehlende, leere oder kaputte Datei ist
 *   Sache der Selbstheilung in bm_config(); hier wird nichts angelegt.
 * - Geschrieben werden die WERTE AUS DER DATEI, unveraendert, plus die
 *   fehlenden Schluessel - nicht die von bm_config() begrenzten Werte.
 *   Fehlende Schluessel bekommen den Wert, mit dem bm_config() sie liest:
 *   die Vorgabe, bei endpunkt_ein und mqtt_ein die Lese-Regel fuer den
 *   Bestand (bm_bestand_lese_regel) - sonst schaltete das Vervollstaendigen
 *   den HTTP-Lesezweig einer bestehenden Anlage still ab.
 * - Fremde Schluessel bleiben stehen; geschrieben wird nur, wenn etwas fehlt.
 * - Geschrieben ueber bm_config_speichern() (0600, Zweitschrift wie beim
 *   Speichern im Formular), unter der Sperre token.lock.
 * - Im unangemeldeten Bereich (bm_nur_lesen) geschieht nichts.
 *
 * Rueckgabe: Liste der eingetragenen Schluessel (leer = nichts zu tun).
 */
function bm_config_vervollstaendigen()
{
    if (bm_nur_lesen()) {
        return array();
    }
    $p = bm_paths();
    clearstatcache(true, $p['config']);
    /* 0.9.57 (Lade-Beanstandungen, Regeln/05): vervollstaendigt wird jede Datei mit nicht leerem Token, auch einem
     * formwidrigen (es bleibt stehen und wird gemeldet); bis 0.9.56 nur eine, die bm_konfig_taugt() bestand - bei einem
     * formwidrigen Token fehlten neue Schluessel fuer immer. Die Zweitschrift zieht bm_config_speichern() weiter nur mit
     * formgueltigem Token nach. */
    $bm_vd = is_file($p['config']) ? json_decode(trim((string) @file_get_contents($p['config'])), true) : null;
    if (!is_array($bm_vd) || !isset($bm_vd['aktionstoken']) || !is_string($bm_vd['aktionstoken'])
        || $bm_vd['aktionstoken'] === '') {
        return array();
    }
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    $fp = @fopen($p['datadir'] . '/token.lock', 'c+');
    if ($fp === false || !@flock($fp, LOCK_EX)) {
        if ($fp !== false) {
            fclose($fp);
        }
        return array();
    }
    $fehlend = array();
    $gescheitert = false;
    // zweiter Blick unter der Sperre - die Oberflaeche kann eben gespeichert haben
    clearstatcache(true, $p['config']);
    $roh = is_file($p['config']) ? (string) @file_get_contents($p['config']) : '';
    $bm_vd = json_decode(trim($roh), true);     // 0.9.57: dasselbe Merkmal wie oben (nicht leeres Token)
    if (is_array($bm_vd) && isset($bm_vd['aktionstoken']) && is_string($bm_vd['aktionstoken'])
        && $bm_vd['aktionstoken'] !== '') {
        $datei = json_decode(trim($roh), true);
        // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme beim
        // Schreiben als [] zurueck - der Rohwert wird erhalten, bevor ergaenzt wird (11.11.2026).
        $datei = bm_json_leere_objekte($datei, json_decode(trim($roh)));
        $gelesen = bm_bestand_lese_regel($datei);
        foreach (bm_vorgaben() as $k => $w) {
            if (!array_key_exists($k, $datei)) {
                $datei[$k] = array_key_exists($k, $gelesen) ? $gelesen[$k] : $w;
                $fehlend[] = $k;
            }
        }
        if ($fehlend && !bm_config_speichern($datei)) {
            $gescheitert = true;
        }
    }
    @flock($fp, LOCK_UN);
    fclose($fp);
    if ($gescheitert) {
        bm_log_gebremst('vervollstaendigen', 'Die Konfiguration liess sich nicht vervollstaendigen '
            . '(Schreiben scheiterte). Es fehlen weiter: ' . implode(', ', $fehlend) . '.', 3600);
        return array();
    }
    if ($fehlend) {
        bm_log('Konfiguration vervollstaendigt, mit Vorgabe eingetragen: ' . implode(', ', $fehlend));
    }
    return $fehlend;
}

/** Woran die Meldungen einen Speicher wiedererkennen: seine Anschrift. Die Nummer wandert, wenn eine Zeile der Liste wegfaellt. */
function bm_meld_kennung($g)
{
    $a = array();
    foreach (array('ip', 'geraetedatei', 'port', 'unit') as $k) { $a[] = isset($g[$k]) && is_scalar($g[$k]) ? trim((string) $g[$k]) : ''; }
    if ($a[0] . $a[1] === '' || $a[2] === '' || $a[3] === '') { $a[] = isset($g['profil']) && is_scalar($g['profil']) ? (string) $g['profil'] : ''; }
    return 'g' . substr(md5(implode('|', $a)), 0, 8);
}

/** Rueckt ein Geraet auf eine andere Nummer oder bekommt eine Nummer ein anderes Geraet, zieht das unter der Nummer Gemerkte mit.
 *  $vor, $nach: Nummer => Anschrift, $dateien: Pfade mit %d. */
function bm_merker_umziehen(array $vor, array $nach, array $dateien)
{
    $inhalt = array();
    $weg = array_diff_assoc($vor, $nach);
    $dazu = array_diff_assoc($nach, $vor);
    foreach ($weg + $dazu as $n => $a) {
        foreach ($dateien as $f) {
            if (isset($weg[$n])) { $inhalt[$a][$f] = meld_merker_lesen(sprintf($f, $n)); }
            meld_merker_schreiben(sprintf($f, $n), '');
        }
    }
    foreach ($dazu as $n => $a) {
        foreach (isset($inhalt[$a]) ? $inhalt[$a] : array() as $f => $text) {
            if ($text !== '') { meld_merker_schreiben(sprintf($f, $n), $text, 0600); }
        }
    }
}

function bm_config_speichern($cfg, $lade_behalten = true)
{
    $p = bm_paths();
    /* 0.9.57 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn "Dateiwert behalten"): ein beim Laden
     * beanstandetes Feld, das der neue Stand nicht geaendert hat, behaelt seinen gespeicherten Wert - jeder Speicherweg
     * liest bm_config(), aendert einen Teil und schreibt hier ganz zurueck. Nicht beim Zurueckspielen und nicht beim
     * Knopf "Angezeigte Werte uebernehmen" ($lade_behalten = false). */
    if ($lade_behalten && is_array($cfg)) { $cfg = bm_lade_behalten($cfg); }
    /* 0.9.60: das Ansichtstoken entsteht einmal - beim ersten Schreiben, das den Schluessel in die Datei bringt
     * (Regeln/05: array_key_exists, nicht empty). Steht er dort, auch leer, bleibt er, wie er ist. */
    if (is_array($cfg) && !bm_nur_lesen() && (!isset($cfg['ansicht_token']) || $cfg['ansicht_token'] === '')) {
        $bm_ar = bm_lade_roh();
        if (!is_array($bm_ar) || !array_key_exists('ansicht_token', $bm_ar)) {
            $cfg['ansicht_token'] = bm_token_erzeugen();
        }
    }
    $bisher = bm_config(false);
    $eben_ein = !empty($cfg['wache_lb_melden']) && empty($bisher['wache_lb_melden']);
    // Die Konfiguration enthaelt das Aktionstoken - deshalb 0600, nicht 0644.
    if (!bm_json_schreiben($p['config'], $cfg, 0600)) {
        return false;
    }
    $liste = function ($c) { $l = array(); foreach (isset($c['geraete']) ? array_values((array) $c['geraete']) : array() as $i => $g) { $l[$i + 1] = bm_meld_kennung($g); } return $l; };
    bm_merker_umziehen($liste($bisher), $liste($cfg), array($p['datadir'] . '/schreiber_geraet%d.json', $p['datadir'] . '/wache_runde_geraet%d'));
    if ($eben_ein) { foreach (bm_geraete() as $nr => $g) { meld_merker_schreiben(bm_wache_runde_datei($nr), '|', 0600); } }     // '|': eingeschaltet, noch niemand genannt
    /* Die Zweitschrift wird NUR mitgezogen, wenn der geschriebene Stand das
     * Geheimnis wirklich traegt (B02). Sonst ueberschreibt eine
     * Werkseinstellung, die gerade erst aus einem Fehler entstanden ist, die
     * letzte brauchbare Sicherung - und dann ist nichts mehr da. */
    if (isset($cfg['aktionstoken']) && bm_token_gueltig($cfg['aktionstoken'])) {
        /* C11: die Zweitschrift ueber denselben unteilbaren Weg, Rechte vor
         * dem Inhalt. Bis 0.9.29 copy() und danach chmod - beim ersten
         * Anlegen stand die Datei mit dem Token kurz mit 0644 da (in WSL
         * gemessen, umask 022), und ein misslungenes Kopieren blieb stumm. */
        if (!bm_json_schreiben($p['sicherung'], $cfg, 0600)) {
            bm_log_gebremst('zweitschrift', 'Die Zweitschrift ' . $p['sicherung']
                . ' liess sich nicht schreiben. Die Konfiguration selbst ist gespeichert;'
                . ' ein Update oder eine Selbstheilung faende aber den vorigen Stand.', 3600);
        }
    }
    return true;
}

/**
 * Geraeteliste, 1-basiert, nur vollstaendige Eintraege.
 *
 * Unvollstaendige Zeilen werden uebergangen - gemeldet werden sie schon beim
 * Speichern in der Oberflaeche, nicht erst hier.
 */
/**
 * Die Geraetezeilen einer zurueckgespielten Sicherung beurteilen.
 *
 * Dieselben Massstaebe wie im Formular - das ist der Sinn (B01/B04).
 * Rueckgabe: Liste von Beanstandungen, leer heisst in Ordnung.
 */
function bm_geraetezeilen_pruefen($liste, array $zusatzprofile = array())
{
    $bean = array();
    if (!is_array($liste)) {
        return array(bm_t('EINST.FEHLER_KONFIG_FORM'));
    }
    $profile = bm_profile();
    $nr = 0;
    foreach ($liste as $g) {
        $nr++;
        if (!is_array($g)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_PROFIL'), $nr);
            continue;
        }
        $pk = (isset($g['profil']) && is_string($g['profil'])) ? $g['profil'] : '';
        /* O10: ein Profil, das die Sicherung selbst mitbringt
         * ($zusatzprofile), zaehlt als vorhanden. Fehlt es trotzdem, nennt
         * die Abweisung seinen Schluessel - bis 0.9.29 hiess es nur "kein
         * gueltiges Profil gewaehlt", und beim Umzug war nicht zu sehen,
         * welches eigene Profil fehlt. */
        if (!isset($profile[$pk]) && !isset($zusatzprofile[$pk])) {
            $bean[] = ($pk === '') ? sprintf(bm_t('EINST.FEHLER_PROFIL'), $nr)
                : sprintf(bm_t('EINST.FEHLER_PROFIL_FEHLT'), $nr, bm_text_sauber($pk, 60));
            continue;
        }
        /* C10 (Durchgang 29.09.2026): die Werte der Zeile, die bis 0.9.29
         * gar nicht beurteilt wurden. Gemessen: "schreiben": "nein" wurde
         * angenommen und gab das Schreiben FREI (bm_geraete() las
         * !empty()), waehrend die Seite "Nein" zeigte; ein Name als Liste
         * ergab unter PHP 8.5 elf Warnungen in der Seite. Dieselben
         * Massstaebe wie im Formular. */
        if (array_key_exists('schreiben', $g)
            && !in_array($g['schreiben'], array(0, 1, '0', '1'), true)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_SCHREIBEN'), $nr);
        }
        if (array_key_exists('vorzeichen', $g)
            && !in_array($g['vorzeichen'], array(1, -1, '1', '-1'), true)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_VORZEICHEN'), $nr);
        }
        if (array_key_exists('name', $g) && !bm_geraetename_taugt($g['name'])) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_NAME'), $nr, BM_NAME_HOECHSTENS);
        }
        if (array_key_exists('nennkapaz', $g) && $g['nennkapaz'] !== ''
            && (is_array($g['nennkapaz']) || is_bool($g['nennkapaz']) || $g['nennkapaz'] === null
                || preg_match('/^[0-9]{1,4}([.,][0-9]{1,2})?\z/', (string) $g['nennkapaz']) !== 1)) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_KAPAZ'), $nr);
        }
        /* 0.9.48 (Issue #1/#4): Anzahl Tuerme - leer, 1 bis 8, ueber 1 nur bei einem Profil mit Turmabfrage.
         * Dieselbe Beurteilung wie im Formular (bm_tuerme_grund()). */
        if (array_key_exists('tuerme', $g)) {
            $bm_tg = bm_tuerme_grund($g['tuerme'], isset($profile[$pk]) ? $profile[$pk]
                : (isset($zusatzprofile[$pk]) ? $zusatzprofile[$pk] : null));
            if ($bm_tg === 'zahl') {
                $bean[] = sprintf(bm_t('EINST.FEHLER_TUERME'), $nr, BM_TUERME_HOECHSTENS);
            } elseif ($bm_tg === 'profil') {
                $bean[] = sprintf(bm_t('EINST.FEHLER_TUERME_PROFIL'), $nr);
            }
        }
        foreach (array('ip', 'geraetedatei', 'profil') as $bm_tf) {
            if (isset($g[$bm_tf]) && !is_string($g[$bm_tf])) {
                $bean[] = sprintf(bm_t('EINST.FEHLER_ZEILE_TEXT'), $nr, $bm_tf);
            }
        }
        /* Geprueft wird der Wert, der gespeichert wird - nicht eine
         * getrimmte Kopie. Bis 0.9.25 ging "192.168.1.5\n" aus einer
         * Sicherung hier durch und stand danach roh in der Konfiguration
         * (gemessen 24.09.2026). Das Formular speichert ohnehin ohne Rand
         * (trim in $hol(), Handler "Einstellungen speichern"); eine eigene
         * Sicherung trifft das also nicht. */
        $dev = (isset($g['geraetedatei']) && is_string($g['geraetedatei'])) ? $g['geraetedatei'] : '';
        if ($dev !== '' && ($dev !== trim($dev) || !bm_geraetedatei_taugt($dev))) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_DEV'), $nr);
        }
        $ip = (isset($g['ip']) && is_string($g['ip'])) ? $g['ip'] : '';
        if ($ip !== ''
            && preg_match('/^\d{1,3}(\.\d{1,3}){3}\z/', $ip) !== 1
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9\.\-]{1,80}\z/', $ip) !== 1) {
            $bean[] = sprintf(bm_t('EINST.FEHLER_IP'), $nr);
        }
        foreach (array('port' => array(1, 65535), 'unit' => array(0, 247),
                       'baud' => array(300, 921600),
                       'max_laden' => array(0, 30000),
                       'max_entladen' => array(0, 30000)) as $f => $gr) {
            if (!isset($g[$f]) || $g[$f] === '') {
                continue;
            }
            if (is_array($g[$f]) || is_bool($g[$f])
                || preg_match('/^[0-9]{1,6}\z/', (string) $g[$f]) !== 1
                || (int) $g[$f] < $gr[0] || (int) $g[$f] > $gr[1]) {
                $bean[] = sprintf(bm_t('EINST.FEHLER_ZAHL_ZEILE'), $nr,
                    bm_t('EINST.T_' . strtoupper($f)), $gr[0], $gr[1]);
            }
        }
    }
    return $bean;
}

/* ==================================================================
 * Einstellungen sichern und zurueckspielen - gemeinsames Sicherungsmodul
 * (seit 0.9.51, Modul webfrontend/html/sicherung.php, Werkzeuge/gemeinsam/
 * sicherung.php im Arbeitsordner; Entscheidungen des Hausherrn 12.11.2026,
 * fuer diese Linie 14.11.2026).
 *
 * Pruefen und Zurueckspielen macht das Modul. Bis 0.9.50 stand hier eine
 * eigene Pruefung (bm_rueckspiel_pruefen()): ein unbekannter Schluessel oben
 * oder in den Sprachansagen wies die ganze Datei ab, ein unbekanntes Feld einer
 * Geraetezeile ging still in die Konfiguration, ein leerer Wert wies die Datei
 * ab, eine Datei ohne Kennzeichen oder mit dem eines anderen Plugins wurde
 * gelesen wie eine eigene, und ein fehlender Schluessel fiel still auf die
 * Werkseinstellung (array_merge(bm_vorgaben(), ...)). Gemessen 14.11.2026 an
 * 0.9.50 mit Werkzeuge/sicherung_pruefstand.py --profil ist.
 *
 * Seither: der Kopf traegt _plugin = 'LoxBerry-Plugin-BatterieBMS' (Name des
 * Repositorys; bis 0.9.50 gab es kein Kennzeichen) und _fassung; eine Datei
 * mit fremdem Kennzeichen wird abgewiesen, eine ohne nur dann gelesen, wenn
 * sie eine aeltere eigene Sicherung ist (bm_sicherung_alt_erkennen(), ab
 * 0.9.30). Unbekannte Schluessel oben, in den Sprachansagen und in den
 * Geraetezeilen werden verworfen und mit Namen gemeldet; ein leerer Wert
 * ueberschreibt keinen bestehenden; was eine fruehere Fassung nicht kannte
 * (bm_sicherung_spaete_schluessel()), behaelt den geltenden Wert und wird
 * genannt; die uebrigen Schluessel hat jede Fassung mit Kopf geschrieben -
 * fehlen sie, wird die Datei mit ihren Namen abgewiesen.
 *
 * Die eigenen Profile (Datenordner, profile/<schluessel>.json) stehen seit
 * 0.9.51 als Teil "profile" in der Datei (Entscheidung des Hausherrn
 * 14.11.2026: aus dem Kopf heraus). 0.9.30 bis 0.9.50 schrieben sie in den
 * Kopfschluessel _profile; das Modul benennt ihn vor allen Regeln um
 * ('umbenennen'). Jedes Profil geht durch bm_profil_pruefen() wie beim
 * Hochladen eines Profils.
 *
 * Wie bisher: jeder Wert geht durch bm_wert_pruefen() (dieselbe Beurteilung
 * wie im Formular), jede Geraetezeile durch bm_geraetezeilen_pruefen() (die
 * Profile der Datei zaehlen als vorhanden), das Ladezustandsfenster und die
 * Kreuzpruefung der Schreiber-Wache; eine Datei mit Sprechtoken wird
 * abgewiesen; eine halb gueltige Datei aendert nichts; ein Speicher mit
 * offenem Zwang darf nicht von seiner Nummer verdraengt werden
 * ('vorbedingung'). Die Vermerke ansage_token_herkunft und ansage_aus_datei
 * kommen nie aus einer Datei.
 * ================================================================== */

/** Die Beschreibung der Sicherung fuer das gemeinsame Modul (sicherung_bauen(), sicherung_lesen()). */
function bm_sicherung_beschreibung()
{
    $p = bm_paths();
    $tts = array_merge(array_keys(ansage_werk_block()), ansage_geheim());
    $schluessel = array(
        'tts' => sicherung_block($tts, array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))
                                                        + array('fehlt' => 'behalten')))
                 + array(
                     'sichern' => 'ansage_sicherung_bereinigen',
                     'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                         /* Eine Sicherung dieses Plugins traegt nie ein Sprechtoken (seit 0.9.40) - traegt die
                          * Datei eines, wird sie abgewiesen. Gemessen am Block der DATEI, denn Regel 3 des Moduls
                          * setzt ein leeres Feld vorher auf den geltenden Wert. */
                         if (ansage_sicherung_mangel($roh) || bm_ansage_wert('tts', ansage_sicherung_bereinigen($w)) !== true) {
                             return bm_e(bm_ansage_warum('tts', $w));
                         }
                         return '';
                     },
                     'wandeln' => function ($w) {
                         $g = '';
                         return ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, bm_ansage_modi());
                     }),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())),
        'ansage_haken' => sicherung_block(array('alarm', 'ausgleich')),
        'meldung'      => meld_sicherung_knoten(bm_ansage_anlaesse(), bm_meld_k()),     // 0.9.57
        'schaubild'    => schaubild_sicherung_knoten(array('t' => 'bm_t')),
        /* Die Felder einer Geraetezeile, wie das Formular sie schreibt (index.php, Handler "Einstellungen
         * speichern"): gemessen 14.11.2026 an allen Fassungen 0.9.13 bis 0.9.51 - name, profil, ip, geraetedatei,
         * schreiben, vorzeichen, die Zahlenfelder port, unit, baud, max_laden, max_entladen, nennkapaz; tuerme seit
         * 0.9.48. Ohne Zuordnungsschluessel: die Nummer eines Speichers ist seine Stelle in der Liste, ein Eintrag
         * der Datei hat am Ziel kein sicher bestimmbares Gegenstueck (Regeln/05, Regel 3). */
        'geraete' => sicherung_liste(array('name', 'profil', 'ip', 'geraetedatei', 'schreiben', 'vorzeichen', 'port',
                                           'unit', 'baud', 'max_laden', 'max_entladen', 'nennkapaz', 'tuerme')),
    );
    foreach (bm_sicherung_spaete_schluessel() as $s) {
        if (!isset($schluessel[$s])) { $schluessel[$s] = array(); }
        $schluessel[$s]['fehlt'] = 'behalten';
    }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-BatterieBMS',
        /* Der Kopftext wie bis 0.9.50: bm_sicherung_alt_erkennen() erkennt aeltere Sicherungen an seinem Anfang. */
        'hinweis' => bm_t('EINST.SICHERUNG_KOPF'),
        /* _fassung aus der Plugin-Datenbank bzw. plugin.cfg - keine fuenfte Stelle neben den vier, die
         * Werkzeuge/fassung_setzen.py pflegt. */
        'home' => (string) $p['home'], 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => bm_vorgaben(),
        'schluessel' => $schluessel,
        'umbenennen' => array('_profile' => 'profile'),
        'nie_aus_datei' => array('ansage_token_herkunft', 'ansage_aus_datei'),
        'teile' => array('profile' => 'bm_sicherung_profile_lesen'),
        'geheim' => array('ansicht_token'),     // 0.9.60
        'pruefen' => function ($k, $w) {
            $g = bm_wert_pruefen((string) $k, $w);
            /* 0.9.57: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($g === '' && $k === 'mqtt_topic' && hb_bereich($w) !== '') {
                $g = sprintf(bm_t('HAUSBEREICH.SICH_W'), hb_bereich($w));
            }
            return $g === '' ? '' : bm_e((string) $k) . ': ' . bm_e($g);
        },
        'quer' => 'bm_sicherung_quer',
        'uebersetzer' => 'bm_sicherung_alt_erkennen',
        'vorbereiten' => 'bm_sicherung_vorbereiten',
        'vorbedingung' => 'bm_sicherung_vorbedingung',
        'jetzt' => 'bm_ansage_cfg',
        't' => 'bm_t',
        'e' => 'bm_e',
    );
}

/**
 * Eine Sicherung dieser Linie aus der Zeit vor dem Kennzeichen _plugin (0.9.30
 * bis 0.9.50) traegt den lesbaren Kopf _hinweis aus EINST.SICHERUNG_KOPF und
 * den Kopfschluessel _profile - beides schreibt nur der Sichern-Knopf dieser
 * Linie, je nach Sprache der Oberflaeche deutsch oder englisch. Gemessen
 * 14.11.2026 an allen Fassungen 0.9.13 bis 0.9.50 (Ordner und Archive): ab
 * 0.9.30 beginnt der Kopf mit "Sicherung des Plugins Batterie-Heimspeicher
 * (BMS)." bzw. "Backup of the plugin Home battery storage (BMS).", und
 * _profile steht daneben. 0.9.13 bis 0.9.29 gaben die Konfiguration roh ohne
 * Kopf aus; eine solche Datei ist nicht sicher von einer fremden zu
 * unterscheiden und wird abgewiesen (Entscheidung des Hausherrn 12.11.2026).
 * Rueckgabe: die Daten oder null.
 */
function bm_sicherung_alt_erkennen($d)
{
    if (!is_array($d) || !isset($d['_hinweis']) || !is_string($d['_hinweis']) || !array_key_exists('_profile', $d)) {
        return null;
    }
    foreach (array('Sicherung des Plugins Batterie-Heimspeicher (BMS).', 'Backup of the plugin Home battery storage (BMS).') as $a) {
        if (strpos($d['_hinweis'], $a) === 0) {
            return $d;
        }
    }
    return null;
}

/**
 * Der Teil "profile": die eigenen Profile der Datei (Schluessel => Profil). Sie
 * gehen nicht in die Konfiguration, sondern als profile/<schluessel>.json in den
 * Datenordner (beim Speichern, vor der Konfiguration). Dieselbe Beurteilung wie
 * beim Hochladen eines Profils (bm_profil_pruefen()); der Schluessel aus
 * Kleinbuchstaben, Ziffern und Unterstrich, 1 bis 60 Zeichen. Rueckgabe fuer das
 * Sicherungsmodul: array(Profile|null, Beanstandungen[], Hinweise[]).
 */
function bm_sicherung_profile_lesen($w, $jetzt = null)
{
    if (!is_array($w)) {
        return array(null, array(bm_e('profile: ' . bm_t('EINST.FEHLER_KONFIG_FORM'))));
    }
    $bean = array();
    $aus = array();
    foreach ($w as $pk => $pr) {
        $pk = (string) $pk;
        if (preg_match('/^[a-z0-9_]{1,60}\z/', $pk) !== 1) {
            $bean[] = bm_e('profile: ' . bm_t('EINST.FEHLER_PROFIL_NAME'));
            continue;
        }
        foreach (bm_profil_pruefen($pr) as $pb) {
            $bean[] = bm_e('profile/' . $pk) . ': ' . $pb;
        }
        $aus[$pk] = $pr;
    }
    if ($bean) {
        return array(null, $bean);
    }
    $hinweise = $aus ? array(sprintf(bm_e(bm_t('EINST.KONFIG_PROFILE')), count($aus), bm_e(implode(', ', array_keys($aus)))))
                     : array();
    return array($aus, array(), $hinweise);
}

/** Die eigenen Profile, wie "Einstellungen sichern" sie in den Teil "profile" legt (ohne herkunft und datei). */
function bm_sicherung_profile_jetzt()
{
    $eigene = array();
    foreach (bm_profile() as $pk => $pr) {
        if (!empty($pr['datei'])) {
            unset($pr['herkunft'], $pr['datei']);
            $eigene[$pk] = $pr;
        }
    }
    return $eigene;
}

/**
 * Was nur im ZUSAMMENSPIEL falsch sein kann (wie bis 0.9.50). Rueckgabe fuer das
 * Sicherungsmodul: Liste von array(Name, Text), Texte fertig maskiert.
 *  - die Geraetezeilen wie im Formular (C10); ein Profil, das die Datei selbst
 *    mitbringt, zaehlt als vorhanden (O10);
 *  - das Ladezustandsfenster (C10);
 *  - Energie-1 C1: Fremde Schreiber abweisen ohne Fuehrung und ohne erlaubten
 *    Schreiber.
 */
function bm_sicherung_quer($neu, $r, $daten)
{
    $aus = array();
    $bean = array();
    foreach ($r['beanstandet'] as $x) { $bean[] = $x['name']; }
    if (!in_array('geraete', $bean, true) && !in_array('profile', $bean, true)) {
        $zus = (isset($r['teile']['profile']) && is_array($r['teile']['profile'])) ? $r['teile']['profile'] : array();
        foreach (bm_geraetezeilen_pruefen($neu['geraete'], $zus) as $g) {
            $aus[] = array('geraete', bm_e($g));
        }
    }
    if (!in_array('soc_min', $bean, true) && !in_array('soc_max', $bean, true)
        && is_numeric($neu['soc_min']) && is_numeric($neu['soc_max']) && (int) $neu['soc_min'] >= (int) $neu['soc_max']) {
        $aus[] = array('soc_min', bm_e(bm_t('EINST.FEHLER_SOC_FENSTER')));
    }
    if (!array_intersect(array('wache_sperren_ein', 'wache_erlaubt', 'fuehrung'), $bean) && bm_wache_kreuzmangel($neu)) {
        $aus[] = array('wache_sperren_ein', bm_e(bm_t('EINST.FEHLER_WACHE_LEER')));
    }
    return $aus;
}

/**
 * Vor dem Speichern (Rueckruf 'vorbereiten' des Moduls):
 *  - der Block tts wird wie bis 0.9.50 vervollstaendigt, und die geltenden
 *    Sprechtoken bleiben (die Sicherung traegt keine); kam er nicht aus der
 *    Datei, steht dort schon der geltende;
 *  - M3: wechselt das Themenpraefix, wird das verlassene in mqtt_praefix_alt
 *    gemerkt (wie beim Speichern im Formular);
 *  - Regel dieser Linie seit 0.9.40 (bis 0.9.50 in bm_ansage_sicherung_vor()):
 *    ansage_aus_datei = 1 - nach dem Zurueckspielen gilt die Sprachausgabe der
 *    Sicherung, eine liegengebliebene ansage.json aus der Probe vom 01.11. wird
 *    nicht mehr uebernommen. Den Herkunftsvermerk ansage_token_herkunft haelt
 *    das Modul ('nie_aus_datei').
 */
function bm_sicherung_vorbereiten($neu, $jetzt, $r)
{
    if (!in_array('tts', $r['fehlt_behalten'], true) && isset($neu['tts']) && is_array($neu['tts'])) {
        $jt = (is_array($jetzt) && isset($jetzt['tts']) && is_array($jetzt['tts'])) ? $jetzt['tts'] : array();
        list($tv) = ansage_vervollstaendigen($neu['tts'], 'aus');
        $neu['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
    }
    if (is_array($jetzt) && isset($jetzt['mqtt_topic'])) {
        bm_mqtt_praefix_merken($jetzt, $neu);
    }
    $neu['ansage_aus_datei'] = 1;
    return $neu;
}

/**
 * C4 (wie bis 0.9.50 im Handler): die Liste darf keinen Speicher mit offenem
 * Zwang von seiner Nummer verdraengen. Ein Zustand der Anlage, kein Wert der
 * Datei - deshalb 'vorbedingung' des Moduls: nicht erfuellt heisst nicht
 * gespeichert, und die Meldung nennt diesen Satz.
 */
function bm_sicherung_vorbedingung($neu, $jetzt, $r)
{
    $zus = (isset($r['teile']['profile']) && is_array($r['teile']['profile'])) ? $r['teile']['profile'] : array();
    $v = bm_zwang_verschoben($neu['geraete'], array_merge(bm_profile(), $zus));
    return $v !== '' ? array(sprintf(bm_e(bm_t('EINST.FEHLER_ZWANG_OFFEN')), bm_e($v))) : array();
}

/**
 * Nach dem Zurueckspielen: was mit dem Dienst geschah (Regeln/05). Er wird
 * nicht neu gestartet. Gemessen am Quelltext (bin/bms_dienst.php): die Schleife
 * liest bm_config() bei jedem Umlauf neu, bm_durchlauf() die Geraeteliste bei
 * jedem Abruf - die Einstellungen gelten also ohne Neustart. Die Profile haelt
 * ein laufender Dienst aber in bm_profile() fest (static); neue oder geaenderte
 * eigene Profile kennt er erst nach einem Neustart. Rueckgabe: Saetze, fertig
 * maskiert.
 */
function bm_sicherung_dienst_saetze($r)
{
    if (bm_dienst_pid() <= 0) {
        return array(bm_e(bm_t('EINST.SICH_DIENST_AUS')));
    }
    $h = array(bm_e(bm_t('EINST.SICH_DIENST_TAKT')));
    if (!empty($r['teile']['profile'])) {
        $h[] = bm_e(bm_t('EINST.SICH_DIENST_PROFILE'));
    }
    return $h;
}

/**
 * Die Sicherung als Feld: lesbarer Kopf (_hinweis, _plugin, _fassung, _stand,
 * bei Bedarf _warnung), alle Einstellungen der geltenden Konfiguration und die
 * eigenen Profile im Teil "profile". Gebaut vom gemeinsamen Sicherungsmodul
 * (sicherung_bauen()); nie ein Sprechtoken, nie die Vermerke. X-3: wuerde das
 * eigene Zurueckspielen die Datei abweisen, nennt _warnung die Namen, nie Werte;
 * geliefert wird sie trotzdem. null, wenn die Konfigurationsdatei nicht als
 * JSON-Objekt lesbar ist (wie bis 0.9.50: dann keine Sicherung aus Vorgaben).
 */
function bm_sicherung_daten()
{
    $p = bm_paths();
    $roh = @file_get_contents($p['config']);
    if ($roh === false || !is_array(json_decode((string) $roh, true))) {
        return null;
    }
    $eigene = bm_sicherung_profile_jetzt();
    return sicherung_bauen(bm_sicherung_beschreibung(), bm_config(),
                           array('profile' => $eigene ? $eigene : new stdClass()));
}

/**
 * X-3: welche gespeicherten Werte wuerde das eigene Zurueckspielen abweisen?
 * Seit 0.9.51 dieselbe Pruefung wie beim Zurueckspielen ueber das
 * Sicherungsmodul (sicherung_selbstpruefung()) an genau der Datei, die
 * "Einstellungen sichern" liefert. Rueckgabe: Liste der NAMEN, nie der Werte;
 * leer = die Sicherung liesse sich zurueckspielen.
 */
function bm_rueckspiel_altwerte()
{
    $d = bm_sicherung_daten();
    if (!is_array($d)) {
        return array();
    }
    unset($d['_warnung']);
    return sicherung_selbstpruefung(bm_sicherung_beschreibung(), $d, bm_ansage_cfg());
}

function bm_geraete()
{
    $cfg = bm_config();
    $profile = bm_profile();
    $out = array();
    /* Die Nummer ist eine ADRESSE und kommt aus der STELLE in der Liste,
     * nicht aus einem Zaehler ueber die gueltigen Zeilen (B06, 04.09.2026).
     *
     * Gemessen: Zeile 1 mit einem Profil, das es nicht mehr gab, Zeile 2
     * 'Garage' - bm_geraete() lieferte EINE Zeile, und die trug die Nummer 1.
     * Loxone fragte weiter geraet=1 und bekam ab da die Werte der anderen
     * Batterie, mit OK=1 und ohne jeden Hinweis. An derselben Nummer haengen
     * die Sollwertdatei und der Verlauf: ein Ladezwang traf danach den
     * falschen Speicher.
     *
     * Der Anlass ist nicht ausgedacht - eigene Profile liegen unter
     * data/plugins/<ordner>/profile/, und der Installer raeumt dieses
     * Verzeichnis bei JEDEM Upgrade ab.
     *
     * Auf einer heilen Anlage aendert sich dadurch nichts: sind alle Zeilen
     * gueltig, ist Stelle+1 dieselbe Zahl wie bisher. Faellt eine Zeile aus,
     * entsteht jetzt eine LUECKE statt einer Verschiebung - geraet=1
     * antwortet dann GERAET_UNBEKANNT, statt still einen anderen Speicher zu
     * liefern. */
    $n = 0;
    foreach ((array) $cfg['geraete'] as $g) {
        $n++;
        if (!is_array($g)) {
            continue;
        }
        $pk = (isset($g['profil']) && is_string($g['profil'])) ? $g['profil'] : '';
        if (!isset($profile[$pk])) {
            bm_log_gebremst('profil_weg_' . $n, 'Speicher ' . $n . ': das Profil "'
                . $pk . '" gibt es nicht (mehr). Die Zeile wird uebergangen, ihre '
                . 'Nummer bleibt aber belegt - geraet=' . $n . ' antwortet '
                . 'GERAET_UNBEKANNT. Eigene Profile liegen unter '
                . 'data/plugins/<ordner>/profile/ und ueberstehen kein Upgrade.', 3600);
            continue;
        }
        $pr = $profile[$pk];
        /* 0.9.48: ein unzulaessiger Wert "Anzahl Tuerme" (nur aus einer von Hand bearbeiteten Datei moeglich -
         * Formular und Zurueckspielen weisen ihn ab) wird gemeldet; gelesen wird dann wie bisher nur Turm 1. */
        if (isset($g['tuerme']) && $g['tuerme'] !== '' && bm_tuerme_grund($g['tuerme'], $pr) !== '') {
            bm_log_gebremst('tuerme_' . $n, 'Speicher ' . $n . ': "Anzahl Tuerme" ist keine zulaessige Angabe '
                . '(1 bis ' . BM_TUERME_HOECHSTENS . ', ueber 1 nur bei einem Profil mit Turmabfrage) - es wird '
                . 'nur Turm 1 gelesen. Bitte im Reiter Einstellungen berichtigen.', 3600);
        }
        $seriell = ($pr['transport'] === 'pylontech_rs485');
        $ip = (isset($g['ip']) && is_string($g['ip'])) ? trim($g['ip']) : '';
        $dev = (isset($g['geraetedatei']) && is_string($g['geraetedatei'])) ? trim($g['geraetedatei']) : '';
        if ($seriell) {
            if ($dev === '') {
                $dev = isset($pr['geraetedatei']) ? $pr['geraetedatei'] : '/dev/ttyUSB0';
            }
            /* Dieselbe Beurteilung wie im Formular (B04). Bis 0.9.15 stand das
             * Muster NUR im Speichern-Zweig; gemessen gingen hier
             * '/dev/../etc/passwd', '/etc/passwd' und ein Pfad mit
             * Zeilenumbruch glatt durch - und der Wert landet in
             * bm_seriell_einstellen() (stty) und bm_pyl_befehl() (fopen r+b).
             * Erreichbar ueber eine zurueckgespielte Sicherung oder eine von
             * Hand bearbeitete Konfigurationsdatei. */
            if (!bm_geraetedatei_taugt($dev)) {
                bm_log_gebremst('dev_' . $n, 'Speicher ' . $n . ': die Geraetedatei '
                    . 'ist keine zulaessige Angabe (' . strlen($dev) . ' Zeichen, '
                    . 'erwartet wird ein Pfad unter /dev ohne ".."). Die Zeile wird '
                    . 'uebergangen.', 3600);
                continue;
            }
        } else {
            if ($ip === '') {
                $ip = isset($pr['ip']) ? $pr['ip'] : '';
            }
            if ($ip === '') {
                continue;
            }
        }
        $out[$n] = array(
            'nr'           => $n,
            // O15: der Ersatzname kommt aus der Sprachdatei (bis 0.9.29 fest
            // "Speicher N", auch in der englischen Oberflaeche). Ein Name, der
            // kein Text ist, gilt als leer (C10).
            'name'         => (isset($g['name']) && is_string($g['name']) && trim($g['name']) !== '')
                              ? trim($g['name']) : sprintf(bm_t('ALLG.SPEICHER_NAME'), $n),
            'profil'       => $pk,
            'profilname'   => $pr['name'],
            'transport'    => $pr['transport'],
            'stand'        => $pr['stand'],
            'ip'           => $ip,
            'port'         => isset($g['port']) && $g['port'] !== ''
                              ? max(1, min(65535, (int) $g['port'])) : (int) $pr['port'],
            'unit'         => isset($g['unit']) && $g['unit'] !== ''
                              ? max(0, min(247, (int) $g['unit'])) : (int) $pr['unit'],
            'geraetedatei' => $dev,
            'baud'         => isset($g['baud']) && $g['baud'] !== ''
                              ? (int) $g['baud'] : (int) (isset($pr['baud']) ? $pr['baud'] : 115200),
            // Nennkapazitaet in kWh. Ohne sie bleibt SOH bei Pylontech leer.
            'nennkapaz'    => isset($g['nennkapaz']) && $g['nennkapaz'] !== ''
                              ? (float) $g['nennkapaz'] : 0.0,
            // Vorzeichen von Strom und Leistung. Welche Richtung ein Geraet
            // als positiv meldet, steht in keinem Datenblatt verlaesslich -
            // deshalb ein Schalter statt einer Annahme. Hausvorgabe:
            // positiv = laden.
            'vorzeichen'   => bm_vorzeichen_wert(isset($g['vorzeichen']) ? $g['vorzeichen'] : 1),
            /* C10: nur 1 oder "1" gibt das Schreiben frei. Bis 0.9.29 stand
             * hier !empty() - "nein", "false" und "0.0" gaben es FREI, waehrend
             * die Seite "Nein" zeigte (gemessen, Befund O2/R). */
            'schreiben'    => bm_schreiben_an(isset($g['schreiben']) ? $g['schreiben'] : 0),
            'max_laden'    => isset($g['max_laden']) && $g['max_laden'] !== ''
                              ? max(0, min(30000, (int) $g['max_laden'])) : 0,
            'max_entladen' => isset($g['max_entladen']) && $g['max_entladen'] !== ''
                              ? max(0, min(30000, (int) $g['max_entladen'])) : 0,
            /* 0.9.48: Anzahl Tuerme. Leer, fehlend (jede Konfiguration bis 0.9.47) oder unzulaessig: 1 - der
             * Dienst liest wie bisher nur BMS-Index 1. Ueber 1 nur bei einem Profil mit Turmabfrage. */
            'tuerme'       => (bm_profil_kennt_tuerme($pr) && bm_tuerme_grund(isset($g['tuerme']) ? $g['tuerme'] : '', $pr) === '')
                              ? bm_tuerme_zahl($g) : 1,
        );
    }
    return $out;
}

function bm_geraet($nr)
{
    $g = bm_geraete();
    $nr = max(1, (int) $nr);
    return isset($g[$nr]) ? $g[$nr] : null;
}

/** Zufallstoken fuer den unangemeldeten Endpunkt. */
function bm_token_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Das Aktionstoken holen, bei Bedarf erzeugen.
 *
 * Die Erzeugung liegt hinter einer Dateisperre. Ohne sie koennen zwei
 * gleichzeitige Aufrufe - zwei offene Reiter der Oberflaeche genuegen - je
 * ein eigenes Token erzeugen und nacheinander speichern. Der zuerst
 * angezeigte Wert waere dann schon ueberholt, und die daraus gebaute
 * Loxone-Vorlage traege ein Token, das nicht mehr gilt. Der Miniserver
 * bekaeme spaeter HTTP 403 und niemand wuesste, warum.
 *
 * Nach dem Sperren wird die Konfiguration ERNEUT gelesen: der Prozess, der
 * die Sperre vor uns hatte, hat womoeglich schon eines geschrieben.
 *
 * Der Endpunkt index.php erzeugt uebrigens NIE ein Token - er liest nur und
 * antwortet mit 403, solange keines da ist. Diese Funktion laeuft
 * ausschliesslich in der angemeldeten Oberflaeche.
 */
function bm_token()
{
    $cfg = bm_config();
    /* C9 (Durchgang 29.09.2026): nur ein Token, das taugt (bm_token_gueltig()),
     * wird zurueckgegeben. Bis 0.9.29 machte (string) aus einer Liste "Array" -
     * und genau dieses Wort galt danach als Token. */
    if (bm_token_gueltig($cfg['aktionstoken'])) {
        return $cfg['aktionstoken'];
    }
    /* Die Sperre des unangemeldeten Bereichs gilt auch hier: der Endpunkt
     * antwortet lieber mit 403, als ein Token anzulegen (B03). */
    if (bm_nur_lesen()) {
        return '';
    }
    /* 0.9.57 (Lade-Beanstandungen, Regeln/05; Entscheidungen des Hausherrn 24.11.2026 Nr. 1 und 2): ein vorhandenes
     * Aktionstoken wird nie ersetzt oder geleert - ein formwidriges bleibt stehen und wird gemeldet
     * (bm_lade_beanstandungen()); der Endpunkt nimmt es an (Punkt 2 und 11). Ein neues entsteht nur, wenn der
     * Schluessel in der Datei fehlt (Neuinstallation "{}", unlesbare Datei); das Formularmerkmal haengt am eigenen
     * Merkwort (bm_formtoken()), nicht am Token. Bis 0.9.56 wuerfelte jedes Oeffnen der Oberflaeche ein neues und
     * schrieb die ganze, von bm_config() begrenzte Konfiguration zurueck. */
    $bm_tr = bm_lade_roh();
    if (is_array($bm_tr) && array_key_exists('aktionstoken', $bm_tr)) {
        return is_string($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '';
    }
    /* 0.9.57 (Entscheidung des Hausherrn 24.11.2026, Punkt 9): hier stand bis 0.9.56 der Zweig "Token taugt nicht ->
     * ersetzen". Seit dem Rueckgabeweg oben (Schluessel in der Datei: nie ersetzen) wurde er nie mehr erreicht und ist
     * entfernt. */
    /* Fehlt das Token, obwohl eine Konfiguration BESTEHT, ist das kein
     * Neuanfang, sondern ein Verlust - meist aus einer unvollstaendigen
     * zurueckgespielten Sicherung (B05). Gemessen: alle Adressen im
     * Miniserver antworten danach 403, und ein Virtueller Ausgang wertet das
     * nicht aus. Genau eine Zeile, damit niemand den Fehler in Loxone sucht. */
    if (bm_konfig_lage() !== 'fehlt' && count($cfg) > count(bm_vorgaben()) - 1
        && is_file(bm_paths()['config'])) {
        bm_log_gebremst('token_neu', 'Es bestand eine Konfiguration, aber kein '
            . 'Aktionstoken. Es wird ein neues erzeugt - alle Adressen im '
            . 'Miniserver muessen im Reiter "Einbindung in Loxone" neu '
            . 'uebernommen werden.', 3600);
    }
    $p = bm_paths();
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    $sperre = $p['datadir'] . '/token.lock';
    $fp = @fopen($sperre, 'c+');
    if ($fp === false) {
        // Ohne Sperre lieber trotzdem eines erzeugen als gar keines - ohne
        // Token laeuft der Miniserver-Endpunkt ueberhaupt nicht.
        bm_log('Die Sperrdatei ' . $sperre . ' liess sich nicht anlegen - das Token '
             . 'wird ohne Sperre erzeugt.');
        $cfg['aktionstoken'] = bm_token_erzeugen();
        bm_config_speichern($cfg);
        return (string) $cfg['aktionstoken'];
    }
    if (@flock($fp, LOCK_EX)) {
        $cfg = bm_config();                      // zweiter Blick unter der Sperre
        /* 0.9.57 (Punkt 2 und 11): ein inzwischen geschriebenes formwidriges, nicht leeres Token bleibt. */
        if (!is_string($cfg['aktionstoken']) || trim($cfg['aktionstoken']) === '') {
            $cfg['aktionstoken'] = bm_token_erzeugen();
            if (!bm_config_speichern($cfg)) {
                bm_log('Das neu erzeugte Aktionstoken liess sich NICHT speichern. '
                     . 'Beim naechsten Aufruf wird ein anderes erzeugt - die '
                     . 'Loxone-Adressen muessten dann erneut uebernommen werden.');
            }
        }
        @flock($fp, LOCK_UN);
    }
    fclose($fp);
    return (string) $cfg['aktionstoken'];
}

/**
 * Die Art eines laufenden Zwangs als Zahl.
 *
 *   0  kein Zwang, der Speicher regelt selbst
 *   1  Laden erzwungen
 *   2  Entladen erzwungen
 *   3  gesperrt (nicht entladen)
 *
 * Der Sollwert ist eine Zeichenkette wie 'laden:500'. Als Text taugt er weder
 * fuer einen analogen virtuellen Eingang noch fuer einen Vergleicher in
 * Loxone. Der Endpunkt liefert ihn deshalb ZUSAETZLICH als Zahl; die
 * Zeichenkette bleibt unveraendert stehen, damit bestehende Projekte weiter
 * finden, was sie suchen.
 */
function bm_sollart($sollwert)
{
    $s = (string) $sollwert;
    /* 4 = eine Schrittfolge ist mitten im Absetzen abgebrochen, und die
     * Ruecknahme in die Automatik ist ebenfalls gescheitert (B10). Das Geraet
     * steht dann moeglicherweise im Zwangsbetrieb, ohne dass jemand einen
     * Sollwert gesetzt haette. Hinten angehaengt, damit die bestehenden
     * Zahlen 0 bis 3 ihre Bedeutung behalten. */
    if (strpos($s, 'unvollstaendig') === 0) {
        return 4;
    }
    // 'entladen' zuerst: 'laden' steckt darin, wenn auch nicht an Stelle 0.
    if (strpos($s, 'entladen') === 0) {
        return 2;
    }
    if (strpos($s, 'laden') === 0) {
        return 1;
    }
    if (strpos($s, 'sperren') === 0) {
        return 3;
    }
    return 0;
}

/* ==================================================================
 * Offene Zwaenge (C4/C5/I4, Durchgang 29.09.2026)
 *
 * Ein Zwang am Speicher hinterlaesst die Sollwertdatei
 * data/plugins/<ordner>/soll_geraetN.json. Bis 0.9.29 trug sie nur Aktion,
 * Leistung und Zeitpunkt, und Totmannschaltung wie Ruecknahme beim Anhalten
 * liefen ueber die GERAETELISTE. Gemessen (Befund C4, Faelle G1, G2, B4):
 * wurde die Zeile des gezwungenen Speichers entfernt, rueckte die Liste auf,
 * oder war die Konfiguration kaputt, sah keiner der beiden Wege die Datei
 * mehr - der Speicher blieb im Zwang, und nichts meldete es.
 *
 * Seit 0.9.30 traegt die Datei die ANSCHRIFT des Speichers (Weg, Adresse,
 * Port, Unit, Geraetedatei, Profil, Name) und die Schrittfolge "automatik"
 * des Profils. Die Ruecknahme findet den Speicher darueber, auch wenn er in
 * der Liste nicht mehr - oder unter einer anderen Nummer - steht.
 * ================================================================== */

/** Die Anschrift eines Speichers aus seiner Geraetezeile (bm_geraete()). */
function bm_geraet_anschrift(array $g)
{
    return array(
        'name'         => isset($g['name']) ? (string) $g['name'] : '',
        'profil'       => isset($g['profil']) ? (string) $g['profil'] : '',
        'transport'    => isset($g['transport']) ? (string) $g['transport'] : '',
        'ip'           => isset($g['ip']) ? (string) $g['ip'] : '',
        'port'         => isset($g['port']) ? (int) $g['port'] : 0,
        'unit'         => isset($g['unit']) ? (int) $g['unit'] : 0,
        'geraetedatei' => isset($g['geraetedatei']) ? (string) $g['geraetedatei'] : '',
        'baud'         => isset($g['baud']) ? (int) $g['baud'] : 0,
    );
}

/** Bezeichnen zwei Anschriften dasselbe Geraet? Der Name zaehlt nicht mit -
 *  er ist Beschriftung, keine Adresse. */
function bm_anschrift_gleich($a, $b)
{
    if (!is_array($a) || !is_array($b)) {
        return false;
    }
    foreach (array('transport', 'ip', 'port', 'unit', 'geraetedatei') as $k) {
        $x = isset($a[$k]) ? (string) $a[$k] : '';
        $y = isset($b[$k]) ? (string) $b[$k] : '';
        if ($x !== $y) {
            return false;
        }
    }
    return true;
}

/**
 * Die Anschrift einer ROHEN Geraetezeile (Formular, Sicherung), mit den
 * Vorgaben des Profils ergaenzt wie in bm_geraete(). null, wenn die Zeile
 * keinen Speicher beschreibt (kein Profil, keine Adresse).
 */
function bm_zeile_anschrift($zeile, array $profile)
{
    if (!is_array($zeile)) {
        return null;
    }
    $pk = (isset($zeile['profil']) && is_string($zeile['profil'])) ? $zeile['profil'] : '';
    if (!isset($profile[$pk])) {
        return null;
    }
    $pr = $profile[$pk];
    $g = array('profil' => $pk, 'transport' => (string) $pr['transport'],
               'name' => (isset($zeile['name']) && is_string($zeile['name'])) ? trim($zeile['name']) : '');
    $ip = (isset($zeile['ip']) && is_string($zeile['ip'])) ? trim($zeile['ip']) : '';
    $dev = (isset($zeile['geraetedatei']) && is_string($zeile['geraetedatei'])) ? trim($zeile['geraetedatei']) : '';
    if ($g['transport'] === 'pylontech_rs485') {
        $g['ip'] = $ip;
        $g['geraetedatei'] = $dev !== '' ? $dev
            : (isset($pr['geraetedatei']) ? (string) $pr['geraetedatei'] : '/dev/ttyUSB0');
    } else {
        $g['ip'] = $ip !== '' ? $ip : (isset($pr['ip']) ? (string) $pr['ip'] : '');
        $g['geraetedatei'] = $dev;
        if ($g['ip'] === '') {
            return null;
        }
    }
    $g['port'] = (isset($zeile['port']) && $zeile['port'] !== '' && !is_array($zeile['port']))
        ? max(1, min(65535, (int) $zeile['port'])) : (int) (isset($pr['port']) ? $pr['port'] : 0);
    $g['unit'] = (isset($zeile['unit']) && $zeile['unit'] !== '' && !is_array($zeile['unit']))
        ? max(0, min(247, (int) $zeile['unit'])) : (int) (isset($pr['unit']) ? $pr['unit'] : 0);
    $g['baud'] = (isset($zeile['baud']) && $zeile['baud'] !== '' && !is_array($zeile['baud']))
        ? (int) $zeile['baud'] : (int) (isset($pr['baud']) ? $pr['baud'] : 115200);
    return bm_geraet_anschrift($g);
}

/**
 * C4 (Durchgang 29.09.2026): Wuerde eine neue Geraeteliste einen Speicher mit
 * offenem Zwang von seiner Nummer verdraengen (entfernt, aufgerueckt, andere
 * Adresse)? Rueckgabe: Klartext der betroffenen Speicher, leer = nein.
 * Der Formular-Handler und das Zurueckspielen weisen dann ab, statt die Liste
 * still zu verdichten - erst "Automatik", dann umbauen.
 */
function bm_zwang_verschoben($neue_liste, array $profile = array())
{
    $offen = bm_zwang_offen();
    if (!$offen) {
        return '';
    }
    if (!$profile) {
        $profile = bm_profile();
    }
    $jetzt = bm_geraete();
    $neu = array_values(is_array($neue_liste) ? $neue_liste : array());
    $betroffen = array();
    foreach ($offen as $nr => $soll) {
        if (isset($soll['anschrift']) && is_array($soll['anschrift'])) {
            $ref = $soll['anschrift'];
        } elseif (isset($jetzt[$nr])) {
            $ref = bm_geraet_anschrift($jetzt[$nr]);
        } else {
            continue;   // schon verwaist - das meldet und erledigt der Dienst
        }
        $ziel = isset($neu[$nr - 1]) ? bm_zeile_anschrift($neu[$nr - 1], $profile) : null;
        if ($ziel === null || !bm_anschrift_gleich($ref, $ziel)) {
            $betroffen[$nr] = $soll;
        }
    }
    return $betroffen ? bm_zwang_namen($betroffen) : '';
}

/**
 * Alle offenen Zwaenge nach Nummer: array(nr => Inhalt der Sollwertdatei).
 * Gelesen wird der Datenordner, nicht die Geraeteliste - das ist der Punkt.
 */
function bm_zwang_offen()
{
    $aus = array();
    $ordner = bm_paths()['datadir'];
    clearstatcache();
    foreach ((array) glob($ordner . '/soll_geraet*.json') as $datei) {
        if (!preg_match('/soll_geraet([0-9]{1,3})\.json$/', $datei, $m)) {
            continue;
        }
        $d = bm_json_lesen($datei);
        $aus[(int) $m[1]] = is_array($d) ? $d : array();
    }
    ksort($aus);
    return $aus;
}

/** Klartext der offenen Zwaenge fuer Meldungen: "Keller (Speicher 1), ...". */
function bm_zwang_namen(?array $offen = null)
{
    if ($offen === null) {
        $offen = bm_zwang_offen();
    }
    $geraete = bm_geraete();
    $teile = array();
    foreach ($offen as $nr => $s) {
        $name = (isset($s['anschrift']['name']) && (string) $s['anschrift']['name'] !== '')
            ? (string) $s['anschrift']['name']
            : (isset($geraete[$nr]) ? $geraete[$nr]['name'] : '');
        $teile[] = ($name !== '' ? bm_text_sauber($name, 64) . ' ' : '')
                 . '(' . sprintf(bm_t('ALLG.SPEICHER_NAME'), (int) $nr) . ')';
    }
    return implode(', ', $teile);
}

/**
 * Wie lange darf das Anhalten dauern? (C5, Durchgang 29.09.2026)
 *
 * Beim Anhalten nimmt der Dienst jeden offenen Zwang zurueck, einen Speicher
 * nach dem anderen. Ein Speicher, der nicht antwortet, kostet die
 * Zeitueberschreitung beim Verbinden und noch einmal beim Schreiben. Bis
 * 0.9.29 liess bin/dienst.sh fest zehn Sekunden Zeit und schoss dann mit
 * kill -9 nach - bei zwei Speichern, von denen der erste schwieg, wurde der
 * zweite nie zurueckgenommen (gemessen, Fall K, Zeitueberschreitung 30 s).
 *
 * Je Speicher (eingerichtet ODER mit offenem Zwang): 2 x Zeitueberschreitung
 * + 2 s, zusammen mindestens 10 s. Gewaehlt, nicht gemessen; die Rechnung
 * steht im Hilfetext.
 */
function bm_anhalte_frist($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    $tmo = max(1, min(30, (int) $cfg['zeitueberschreitung']));
    $nummern = array();
    foreach (array_keys(bm_geraete()) as $nr) {
        $nummern[(int) $nr] = true;
    }
    foreach (array_keys(bm_zwang_offen()) as $nr) {
        $nummern[(int) $nr] = true;
    }
    return max(10, count($nummern) * (2 * $tmo + 2));
}

/**
 * Ab welchem Alter des Abbilds gilt OK nicht mehr? (C8, Entscheidung 4 vom
 * 29.09.2026): OK=0, sobald ALTER groesser ist als das Dreifache des
 * Abruftakts. ALTER bleibt daneben unveraendert.
 */
function bm_ok_grenze($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    return 3 * max(5, min(3600, (int) $cfg['intervall']));
}

/**
 * Die beiden Registerworte eines 32-Bit-Schreibschritts in der Reihenfolge
 * des Profils ('wort' => 'nieder' heisst niederes Wort zuerst). EINE Stelle
 * fuer den Normalweg UND die Notruecknahme (C11): bis 0.9.29 las die
 * Notruecknahme das Feld 'wort' nicht und schrieb immer hohes Wort zuerst.
 */
function bm_worte($wert, array $schritt)
{
    $wert = (int) $wert;
    return (isset($schritt['wort']) && $schritt['wort'] === 'nieder')
        ? array($wert & 0xFFFF, ($wert >> 16) & 0xFFFF)
        : array(($wert >> 16) & 0xFFFF, $wert & 0xFFFF);
}

/* ---------------- Zwischenspeicher ---------------- */

function bm_loxone()
{
    return bm_json_lesen(bm_paths()['datadir'] . '/loxone.json');
}

function bm_zustand()
{
    return bm_json_lesen(bm_paths()['datadir'] . '/zustand.json');
}

function bm_werte()
{
    $l = bm_loxone();
    return isset($l['geraete']) && is_array($l['geraete']) ? $l['geraete'] : array();
}

/** Alter des Abbilds in Sekunden, oder -1 wenn es keines gibt. */
function bm_alter()
{
    $l = bm_loxone();
    return isset($l['ts']) ? max(0, time() - (int) $l['ts']) : -1;
}

/* ---------------- Protokollierung ---------------- */

/**
 * Eine Zeile ins Protokoll.
 *
 * LOCK_EX ist hier Pflicht, nicht Zierde: in diese eine Datei schreiben der
 * Dienst, der Miniserver-Endpunkt, die Oberflaeche und das Startskript -
 * teils gleichzeitig. Ohne Sperre koennen sich zwei Zeilen ineinander
 * schieben, und im Log stehen dann Bruchstuecke, an denen die Fehlersuche
 * scheitert.
 *
 * Auch die Rotation braucht die Sperre. Sie ist Lesen-Aendern-Schreiben:
 * ohne Sperre kann ein zweiter Prozess zwischen dem Lesen und dem
 * Zurueckschreiben Zeilen anhaengen, die dann verloren sind - oder er
 * rotiert gleichzeitig und die Datei wird doppelt gekuerzt.
 */
function bm_log($text)
{
    $p = bm_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    $zeile = '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n";

    // Ohne diese Zeile oeffnet das Tor unten in einem langlebigen
    // Prozess nie: filesize() sieht die erste Groesse und danach keine
    // neue. Das clearstatcache UNTER der Sperre hilft dann nicht mehr,
    // weil es nie erreicht wird. Gemessen 29.08.2026 unter PHP 7.4.33.
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000) {
        $fp = @fopen($p['log'], 'c+');
        if ($fp !== false) {
            if (@flock($fp, LOCK_EX)) {
                // Unter der Sperre neu bemessen - ein anderer Prozess kann
                // inzwischen rotiert haben.
                clearstatcache(true, $p['log']);
                if (filesize($p['log']) > 512000) {
                    $inhalt = stream_get_contents($fp, -1, 0);
                    $rest = array_slice(explode("\n", (string) $inhalt), -400);
                    ftruncate($fp, 0);
                    rewind($fp);
                    fwrite($fp, implode("\n", $rest) . "\n");
                    fflush($fp);
                }
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }
    @file_put_contents($p['log'], $zeile, FILE_APPEND | LOCK_EX);
}

/** Dieselbe Meldung hoechstens einmal je Zeitfenster - sonst wird die
 *  Logdatei durch eine Dauerstoerung unlesbar. */
function bm_log_gebremst($schluessel, $text, $sekunden = 3600)
{
    if (!empty($GLOBALS['bm_ohne_protokoll'])) {   // Healthcheck: nichts schreiben
        return;
    }
    $f = bm_paths()['datadir'] . '/.meld_' . preg_replace('/[^a-z0-9_]/i', '', $schluessel);
    $letzte = is_file($f) ? (int) @file_get_contents($f) : 0;
    if (time() - $letzte >= $sekunden) {
        @file_put_contents($f, (string) time());
        bm_log($text);
    }
}

/* ---------------- Dienst ---------------- */

/** Der eigene Dauerlaeufer mit vollstaendigem Pfad, nicht nur mit Dateinamen. */
function bm_dienst_skript()
{
    return bm_paths()['bindir'] . '/bms_dienst.php';
}

/**
 * Ist die Prozessnummer $pid der Dauerlaeufer DIESES Plugins?
 *
 * Argumentweise (Regeln/03, "Prozesse argumentweise erkennen"), nicht ueber
 * eine Teilzeichenkette. Bis 0.9.23 stand hier
 *     strpos($cmd, 'bms_dienst.php') !== false
 * und das hielt jeden Prozess fuer den Dienst, in dessen Befehlszeile der Name
 * irgendwo vorkommt: einen Editor mit der Datei offen, ein Sicherungsskript,
 * das den Ordner durchsucht, den Einmallauf des Reiters Test. In WSL gemessen
 * (Pruefung-BatterieBMS-0.9.23, Fall 11): fuer einen fremden Prozess
 * "tail -f <dienstpfad>", dessen Nummer in der PID-Datei stand, gab
 * bm_dienst_pid() dessen Nummer zurueck - die Kachel meldete "Dienst laeuft".
 *
 * Ein Treffer hat GENAU zwei Argumente: argv[0] ist ein PHP, argv[1] ist genau
 * der eigene Dienstpfad. bin/dienst.sh startet den Dauerlaeufer an genau einer
 * Stelle als  nohup php <bindir>/bms_dienst.php ; die Einmallaeufe (--einmal,
 * --selbsttest) haben ein drittes Argument und sind kein laufender Dienst.
 *
 * Der zweite Vergleich ueber realpath() deckt den Fall ab, dass der Dienst
 * ueber einen anderen Pfad auf dieselbe Datei gestartet wurde: bin/dienst.sh
 * loest seinen Ablageort mit readlink -f auf, bm_paths() baut ihn aus
 * LBHOMEDIR. Ohne ihn meldete die Oberflaeche "gestoppt", waehrend der Dienst
 * laeuft.
 */
function bm_ist_dienst($pid)
{
    $pid = (int) $pid;
    if ($pid <= 0) {
        return false;
    }
    $roh = @file_get_contents('/proc/' . $pid . '/cmdline');
    if (!is_string($roh) || $roh === '') {
        return false;
    }
    // Die Befehlszeile ist eine Folge von Argumenten, jedes mit einem Nullbyte
    // abgeschlossen; das letzte Stueck nach dem Trennen ist deshalb leer.
    $teile = explode("\0", $roh);
    if ($teile[count($teile) - 1] === '') {
        array_pop($teile);
    }
    if (count($teile) !== 2) {
        return false;
    }
    $a0 = basename($teile[0]);
    if ($a0 !== 'php' && !preg_match('/^php[0-9][0-9.]*$/', $a0)) {
        return false;
    }
    $soll = bm_dienst_skript();
    if ($teile[1] === $soll) {
        return true;
    }
    $r1 = @realpath($teile[1]);
    $r2 = @realpath($soll);
    return $r1 !== false && $r2 !== false && $r1 === $r2;
}

/**
 * Unter welcher Benutzernummer laeuft der Dienst? -1 heisst "unbekannt".
 *
 * Gestartet wird er als loxberry (bin/dienst.sh steigt dafuer eigens ab).
 * Laesst sich die Nummer nicht ermitteln - ohne die POSIX-Erweiterung geht es
 * nicht -, wird NICHT gefiltert, und die Erkennung stuetzt sich allein auf die
 * Befehlszeile. Das ist hier die geschlossene Seite: ein uebersehener Dienst
 * haelt die Modbus-Verbindung, waehrend ein Beenden ueber die Benutzergrenze
 * hinweg ohnehin scheitern wuerde.
 */
function bm_dienst_uid()
{
    if (function_exists('posix_getpwnam')) {
        $pw = @posix_getpwnam('loxberry');
        if (is_array($pw) && isset($pw['uid'])) {
            return (int) $pw['uid'];
        }
    }
    return -1;
}

/**
 * Alle laufenden Dienste dieses Plugins, aufsteigend nach Prozessnummer.
 *
 * Auch die OHNE PID-Datei: purge_installation raeumt data/plugins/<ordner>/
 * bei jedem Upgrade ab (Regeln/06), und der minuetliche Waechter kann in der
 * Luecke einen zweiten starten. Bis 0.9.23 sah die Oberflaeche nur die
 * PID-Datei und meldete "gestoppt", waehrend ein Dienst am Speicher hing.
 */
function bm_dienste_suchen()
{
    clearstatcache();
    $treffer = array();
    // Erst nachsehen, ob es /proc ueberhaupt gibt - sonst steht bei jedem
    // Aufruf dieselbe Warnung im Protokoll, und eine Warnung, die immer kommt,
    // liest am Ende niemand mehr.
    if (!@is_dir('/proc')) {
        return $treffer;
    }
    $uid = bm_dienst_uid();
    $dh = @opendir('/proc');
    if ($dh === false) {
        return $treffer;
    }
    while (($e = readdir($dh)) !== false) {
        if (!preg_match('/^[0-9]+$/', $e)) {
            continue;
        }
        if ($uid >= 0) {
            $o = @fileowner('/proc/' . $e);
            if ($o === false || (int) $o !== $uid) {
                continue;
            }
        }
        if (bm_ist_dienst($e)) {
            $treffer[] = (int) $e;
        }
    }
    closedir($dh);
    sort($treffer);
    return $treffer;
}

/**
 * Prozessnummer des laufenden Dienstes, oder 0.
 *
 * Zuerst die PID-Datei - sie ist die billige und die richtige Antwort, solange
 * sie stimmt -, danach die Suche ueber /proc. Beide Wege pruefen die
 * Befehlszeile argumentweise.
 */
function bm_dienst_pid()
{
    clearstatcache();
    $f = bm_paths()['datadir'] . '/dienst.pid';
    if (is_file($f)) {
        $pid = (int) trim((string) @file_get_contents($f));
        if (bm_ist_dienst($pid)) {
            return $pid;
        }
    }
    $alle = bm_dienste_suchen();
    return $alle ? $alle[0] : 0;
}

function bm_dienst_soll()
{
    return is_file(bm_paths()['datadir'] . '/soll_laufen') ? 1 : 0;
}

/** Der letzte Start ist gescheitert (Merker aus bin/dienst.sh). */
function bm_start_gescheitert()
{
    return is_file(bm_paths()['datadir'] . '/start_gescheitert');
}

/**
 * Liegt die Marke "Aktualisierung laeuft"?
 *
 * Rueckgabe array(liegt, gilt, alter). "liegt" sagt, ob die Datei da ist,
 * "gilt", ob bin/dienst.sh deswegen keinen Dienst startet. Beides getrennt,
 * weil eine liegengebliebene Marke ein anderer Befund ist als eine laufende
 * Aktualisierung - im Reiter Test steht zu jedem Fall ein eigener Satz.
 *
 * Die Datei liegt NEBEN dem Datenordner (data/plugins/<ordner>.upgrade_laeuft),
 * weil purge_installation den Ordner beim Upgrade abraeumt. Die Grenzen -
 * 3600 s Alter und 300 s Vorlauf "aus der Zukunft" - sind dieselben wie in
 * bin/dienst.sh, marke_gilt(); wer eine der beiden aendert, aendert beide.
 * Der Vorlauf: die Uhr kann nach dem Setzen der Marke ein Stueck
 * zurueckspringen (in WSL bis 0,64 s, Pruefung-Govee-0.9.20); bis 0.9.27 galt
 * eine Marke schon eine Sekunde "aus der Zukunft" nicht mehr (in WSL gemessen,
 * Pruefung-BatterieBMS-0.9.28, Faelle M1/M3: Marke +2 s, dienst.sh startete).
 * Bauart Govee 0.9.20, gv_upgrade_marke(). Der Inhalt ist hoechstens zwoelf
 * Ziffern lang - mehr kann keine Unixzeit sein. preg_match statt ctype_digit:
 * ctype ist nicht garantiert geladen (Regeln/02).
 */
function bm_upgrade_marke()
{
    $p = bm_paths();
    if ($p['home'] === '') {
        return array(0, 0, -1);
    }
    $f = $p['home'] . '/data/plugins/' . $p['plugin'] . '.upgrade_laeuft';
    clearstatcache();
    if (!is_file($f)) {
        return array(0, 0, -1);
    }
    $roh = trim((string) @file_get_contents($f, false, null, 0, 32));
    if ($roh === '' || !preg_match('/^[0-9]{1,12}$/', $roh)) {
        return array(1, 0, -1);
    }
    $alter = time() - (int) $roh;
    if ($alter < -300 || $alter >= 3600) {
        return array(1, 0, $alter);
    }
    return array(1, 1, max(0, $alter));
}

/** $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe) */
function bm_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, bm_t('EINST.DIENST_UNBEKANNT'));
    }
    /* Waehrend einer Aktualisierung startet bin/dienst.sh ohnehin keinen
     * Dienst. Die Oberflaeche fragt trotzdem selbst: dienst.sh endet dann
     * mit 0, und die Seite meldete "Dienst gestartet.", obwohl nichts
     * gestartet wurde (Fall U1, Zeile "Oberflaeche sagt es"). Anhalten
     * bleibt erlaubt. */
    /* Aus einem ausgepackten Archiv oder Pruefordner (Archivmodus in
     * bm_paths()) fassen die Knoepfe keinen Dienst an - auch "anhalten"
     * nicht. Bis 0.9.27 zeigte bindir dort auf die Anlage, und der Knopf
     * hielt deren Dienst an (in WSL gemessen, Pruefung-BatterieBMS-0.9.28,
     * Fall T12). */
    if (bm_paths()['home'] === '') {
        return array(0, bm_t('EINST.DIENST_ARCHIV'));
    }
    if ($befehl !== 'stop') {
        $bm_mk = bm_upgrade_marke();
        if ($bm_mk[1]) {
            return array(0, sprintf(bm_t('EINST.DIENST_MARKE'), (int) $bm_mk[2]));
        }
    }
    $skript = bm_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, sprintf(bm_t('EINST.DIENST_SH_FEHLT'), $skript));
    }
    $ausgabe = array();
    $code = 0;
    // escapeshellarg, nicht escapeshellcmd: letzteres maskiert nur einzelne
    // Sonderzeichen und laesst ein Leerzeichen im Pfad unangetastet - der
    // Aufruf zerfiele dann in zwei Worte. Hausregel aus AudiConnect.
    @exec(escapeshellarg($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    /* Gruppe 31 (B13, nur die Meldung): das dritte Feld ist der Rueckgabewert von dienst.sh - 3 heisst
     * "angehalten, aber ein Zwang ist nicht zurueckgenommen", 4 "nicht zuruecknehmbar" (E2). Die
     * Oberflaeche zeigt beides gelb statt rot. */
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe), (int) $code);
}

/* ==================================================================
 * Serielle Schnittstellen finden
 *
 * /dev/ttyUSB0 ist keine Zusage, sondern eine Reihenfolge: sie richtet sich
 * danach, welcher Adapter beim Hochfahren zuerst erkannt wurde. Steckt neben
 * dem RS485-Adapter noch ein EnOcean- oder Zigbee-Stick, kann der Speicher
 * nach jedem Neustart woanders liegen - und das Plugin meldet dann
 * 'keine Antwort', obwohl alles heil ist.
 *
 * Die Namen unter /dev/serial/by-id/ haengen dagegen am Geraet selbst und
 * bleiben gleich. Die Oberflaeche bietet sie deshalb zur Auswahl an.
 * ================================================================== */
function bm_serielle_geraete()
{
    $out = array();
    foreach (array('/dev/serial/by-id') as $ordner) {
        foreach ((array) @glob($ordner . '/*') as $pfad) {
            $ziel = @readlink($pfad);
            $out[$pfad] = array(
                'pfad'   => $pfad,
                'zeigt'  => $ziel ? basename($ziel) : '',
                'stabil' => 1,
            );
        }
    }
    foreach ((array) @glob('/dev/tty{USB,ACM,AMA,S}[0-9]*', GLOB_BRACE) as $pfad) {
        if (!isset($out[$pfad])) {
            $out[$pfad] = array('pfad' => $pfad, 'zeigt' => '', 'stabil' => 0);
        }
    }
    ksort($out);
    return $out;
}

/**
 * Zu einem klassischen Namen den gleichwertigen stabilen suchen.
 * Rueckgabe: der by-id-Pfad oder '' - es wird NICHTS umgestellt, nur
 * vorgeschlagen. Ein Pfad, den der Anwender eingetragen hat, wird nicht
 * hinter seinem Ruecken ausgetauscht.
 */
function bm_serielle_empfehlung($pfad)
{
    $pfad = trim((string) $pfad);
    if ($pfad === '' || strpos($pfad, '/dev/serial/by-id/') === 0) {
        return '';
    }
    $echt = @realpath($pfad);
    if ($echt === false) {
        return '';
    }
    foreach ((array) @glob('/dev/serial/by-id/*') as $kand) {
        if (@realpath($kand) === $echt) {
            return $kand;
        }
    }
    return '';
}

/* ---------------- Befehlswarteschlange ----------------
 *
 * Sowohl der Miniserver-Endpunkt als auch der Reiter Test setzen Befehle ueber
 * diese eine Funktion ab. Zwei Kopien derselben Logik laufen zwangslaeufig
 * auseinander.
 *
 * Der Endpunkt spricht NIE selbst mit einem Speicher. Grund ist nicht nur die
 * Sauberkeit: mehrere Speicher lassen nur eine Verbindung gleichzeitig zu.
 * Wuerde der Endpunkt nebenher eine zweite oeffnen, verloere der Dienst seine.
 *
 * Rueckgabe: array(ok, Meldung). ok = 1 erledigt, 0 abgelehnt,
 * 2 eingereiht, aber ohne Antwort in der Wartezeit - Ergebnis unbekannt.
 * Es wird nie ein Erfolg gemeldet, den niemand geprueft hat.
 *
 * Ohne laufenden Dienst wird NICHTS eingereiht. Bis 0.9.24 legte der Reiter
 * Test den Befehl trotzdem ab, und der naechste Dienststart schrieb ihn an den
 * Speicher - gemessen 2 Schreibbefehle fuer ein "Laden 500 W", das niemand
 * mehr erwartete (Pruefung-BatterieBMS-0.9.24, Fall U3; 0.9.25, Fall W2).
 * Der Endpunkt prueft schon vorher selbst (webfrontend/html/index.php, 503);
 * hier steht die Sperre fuer jeden Weg, der ueber diese Funktion einreiht.
 * Erkannt wird mit bm_dienst_pid(), derselben argumentweisen Suche wie
 * ueberall in diesem Plugin.
 */
function bm_befehl_absetzen($befehl, $wartezeit = null)
{
    $cfg = bm_config();
    if ($wartezeit === null) {
        $wartezeit = (int) $cfg['wartezeit'];
    }
    $wartezeit = max(0, min(30, (int) $wartezeit));
    list($ok, $kennung) = bm_befehl_ablegen($befehl);
    if (!$ok) {
        return array(0, $kennung, 0, '', '');
    }
    $a = bm_befehl_antworten(array($kennung), $wartezeit);
    return isset($a[$kennung]) ? $a[$kennung]
        : array(2, sprintf(bm_t('DIENST.KEINE_ANTWORT'), $wartezeit), 0, 'keine_antwort', '');
}

/**
 * b1 (Verbesserungsbau 30.09.2026): der erste Teil von bm_befehl_absetzen() -
 * einen Befehl in die Warteschlange legen, ohne auf die Antwort zu warten.
 * Getrennt, damit "Zwang jetzt ueberall aufheben" alle Speicher auf einmal
 * einreihen und danach gemeinsam warten kann, statt je Speicher die volle
 * Wartezeit nacheinander. Dieselbe Sperre ohne laufenden Dienst, dieselbe
 * Ablage, derselbe Dienstweg wie der Endpunkt.
 * Rueckgabe array(1, Kennung) oder array(0, Meldung).
 */
function bm_befehl_ablegen($befehl)
{
    if (bm_dienst_pid() === 0) {
        return array(0, bm_t('TEST.M_DIENST_LAEUFT_NICHT'));
    }
    // Gruppe 31 (N1): die Warteschlange des Dienstes liegt in auftraege/ - befehle/ gehoert der Befehlsbruecke.
    $ordner = bm_auftraege_ordner();
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return array(0, sprintf(bm_t('DIENST.ORDNER_WARTESCHLANGE'), $ordner));
    }
    $uhr = explode(' ', microtime());
    $kennung = sprintf('%08x%05x%03x', (int) $uhr[1], min(999999, (int) ((float) $uhr[0] * 1000000)), random_int(0, 4095));
    $datei = $ordner . '/' . $kennung . '.json';
    $tmp = $datei . '.tmp';
    /* C11: die volle Laenge zaehlt, nicht "nicht false". Ein gekuerzt
     * geschriebener Befehl galt bis 0.9.29 als abgelegt und bekam nach der
     * Wartezeit "Ergebnis unbekannt". Seine Nutzlast wird VOR dem Schreiben
     * gebildet und geprueft. */
    $js = json_encode($befehl);
    if ($js === false || @file_put_contents($tmp, $js) !== strlen($js) || !@rename($tmp, $datei)) {
        @unlink($tmp);
        return array(0, sprintf(bm_t('DIENST.BEFEHL_NICHT_ABGELEGT'), $datei));
    }
    return array(1, $kennung);
}

/**
 * b1: der zweite Teil von bm_befehl_absetzen() - auf die Antworten des
 * Dienstes zu mehreren Kennungen warten, hoechstens $wartezeit Sekunden
 * zusammen. Rueckgabe array(Kennung => array(ok, Meldung)) nur fuer die,
 * die geantwortet haben; wer fehlt, hat in der Wartezeit nicht geantwortet.
 */
function bm_befehl_antworten(array $kennungen, $wartezeit)
{
    $p = bm_paths();
    $aus = array();
    $offen = array_values($kennungen);
    for ($i = 0; $i < $wartezeit * 10 && $offen; $i++) {
        foreach ($offen as $j => $kennung) {
            $antwort = $p['datadir'] . '/antworten/' . $kennung . '.json';
            if (is_file($antwort)) {
                $a = bm_json_lesen($antwort);
                @unlink($antwort);
                // X-7: drittes Feld 1 = unveraendert, nichts gesendet. Gruppe 31 (N7/N6): viertes Feld 'bremse',
                // wenn der Dienst mit 2 geantwortet hat (Schreibbremse, Nachholmappe); fuenftes die ASCII-Quittung.
                $ok = (int) (isset($a['ok']) ? $a['ok'] : 0);
                $aus[$kennung] = array($ok,
                                       (string) (isset($a['meldung']) ? $a['meldung'] : ''),
                                       empty($a['unveraendert']) ? 0 : 1,
                                       $ok === 2 ? 'bremse' : '',
                                       (isset($a['quittung']) && is_string($a['quittung'])) ? $a['quittung'] : '');
                unset($offen[$j]);
            }
        }
        if ($offen) {
            usleep(100000);
        }
    }
    return $aus;
}

/* ================= Schreiber-Wache (Energie-1 C1, Entscheidung Nr. 25) ==================
 *
 * WOZU. Den Speicher sollen nicht zwei Regler zugleich fuehren. Im Haus
 * koordiniert Loxone (Vorrangkette seit 26.07.2026). Am Endpunkt koennen
 * neben dem Miniserver auch EVCC (aktion=batteriemodus) und jede andere Linie
 * schreiben. ENERGIE1_ENTWURF.md, K8: EVCC-batteriemodus 2/3 gegen Loxone
 * laden/entladen - der letzte Schreiber gewinnt, die Gleichwert-Unterdrueckung
 * greift nicht (die Werte unterscheiden sich), und beide halten ihren Zwang
 * mit Lebenszeichen am Leben. Bis 0.9.33 unterschied der Endpunkt seine
 * Schreiber nicht, und nirgends stand es.
 *
 * WAS. Jeder schaltende Befehl (laden, entladen, sperren, lebenszeichen,
 * automatik, batteriemodus - nicht abruf) wird mit seiner Herkunft gemerkt:
 * optional &von=<kennung> (die Vorlage setzt von=loxone, die EVCC-Adresse im
 * Reiter Loxone von=evcc) und der Absender (REMOTE_ADDR). Ein Schreiber ist
 * das Paar Kennung@Absender; ohne &von= heisst er "ohne Kennung" - das ist
 * kein Fehler, so erscheint jede Vorlage, die nicht neu eingelesen wurde.
 * Kommen innerhalb des Fensters (wache_fenster_min, ab Werk 15) Befehle von
 * mehr als einem Schreiber, steht das
 *   - im Protokoll, gebremst: eine Zeile je Speicher, wenn die Runde der
 *     Schreiber neu ist, sonst hoechstens eine je Fenster,
 *   - in der Antwort (;SCHREIBER=n, hinten angehaengt),
 *   - im Reiter Test (die Schreiber der letzten 24 h),
 *   - nur mit wache_lb_melden (ab Werk aus) als LoxBerry-Meldung, wenn in der
 *     Runde ein Schreiber steht, der noch nicht gemeldet ist (bm_wache_lb_runde()).
 * Abgewiesen wird dadurch NICHTS (melden ab Werk an, Entscheidung Nr. 25).
 *
 * FUEHRUNG (fuehrung: beide | loxone | evcc; ab Werk beide = wie bis 0.9.33).
 * Die Rolle eines Befehls: von=loxone -> Loxone, von=evcc -> EVCC; ohne
 * Kennung wie bisher die Quelle im Sollwert (batteriemodus -> EVCC, alles
 * andere -> Loxone); jede andere Kennung -> "andere". Steht die Fuehrung auf
 * Loxone oder EVCC, meldet die Wache einen Sollwert einer anderen Rolle (eine
 * Zeile je Rolle und Fenster) - auch dann, wenn er der einzige Schreiber ist.
 * Mit Sperren wird er abgewiesen.
 *
 * SPERREN (wache_sperren_ein, ab Werk aus): ein Sollwert, dessen Rolle nicht
 * fuehrt oder dessen Schreiber nicht in wache_erlaubt steht (sofern die Liste
 * etwas enthaelt), bekommt HTTP 409 GRUND=FREMDSCHREIBER und wird nicht
 * eingereiht. Eine Ruecknahme (automatik, laden/entladen mit watt=0,
 * batteriemodus=1) wird NIE abgewiesen - sie ist der Sicherheitsweg und fuehrt
 * keinen zweiten Regelkreis (ENERGIE1_ENTWURF.md, Weg C 1). Das Urteil braucht
 * den Merker nicht. Ist Sperren an, aber weder eine Fuehrung gewaehlt noch eine
 * brauchbare Liste da (nur von Hand moeglich - Formular und Sicherung weisen das
 * ab), wirkt die Sperre NICHT, und das Protokoll sagt es: eine verschriebene
 * Liste darf den Hausregler nicht aussperren.
 *
 * DER MERKER FAELLT OFFEN AUS. schreiber_geraet<N>.json im Datenordner unter
 * flock, geoeffnet mit close-on-exec ('e', wo das System es kennt), gehalten
 * nur fuer Lesen und Schreiben, nie waehrend des Einreihens und nie waehrend
 * einer LoxBerry-Meldung. Laesst er sich nicht oeffnen, sperren oder schreiben,
 * geht der Befehl trotzdem in die Warteschlange - die Antwort traegt
 * ;WACHE=MERKER, das Protokoll eine Zeile (gebremst; eine weitere, wenn er
 * wieder geht). Die Wache beobachtet nur; wiese sie wegen einer vollen Karte
 * den Hausregler ab, richtete sie den Schaden an, vor dem sie warnen soll.
 *
 * WARUM 15 MINUTEN. Das Fenster muss den langsamsten regelmaessigen Schreiber
 * fassen: der Miniserver schickt Sollwert oder Lebenszeichen innerhalb der
 * Totmannzeit (ab Werk 300 s), EVCC schickt batteriemodus bei jedem Wechsel.
 * 15 min sind drei Totmannzeiten; ein laengeres Fenster liesse einen Wechsel
 * der Vorlage (ohne Kennung -> von=loxone) entsprechend laenger als zwei
 * Schreiber stehen. Einstellbar 1 bis 120 min (wie MarstekVenus 1.1.19).
 */
if (!defined('BM_WACHE_AUFBEWAHREN_S')) {
    define('BM_WACHE_AUFBEWAHREN_S', 86400);   // Reiter Test: Schreiber der letzten 24 h
}
if (!defined('BM_WACHE_HOECHSTENS')) {
    define('BM_WACHE_HOECHSTENS', 20);          // Schreiber je Speicher im Merker
}

/** Pfad des Merkers der Schreiber-Wache fuer Speicher $nr. */
function bm_wache_datei($nr)
{
    return bm_paths()['datadir'] . '/schreiber_geraet' . (int) $nr . '.json';
}

/** Eine Kennung fuer &von= und fuer die Liste: 1 bis 32 Zeichen aus A-Z a-z
 *  0-9 _ -. Ohne Punkt und Doppelpunkt - so verwechselt sie sich nie mit
 *  einer Adresse. */
function bm_wache_kennung_gueltig($k)
{
    return is_string($k) && preg_match('/^[A-Za-z0-9_\-]{1,32}\z/', $k) === 1;
}

/** Eine Absenderadresse (IPv4 oder IPv6) fuer die Liste. */
function bm_wache_adresse_gueltig($a)
{
    return is_string($a) && $a !== '' && filter_var($a, FILTER_VALIDATE_IP) !== false;
}

/** Zwei Adressen gleich? IPv6 in jeder Schreibweise (::1 = 0:0:0:0:0:0:0:1). */
function bm_wache_adresse_gleich($a, $b)
{
    if ((string) $a === (string) $b) {
        return true;
    }
    $x = @inet_pton((string) $a);
    $y = @inet_pton((string) $b);
    return $x !== false && $y !== false && $x === $y;
}

/** Der Absender dieser Anfrage, gesaeubert wie in bm_ep_log(). */
function bm_wache_absender()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/[^0-9A-Fa-f:.]/', '', (string) $_SERVER['REMOTE_ADDR']) : '';
    return substr((string) $ip, 0, 45);
}

/**
 * Die Liste der erlaubten Schreiber zerlegen (rein).
 * Eintraege durch Komma, Semikolon oder Leerraum getrennt, je Eintrag eine
 * Kennung ("loxone"), eine Adresse ("192.168.178.10") oder beides als
 * Kennung@Adresse ("loxone@<Adresse>"). Hoechstens 16 Eintraege.
 * Rueckgabe: array(Eintraege array('von','ip'), unzulaessige Teile).
 */
function bm_wache_liste($text)
{
    if (!is_string($text)) {
        return array(array(), array('?'));
    }
    $ein = array();
    $fehl = array();
    foreach (preg_split('/[\s,;]+/', trim($text)) as $teil) {
        if ($teil === '') {
            continue;
        }
        if (strpos($teil, '@') !== false) {
            list($von, $ip) = explode('@', $teil, 2);
            if (bm_wache_kennung_gueltig($von) && bm_wache_adresse_gueltig($ip)) {
                $ein[] = array('von' => $von, 'ip' => $ip);
                continue;
            }
        } elseif (bm_wache_adresse_gueltig($teil)) {
            $ein[] = array('von' => '', 'ip' => $teil);
            continue;
        } elseif (bm_wache_kennung_gueltig($teil)) {
            $ein[] = array('von' => $teil, 'ip' => '');
            continue;
        }
        $fehl[] = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $teil), 0, 40);
    }
    if (count($ein) > 16) {
        $fehl[] = '> 16';
    }
    return array($ein, $fehl);
}

/** Steht der Schreiber Kennung@Absender in der Liste? (rein) */
function bm_wache_erlaubt(array $eintraege, $von, $ip)
{
    foreach ($eintraege as $e) {
        if ($e['von'] !== '' && $e['von'] !== (string) $von) {
            continue;
        }
        if ($e['ip'] !== '' && !bm_wache_adresse_gleich($e['ip'], $ip)) {
            continue;
        }
        return true;
    }
    return false;
}

/** Die Rolle eines Befehls (rein, siehe Kopf "FUEHRUNG"). $evcc_weg: der
 *  Befehl kam als aktion=batteriemodus. */
function bm_wache_rolle($von, $evcc_weg)
{
    $v = strtolower((string) $von);
    if ($v === 'loxone' || $v === 'evcc') {
        return $v;
    }
    if ($v === '') {
        return $evcc_weg ? 'evcc' : 'loxone';
    }
    return 'andere';
}

/** Fuehrt diese Rolle bei dieser Einstellung? "beide": jede Rolle. */
function bm_wache_fuehrt($fuehrung, $rolle)
{
    return $fuehrung === 'beide' || $fuehrung === $rolle;
}

/** Name einer Rolle oder Fuehrung fuer Protokoll und Antwort. */
function bm_wache_rollenname($r)
{
    $n = array('loxone' => 'Loxone', 'evcc' => 'EVCC', 'andere' => 'andere', 'beide' => 'Loxone und EVCC');
    return isset($n[$r]) ? $n[$r] : '?';
}

/** Ist $v fuer diese Einstellung der Wache zulaessig? (rein, ohne Sprachdatei -
 *  der Endpunkt fragt das bei jedem Befehl). Dieselben Grenzen wie in
 *  bm_wert_pruefen(). */
function bm_wache_wert_ok($k, $v)
{
    switch ($k) {
        case 'wache_ein':
        case 'wache_sperren_ein':
        case 'wache_lb_melden':
            return (is_int($v) || is_string($v)) && in_array((string) $v, array('0', '1'), true);
        case 'wache_fenster_min':
            return (is_int($v) || (is_string($v) && preg_match('/^[0-9]{1,3}\z/', $v) === 1))
                && (int) $v >= 1 && (int) $v <= 120;
        case 'wache_erlaubt':
            if (!is_string($v) || strlen($v) > 512) {
                return false;
            }
            list(, $f) = bm_wache_liste($v);
            return !$f;
        case 'fuehrung':
            return is_string($v) && in_array($v, array('beide', 'loxone', 'evcc'), true);
    }
    return false;
}

/** Die Einstellungen der Wache aus einer Konfiguration. Was die eigene Pruefung
 *  nicht besteht (von Hand bearbeitet), gilt mit der Vorgabe; eine so
 *  verdorbene Liste merkt sich 'liste_kaputt' - dann wirkt die Sperre nicht. */
function bm_wache_einstellungen(array $cfg)
{
    $v = bm_vorgaben();
    $aus = array();
    foreach (array('wache_ein', 'wache_fenster_min', 'wache_lb_melden', 'wache_sperren_ein',
                   'wache_erlaubt', 'fuehrung') as $k) {
        $aus[$k] = (array_key_exists($k, $cfg) && bm_wache_wert_ok($k, $cfg[$k])) ? $cfg[$k] : $v[$k];
    }
    $aus['wache_ein'] = (int) $aus['wache_ein'];
    $aus['wache_fenster_min'] = (int) $aus['wache_fenster_min'];
    $aus['wache_lb_melden'] = (int) $aus['wache_lb_melden'];
    $aus['wache_sperren_ein'] = (int) $aus['wache_sperren_ein'];
    $aus['wache_erlaubt'] = (string) $aus['wache_erlaubt'];
    $aus['fuehrung'] = (string) $aus['fuehrung'];
    $aus['liste_kaputt'] = array_key_exists('wache_erlaubt', $cfg)
        && !bm_wache_wert_ok('wache_erlaubt', $cfg['wache_erlaubt']);
    return $aus;
}

/** Kreuzpruefung (Formular und Zurueckspielen): "Fremde Schreiber abweisen"
 *  ohne Fuehrung und ohne einen einzigen erlaubten Schreiber hat nichts, woran
 *  es fremd und erlaubt unterscheidet. true = Mangel. */
function bm_wache_kreuzmangel(array $c)
{
    $s = array_key_exists('wache_sperren_ein', $c) ? $c['wache_sperren_ein'] : 0;
    $e = array_key_exists('wache_erlaubt', $c) ? $c['wache_erlaubt'] : '';
    $f = array_key_exists('fuehrung', $c) ? $c['fuehrung'] : 'beide';
    return (is_int($s) || is_string($s)) && (string) $s === '1'
        && is_string($e) && trim($e) === '' && $f === 'beide';
}

/**
 * Das Urteil der Sperre (rein). Rueckgabe array(aktiv, erlaubt, fehler, grund):
 * aktiv = Sperren an UND etwas, woran sie urteilt (Fuehrung oder Liste).
 * fehler 'LISTE': Sperren an, aber weder Fuehrung noch eine brauchbare Liste -
 * dann wirkt die Sperre NICHT (Kopf). grund bei erlaubt = false: 'FUEHRUNG'
 * (die Rolle fuehrt nicht) oder 'LISTE' (Schreiber nicht in der Liste).
 * Ob es eine Ruecknahme ist, entscheidet der Aufrufer (die wird nie abgewiesen).
 */
function bm_wache_sperre_urteil(array $w, $von, $ip, $rolle)
{
    if ((int) $w['wache_sperren_ein'] !== 1) {
        return array(false, true, '', '');
    }
    if (!empty($w['liste_kaputt'])) {
        return array(false, true, 'LISTE', '');
    }
    list($ein, $fehl) = bm_wache_liste((string) $w['wache_erlaubt']);
    $fuehrung = (string) $w['fuehrung'];
    if ($fehl || (!$ein && $fuehrung === 'beide')) {
        return array(false, true, 'LISTE', '');
    }
    if (!bm_wache_fuehrt($fuehrung, $rolle)) {
        return array(true, false, '', 'FUEHRUNG');
    }
    if ($ein && !bm_wache_erlaubt($ein, $von, $ip)) {
        return array(true, false, '', 'LISTE');
    }
    return array(true, true, '', '');
}

/**
 * Den Merker eines Speichers fortschreiben (rein, ohne Datei - Selbsttest).
 * $m: array('schreiber' => array('<von>@<ip>' => Eintrag), 'runde' => '', 'gemeldet' => ts)
 * Rueckgabe: array(Merker, Schreiber im Fenster (neueste zuerst), melden, neue Runde).
 * "Runde" ist die Menge der Schreiber im Fenster; gemeldet wird eine neue Runde
 * sofort, dieselbe hoechstens einmal je Fenster. Faellt die Runde auf einen
 * Schreiber zurueck, gilt die naechste zweite wieder als neu.
 */
function bm_wache_fortschreiben(array $m, $von, $ip, $rolle, $art, $abgewiesen, $jetzt, $fenster_s)
{
    $jetzt = (int) $jetzt;
    $liste = (isset($m['schreiber']) && is_array($m['schreiber'])) ? $m['schreiber'] : array();
    $schl = (string) $von . '@' . (string) $ip;
    $e = (isset($liste[$schl]) && is_array($liste[$schl])) ? $liste[$schl]
        : array('von' => (string) $von, 'ip' => (string) $ip, 'erst' => $jetzt, 'n' => 0, 'abgewiesen' => 0);
    $e['zuletzt'] = $jetzt;
    $e['n'] = (int) (isset($e['n']) ? $e['n'] : 0) + 1;
    $e['abgewiesen'] = (int) (isset($e['abgewiesen']) ? $e['abgewiesen'] : 0) + ($abgewiesen ? 1 : 0);
    $e['art'] = (string) $art;
    $e['rolle'] = (string) $rolle;
    $liste[$schl] = $e;
    // Aufbewahren: 24 h (in beide Richtungen - eine zurueckgesprungene Uhr
    // laesst keinen Eintrag ewig stehen), hoechstens BM_WACHE_HOECHSTENS.
    foreach ($liste as $k => $x) {
        if (!is_array($x) || !isset($x['zuletzt'], $x['von'], $x['ip'])
                || abs($jetzt - (int) $x['zuletzt']) > BM_WACHE_AUFBEWAHREN_S) {
            unset($liste[$k]);
        }
    }
    uasort($liste, function ($a, $b) {
        return (int) $b['zuletzt'] - (int) $a['zuletzt'];
    });
    $liste = array_slice($liste, 0, BM_WACHE_HOECHSTENS, true);
    $fenster = array();
    foreach ($liste as $k => $x) {
        if (abs($jetzt - (int) $x['zuletzt']) < (int) $fenster_s) {
            $fenster[$k] = $x;
        }
    }
    $gemeldet = isset($m['gemeldet']) ? (int) $m['gemeldet'] : 0;
    $runde = '';
    $melden = false;
    $neu = false;
    if (count($fenster) > 1) {
        $k2 = array_keys($fenster);
        sort($k2, SORT_STRING);
        $runde = implode('|', $k2);
        $neu = ($runde !== (isset($m['runde']) ? (string) $m['runde'] : ''));
        $melden = $neu || abs($jetzt - $gemeldet) >= (int) $fenster_s;
        if ($melden) {
            $gemeldet = $jetzt;
        }
    } else {
        $gemeldet = 0;
    }
    return array(array('schreiber' => $liste, 'runde' => $runde, 'gemeldet' => $gemeldet),
                 array_values($fenster), $melden, $neu);
}

/** Die gemeldeten Schreiber der Wache, im Datenordner: sie ueberstehen Neustart und Update. */
function bm_wache_runde_datei($nr)
{
    return bm_paths()['datadir'] . '/wache_runde_geraet' . (int) $nr;
}

/**
 * Die mit einer LoxBerry-Meldung schon genannten Schreiber; $neu ergaenzt sie. $f: bm_wache_runde_datei(), $m: der
 * fortgeschriebene Merker. Vergessen werden sie, wenn die Meldung aus ist (!$an) oder 24 h lang nur ein Schreiber da war.
 */
function bm_wache_lb_runde($f, $an, array $m, $jetzt, array $neu = array())
{
    $alt = meld_merker_lesen($f);
    $x = empty($m['schreiber']) ? array() : reset($m['schreiber']);
    $allein = isset($x['erst']) && count($m['schreiber']) < 2 && $jetzt - (int) $x['erst'] >= BM_WACHE_AUFBEWAHREN_S;
    $l = $an && !$allein ? array_slice(array_unique(array_merge(array_filter(explode('|', $alt)), $neu)), -50) : array();
    if (implode('|', $l) !== $alt) { meld_merker_schreiben($f, implode('|', $l), 0600); }
    return $l;
}

/** Die Schreiber einer Runde als Text fuer Protokoll und Meldung. */
function bm_wache_text(array $fenster)
{
    $t = array();
    foreach ($fenster as $x) {
        $t[] = ((string) $x['von'] !== '' ? $x['von'] : 'ohne Kennung') . '@' . ((string) $x['ip'] !== '' ? $x['ip'] : '?')
             . ' (' . (isset($x['rolle']) ? bm_wache_rollenname($x['rolle']) . ', ' : '') . (int) $x['n'] . 'x'
             . (!empty($x['abgewiesen']) ? ', ' . (int) $x['abgewiesen'] . ' abgewiesen' : '')
             . ', zuletzt ' . date('H:i:s', (int) $x['zuletzt']) . ')';
    }
    return implode(', ', $t);
}

/** Den Merker oeffnen - mit close-on-exec ('e'): ein Kindprozess erbt die
 *  flock-Sperre sonst und haelt sie ueber das Ende des Endpunkts hinaus
 *  (gemessen an Bewaesserung und Sprachsteuerung: "Sperre vererbt sich an
 *  Kinder"). 'e' kennt PHP nur auf POSIX-Systemen; unter Windows (Pruefstand
 *  der Oberflaeche) ohne. Rueckgabe Handle oder false; ein Verzeichnis an der
 *  Stelle ist false. */
function bm_wache_oeffnen($f, $modus = 'c+')
{
    if (is_dir($f)) {
        return false;
    }
    return @fopen($f, $modus . (DIRECTORY_SEPARATOR === '/' ? 'e' : ''));
}

/**
 * Ein Argument fuer die Schale anfuehren, Byte fuer Byte: fuer Themen, Werte und Texte, nicht fuer Pfade.
 * Bis 0.9.39 stand hier escapeshellarg(). Es verwirft unter PHP 7.4 jedes Byte, das im LC_CTYPE kein gueltiges Zeichen ist; Apache startet mit LANG=C, eine
 * Befehlsbruecke ohne LANG: aus "Kueche" mit Umlaut wurde "Kche", ohne Fehler (am Geraet gemessen 01.11.2026). setlocale() fehlt, wo keine UTF-8-Locale
 * erzeugt ist, und aendert basename() und PCRE. Einfache Anfuehrungszeichen sind fuer sh und dash byte-erhaltend; ein Nullbyte kann kein Argument tragen.
 */
function bm_shell_arg($s)
{
    return "'" . str_replace("'", "'\\''", str_replace("\0", '', (string) $s)) . "'";
}

/** LoxBerry-Meldung der Wache (nur mit wache_lb_melden), ueber
 *  bin/bm_notify.php wie die Meldung des Dienstes bei offenem Zwang. Laeuft
 *  erst, wenn der Merker wieder frei ist; hoechstens 10 s. */
function bm_wache_lb_melden($text)
{
    $skript = bm_paths()['bindir'] . '/bm_notify.php';
    if (!is_file($skript)) {
        bm_log_gebremst('wache_lb', 'Schreiber-Wache: ' . $skript . ' fehlt - keine LoxBerry-Meldung.', 3600);
        return false;
    }
    $php = (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $befehl = escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' 4 '
        . bm_shell_arg((string) $text) . ' ' . escapeshellarg((string) bm_paths()['plugin']);
    if (DIRECTORY_SEPARATOR === '/' && is_executable('/usr/bin/timeout')) {
        $befehl = '/usr/bin/timeout 10 ' . $befehl;
    }
    $a = array();
    $rc = 1;
    @exec($befehl . ' 2>&1', $a, $rc);
    $ok = strpos(implode(' ', $a), 'ABLEGEN') !== false && in_array($rc, array(0, 124, 137), true);
    if (!$ok) {
        bm_log_gebremst('wache_lb', 'Schreiber-Wache: die LoxBerry-Meldung liess sich nicht ablegen ('
            . bm_text_sauber(implode(' ', $a), 200) . ').', 3600);
    }
    return $ok;
}

/**
 * Einen Befehl bei der Wache anmelden. Faellt offen aus (Kopf).
 * $w: bm_wache_einstellungen().
 * Rueckgabe: array('merker' => ging, 'anzahl' => Zahl der Schreiber im Fenster).
 */
function bm_wache_merken($nr, $von, $ip, $rolle, $art, $abgewiesen, array $w)
{
    $nr = (int) $nr;
    $aus = array('merker' => true, 'anzahl' => 0);
    $fenster_s = 60 * (int) $w['wache_fenster_min'];
    $jetzt = time();
    $f = bm_wache_datei($nr);
    $gesagt_datei = bm_wache_runde_datei($nr);
    $an = (int) $w['wache_lb_melden'] === 1;
    $erg = null;
    $fh = bm_wache_oeffnen($f);
    if ($fh !== false) {
        $ende = microtime(true) + 2;
        $gesperrt = true;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $ende) {
                $gesperrt = false;
                break;
            }
            usleep(20000);
        }
        if ($gesperrt) {
            $roh = (string) stream_get_contents($fh);
            $m = $roh === '' ? array() : json_decode($roh, true);
            if (!is_array($m)) {
                // Unlesbar: neu beginnen - der Merker beobachtet nur. Eine Zeile,
                // danach ist er wieder lesbar (kein Dauerprotokoll).
                bm_log('Schreiber-Wache, Speicher ' . $nr . ': der Merker war unlesbar ('
                    . strlen($roh) . ' Byte) und beginnt neu.');
                $m = array();
            }
            list($m2, $fenster, $melden, $neu) = bm_wache_fortschreiben($m, $von, $ip, $rolle, $art,
                $abgewiesen, $jetzt, $fenster_s);
            $m2['lb_datei'] = 1;     // ohne dieses Feld ist die Runde im Merker schon gemeldet
            $inhalt = (string) json_encode($m2);
            if ($inhalt !== '' && ftruncate($fh, 0) && rewind($fh)
                    && fwrite($fh, $inhalt) === strlen($inhalt) && fflush($fh)) {
                $erg = array($fenster, $melden, bm_wache_lb_runde($gesagt_datei, $an, $m2, $jetzt,
                    empty($m['lb_datei']) && !empty($m['runde']) && meld_merker_lesen($gesagt_datei) === '' ? explode('|', (string) $m['runde']) : array()));
            }
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }
    $schl = 'wache_merker_' . $nr;
    $merk = bm_paths()['datadir'] . '/.meld_' . $schl;
    if ($erg === null) {
        $aus['merker'] = false;
        bm_log_gebremst($schl, 'Schreiber-Wache, Speicher ' . $nr . ': der Merker ' . $f
            . ' laesst sich nicht oeffnen, sperren oder schreiben - die Befehle gehen weiter in die'
            . ' Warteschlange, nur das Melden mehrerer Schreiber faellt aus, bis das behoben ist.'
            . ' Pruefen: Platz und Eigentuemer (loxberry).', 3600);
        return $aus;
    }
    if (is_file($merk)) {
        @unlink($merk);
        bm_log('Schreiber-Wache, Speicher ' . $nr . ': der Merker ist wieder lesbar.');
    }
    list($fenster, $melden, $gesagt) = $erg;
    $aus['anzahl'] = count($fenster);
    if ($melden) {
        $text = 'Schreiber-Wache, Speicher ' . $nr . ': ' . count($fenster) . ' Schreiber in den letzten '
              . (int) $w['wache_fenster_min'] . ' min - ' . bm_wache_text($fenster)
              . ((int) $w['wache_sperren_ein'] === 1 ? '.' : '. Nichts abgewiesen (Sperren aus).');
        bm_log($text);
        $runde = explode('|', $m2['runde']);
        if ($an && array_diff($runde, $gesagt) && bm_wache_lb_melden($text)) { bm_wache_lb_runde($gesagt_datei, true, $m2, $jetzt, $runde); }
    }
    return $aus;
}

/** Die Schreiber eines Speichers fuer den Reiter Test, neueste zuerst.
 *  Rueckgabe array(zustand, eintraege): 'ok' | 'leer' (kein Befehl in 24 h
 *  oder seit dem letzten Update) | 'merker' (nicht lesbar). */
function bm_wache_lesen($nr)
{
    $f = bm_wache_datei($nr);
    if (!file_exists($f)) {
        return array('leer', array());
    }
    $fh = bm_wache_oeffnen($f, 'r');
    if ($fh === false) {
        return array('merker', array());
    }
    $ende = microtime(true) + 2;
    $ok = true;
    while (!@flock($fh, LOCK_SH | LOCK_NB)) {
        if (microtime(true) >= $ende) {
            $ok = false;
            break;
        }
        usleep(20000);
    }
    $roh = $ok ? (string) stream_get_contents($fh) : '';
    if ($ok) {
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    $m = ($ok && $roh !== '') ? json_decode($roh, true) : ($ok ? array() : null);
    if (!is_array($m)) {
        return array('merker', array());
    }
    $aus = array();
    $liste = (isset($m['schreiber']) && is_array($m['schreiber'])) ? $m['schreiber'] : array();
    foreach ($liste as $x) {
        if (!is_array($x) || !isset($x['zuletzt'], $x['n'])
                || abs(time() - (int) $x['zuletzt']) > BM_WACHE_AUFBEWAHREN_S) {
            continue;
        }
        $aus[] = array('von' => isset($x['von']) && is_string($x['von']) ? $x['von'] : '',
                       'ip' => isset($x['ip']) && is_string($x['ip']) ? $x['ip'] : '',
                       'erst' => (int) (isset($x['erst']) ? $x['erst'] : 0), 'zuletzt' => (int) $x['zuletzt'],
                       'n' => (int) $x['n'], 'abgewiesen' => (int) (isset($x['abgewiesen']) ? $x['abgewiesen'] : 0),
                       'art' => isset($x['art']) && is_string($x['art']) ? $x['art'] : '',
                       'rolle' => isset($x['rolle']) && is_string($x['rolle']) ? $x['rolle'] : '');
    }
    usort($aus, function ($a, $b) {
        return $b['zuletzt'] - $a['zuletzt'];
    });
    return array($aus ? 'ok' : 'leer', $aus);
}

/**
 * b1: "Zwang jetzt ueberall aufheben" - jeden eingerichteten Speicher auf
 * Automatik stellen, ueber denselben Weg wie ?aktion=automatik am Endpunkt
 * (Warteschlange, Dienst, bm_steuern(..., 'automatik')). Die Ruecknahme
 * haengt an keiner Freigabe (C3); ohne laufenden Dienst wird nichts
 * eingereiht - wie am Endpunkt (dort 503). Gewartet wird gemeinsam, so
 * lange wie das Anhalten des Dienstes je Speicher Zeit laesst
 * (bm_anhalte_frist()), hoechstens 30 s.
 * Rueckgabe: Liste von array(ok, Text) - ok 1 zurueckgenommen, 0 nicht.
 */
function bm_zwang_ueberall_aufheben()
{
    $cfg = bm_config();
    $geraete = bm_geraete();
    if (!$geraete) {
        return array(array(0, bm_t('TEST.ZWANG_KEIN_SPEICHER')));
    }
    if (bm_dienst_pid() === 0) {
        return array(array(0, bm_t('TEST.M_DIENST_LAEUFT_NICHT')));
    }
    $zeilen = array();
    $kenn = array();
    foreach ($geraete as $nr => $g) {
        list($ok, $k) = bm_befehl_ablegen(array('aktion' => 'automatik', 'geraet' => (int) $nr,
                                                'quelle' => 'Oberflaeche'));
        if ($ok) {
            $kenn[(int) $nr] = $k;
        } else {
            $zeilen[] = array(0, sprintf(bm_t('TEST.ZWANG_ERG_FEHL'),
                bm_text_sauber((string) $g['name'], 64), (int) $nr, $k));
        }
    }
    $warte = min(30, max((int) $cfg['wartezeit'], bm_anhalte_frist($cfg)));
    $antw = bm_befehl_antworten($kenn, $warte);
    foreach ($kenn as $nr => $k) {
        $name = bm_text_sauber((string) $geraete[$nr]['name'], 64);
        if (!isset($antw[$k])) {
            $zeilen[] = array(0, sprintf(bm_t('TEST.ZWANG_ERG_OFFEN'), $name, (int) $nr, $warte));
        } elseif ((int) $antw[$k][0] === 1) {
            $zeilen[] = array(1, sprintf(bm_t('TEST.ZWANG_ERG_OK'), $name, (int) $nr, $antw[$k][1]));
        } else {
            $zeilen[] = array(0, sprintf(bm_t('TEST.ZWANG_ERG_FEHL'), $name, (int) $nr, $antw[$k][1]));
        }
    }
    /* Ein Zwang unter einer Nummer, die nicht mehr in der Liste steht, hat
     * keine Endpunkt-Nummer mehr; ihn nimmt der Dienst selbst ueber die
     * gemerkte Adresse zurueck (bm_zwang_verwaist(), C4). */
    $fremd = array_diff_key(bm_zwang_offen(), $geraete);
    if ($fremd) {
        $zeilen[] = array(0, sprintf(bm_t('TEST.ZWANG_VERWAIST_HINWEIS'), bm_zwang_namen($fremd)));
    }
    return $zeilen;
}

/* ---------------- Verlauf ---------------- */

/**
 * Einen Tagesverlauf lesen.
 *
 * Bis 0.9.7 standen je Zeile nur Zeit, Ladezustand und Leistung. Ab 0.9.8
 * kommen Zelldrift, hoechste Temperatur, Gesundheitszustand und Zyklenzahl
 * dazu - also gerade die vier Groessen, wegen deren langsamer Veraenderung
 * man ein BMS ueberhaupt ausliest.
 *
 * Aeltere Dateien haben drei Spalten und bleiben lesbar; die fehlenden
 * Spalten sind dann null und werden NICHT durch eine 0 ersetzt.
 *
 * Rueckgabe je Punkt: array(ts, soc, pbat, uzdiff, tmax, soh, zyklen). Die
 * ersten drei Stellen sind absichtlich unveraendert, damit bm_soc_svg()
 * weiterlaeuft.
 *
 * 0.9.59 (Issue #6): dahinter niedrigste, mittlere und hoechste Zelle in mV
 * (Stellen 7 bis 9) und die Drift je Turm (Stelle 10, Turm => mV, leer bei
 * einem Turm). Dateien ohne diese Spalten liefern null bzw. ein leeres Feld.
 */
function bm_verlauf_lesen($nummer, $tag = '')
{
    if ($tag === '') {
        $tag = date('Ymd');
    }
    if (!preg_match('/^[0-9]{8}$/', (string) $tag)) {
        return array();
    }
    $f = bm_paths()['datadir'] . '/verlauf/geraet' . (int) $nummer . '_' . $tag . '.csv';
    $out = array();
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $zeile) {
            $c = explode(';', $zeile);
            if (count($c) < 2) {
                continue;
            }
            $z = function ($i) use ($c) {
                return (isset($c[$i]) && $c[$i] !== '') ? (float) $c[$i] : null;
            };
            $tuerme = array();
            for ($i = 10; $i < count($c) && $i < 10 + BM_TUERME_HOECHSTENS; $i++) {
                $tuerme[$i - 9] = $z($i);
            }
            $out[] = array((int) $c[0], (float) $c[1],
                           $z(2) === null ? 0 : $z(2),
                           $z(3), $z(4), $z(5), $z(6),
                           $z(7), $z(8), $z(9), $tuerme);
        }
    }
    return $out;
}

/** 0.9.59: alle Messpunkte von $von bis $bis (Unixzeit) aus den Tagesdateien, nach Zeit geordnet. */
function bm_verlauf_spanne($nummer, $von, $bis)
{
    $von = (int) $von;
    $bis = (int) $bis;
    $out = array();
    if ($bis < $von) {
        return $out;
    }
    $tag = mktime(0, 0, 0, (int) date('n', $von), (int) date('j', $von), (int) date('Y', $von));
    for ($i = 0; $i < 400 && $tag <= $bis; $i++) {
        foreach (bm_verlauf_lesen($nummer, date('Ymd', $tag)) as $pt) {
            if ($pt[0] >= $von && $pt[0] <= $bis) {
                $out[] = $pt;
            }
        }
        $tag = mktime(0, 0, 0, (int) date('n', $tag), (int) date('j', $tag) + 1, (int) date('Y', $tag));
    }
    usort($out, function ($a, $b) {
        return $a[0] - $b[0];
    });
    return $out;
}

/**
 * 0.9.59 (Issue #6): Kennwerte aller Zellen eines Speichers fuer Verlauf und Speicheransicht.
 *
 * $module und $tuerme wie im Abbild. Ab $turmzahl 2 gehoert ein Modul zu dem Turm, in dessen von/bis es liegt
 * (0, wenn kein Turm es nennt); sonst zu Turm 1. Eine Zelle mit 0 mV oder ohne Zahl zaehlt nicht. Bei
 * Gleichstand gilt die erste Zelle in Modul- und Zellreihenfolge, wie bei UZMINMOD/UZMINZELLE.
 */
function bm_zellen_kennwerte($module, $tuerme = array(), $turmzahl = 0)
{
    $aus = array('n' => 0, 'min' => null, 'max' => null, 'mittel' => null, 'drift' => null,
                 'min_ort' => null, 'max_ort' => null, 'module' => array(), 'tuerme' => array(),
                 'zellen_hoechstens' => 0, 'mehrere' => (int) $turmzahl >= 2);
    if (!is_array($module)) {
        return $aus;
    }
    $tuerme = is_array($tuerme) ? $tuerme : array();
    $nummern = array();
    foreach ($module as $m => $md) {
        if ((int) $m >= 1 && is_array($md)) {
            $nummern[(int) $m] = $md;
        }
    }
    ksort($nummern);
    $summe = 0.0;
    foreach ($nummern as $m => $md) {
        $zellen = array();
        foreach ((isset($md['zellen']) && is_array($md['zellen'])) ? $md['zellen'] : array() as $z => $mv) {
            if ((int) $z >= 1 && is_numeric($mv) && $mv > 0) {
                $zellen[(int) $z] = $mv + 0;
            }
        }
        ksort($zellen);
        $turm = 1;
        if ($aus['mehrere']) {
            $turm = 0;
            foreach ($tuerme as $t => $td) {
                if (is_array($td) && isset($td['von'], $td['bis']) && $m >= (int) $td['von'] && $m <= (int) $td['bis']) {
                    $turm = (int) $t;
                    break;
                }
            }
        }
        $temp = function ($k) use ($md) {
            return (isset($md[$k]) && is_numeric($md[$k])) ? $md[$k] + 0 : null;
        };
        $e = array('nr' => $m, 'turm' => $turm, 'zellen' => $zellen, 'n' => count($zellen),
                   'min' => null, 'max' => null, 'spanne' => null, 'mittel' => null,
                   'min_zelle' => null, 'max_zelle' => null, 'tmin' => $temp('tmin'), 'tmax' => $temp('tmax'));
        if (!isset($aus['tuerme'][$turm])) {
            $aus['tuerme'][$turm] = array('n' => 0, 'min' => null, 'max' => null, 'summe' => 0.0,
                                          'mittel' => null, 'drift' => null, 'module' => array());
        }
        $aus['tuerme'][$turm]['module'][] = $m;
        foreach ($zellen as $z => $mv) {
            if ($e['min'] === null || $mv < $e['min']) {
                $e['min'] = $mv;
                $e['min_zelle'] = $z;
            }
            if ($e['max'] === null || $mv > $e['max']) {
                $e['max'] = $mv;
                $e['max_zelle'] = $z;
            }
            if ($aus['min'] === null || $mv < $aus['min']) {
                $aus['min'] = $mv;
                $aus['min_ort'] = array($turm, $m, $z);
            }
            if ($aus['max'] === null || $mv > $aus['max']) {
                $aus['max'] = $mv;
                $aus['max_ort'] = array($turm, $m, $z);
            }
            $tw = &$aus['tuerme'][$turm];
            $tw['n']++;
            $tw['summe'] += $mv;
            $tw['min'] = ($tw['min'] === null) ? $mv : min($tw['min'], $mv);
            $tw['max'] = ($tw['max'] === null) ? $mv : max($tw['max'], $mv);
            unset($tw);
            $summe += $mv;
            $aus['n']++;
            $aus['zellen_hoechstens'] = max($aus['zellen_hoechstens'], $z);
        }
        if ($zellen) {
            $e['spanne'] = $e['max'] - $e['min'];
            $e['mittel'] = array_sum($zellen) / count($zellen);
        }
        $aus['module'][$m] = $e;
    }
    ksort($aus['tuerme']);
    foreach ($aus['tuerme'] as $t => $tw) {
        if ($tw['n'] > 0) {
            $aus['tuerme'][$t]['mittel'] = $tw['summe'] / $tw['n'];
            $aus['tuerme'][$t]['drift'] = $tw['max'] - $tw['min'];
        }
        unset($aus['tuerme'][$t]['summe']);
    }
    if ($aus['n'] > 0) {
        $aus['mittel'] = $summe / $aus['n'];
        $aus['drift'] = $aus['max'] - $aus['min'];
    }
    return $aus;
}

/**
 * 0.9.59: eine Zeile der Tagesdatei. Die ersten sieben Spalten wie bis 0.9.58; dahinter niedrigste, mittlere
 * und hoechste Zelle in mV (ohne Zelldaten niedrigste und hoechste aus UZMIN/UZMAX des Geraets, die mittlere
 * leer) und ab zwei Tuermen die Drift je Turm (tuerme[T]['uzdiff'], dieselbe Zahl, nach der die Warnschwelle
 * urteilt). Ein fehlender Wert bleibt leer.
 */
function bm_verlauf_zeile(array $e, $ts)
{
    $sp = function ($w) {
        return ($w === null || $w === '') ? '' : $w;
    };
    $f = function ($k) use ($e) {
        return array_key_exists($k, $e) ? $e[$k] : null;
    };
    $tz = isset($e['tuerme_n']) ? (int) $e['tuerme_n'] : 0;
    $kw = bm_zellen_kennwerte(isset($e['module']) ? $e['module'] : array(), array(), 0);
    $min = $kw['min'];
    $max = $kw['max'];
    if ($min === null && is_numeric($f('UZMIN')) && $f('UZMIN') > 0) {
        $min = (int) round($f('UZMIN') * 1000);
    }
    if ($max === null && is_numeric($f('UZMAX')) && $f('UZMAX') > 0) {
        $max = (int) round($f('UZMAX') * 1000);
    }
    $zeile = (int) $ts . ';' . $f('SOC') . ';'
        . $sp($f('PBAT')) . ';' . $sp($f('UZDIFF')) . ';' . $sp($f('TMAX')) . ';'
        . $sp($f('SOH')) . ';' . $sp($f('ZYKLEN')) . ';'
        . $sp($min) . ';' . ($kw['mittel'] === null ? '' : number_format($kw['mittel'], 1, '.', '')) . ';'
        . $sp($max);
    if ($tz >= 2) {
        for ($t = 1; $t <= min($tz, BM_TUERME_HOECHSTENS); $t++) {
            $d = (isset($e['tuerme'][$t]['uzdiff']) && is_numeric($e['tuerme'][$t]['uzdiff']))
                ? (int) $e['tuerme'][$t]['uzdiff'] : '';
            $zeile .= ';' . $d;
        }
    }
    return $zeile . "\n";
}

/** Welche Tage liegen fuer diesen Speicher vor? Neueste zuerst. */
function bm_verlauf_tage($nummer)
{
    $muster = bm_paths()['datadir'] . '/verlauf/geraet' . (int) $nummer . '_*.csv';
    $tage = array();
    foreach ((array) glob($muster) as $d) {
        if (preg_match('/_([0-9]{8})\.csv$/', $d, $m)) {
            $tage[] = $m[1];
        }
    }
    rsort($tage);
    return $tage;
}

/* ==================================================================
 * Modbus
 *
 * Zwei Rahmenformen, ein Befehlssatz. Beide bauen dieselbe PDU
 * (Funktionscode + Nutzdaten) und unterscheiden sich nur in dem, was davor
 * und dahinter steht:
 *
 *   modbus_tcp       MBAP-Kopf: Transaktion(2) Protokoll(2) Laenge(2) Unit(1)
 *   modbus_rtu_tcp   Adresse(1) + PDU + CRC16 (Modbus-Polynom, klein zuerst)
 *
 * Alles hier arbeitet mit Streams statt mit der Erweiterung sockets - die ist
 * fuer die MQTT-Veroeffentlichung noetig, fuer Modbus aber entbehrlich.
 * ================================================================== */

/** CRC16 nach Modbus (Polynom 0xA001), Rueckgabe als 2 Bytes, klein zuerst. */
function bm_crc16($daten)
{
    $crc = 0xFFFF;
    $n = strlen($daten);
    for ($i = 0; $i < $n; $i++) {
        $crc ^= ord($daten[$i]);
        for ($b = 0; $b < 8; $b++) {
            if ($crc & 1) {
                $crc = (($crc >> 1) ^ 0xA001);
            } else {
                $crc >>= 1;
            }
        }
    }
    return chr($crc & 0xFF) . chr(($crc >> 8) & 0xFF);
}

/**
 * Betriebssystemfehler uebersetzen.
 *
 * Der nackte Errno-Text hilft niemandem. ECONNREFUSED (erreichbar, aber kein
 * Dienst) bedeutet etwas voellig anderes als eine Zeitueberschreitung (nichts
 * antwortet) oder EHOSTUNREACH (kein Weg dorthin) - und die wahrscheinlichste
 * Ursache gehoert dazugesagt.
 */
/**
 * Fremden Text so zurechtmachen, dass er durch json_encode passt.
 *
 * Alles, was von aussen kommt - die Ausgabe eines Systembefehls, ein
 * Fehlertext des Betriebssystems, ein Geraetename aus einer Antwort - kann
 * Bytes enthalten, die kein gueltiges UTF-8 sind. Ein einziges davon laesst
 * json_encode false zurueckgeben, und dann laesst sich weder das Abbild
 * schreiben noch der JSON-Endpunkt beantworten.
 *
 * Deshalb wird solcher Text an der EINTRITTSSTELLE bereinigt, nicht erst
 * beim Ausgeben. Zusaetzlich fliegen Steuerzeichen heraus: sie haetten in
 * einer Meldung nichts verloren und wuerden ueber den UDP-Weg zum
 * MQTT-Gateway ohnehin stoeren.
 */
function bm_text_sauber($text, $hoechstens = 400)
{
    $t = (string) $text;
    if (!preg_match('//u', $t)) {
        if (function_exists('iconv')) {
            $neu = @iconv('WINDOWS-1252', 'UTF-8//TRANSLIT', $t);
            if ($neu !== false) {
                $t = $neu;
            }
        }
        if (!preg_match('//u', $t)) {
            $t = preg_replace('/[\x80-\xFF]/', '?', $t);
        }
    }
    $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $t);
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    if ($hoechstens > 0 && strlen($t) > $hoechstens) {
        $t = substr($t, 0, $hoechstens);
        // Nicht mitten in einem Mehrbyte-Zeichen abschneiden.
        while ($t !== '' && !preg_match('//u', $t)) {
            $t = substr($t, 0, -1);
        }
        $t .= ' …';
    }
    return $t;
}

function bm_fehlertext($text, $errno = 0)
{
    $text = bm_text_sauber($text);
    $t = strtolower((string) $text);
    if ($errno === 111 || strpos($t, 'connection refused') !== false) {
        return 'Verbindung abgewiesen: der Rechner ist erreichbar, aber auf diesem Port '
             . 'lauscht nichts. Haeufigste Ursachen: falscher Port, Modbus im Geraet nicht '
             . 'eingeschaltet, oder eine andere Anwendung haelt die einzige erlaubte '
             . 'Verbindung besetzt.';
    }
    if ($errno === 113 || strpos($t, 'no route to host') !== false) {
        return 'Kein Weg zu diesem Rechner. Bei der BYD-BCU ist das der Regelfall, solange '
             . 'keine statische Route auf 192.168.16.0/24 eingerichtet ist.';
    }
    if ($errno === 110 || strpos($t, 'timed out') !== false || strpos($t, 'timeout') !== false) {
        return 'Zeitueberschreitung: es kam keine Antwort. Entweder ist die Adresse falsch, '
             . 'das Geraet aus, oder eine Firewall verschluckt die Pakete.';
    }
    if ($errno === 101 || strpos($t, 'network is unreachable') !== false) {
        return 'Das Netz ist nicht erreichbar - der LoxBerry hat keinen Weg in dieses Teilnetz.';
    }
    if (strpos($t, 'name or service not known') !== false || strpos($t, 'getaddrinfo') !== false) {
        return 'Der Rechnername liess sich nicht aufloesen. Statt des Namens die IP-Adresse eintragen.';
    }
    return trim((string) $text) !== '' ? (string) $text : 'Unbekannter Fehler ohne Text.';
}

/**
 * Verbindung oeffnen. Rueckgabe: Stream oder array('_fehler' => Text)
 */
function bm_verbinden(array $g, $tmo)
{
    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $g['ip'] . ':' . (int) $g['port'],
                               $errno, $errstr, $tmo);
    if (!$s) {
        return array('_fehler' => bm_fehlertext($errstr, $errno));
    }
    stream_set_timeout($s, (int) $tmo, 0);
    return $s;
}

/* ==================================================================
 * Offene Verbindungen wiederverwenden
 *
 * Bis 0.9.0 oeffnete JEDER Abruf eine eigene TCP-Verbindung und schloss sie
 * gleich wieder. Bei der BYD-Box hiess das: bm_abruf_modbus() macht auf,
 * liest, macht zu - und bm_zellen_byd() macht im selben Atemzug wieder auf.
 * Die BCU laesst aber nur EINE Verbindung gleichzeitig zu und gibt die alte
 * nicht in derselben Millisekunde frei; der zweite Verbindungsaufbau lief
 * deshalb regelmaessig ins Leere, und im Protokoll stand 'Verbindung
 * abgewiesen', obwohl niemand sonst mit der Box sprach.
 *
 * Deshalb wird eine offene Verbindung je Geraet vorgehalten und ueber die
 * Durchlaeufe hinweg weiterbenutzt.
 *
 * Zur Einordnung der oft genannten Sorge vor TIME_WAIT: bei dem
 * voreingestellten Takt von 30 s waren das rund zwei Verbindungen je Minute.
 * Das erschoepft keinen TCP-Stapel. Der Gewinn liegt woanders - im Wegfall
 * des zweiten Verbindungsaufbaus bei Geraeten, die nur einen zulassen, und
 * in der geringeren Verzoegerung je Durchlauf.
 *
 * Eine wiederverwendete Verbindung kann natuerlich unbemerkt tot sein: das
 * Geraet startet neu, eine Firewall raeumt den Eintrag ab. Darum gilt die
 * Regel: schlaegt eine Anforderung auf einer wiederverwendeten Verbindung
 * fehl, wird sie verworfen und GENAU EINMAL frisch aufgebaut. Erst wenn auch
 * das misslingt, ist es ein Fehler.
 * ================================================================== */

function &bm_verbindungsliste()
{
    static $liste = array();
    return $liste;
}

function bm_verbindungsschluessel(array $g)
{
    return $g['transport'] . '|' . $g['ip'] . '|' . (int) $g['port'] . '|' . (int) $g['unit'];
}

/**
 * Verbindung zu einem Geraet holen - vorhandene wiederverwenden.
 * Rueckgabe: Stream oder array('_fehler' => Text).
 */
function bm_verbindung_holen(array $g, $tmo, $wiederverwenden = true)
{
    $liste = &bm_verbindungsliste();
    $k = bm_verbindungsschluessel($g);
    if ($wiederverwenden && isset($liste[$k])) {
        $s = $liste[$k];
        if (is_resource($s) && !feof($s)) {
            return $s;
        }
        if (is_resource($s)) {
            @fclose($s);
        }
        unset($liste[$k]);
    }
    $s = bm_verbinden($g, $tmo);
    if (is_array($s)) {
        return $s;
    }
    if ($wiederverwenden) {
        $liste[$k] = $s;
    }
    return $s;
}

/** Eine Verbindung verwerfen - nach jedem Fehler darauf. */
function bm_verbindung_verwerfen(array $g)
{
    $liste = &bm_verbindungsliste();
    $k = bm_verbindungsschluessel($g);
    if (isset($liste[$k])) {
        if (is_resource($liste[$k])) {
            @fclose($liste[$k]);
        }
        unset($liste[$k]);
    }
}

/** Alle offenen Verbindungen schliessen (beim Anhalten des Dienstes). */
function bm_verbindungen_schliessen()
{
    $liste = &bm_verbindungsliste();
    foreach ($liste as $k => $s) {
        if (is_resource($s)) {
            @fclose($s);
        }
        unset($liste[$k]);
    }
}

/** Genau $anzahl Bytes lesen oder mit einer Meldung aufgeben. */
function bm_lesen_genau($s, $anzahl)
{
    $puffer = '';
    while (strlen($puffer) < $anzahl) {
        $teil = @fread($s, $anzahl - strlen($puffer));
        if ($teil === false || $teil === '') {
            $m = stream_get_meta_data($s);
            if (!empty($m['timed_out'])) {
                return array('_fehler' => 'Zeitueberschreitung beim Lesen der Antwort: es kamen '
                    . strlen($puffer) . ' von ' . $anzahl . ' erwarteten Bytes an.');
            }
            return array('_fehler' => 'Die Gegenstelle hat die Verbindung geschlossen, nachdem '
                . strlen($puffer) . ' von ' . $anzahl . ' Bytes angekommen waren.');
        }
        $puffer .= $teil;
    }
    return $puffer;
}

function bm_modbus_ausnahme($code)
{
    $t = array(
        1 => 'Funktionscode wird vom Geraet nicht unterstuetzt',
        2 => 'Registeradresse liegt ausserhalb des gueltigen Bereichs',
        3 => 'Der uebergebene Wert ist unzulaessig',
        4 => 'Das Geraet meldet einen internen Fehler',
        5 => 'Angenommen, aber noch nicht ausgefuehrt',
        6 => 'Das Geraet ist beschaeftigt',
        8 => 'Fehler im Speicher des Geraets',
        11 => 'Das Gateway hat keine Antwort vom Zielgeraet bekommen',
    );
    return isset($t[$code]) ? $t[$code] : ('Ausnahmecode ' . (int) $code);
}

/**
 * Eine Modbus-Anforderung absetzen.
 *
 * $pdu ist bereits Funktionscode + Nutzdaten. Rueckgabe: Antwort-PDU ohne
 * Funktionscode, oder array('_fehler' => Text).
 */
function bm_modbus_anfrage($s, array $g, $pdu)
{
    static $transaktion = 0;
    $rtu = ($g['transport'] === 'modbus_rtu_tcp');
    $unit = (int) $g['unit'];

    if ($rtu) {
        $rahmen = chr($unit) . $pdu;
        $rahmen .= bm_crc16($rahmen);
    } else {
        $transaktion = ($transaktion + 1) & 0xFFFF;
        $rahmen = pack('nnnC', $transaktion, 0, strlen($pdu) + 1, $unit) . $pdu;
    }
    bm_mitschnitt('>', $rahmen, $g);
    if (@fwrite($s, $rahmen) === false) {
        return array('_fehler' => 'Die Anforderung liess sich nicht senden.');
    }

    // Antwortkopf lesen. Bei RTU steht die Laenge erst im dritten Byte, bei
    // TCP im MBAP-Kopf - deshalb zwei Wege.
    if ($rtu) {
        $kopf = bm_lesen_genau($s, 3);
        if (is_array($kopf)) {
            return $kopf;
        }
        $fc = ord($kopf[1]);
        if ($fc & 0x80) {
            // Ausnahmeantwort: Adresse, FC, Code, CRC - zwei Bytes fehlen noch.
            $rest = bm_lesen_genau($s, 2);
            if (is_array($rest)) {
                return $rest;
            }
            return array('_fehler' => 'Das Geraet hat die Anforderung abgelehnt: '
                . bm_modbus_ausnahme(ord($kopf[2])));
        }
        if ($fc === 1 || $fc === 2 || $fc === 3 || $fc === 4) {
            // FC 1 und 2 antworten wie 3 und 4 mit einem Laengenbyte. Bis
            // 0.9.7 fielen sie in den Zweig fuer FC 6/16 mit fester Laenge
            // und wurden dadurch falsch gelesen.
            $rest = bm_lesen_genau($s, ord($kopf[2]) + 2);   // Daten + CRC
            if (is_array($rest)) {
                return $rest;
            }
            $ganz = $kopf . $rest;
        } else {
            // FC 6 und 16 antworten mit fester Laenge: Adr FC + 4 Byte + CRC
            $rest = bm_lesen_genau($s, 5);
            if (is_array($rest)) {
                return $rest;
            }
            $ganz = $kopf . $rest;
        }
        bm_mitschnitt('<', $ganz, $g);
        $nutz = substr($ganz, 0, strlen($ganz) - 2);
        $crc = substr($ganz, -2);
        if (bm_crc16($nutz) !== $crc) {
            return array('_fehler' => 'Die Pruefsumme der Antwort stimmt nicht. Meist spricht '
                . 'die Gegenstelle Modbus TCP mit MBAP-Kopf statt Modbus RTU im TCP-Strom - '
                . 'dann im Profil den anderen Uebertragungsweg waehlen.');
        }
        if (ord($nutz[0]) !== $unit) {
            return array('_fehler' => 'Die Antwort traegt die Geraeteadresse ' . ord($nutz[0])
                . ', gefragt war ' . $unit . '.');
        }
        return substr($nutz, 2);
    }

    $kopf = bm_lesen_genau($s, 8);
    if (is_array($kopf)) {
        return $kopf;
    }
    $teile = unpack('ntrans/nproto/nlen/Cunit/Cfc', $kopf);
    /* B16: bis 0.9.15 wurden trans, unit und fc zwar gelesen, aber nie
     * gegengehalten - nur proto, len und das 0x80-Bit. Der RTU-Zweig prueft
     * die Geraeteadresse dagegen sehr wohl. Verbindungen werden ueber
     * Durchlaeufe hinweg offengehalten; traf nach einer Zeitueberschreitung
     * die verspaetete Antwort ein, wurde sie als Messwert des AKTUELLEN
     * Blocks uebernommen - keine Fehlermeldung, sondern die falsche Zahl. */
    if ((int) $teile['trans'] !== (int) $transaktion) {
        return array('_fehler' => 'Die Antwort traegt die Vorgangsnummer '
            . (int) $teile['trans'] . ', gefragt war ' . (int) $transaktion
            . '. Das ist die Antwort auf eine fruehere oder fremde Anforderung.');
    }
    if ((int) $teile['unit'] !== $unit) {
        return array('_fehler' => 'Die Antwort traegt die Geraeteadresse '
            . (int) $teile['unit'] . ', gefragt war ' . $unit . '.');
    }
    if (((int) $teile['fc'] & 0x7F) !== (ord($pdu[0]) & 0x7F)) {
        return array('_fehler' => 'Die Antwort traegt den Funktionscode '
            . ((int) $teile['fc'] & 0x7F) . ', gefragt war ' . (ord($pdu[0]) & 0x7F) . '.');
    }
    if ($teile['proto'] !== 0) {
        return array('_fehler' => 'Die Antwort traegt die Protokollkennung ' . $teile['proto']
            . ' statt 0. Das ist keine Modbus-TCP-Antwort - womoeglich antwortet ein '
            . 'Web-Server auf diesem Port.');
    }
    $offen = (int) $teile['len'] - 2;   // Unit und FC sind schon gelesen
    if ($offen < 0 || $offen > 260) {
        return array('_fehler' => 'Die Laengenangabe der Antwort ist unglaubwuerdig (' . $offen . ').');
    }
    $rest = $offen > 0 ? bm_lesen_genau($s, $offen) : '';
    if (is_array($rest)) {
        return $rest;
    }
    bm_mitschnitt('<', $kopf . $rest, $g);
    if ($teile['fc'] & 0x80) {
        return array('_fehler' => 'Das Geraet hat die Anforderung abgelehnt: '
            . bm_modbus_ausnahme(strlen($rest) > 0 ? ord($rest[0]) : 0));
    }
    return $rest;
}

/**
 * Register lesen. Rueckgabe: array(adresse => rohwert) oder array('_fehler' => …)
 *
 * Modbus erlaubt hoechstens 125 Register je Anforderung. Groessere Bloecke
 * werden aufgeteilt, statt sie stillschweigend zu kuerzen.
 */
function bm_register_lesen($s, array $g, $fc, $start, $anzahl)
{
    $out = array();
    $offen = (int) $anzahl;
    $adr = (int) $start;
    while ($offen > 0) {
        $jetzt = min(125, $offen);
        $pdu = pack('Cnn', (int) $fc, $adr, $jetzt);
        $antwort = bm_modbus_anfrage($s, $g, $pdu);
        if (is_array($antwort)) {
            return $antwort;
        }
        $bytes = strlen($antwort) > 0 ? ord($antwort[0]) : 0;
        $daten = substr($antwort, 1);
        if ($bytes !== $jetzt * 2 || strlen($daten) < $bytes) {
            return array('_fehler' => 'Die Antwort enthaelt ' . strlen($daten) . ' Datenbytes, '
                . 'erwartet waren ' . ($jetzt * 2) . '. Registerbereich '
                . $adr . ' bis ' . ($adr + $jetzt - 1) . '.');
        }
        for ($i = 0; $i < $jetzt; $i++) {
            $out[$adr + $i] = (ord($daten[$i * 2]) << 8) | ord($daten[$i * 2 + 1]);
        }
        $adr += $jetzt;
        $offen -= $jetzt;
    }
    return $out;
}

/** Ein Register schreiben (FC 6). Rueckgabe: true oder array('_fehler' => …) */
function bm_register_schreiben($s, array $g, $reg, $wert)
{
    $reg  = ((int) $reg) & 0xFFFF;
    /* B42: bis 0.9.15 stand hier '$wert = ((int) $wert) & 0xFFFF;' - der Wert
     * wurde also gekappt, und bm_echo_pruefen() bekam den bereits gekappten
     * Wert zum Vergleich, konnte die Kappung also gar nicht sehen. Der
     * Kommentar im Dienst verspricht ausdruecklich 'ABGEWIESEN, nicht
     * stillschweigend gekappt'; fuer alles ueber 16 Bit hielt er nicht.
     * Erreichbar ist das nur ueber ein selbst geschriebenes Profil, das
     * '@watt' als u16 hinterlegt - die eingebauten fuehren es als u32.
     * Abweisen statt kappen: */
    if ((int) $wert < 0 || (int) $wert > 0xFFFF) {
        return array('_fehler' => 'Der Wert ' . (int) $wert . ' passt nicht in ein '
            . '16-Bit-Register (0 bis 65535). Der Befehl gilt als NICHT ausgefuehrt. '
            . 'Ein Profil, das groessere Werte schreiben muss, hinterlegt den '
            . 'Schritt als u32.');
    }
    $wert = (int) $wert;
    $pdu = pack('Cnn', 6, $reg, $wert);
    $antwort = bm_modbus_anfrage($s, $g, $pdu);
    if (is_array($antwort)) {
        return $antwort;
    }
    // Bis 0.9.6 stand hier 'return true' - geprueft war damit der
    // Rueckgabewert, nicht die Wirkung.
    return bm_echo_pruefen($antwort, $reg, $wert, 'den Wert');
}

/**
 * Die Spiegelung einer Schreibantwort gegen das Gesendete halten.
 *
 * Modbus beantwortet FC 6 mit Registeradresse und Wert, FC 16 mit
 * Registeradresse und Anzahl - in beiden Faellen genau zwei 16-Bit-Zahlen,
 * die das Gesendete wiederholen.
 *
 * Bis 0.9.6 wurde diese Antwort weggeworfen. Gemeldet wurde Erfolg, sobald
 * ueberhaupt ein wohlgeformter Rahmen ankam. Ein Geraet, das den Wert kappt,
 * auf ein anderes Register schreibt oder den Befehl nur teilweise annimmt,
 * galt damit als erledigt: in Loxone stand ein Ladezwang, den niemand
 * ausfuehrte, und im Protokoll stand 'erledigt'.
 *
 * Abweichungen werden GEMELDET, nicht hingenommen. Ein Geraet, das statt der
 * bestellten 5000 W nur 3000 uebernimmt, hat nicht diesen Befehl ausgefuehrt,
 * sondern einen anderen - und der Anwender soll das erfahren, solange er noch
 * davorsteht.
 */
function bm_echo_pruefen($antwort, $reg, $zweite, $was)
{
    if (strlen($antwort) < 4) {
        return array('_fehler' => 'Die Bestaetigung des Schreibbefehls ist mit '
            . strlen($antwort) . ' statt 4 Datenbytes zu kurz. Der Befehl gilt als NICHT '
            . 'ausgefuehrt.');
    }
    $e = unpack('nreg/nwert', substr($antwort, 0, 4));
    if ((int) $e['reg'] !== (int) $reg) {
        return array('_fehler' => 'Das Geraet bestaetigt Register ' . (int) $e['reg']
            . ', geschrieben wurde aber Register ' . (int) $reg . '. Der Befehl gilt als '
            . 'NICHT ausgefuehrt.');
    }
    if ((int) $e['wert'] !== (int) $zweite) {
        return array('_fehler' => 'Das Geraet bestaetigt fuer Register ' . (int) $reg . ' '
            . $was . ' ' . (int) $e['wert'] . ', gesendet wurden ' . (int) $zweite . '. Der '
            . 'Wert wurde also veraendert oder abgewiesen; der Befehl gilt als NICHT '
            . 'ausgefuehrt. Bei einer Leistungsangabe heisst das meist, dass das Geraet '
            . 'eine eigene Obergrenze hat.');
    }
    return true;
}

/** Mehrere Register schreiben (FC 16). $werte ist eine Liste von 16-Bit-Zahlen. */
function bm_register_schreiben_mehrere($s, array $g, $reg, array $werte)
{
    $anz = count($werte);
    if ($anz < 1 || $anz > 123) {
        return array('_fehler' => 'Es lassen sich 1 bis 123 Register auf einmal schreiben, '
            . 'nicht ' . $anz . '.');
    }
    $pdu = pack('CnnC', 16, (int) $reg, $anz, $anz * 2);
    foreach ($werte as $w) {
        $pdu .= pack('n', ((int) $w) & 0xFFFF);
    }
    $antwort = bm_modbus_anfrage($s, $g, $pdu);
    if (is_array($antwort)) {
        return $antwort;
    }
    return bm_echo_pruefen($antwort, ((int) $reg) & 0xFFFF, $anz, 'die Registerzahl');
}

/** Rohwerte in eine Zahl umrechnen. Fehlt ein Register, kommt null zurueck. */
/**
 * Wie breit ist das Teilfeld, das eine Maske nach dem Schieben uebriglaesst?
 *
 * Gebraucht fuer das Vorzeichen (B12): nach 'maske 0xF000, schieben 12' ist
 * das Feld vier Bit breit, und 0xF heisst dort -1, nicht 15. Die feste
 * Schwelle 0x8000 traf das nie.
 */
function bm_maskenbreite($maske, $schieben)
{
    $m = ((int) $maske) >> (int) $schieben;
    $b = 0;
    while ($m > 0) {
        $b++;
        $m >>= 1;
    }
    return $b > 0 ? $b : 1;
}

function bm_wert_aus(array $regs, array $feld)
{
    $reg = (int) $feld['reg'];
    if (!isset($regs[$reg])) {
        return null;
    }
    $typ = isset($feld['typ']) ? $feld['typ'] : 'u16';
    $roh = $regs[$reg];
    /* Gruppe 31 (N4): 'leer' - Rohwert oder Liste von Rohwerten, die "kein Wert" bedeuten (Sungrow 0xFFFF bei
     * u16, 0x7FFF bei s16, 0x7FFFFFFF bei s32; Victron 0 fuer einen ungueltigen dbus-Wert). Verglichen wird
     * der UNVERARBEITETE Wert (bei 32 Bit beide Worte in der Reihenfolge des Profils, ohne Vorzeichen). Bis
     * 0.9.37 gingen solche Werte als Messwert durch (Probe P2/P3: SOH 6553,5 %, TBAT 3276,7 Grad). */
    if (isset($feld['leer'])) {
        $bm_vgl = $roh;
        if ($typ === 'u32' || $typ === 's32' || $typ === 'f32') {
            if (!isset($regs[$reg + 1])) {
                return null;
            }
            $bm_vgl = (isset($feld['wort']) && $feld['wort'] === 'nieder')
                ? (($regs[$reg + 1] << 16) | $regs[$reg]) : (($regs[$reg] << 16) | $regs[$reg + 1]);
        }
        foreach ((array) $feld['leer'] as $bm_l) {
            if (is_numeric($bm_l) && (int) $bm_l === (int) $bm_vgl) {
                return null;
            }
        }
    }

    /* B13: bis 0.9.15 hatte der switch darunter kein default. Ein vertippter
     * oder anders geschriebener Typ ('S16', 'int16', 'i16') fiel still auf
     * u16 durch und ergab den Rohwert mal Faktor - eine Zahl, die aussieht
     * wie ein Messwert. Genau die Fehlerart, wegen der 'ascii' in 0.9.7
     * entfernt wurde. Kein Wert ist besser als ein falscher. */
    $bekannt = array('u16', 's16', 'u32', 's32', 'f32', 'u16hi', 'u16lo');
    if (!in_array($typ, $bekannt, true)) {
        bm_log_gebremst('typ_' . $typ, 'Ein Profil nennt den Registertyp "'
            . bm_text_sauber((string) $typ, 20) . '", den es nicht gibt. Erlaubt sind: '
            . implode(', ', $bekannt) . '. Das Feld bleibt leer - ein Rohwert mal '
            . 'Faktor waere eine Zahl, die aussieht wie ein Messwert.', 3600);
        return null;
    }

    /* B11/B12: Maske und Schieben wirkten bis 0.9.15 NUR auf das erste
     * Register und wurden von den 32-Bit-Zweigen ueberschrieben, weil die
     * $roh vollstaendig neu zuweisen. Gemessen: Register 0xFF01/0x0002 mit
     * typ=u32 und maske=0x00FF ergab 4278255618 - exakt den ungemaskten Wert.
     * Jetzt wird zuerst der volle Wert gebildet und die Maske DANACH
     * angewandt; das Vorzeichen richtet sich nach der Breite des Teilfelds,
     * nicht nach der festen Schwelle 0x8000 (0xF000 mit maske=0xF000 und
     * schieben=12 ergab 15 statt -1). */
    $maske = isset($feld['maske']) ? (int) $feld['maske'] : null;
    $schieben = isset($feld['schieben']) ? (int) $feld['schieben'] : 0;
    $breite = 16;

    switch ($typ) {
        case 's16':
            if ($maske !== null) {
                $roh = ($roh & $maske) >> $schieben;
                $breite = bm_maskenbreite($maske, $schieben);
            }
            $halb = 1 << ($breite - 1);
            $roh = ($roh >= $halb) ? $roh - (1 << $breite) : $roh;
            $maske = null;   // schon angewandt
            break;
        case 'u32':
        case 's32':
            if (!isset($regs[$reg + 1])) {
                return null;
            }
            $wort = isset($feld['wort']) ? $feld['wort'] : 'hoch';
            $roh = ($wort === 'nieder')
                ? (($regs[$reg + 1] << 16) | $regs[$reg])
                : (($regs[$reg] << 16) | $regs[$reg + 1]);
            if ($maske !== null) {
                $roh = ($roh & $maske) >> $schieben;
                $breite = bm_maskenbreite($maske, $schieben);
                $maske = null;
            } else {
                $breite = 32;
            }
            if ($typ === 's32') {
                $halb = 1 << ($breite - 1);
                $roh = ($roh >= $halb) ? $roh - (1 << $breite) : $roh;
            }
            break;
        case 'f32':
            /* IEEE 754, einfache Genauigkeit, ueber zwei Register.
             *
             * NaN und Unendlich sind keine Messwerte. Sie kommen vor, wenn ein
             * Geraet ein Register noch nicht belegt hat - und sie wuerden hier
             * ungebremst nach Loxone durchschlagen. Deshalb null: lieber kein
             * Wert als eine Zahl, die niemand gemessen hat. */
            if (!isset($regs[$reg + 1])) {
                return null;
            }
            $wort = isset($feld['wort']) ? $feld['wort'] : 'hoch';
            $hoch   = ($wort === 'nieder') ? $regs[$reg + 1] : $regs[$reg];
            $nieder = ($wort === 'nieder') ? $regs[$reg] : $regs[$reg + 1];
            $auf = @unpack('Gwert', pack('n2', $hoch & 0xFFFF, $nieder & 0xFFFF));
            if (!is_array($auf) || !isset($auf['wert']) || !is_finite($auf['wert'])) {
                return null;
            }
            $roh = $auf['wert'];
            break;
        case 'u16hi':
            $roh = ($roh >> 8) & 0xFF;
            $maske = null;
            break;
        case 'u16lo':
            $roh = $roh & 0xFF;
            $maske = null;
            break;
    }
    /* u16 und f32: die Maske ist hier noch offen. Bei f32 ergibt eine Maske
     * keinen Sinn (das Bitmuster IST die Zahl) - deshalb wird sie dort
     * ausdruecklich uebergangen und gemeldet, statt still zu wirken. */
    if ($maske !== null) {
        if ($typ === 'f32') {
            bm_log_gebremst('maske_f32', 'Ein Profil setzt eine Maske auf ein '
                . 'f32-Feld (Register ' . $reg . '). Bei einer Gleitkommazahl ist '
                . 'das Bitmuster die Zahl selbst - die Maske wird uebergangen.', 3600);
        } else {
            $roh = ($roh & $maske) >> $schieben;
        }
    }
    $faktor = isset($feld['faktor']) ? (float) $feld['faktor'] : 1.0;
    $nk = isset($feld['nk']) ? (int) $feld['nk'] : 0;
    return round($roh * $faktor, $nk);
}

/* ==================================================================
 * Pylontech-Konsolenprotokoll
 *
 * Rahmen:  ~ VER(2) ADR(2) CID1(2) CID2(2) LENID(4) INFO CHKSUM(4) CR
 * Alle Felder sind Hex-ZIFFERN in ASCII, nicht rohe Bytes. VER = 20,
 * CID1 = 46.
 *
 * LENID traegt in den oberen vier Bit eine Pruefziffer ueber die Laenge:
 *   Quersumme der drei Nibbles der Laenge, modulo 16, invertiert, plus 1.
 *
 * CHKSUM ist die Summe aller ASCII-Bytes zwischen '~' und der Pruefsumme,
 * invertiert, modulo 0x10000, plus 1.
 * ================================================================== */

function bm_pyl_lenid($info)
{
    $len = strlen($info);
    if ($len === 0) {
        return 0;
    }
    $summe = ($len & 0xF) + (($len >> 4) & 0xF) + (($len >> 8) & 0xF);
    $pruef = (0xF - ($summe % 16) + 1) & 0xF;
    return ($pruef << 12) + $len;
}

function bm_pyl_chksum($rahmen)
{
    $summe = 0;
    $n = strlen($rahmen);
    for ($i = 0; $i < $n; $i++) {
        $summe += ord($rahmen[$i]);
    }
    $summe = (~$summe) & 0xFFFF;
    return ($summe + 1) & 0xFFFF;
}

function bm_pyl_rahmen($adresse, $cid2, $info = '')
{
    $kern = sprintf('%02X%02X%02X%02X%04X', 0x20, (int) $adresse, 0x46, (int) $cid2,
                    bm_pyl_lenid($info)) . $info;
    return '~' . $kern . sprintf('%04X', bm_pyl_chksum($kern)) . "\r";
}

/**
 * Die serielle Schnittstelle einstellen.
 *
 * PHP hat keine eigene Schnittstelle dafuer; stty ist der uebliche Weg. Der
 * Rueckgabewert wird geprueft - ein stilles Scheitern hier fuehrt sonst zu
 * einer Zeitueberschreitung, deren Ursache niemand findet.
 */
function bm_seriell_einstellen($geraetedatei, $baud)
{
    if (!is_readable($geraetedatei)) {
        return 'Die Geraetedatei ' . $geraetedatei . ' ist nicht lesbar. Steckt der '
             . 'RS485-Adapter, und ist der Benutzer loxberry in der Gruppe dialout? '
             . 'Pruefen mit: ls -l ' . $geraetedatei . ' und id loxberry';
    }
    $ausgabe = array();
    $code = 0;
    @exec('stty -F ' . escapeshellarg($geraetedatei) . ' ' . (int) $baud
        . ' cs8 -cstopb -parenb -icanon -echo -ixon min 0 time 20 2>&1', $ausgabe, $code);
    if ($code !== 0) {
        // Die Ausgabe von stty haengt an der Spracheinstellung des Systems.
        // Auf einem LoxBerry mit de_DE.ISO-8859-1 kommen von dort Bytes, die
        // kein UTF-8 sind - und dieser Text wandert als Fehlermeldung in das
        // Abbild fuer Loxone, das als JSON geschrieben wird. Ein einziges
        // solches Byte liess bis 0.9.0 json_encode scheitern: das Abbild
        // blieb stumm auf dem alten Stand, und ?aktion=roh lieferte eine
        // leere Seite.
        return 'stty konnte die Schnittstelle nicht einstellen: '
             . bm_text_sauber(implode(' ', $ausgabe));
    }
    return '';
}

/**
 * Einen Befehl an ein Pylontech-Modul senden und die Antwort einlesen.
 * Rueckgabe: INFO-Feld als rohe Bytes, oder array('_fehler' => Text).
 */
function bm_pyl_befehl($geraetedatei, $baud, $adresse, $cid2, $info = '', $tmo = 3)
{
    $fehler = bm_seriell_einstellen($geraetedatei, $baud);
    if ($fehler !== '') {
        return array('_fehler' => $fehler);
    }
    $fh = @fopen($geraetedatei, 'r+b');
    if (!$fh) {
        return array('_fehler' => 'Die Geraetedatei ' . $geraetedatei . ' liess sich nicht oeffnen.');
    }
    stream_set_blocking($fh, false);
    /* Alles wegwerfen, was noch im Puffer liegt - sonst wird die Antwort auf
     * den vorigen Befehl fuer die auf diesen gehalten.
     *
     * B36: bis 0.9.15 hatte diese Schleife KEINE Zeitschranke ($tmo gilt erst
     * fuer die Leseschleife darunter). Ein Dauerpegel auf der RS485-Leitung -
     * zweiter Master, vertauschtes A/B-Paar, fehlender Abschlusswiderstand,
     * also genau die Ursachen, die die Fehlertexte dieses Plugins selbst
     * nennen - haengt den ganzen Dienst hier fest; dienst.sh stop wartet dann
     * seine zehn Sekunden ab und setzt mit kill -9 nach. */
    $bm_leer_bis = microtime(true) + 1.0;
    $bm_weg = 0;
    while (@fread($fh, 4096) !== '') {
        $bm_weg++;
        if (microtime(true) > $bm_leer_bis) {
            @fclose($fh);
            return array('_fehler' => 'Auf ' . $geraetedatei . ' liegt ein Dauerpegel: '
                . 'nach einer Sekunde kamen immer noch Daten (' . $bm_weg . ' Bloecke). '
                . 'Meist ein zweiter Master am Bus, ein vertauschtes A/B-Paar oder ein '
                . 'fehlender Abschlusswiderstand.');
        }
        usleep(1000);
    }
    @fwrite($fh, bm_pyl_rahmen($adresse, $cid2, $info));
    @fflush($fh);

    $puffer = '';
    $ende = microtime(true) + $tmo;
    while (microtime(true) < $ende) {
        $teil = @fread($fh, 4096);
        if ($teil !== false && $teil !== '') {
            $puffer .= $teil;
            if (strpos($puffer, "\r") !== false) {
                break;
            }
        } else {
            usleep(20000);
        }
    }
    fclose($fh);

    $anfang = strpos($puffer, '~');
    if ($anfang === false) {
        return array('_fehler' => 'Keine Antwort vom Modul ' . (int) $adresse . '. Es kamen '
            . strlen($puffer) . ' Bytes an. Meist stimmt entweder die Baudrate nicht '
            . '(115200 bei US2000C/US3000C und neuer, 9600 bei aelteren) oder A und B '
            . 'des RS485-Paares sind vertauscht.');
    }
    $puffer = substr($puffer, $anfang);
    $ende_pos = strpos($puffer, "\r");
    if ($ende_pos === false) {
        return array('_fehler' => 'Die Antwort brach ab, bevor das Endezeichen kam ('
            . strlen($puffer) . ' Bytes).');
    }
    $rahmen = substr($puffer, 1, $ende_pos - 1);
    if (strlen($rahmen) < 16) {
        return array('_fehler' => 'Die Antwort ist mit ' . strlen($rahmen) . ' Zeichen zu kurz.');
    }
    $kern = substr($rahmen, 0, strlen($rahmen) - 4);
    $soll = substr($rahmen, -4);
    if (strtoupper($soll) !== sprintf('%04X', bm_pyl_chksum($kern))) {
        return array('_fehler' => 'Die Pruefsumme der Antwort stimmt nicht - die Verbindung '
            . 'ist gestoert oder es antwortet ein anderes Geraet.');
    }
    $rtn = hexdec(substr($kern, 6, 2));
    if ($rtn !== 0) {
        return array('_fehler' => 'Das Modul hat den Befehl abgelehnt (RTN 0x'
            . strtoupper(substr($kern, 6, 2)) . ').');
    }
    $infohex = substr($kern, 12);
    if (strlen($infohex) < 2) {
        return '';
    }
    $roh = @hex2bin(strlen($infohex) % 2 === 0 ? $infohex : substr($infohex, 0, -1));
    return $roh === false ? array('_fehler' => 'Das Datenfeld der Antwort ist kein Hex.') : $roh;
}

/* ==================================================================
 * MQTT-Gateway des LoxBerry
 *
 * Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
 * Es wird nicht nachinstalliert, sondern unter System -> MQTT Gateway
 * eingeschaltet.
 *
 * Mqtt.Brokerhost ist ab Werk auf 'localhost' gesetzt. Eine Pruefung darauf
 * beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen -
 * massgeblich ist Gatewayautostart.
 * ================================================================== */
function bm_mqtt_zustand()
{
    $p = bm_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0, 'broker' => '',
                  'brokerport' => '', 'user' => '', 'pw' => '', 'lokal' => 0);
    if ($p['home'] === '') {
        return $leer;
    }
    $gen = bm_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) {
        $m = $gen['Mqtt'];
    } elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) {
        $m = $gen['mqtt'];
    }
    if (!$m) {
        return $leer;
    }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) {
            return $m[$gross];
        }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    return array(
        'gefunden'   => 1,
        'autostart'  => gesund_autostart($hol('Gatewayautostart', 'gatewayautostart')) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'user'       => (string) $hol('Brokeruser', 'brokeruser'),
        /* Nur fuer die Rueckfrage beim Broker (bm_mqtt_behalten_fragen()).
         * Es steht nie in einem Protokoll, einer Ausgabe oder auf einer
         * Kommandozeile - nur im CONNECT-Paket. */
        'pw'         => (string) $hol('Brokerpass', 'brokerpass'),
        'lokal'      => in_array((string) $hol('Uselocalbroker', 'uselocalbroker'), array('1', 'true'), true) ? 1 : 0,
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
/**
 * Die Abo-Datei des MQTT-Gateways: config/plugins/<ordner>/mqtt_subscriptions.cfg
 * mit einer Zeile "<praefix>/#" (M4, Durchgang 29.09.2026).
 *
 * Das Gateway V1 liest diese Datei jedes installierten Plugins und abonniert
 * daraus, beim Start und bei jeder Aenderung (Regeln/07, am Geraet belegt
 * 13.09.2026, Midea2Lox). Bis 0.9.29 lieferte dieses Plugin keine; unter V1
 * kam ohne einen Eintrag von Hand am Miniserver nichts an, und nach einem
 * Praefixwechsel musste er neu gemacht werden. Mitgeliefert wird
 * "batteriebms/#"; beim Dienststart und beim Speichern des Praefixes wird sie
 * nachgefuehrt, NUR wenn sie abweicht (Bauart Einspeisebremse 0.9.20). Ob
 * Gateway V2 die Datei liest, ist NICHT gemessen.
 *
 * Rueckgabe array(pfad, steht das Praefix darin?).
 */
function bm_abo_datei($praefix, $schreiben = false)
{
    $p = bm_paths();
    $pfad = $p['configdir'] . '/mqtt_subscriptions.cfg';
    $pr = bm_mqtt_thema_saeubern((string) $praefix);
    if ($pr === '') {
        $pr = 'batteriebms';
    }
    $soll = $pr . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $p['home'] !== '' && $roh !== $soll . "\n" && is_dir($p['configdir'])) {
        if (bm_datei_schreiben($pfad, $soll . "\n", 0644)) {
            bm_log('MQTT: Abo-Datei des Gateways gesetzt: ' . $soll . ' (' . $pfad . ').');
            $da = true;
        } else {
            bm_log_gebremst('abo_datei', 'MQTT: die Abo-Datei ' . $pfad . ' liess sich nicht '
                . 'schreiben - unter Gateway V1 muss das Abo ' . $soll . ' von Hand eingetragen werden.');
        }
    }
    return array($pfad, $da);
}

function bm_abo_text()
{
    /* Gruppe 31 (Entscheidung 3): die Weiche des MQTT-Gateways V2 - unter Gateway V1 das Abo <praefix>/#
     * (Abo-Datei, Rueckfall), unter Gateway V2 die Datenpunkte der Hakenliste anhaken; nicht feststellbar: beides. */
    $m = bm_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    $cfg = bm_config();
    $text = bm_gateway_info((string) $cfg['mqtt_topic']);
    if ($f <= 0) {
        return $text;
    }
    return $text . ' <span class="sm-mono">' . sprintf(bm_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
}


/**
 * Werte ueber das LoxBerry-Gateway veroeffentlichen.
 *
 * Bewusst ueber den UDP-Eingang des Gateways und nicht mit einem eigenen
 * MQTT-Client: so muss das Plugin ueberhaupt keine Broker-Zugangsdaten
 * kennen, um zu senden. Das Gateway hat sie ohnehin.
 */
/**
 * Welche Themen gingen in einer veroeffentlichten Fassung retained hinaus und
 * heute nicht mehr? Entschieden am letzten Namensteil wie bm_mqtt_retained().
 *
 *   ok          0.9.17-0.9.21 (auch geraetN/ok) - seit 0.9.22 fluechtig
 *   fehlertext  0.9.17-0.9.27 - der Text der EIGENEN Abrufausnahme bzw. der
 *               Ausfallpause ("noch N s"): eine Aussage des Dienstes ueber
 *               seinen Abruf, dazu eine mit Zeitbezug
 *   alarm,      0.9.17-0.9.27 - bei ok=0 trug der Sammelmerker den eigenen
 *   alarmtext   Abruffehler ("antwortet nicht"), sonst Geraetebits und
 *               Rechnung; gemischt, deshalb fluechtig, und die Geraeteseite
 *               steht retained daneben (bmsalarm, bmsalarmtext)
 * Entscheidung des Hausherrn vom 18./19.09.2026 (Regeln/07, Abschnitt 3):
 * jede Aussage des Dienstes ueber sich selbst ist nie retained; Liste
 * Bestand-2026-09-18/klasse-E/Dienstzustand-retained_2026-09-19.md.
 */
function bm_mqtt_frueher_retained()
{
    return array('ok', 'fehlertext', 'alarm', 'alarmtext');
}

/** Ging dieses Thema in irgendeiner veroeffentlichten Fassung retained hinaus? */
function bm_mqtt_je_retained($thema)
{
    $teile = explode('/', (string) $thema);
    return bm_mqtt_retained($thema) || in_array(end($teile), bm_mqtt_frueher_retained(), true);
}

/**
 * Den Broker der Anlage fragen, welche dieser Themen zurueckbehalten stehen.
 *
 * Rueckgabe: array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => wert))
 *   ok         der Broker hat das Abonnement bestaetigt; was nicht unter
 *              'belegt' steht, steht nicht zurueckbehalten da
 *   unbekannt  keine Wurzel, kein Mqtt-Abschnitt, keine Verbindung,
 *              Anmeldung abgewiesen oder keine Bestaetigung
 *
 * Warum fragen: gesendet wird ueber den UDP-Eingang des Gateways, und dort
 * meldet sendto() auch fuer ein verworfenes Datagramm Erfolg. Am Geraet
 * gemessen (Regeln/07, "Ein Absender merkt nichts davon", 19.09.2026; an
 * dieser Linie Stand-Protokolle/2026-09-19_BatterieBMS_0.9.25.md, Abschnitt 4):
 * der Eingang verwarf 7 von 10 Datagrammen, und bis 0.9.27 setzte diese Linie
 * nach einem einzigen Senden den Merker "geloescht".
 *
 * MQTT 3.1.1 von Hand - CONNECT, SUBSCRIBE (QoS 0), DISCONNECT -, ohne fremde
 * Bibliothek; uebernommen aus ZendureSolarFlow 0.9.26
 * (zd_mqtt_behalten_fragen). Die Anmeldung nimmt Brokeruser/Brokerpass aus
 * der general.json (Regeln/07, Abschnitt 2); das Kennwort steht nur im
 * CONNECT-Paket, nie in einem Protokoll und nie auf einer Kommandozeile.
 */
function bm_mqtt_behalten_fragen(array $themen)
{
    /* M5 (Durchgang 29.09.2026): 'grund' sagt im Klartext, WARUM die
     * Rueckfrage scheiterte. Bis 0.9.29 ergaben CONNACK 5, ein abgelehntes
     * Abonnement und ein geschlossener Port wortgleich dieselbe
     * Protokollzeile (gemessen, Faelle F7 bis F9). */
    $aus = array('lage' => 'unbekannt', 'belegt' => array(), 'grund' => '');
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') {
            $soll[(string) $t] = true;
        }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $m = bm_mqtt_zustand();
    if (!$m['gefunden']) {
        $aus['grund'] = 'in der general.json steht kein MQTT-Abschnitt';
        return $aus;
    }
    $host = trim((string) $m['broker']);
    if ($host === '' || $host === 'localhost') {
        $host = '127.0.0.1';
    }
    $port = (int) $m['brokerport'];
    if ($port <= 0 || $port > 65535) {
        $port = 1883;
    }
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) {
        $aus['grund'] = 'keine Verbindung zum Broker ' . $host . ':' . $port . ' ('
            . bm_text_sauber((string) $errstr, 120) . ')';
        return $aus;
    }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 0.9.39 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $benutzer = (string) $m['user'];
    $kennwort = (string) $m['pw'];
    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('bmrueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
        if ($kennwort !== '') { $flags |= 0x40; }
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) === false) {
        $aus['grund'] = 'CONNECT liess sich nicht senden';
    } else {
        $ack = $paket();
        if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) {
            $aus['grund'] = 'der Broker hat auf CONNECT nicht geantwortet';
        } elseif (ord($ack[1][1]) !== 0) {
            /* Rueckgabecodes nach MQTT 3.1.1, Abschnitt 3.2.2.3. */
            $cn = ord($ack[1][1]);
            $ct = array(1 => 'Protokollfassung abgelehnt', 2 => 'Client-Kennung abgelehnt',
                        3 => 'Broker nicht verfuegbar', 4 => 'Benutzername oder Kennwort falsch',
                        5 => 'nicht autorisiert');
            $aus['grund'] = 'CONNACK ' . $cn . ' (' . (isset($ct[$cn]) ? $ct[$cn] : 'unbekannter Code')
                . ')' . ((string) $m['user'] === '' ? ', ohne Anmeldung' : ', mit Anmeldung');
        }
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $sub = pack('n', 1);
            foreach (array_keys($soll) as $t) {
                $sub .= $zk($t) . chr(0);
            }
            @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            $bestaetigt = false;
            $ende = microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Je Filter ein Rueckgabebyte hinter der Paketkennung, in der
                       Reihenfolge des SUBSCRIBE; ab 0x80 heisst abgelehnt (etwa
                       durch eine ACL). Danach schickt der Broker nichts - ungeprueft
                       hiesse das "nichts belegt", und der Merker laege auf einer
                       Antwort, die keine war (in WSL gemessen, Pruefung-BatterieBMS-0.9.29,
                       Faelle S3, S4, S7, S9, S11). Bauart bw_mqtt_behalten_liste(),
                       Beschattungswaechter 0.9.21. */
                    $rc = (string) substr($pk[1], 2);
                    if (strlen($rc) !== count($soll)) {
                        $aus['grund'] = 'SUBACK mit ' . strlen($rc) . ' statt ' . count($soll) . ' Rueckgabecodes';
                        break;
                    }
                    $abgelehnt = false;
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) {
                        $aus['grund'] = 'SUBACK: der Broker hat das Abonnement abgelehnt (0x80, etwa durch eine ACL)';
                        break;
                    }
                    $bestaetigt = true;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    $ende = min($ende, microtime(true) + 1.0);
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = $wert;
                    }
                }
            }
            if ($bestaetigt) {
                $aus['lage'] = 'ok';
            } elseif ($aus['grund'] === '') {
                $aus['grund'] = 'der Broker hat das Abonnement nicht bestaetigt';
            }
        }
        @fwrite($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Welche Altwerte muessen in DIESEM Senden noch abgeraeumt werden?
 *
 * $themen: Themen ohne Praefix, die gleich fluechtig gesendet werden und in
 * einer Vorfassung retained hinausgingen (bm_mqtt_je_retained()).
 * Rueckgabe: array(thema => true) - fuer diese geht unmittelbar vor dem
 * gueltigen Wert die leere retain-Nutzlast hinaus (bm_mqtt_senden()).
 *
 * Je Thema, bis der Merker es fuehrt:
 *   Broker sagt "steht nicht da"  -> Merker, nichts abraeumen
 *   Broker sagt "steht da"        -> abraeumen, KEIN Merker - beim naechsten
 *                                    Senden wird wieder gefragt
 *   Broker nicht zu fragen        -> abraeumen, kein Merker
 * Der Merker liegt im Datenordner, eine Zeile "leer-bestaetigt <praefix>/
 * <thema>" je Thema. Der Merker der Vorfassungen (retain_ok_geloescht, nach
 * einem einzigen Senden gesetzt) hat einen anderen Namen und eine andere
 * Form, ein anderes Praefix traegt andere Zeilen - beides gilt also nicht als
 * erledigt. purge_installation raeumt den Merker bei jedem Upgrade mit ab;
 * dann wird genau einmal nachgefragt. Bauart ZendureSolarFlow 0.9.26.
 */
function bm_mqtt_altlast_pruefen($praefix, array $themen)
{
    $datei = bm_paths()['datadir'] . '/.mqtt_altlast_geraeumt';
    $kennung = 'leer-bestaetigt ';
    $zeilen = is_file($datei) ? preg_split('/\r?\n/', (string) @file_get_contents($datei)) : array();
    $bestaetigt = array_flip(array_map('trim', $zeilen));
    $offen = array();
    foreach ($themen as $t) {
        $voll = bm_mqtt_thema_saeubern($praefix . '/' . $t);
        if ($voll === '' || isset($bestaetigt[$kennung . $voll])) {
            continue;
        }
        $offen[(string) $t] = $voll;
    }
    if (!$offen) {
        return array();
    }
    /* M5 (Durchgang 29.09.2026): Scheitert die Rueckfrage, ging bis 0.9.29
     * in JEDEM Takt je Thema eine leere retain-Nutzlast hinaus (gemessen:
     * 12 je Minute bei Takt 5 s). Jetzt hoechstens ein Versuch je Stunde:
     * Rueckfrage und - nur wenn sie scheitert - einmal abraeumen. Der Merker
     * haengt weiter allein an der Bestaetigung des Brokers. */
    $versuch = bm_paths()['datadir'] . '/.mqtt_rueckfrage_versuch';
    $zuletzt = is_file($versuch) ? (int) trim((string) @file_get_contents($versuch)) : 0;
    if ($zuletzt > 0 && $zuletzt <= time() && time() - $zuletzt < 3600) {
        return array();
    }
    $f = bm_mqtt_behalten_fragen(array_values($offen));
    if ($f['lage'] !== 'ok') {
        @file_put_contents($versuch, time() . "\n");
        bm_log_gebremst('mqtt_rueckfrage', 'MQTT: der Broker liess sich nicht befragen, ob unter '
            . implode(', ', $offen) . ' noch ein zurueckbehaltener Wert einer Vorfassung steht ('
            . ($f['grund'] !== '' ? $f['grund'] : 'ohne Angabe') . '). '
            . 'Er wird jetzt einmal geloescht; der naechste Versuch folgt fruehestens in einer Stunde.');
        return array_fill_keys(array_keys($offen), true);
    }
    if (is_file($versuch)) {
        @unlink($versuch);
    }
    $raeumen = array();
    $neu = array();
    foreach ($offen as $t => $voll) {
        if (isset($f['belegt'][$voll])) {
            $raeumen[$t] = true;
            continue;
        }
        $neu[] = $kennung . $voll;
    }
    if ($neu) {
        $alt = array();
        foreach ($zeilen as $z) {
            $z = trim((string) $z);
            if (strpos($z, $kennung) === 0) {
                $alt[] = $z;
            }
        }
        $alle = array_values(array_unique(array_merge($alt, $neu)));
        if (@file_put_contents($datei, implode("\n", $alle) . "\n") === false) {
            bm_log_gebremst('mqtt_merker', 'MQTT: der Merker ' . $datei . ' liess sich nicht '
                . 'schreiben - der Broker wird beim naechsten Senden wieder gefragt.');
        } else {
            bm_log('MQTT: vom Broker bestaetigt, kein zurueckbehaltener Altwert mehr unter '
                . implode(', ', array_map(function ($z) use ($kennung) {
                    return substr($z, strlen($kennung));
                }, $neu)) . '. Diese Themen gehen fluechtig hinaus.');
        }
    }
    return $raeumen;
}

/**
 * Die Themen (ohne Praefix), die die Deinstallation leert: jedes, das eine
 * veroeffentlichte Fassung je retained gesendet hat (bm_mqtt_je_retained()),
 * fuer jede Speichernummer aus der Konfiguration (jeder Eintrag, auch ein
 * unvollstaendiger) und aus dem letzten Abbild (loxone.json).
 */
function bm_mqtt_leer_themen($auswahl = null)
{
    /* M3 (Durchgang 29.09.2026): $auswahl waehlt einen Teil aus, statt alles
     * zu leeren - array('geraete' => array(nr, ...), 'evcc' => bool,
     * 'allgemein' => bool). null heisst wie bisher: alles (Deinstallation,
     * Praefixwechsel, MQTT aus). */
    $p = bm_paths();
    $cfg = bm_config();
    $nummern = array();
    if (is_array($auswahl)) {
        foreach ((isset($auswahl['geraete']) ? (array) $auswahl['geraete'] : array()) as $nr) {
            if ((int) $nr > 0) {
                $nummern[(int) $nr] = true;
            }
        }
    } else {
        $n = (isset($cfg['geraete']) && is_array($cfg['geraete'])) ? count($cfg['geraete']) : 0;
        for ($i = 1; $i <= $n; $i++) {
            $nummern[$i] = true;
        }
        $lox = bm_json_lesen($p['datadir'] . '/loxone.json');
        if (isset($lox['geraete']) && is_array($lox['geraete'])) {
            foreach (array_keys($lox['geraete']) as $nr) {
                if ((int) $nr > 0) {
                    $nummern[(int) $nr] = true;
                }
            }
        }
    }
    $mit_evcc = !is_array($auswahl) || !empty($auswahl['evcc']);
    $mit_allgemein = !is_array($auswahl) || !empty($auswahl['allgemein']);
    $themen = array();
    foreach (array_keys(bm_mqtt_themen()) as $st) {
        if (strpos($st, '/M/') !== false) {
            continue;       // Modul- und Zellthemen gingen nie retained hinaus
        }
        if (strncmp($st, 'evcc/', 5) === 0 && !$mit_evcc) {
            continue;
        }
        if (strncmp($st, 'evcc/', 5) !== 0 && strncmp($st, 'geraetN/', 8) !== 0 && !$mit_allgemein) {
            continue;
        }
        if (strncmp($st, 'geraetN/', 8) === 0) {
            foreach (array_keys($nummern) as $nr) {
                $t = 'geraet' . $nr . '/' . substr($st, 8);
                if (bm_mqtt_je_retained($t)) {
                    $themen[$t] = true;
                }
            }
        } elseif (bm_mqtt_je_retained($st)) {
            $themen[$st] = true;
        }
    }
    ksort($themen);
    return array_keys($themen);
}

/**
 * Aus der Deinstallation: alle zurueckbehaltenen Themen der Linie leeren.
 *
 * Der Weg ist derselbe wie beim Senden - der UDP-Eingang des Gateways,
 * "retain <thema> " mit leerer Nutzlast (mqttgateway.pl, am Geraet belegt:
 * die leere Nachricht geht als Loeschung an den Broker, Regeln/07). Nach
 * jeder Runde wird der Broker gefragt (bm_mqtt_behalten_fragen()); nur was
 * dort noch steht, geht in der naechsten Runde wieder hinaus. Hoechstens
 * $runden Runden. Ist der Broker nicht zu fragen, gehen alle Runden hinaus,
 * und die Ausgabe sagt, dass nicht nachgelesen wurde.
 *
 * Schreibt kein Protokoll und legt nichts an (der Aufrufer setzt
 * bm_nur_lesen(true)). Rueckgabe 0 geleert oder nicht nachpruefbar, 1 es
 * steht noch etwas bzw. Senden gescheitert, 2 nicht moeglich.
 * Bauart ZendureSolarFlow 0.9.26, zd_mqtt_leeren().
 */
function bm_mqtt_leeren($runden = 3, $pause = 1.0, $praefix = null, $auswahl = null)
{
    if (bm_paths()['home'] === '') {
        echo "<INFO> MQTT: keine LoxBerry-Wurzel - zurueckbehaltene Themen wurden nicht geleert.\n";
        return 2;
    }
    /* M3: ein anderes Praefix als das eingestellte (das alte nach einem
     * Wechsel, auch aus der Deinstallation: --mqtt-leeren --praefix=...). */
    if ($praefix !== null && (string) $praefix !== '') {
        $praefix = bm_mqtt_thema_saeubern((string) $praefix);
    } else {
        $cfg = bm_config();
        $praefix = bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']);
    }
    if ($praefix === '') {
        $praefix = 'batteriebms';
    }
    $z = bm_mqtt_zustand();
    if (!$z['udpport']) {
        echo "<INFO> MQTT: in general.json steht kein UDP-Eingangsport des Gateways - "
           . "zurueckbehaltene Themen unter " . $praefix . "/ wurden nicht geleert.\n";
        return 2;
    }
    $offen = array();
    foreach (bm_mqtt_leer_themen($auswahl) as $t) {
        $offen[] = $praefix . '/' . $t;
    }
    $n = count($offen);
    if ($n === 0) {
        echo "<OK> MQTT: unter " . $praefix . "/ ist nichts zu leeren.\n";
        return 0;
    }
    $strom = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $errno, $errstr, 2);
    if (!$strom) {
        echo "<WARNING> MQTT: der UDP-Eingang des Gateways war nicht erreichbar - "
           . "zurueckbehaltene Themen unter " . $praefix . "/ wurden nicht geleert.\n";
        return 1;
    }
    $nachgelesen = false;
    $datagramme = 0;
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) {
            usleep((int) ($pause * 1000000));
        }
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            @fwrite($strom, 'retain ' . $t . ' ');
            $datagramme++;
            usleep(BM_MQTT_PAUSE_US);
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = bm_mqtt_behalten_fragen($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($strom);
    echo "<INFO> MQTT: " . $n . " zurueckbehaltene Themen unter " . $praefix . "/ mit leerer "
       . "Nutzlast an den UDP-Eingang " . (int) $z['udpport'] . " des Gateways gesendet ("
       . $datagramme . " Datagramme).\n";
    if ($nachgelesen && !$offen) {
        echo "<OK> MQTT: der Broker bestaetigt: keines der " . $n . " Themen steht mehr zurueckbehalten.\n";
        return 0;
    }
    if ($nachgelesen) {
        echo "<WARNING> MQTT: " . count($offen) . " Themen stehen noch zurueckbehalten im Broker ("
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . "). Von Hand: mosquitto_pub -r -n -t <thema>\n";
        return 1;
    }
    echo "<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang "
       . "verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit "
       . "mosquitto_pub -r -n -t <thema> von Hand loeschen.\n";
    return 0;
}

function bm_mqtt_senden(array $paare, $praefix)
{
    if (!function_exists('socket_create')) {
        bm_log_gebremst('mqtt_keine_sockets',
            'MQTT: die PHP-Erweiterung sockets fehlt - es wird nichts veroeffentlicht. '
            . 'Abhilfe: sudo apt install php-sockets');
        return false;
    }
    $z = bm_mqtt_zustand();
    if (!$z['udpport']) {
        bm_log_gebremst('mqtt_kein_port',
            'MQTT: kein UDP-Eingangsport in der general.json gefunden - nichts gesendet.');
        return false;
    }
    if (!$z['autostart']) {
        bm_log_gebremst('mqtt_aus', 'MQTT: das Gateway ist nicht auf Autostart gestellt '
            . '(System, MQTT Gateway). Es wird gesendet, aber vermutlich hoert niemand zu.');
    }
    $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!$s) {
        bm_log_gebremst('mqtt_socket', 'MQTT: Socket nicht moeglich.');
        return false;
    }
    /* Altwerte der Vorfassungen: fuer jedes Thema, das heute fluechtig geht
     * und frueher retained ging, erst den Broker fragen; steht dort noch
     * etwas, geht die leere retain-Nutzlast unmittelbar vor dem gueltigen
     * Wert hinaus (bm_mqtt_altlast_pruefen()). Bis 0.9.27 raeumte
     * bm_mqtt_altlast_ok() nur ok ab, einmal, und setzte den Merker auf
     * sendto() - in WSL gemessen (Pruefung-BatterieBMS-0.9.28, Fall R12): ging
     * die Loeschung verloren, wurde nie wieder geraeumt. */
    $alt = array();
    foreach (array_keys($paare) as $k) {
        if (!bm_mqtt_retained($k) && bm_mqtt_je_retained($k)) {
            $alt[] = (string) $k;
        }
    }
    $raeumen = $alt ? bm_mqtt_altlast_pruefen($praefix, $alt) : array();
    /* M6 (Durchgang 29.09.2026): Aenderungsversand, Bauart Einspeisebremse.
     * Bis 0.9.29 ging in jedem Takt der volle Satz hinaus - bei Takt 5 s und
     * einem Speicher rund 370 Datagramme je Minute an einen UDP-Eingang, der
     * unter Last verwirft (Regeln/07). Jetzt:
     *   - ein Wert geht nur hinaus, wenn er sich gegen den zuletzt gesendeten
     *     geaendert hat,
     *   - der volle Satz hoechstens alle 10 min (und nach jedem Dienststart,
     *     Praefixwechsel oder Speichern, weil dann der Merker fehlt),
     *   - das Lebenszeichen ts und geraetN/ts hoechstens alle 30 s,
     *   - Modul- und Zellwerte nur bei Aenderung oder im vollen Satz.
     * Der Merker liegt im Datenordner (mqtt_letzte.json); fehlt er oder
     * taugt er nicht, geht der volle Satz hinaus. */
    $jetzt = time();
    $mdatei = bm_paths()['datadir'] . '/mqtt_letzte.json';
    $merk = bm_json_lesen($mdatei);
    if (!is_array($merk) || !isset($merk['_praefix'], $merk['_voll'], $merk['werte'])
        || !is_array($merk['werte']) || (string) $merk['_praefix'] !== (string) $praefix) {
        $merk = array('_praefix' => (string) $praefix, '_voll' => 0, '_ts' => 0, 'werte' => array());
    }
    $voll = ($jetzt - (int) $merk['_voll'] >= 600) || (int) $merk['_voll'] > $jetzt;
    $ts_faellig = $voll || ($jetzt - (int) (isset($merk['_ts']) ? $merk['_ts'] : 0) >= 30)
        || (int) (isset($merk['_ts']) ? $merk['_ts'] : 0) > $jetzt;
    $ts_gesendet = false;
    foreach ($paare as $k => $v) {
        $k = (string) $k;
        $vorab = bm_mqtt_nutzlast($k, $v);
        if ($vorab === null) {
            // Fehlt der Wert, merkt sich der Versand nichts: kommt derselbe
            // Wert zurueck, geht er wieder hinaus.
            unset($merk['werte'][$k]);
            continue;
        }
        $teile = explode('/', $k);
        $ist_ts = (end($teile) === 'ts');
        if (!$voll && !isset($raeumen[$k])) {
            if ($ist_ts && !$ts_faellig) {
                continue;
            }
            if (!$ist_ts && array_key_exists($k, $merk['werte']) && $merk['werte'][$k] === $vorab) {
                continue;
            }
        }
        $merk['werte'][$k] = $vorab;
        if ($ist_ts) {
            $ts_gesendet = true;
        }
        // Der UDP-Eingang des Gateways wertet einen Zeilenumbruch als Ende
        // des Befehls. Ein mehrzeiliger Wert - etwa eine Fehlermeldung des
        // Betriebssystems oder die Ausgabe von stty - zerlegt die Uebertragung
        // deshalb in Bruchstuecke, aus denen das Gateway erfundene Topics
        // bildet. Auch ein Tabulator hat dort nichts zu suchen: Leerzeichen
        // trennt Thema und Wert.
        $wert = bm_mqtt_nutzlast($k, $v);
        if ($wert === null) {
            continue;   // fehlender Messwert: nichts senden statt einer erfundenen 0
        }
        /* Auch THEMA und Schluessel saeubern, nicht nur den Wert (B41).
         * Bis 0.9.15 lief nur der Wert durch die Reinigung. Das Praefix kommt
         * aus mqtt_topic, und das Zurueckspielen einer Sicherung pruefte
         * keinen Wert - ein Zeilenumbruch darin haette in jedem Datagramm
         * eine zweite publish-Zeile erzeugt. Dieselbe Bauart wie der
         * Saugroboter-Befund vom 27.08.2026. */
        $thema = bm_mqtt_thema_saeubern($praefix . '/' . $k);
        if ($thema === '') {
            continue;
        }
        if (isset($raeumen[(string) $k])) {
            // Die eine gewollte leere Nutzlast: sie loescht den Altwert, und
            // der gueltige Wert folgt unmittelbar (Regeln/07, Abschnitt 3).
            $leer = 'retain ' . $thema . ' ';
            @socket_sendto($s, $leer, strlen($leer), 0, '127.0.0.1', $z['udpport']);
            usleep(BM_MQTT_PAUSE_US);
        }
        /* Zustaende retained, alles andere nicht (B45). Beide Woerter
         * stehen bewusst als Literal da - so bleibt die Sendefunktion fuer
         * mqtt_bestand.py erkennbar, und man sieht beim Lesen sofort, dass es
         * zwei Wege gibt. */
        $msg = (bm_mqtt_retained($k) ? 'retain ' : 'publish ') . $thema . ' ' . $wert;
        @socket_sendto($s, $msg, strlen($msg), 0, '127.0.0.1', $z['udpport']);
        /* 5 ms Pause je Datagramm (B50, 17.09.2026).
         *
         * Der UDP-Eingang des Gateways verwirft unter Last, und sendto()
         * meldet auch fuer ein verworfenes Datagramm Erfolg (Regeln/07). Am
         * Geraet gemessen (Fensterbilanz 0.12.9, 16.09.2026): ohne Pause kamen
         * von 90 Datagrammen 0, 0 und 6 an, mit 5 ms alle 90. Ein Speicher
         * mit Zelldaten schickt hier weit ueber hundert Themen je Durchlauf.
         * Bis 0.9.21 lief diese Schleife ohne Pause; die Bestandsaufnahme vom
         * 16.09.2026 fuehrte die Linie trotzdem als 'hat Pause' - der Sucher
         * hatte ein usleep() in bm_pyl_befehl() gefunden, nicht hier. */
        usleep(BM_MQTT_PAUSE_US);
    }
    socket_close($s);
    // Was in diesem Satz nicht vorkam, geht beim Wiederkommen wieder hinaus.
    $merk['werte'] = array_intersect_key($merk['werte'], $paare);
    if ($voll) {
        $merk['_voll'] = $jetzt;
    }
    if ($ts_gesendet) {
        $merk['_ts'] = $jetzt;
    }
    $mjson = json_encode($merk);
    if (!is_string($mjson) || !bm_datei_schreiben($mdatei, $mjson, 0644)) {
        @unlink($mdatei);   // lieber beim naechsten Mal den vollen Satz
        bm_log_gebremst('mqtt_letzte', 'MQTT: der Merker ' . $mdatei . ' liess sich nicht schreiben - '
            . 'beim naechsten Takt geht wieder der volle Satz hinaus.');
    }
    return true;
}

/**
 * M6: den Merker des Aenderungsversands verwerfen - der naechste Takt sendet
 * den vollen Satz (Dienststart, Speichern der Einstellungen, Praefixwechsel).
 */
function bm_mqtt_voll_senden()
{
    $d = bm_paths()['datadir'] . '/mqtt_letzte.json';
    if (is_file($d)) {
        @unlink($d);
    }
}

/**
 * M3 (Durchgang 29.09.2026), Entscheidung Nr. 5: nach dem Speichern abraeumen,
 * was nicht mehr stehen darf. $alt/$neu sind die Konfiguration vor und nach
 * dem Speichern. Vor dem Speichern ruft der Handler bm_mqtt_praefix_merken()
 * auf, damit die Deinstallation ein verlassenes Praefix kennt.
 *   MQTT aus                -> eigenes (bisheriges) Praefix ganz
 *   Praefixwechsel          -> altes Praefix ganz
 *   Speicher entfernt       -> geraetN/* der weggefallenen Nummern
 *   EVCC aus                -> evcc/*
 * Geraeumt wird nur, wenn vorher veroeffentlicht wurde (mqtt_ein). Rueckgabe:
 * Liste von Klartextzeilen fuer die Einmalmeldung.
 */
function bm_mqtt_nachziehen(array $alt, array $neu)
{
    $aus = array();
    $geraeumt = false;
    if (empty($alt['mqtt_ein'])) {
        return $aus;
    }
    $p_alt = bm_mqtt_thema_saeubern((string) $alt['mqtt_topic']);
    $p_neu = bm_mqtt_thema_saeubern((string) $neu['mqtt_topic']);
    if (empty($neu['mqtt_ein'])) {
        list($rc, $t) = bm_mqtt_abraeumen($p_alt, null, 'MQTT aus');
        $aus[] = sprintf(bm_t('MQTT.GERAEUMT_AUS'), bm_e($p_alt)) . ' ' . bm_e($t);
        $geraeumt = true;
    } elseif ($p_alt !== $p_neu) {
        list($rc, $t) = bm_mqtt_abraeumen($p_alt, null, 'Praefixwechsel');
        $aus[] = sprintf(bm_t('MQTT.GERAEUMT_PRAEFIX'), bm_e($p_alt), bm_e($p_neu)) . ' ' . bm_e($t);
        $geraeumt = true;
    } else {
        $n_alt = is_array($alt['geraete']) ? count($alt['geraete']) : 0;
        $n_neu = is_array($neu['geraete']) ? count($neu['geraete']) : 0;
        $weg = array();
        for ($i = $n_neu + 1; $i <= $n_alt; $i++) {
            $weg[] = $i;
        }
        $evcc_aus = !empty($alt['evcc_ein']) && empty($neu['evcc_ein']);
        if ($weg || $evcc_aus) {
            list($rc, $t) = bm_mqtt_abraeumen($p_alt,
                array('geraete' => $weg, 'evcc' => $evcc_aus, 'allgemein' => false),
                'Speicher entfernt/EVCC aus');
            if ($weg) {
                $aus[] = sprintf(bm_t('MQTT.GERAEUMT_GERAETE'), implode(', ', $weg)) . ' ' . bm_e($t);
            }
            if ($evcc_aus) {
                $aus[] = bm_t('MQTT.GERAEUMT_EVCC') . ($weg ? '' : ' ' . bm_e($t));
            }
            $geraeumt = true;
        }
    }
    if ($geraeumt) {
        bm_mqtt_voll_senden();
    }
    return $aus;
}

/** M3: beim Praefixwechsel das verlassene Praefix in der Konfiguration merken. */
function bm_mqtt_praefix_merken(array $alt, array &$neu)
{
    $p_alt = bm_mqtt_thema_saeubern((string) $alt['mqtt_topic']);
    $p_neu = bm_mqtt_thema_saeubern((string) $neu['mqtt_topic']);
    if ($p_alt !== '' && $p_alt !== $p_neu) {
        $neu['mqtt_praefix_alt'] = $p_alt;
    }
}

/**
 * M3 (Durchgang 29.09.2026): aus dem Formular-Handler abraeumen, was nach
 * Entscheidung Nr. 5 nicht mehr stehen darf. Gibt array(rc, text) zurueck;
 * die Ausgabe von bm_mqtt_leeren() geht ins Protokoll statt auf die Seite.
 */
function bm_mqtt_abraeumen($praefix, $auswahl, $anlass)
{
    ob_start();
    $rc = bm_mqtt_leeren(3, 1.0, $praefix, $auswahl);
    $aus = (string) ob_get_clean();
    $zeilen = array();
    foreach (preg_split('/\r?\n/', trim($aus)) as $z) {
        $z = trim(preg_replace('/^<[A-Z]+>\s*/', '', (string) $z));
        if ($z !== '') {
            $zeilen[] = $z;
        }
    }
    bm_log('MQTT abraeumen (' . $anlass . '): ' . implode(' / ', $zeilen));
    return array($rc, implode(' ', $zeilen));
}

/**
 * Dieselbe Bereinigung wie beim Senden - fuer die Selbstpruefung, damit sich
 * nachweisen laesst, dass sie greift.
 */
if (!defined('BM_MQTT_PAUSE_US')) {
    define('BM_MQTT_PAUSE_US', 5000);   // Mikrosekunden zwischen zwei Datagrammen (B50)
}

/**
 * Die Nutzlast fuer EIN Thema - oder null, wenn nichts hinausgehen soll.
 *
 * Eine Quelle fuer den Sendeweg und den Selbsttest (B49, 17.09.2026).
 *
 * Bis 0.9.21 wurde jeder leere Wert uebersprungen. Fuer Messwerte ist das
 * richtig: nichts senden statt einer erfundenen 0. Seit 0.9.17 gehen aber
 * die Zustaende retained hinaus (B45) - und ein Zustand, der LEER wird, kam
 * dann nie an. Ein Speicher, der sich erholte, behielt seinen alten
 * fehlertext im Broker, ein abgeklungener Alarm seinen alarmtext, und
 * sollquelle nannte weiter 'loxone', waehrend sollwert schon 'automatik'
 * sagte - nach jedem Neustart des Miniservers wieder.
 *
 * Eine leere Nutzlast waere keine Loesung: sie LOESCHT ein zurueckbehaltenes
 * Thema (am Broker gemessen 14.09.2026). Deshalb der Strich - und zwar NACH
 * dem Saeubern, weil erst die Saeuberung aus '  ' oder einem blanken
 * Zeilenumbruch eine leere Zeichenkette macht (Regeln/07, Sprachsteuerung
 * 0.11.5).
 *
 * Seit 0.9.28 gehen fehlertext und alarmtext fluechtig hinaus
 * (bm_mqtt_frueher_retained()). Der Strich bleibt ihnen trotzdem: ein
 * virtueller Eingang behaelt seinen letzten Wert, und ein Text, der beim
 * Leerwerden gar nicht mehr gesendet wird, stuende in Loxone fuer immer da
 * (Regeln/07, "`0` und `''` sind Werte und werden gesendet").
 */
function bm_mqtt_nutzlast($thema, $v)
{
    $wert = ($v === null) ? '' : bm_mqtt_wert_saeubern($v);
    if ($wert !== '') {
        return $wert;
    }
    return (bm_mqtt_retained($thema) || bm_mqtt_leertext($thema)) ? '-' : null;
}

/** Ein fluechtiger Text, der leer wird, geht als Strich hinaus (siehe oben). */
function bm_mqtt_leertext($thema)
{
    $teile = explode('/', (string) $thema);
    return in_array(end($teile), array('fehlertext', 'alarmtext'), true);
}

function bm_mqtt_wert_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t"), ' ', (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

/**
 * Dasselbe fuer die andere Haelfte der Zeile: das Thema.
 *
 * Das Gateway liest 'publish <thema> <wert>' zeilenweise und trennt Thema und
 * Wert am Leerzeichen. Ein Zeilenumbruch im Thema erzeugt eine zweite
 * Anweisung, ein Leerzeichen verschiebt die Grenze. Zugelassen ist deshalb
 * nur, was in einem MQTT-Thema ohnehin vorkommt.
 */
function bm_mqtt_thema_saeubern($t)
{
    $t = preg_replace('#[^A-Za-z0-9_/\-]+#', '_', (string) $t);
    $t = preg_replace('#/{2,}#', '/', $t);
    return trim($t, '/');
}

/**
 * Alle Themen-Wert-Paare eines Abbilds bilden - ohne zu senden.
 *
 * Bis 0.9.6 entstanden diese Paare mitten im Dienst, in bm_veroeffentlichen().
 * Von aussen war damit nicht pruefbar, WAS tatsaechlich veroeffentlicht wird -
 * der Reiter Test konnte nur auflisten, welche Themen es geben koennte. Als
 * eigene Funktion lassen sie sich rechnen und ansehen, ohne ein einziges Paket
 * zu schicken.
 *
 * $melden = false unterdrueckt die Protokollzeile ueber ein fehlendes
 * EVCC-Geraet. Der Reiter Test rechnet die Paare nur zum Ansehen nach, und
 * eine Pruefung darf nichts schreiben.
 */
function bm_mqtt_paare(array $abbild, $melden = true, $cfg = null)
{
    // $cfg nur fuer die Selbstpruefung (Themenliste gegen Sendecode, O5):
    // dort wird mit eingeschaltetem EVCC gerechnet, ohne etwas zu speichern.
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    $geraete = (isset($abbild['geraete']) && is_array($abbild['geraete']))
        ? $abbild['geraete'] : array();
    // Gruppe 31 (-1-Regel, Fall c): die Speicher, deren Ausfall dieser Durchlauf meldet (vom Dienst, nur zum Senden).
    $ausfall = (isset($abbild['ausfall']) && is_array($abbild['ausfall'])) ? $abbild['ausfall'] : array();
    $paare = array(
        'ok'      => (int) (isset($abbild['ok']) ? $abbild['ok'] : 0),
        'geraete' => count($geraete),
        /* Der Zeitstempel des Abbilds - neu in 0.9.7. Seit 0.9.38 traegt das
         * Lebenszeichen status/* im festen 60-s-Takt die Aussage "der Dienst
         * lebt" (bm_lebenszeichen_paare()); ok/ts/geraete bleiben fuer fremde
         * Abos und EVCC-Anleitungen (E-E4).
         *
         * Loxone rechnet in Sekunden seit dem 01.01.2009. Das Alter ergibt
         * sich dort als (Loxone-Zeit + 1230768000) - ts. */
        'ts'      => (int) (isset($abbild['ts']) ? $abbild['ts'] : 0),
    );
    /* Die -1-Regel (Gruppe 31, Entscheidung 3, Hausform G16 ff.; N15: der Kopf
     * sagte bis 0.9.37 "ist der Abruf gescheitert, gehen sie gar nicht hinaus" -
     * das stimmte nur, weil die Felder null waren). Drei Faelle:
     *  (a) Abruf gelungen, Feld fehlt (das Profil liefert es nicht oder ein
     *      Leerwert, N4): Zahl -1, Temperatur -999 - "kein Wert", keine Stoerung.
     *  (b) einzelner Aussetzer (ok = 0, nicht laenger als bm_ok_grenze()): wie
     *      bisher - die Messwerte gehen nicht hinaus und bleiben im Broker und im
     *      Virtuellen Eingang stehen, geraetN/ok = 0 sagt es (Regeln/07, "nur das
     *      Signal", Faelle R13/R14 von 0.9.28).
     *  (c) Ausfall (ok = 0 laenger als bm_ok_grenze()): EINMAL je Ausfall alle
     *      fluechtigen Zahlenthemen dieses Speichers auf -1 bzw. -999; die
     *      zurueckbehaltenen Zustaende (fehler, warnung, modus, bmsalarm*,
     *      sollwert, sollart, sollquelle) bleiben - zuletzt bekannter Stand,
     *      geraetN/ok und status/ok sagen "alt". Modul- und Zellthemen bekommen
     *      kein -1 (wechselnde Menge). Fehler- und Alarmtext tragen beim Ausfall
     *      den Klartext des Abrufs (sie beschreiben ihn) und gehen nicht auf "-".
     * pbat/ibat: -1 kann auch ein echter Wert sein - mit geraetN/ok lesen. */
    $nurBeiAntwort = array('fehler' => true, 'warnung' => true, 'modus' => true);
    $sp = bm_spotladen_lesen();
    $ag = bm_ausgleich_lesen();
    foreach ($geraete as $nr => $e) {
        $vor = 'geraet' . (int) $nr;
        $geraetOk = !empty($e['ok']);
        $meldeAusfall = !$geraetOk && in_array((int) $nr, $ausfall, true);
        foreach (array('SOC' => 'soc', 'SOH' => 'soh', 'UBAT' => 'ubat', 'IBAT' => 'ibat',
                       'PBAT' => 'pbat', 'TMAX' => 'tmax', 'TMIN' => 'tmin',
                       'UZMAX' => 'uzmax', 'UZMIN' => 'uzmin', 'UZDIFF' => 'uzdiff',
                       'ZYKLEN' => 'zyklen', 'KAPAZ' => 'kapaz', 'MODULE' => 'module',
                       'ZELLEN' => 'zellen', 'FEHLER' => 'fehler', 'WARNUNG' => 'warnung',
                       'MODUS' => 'modus', 'UZMINMOD' => 'uzminmod',
                       'UZMINZELLE' => 'uzminzelle', 'RESTKWH' => 'restkwh',
                       'RESTZEIT' => 'restzeit', 'ALARM' => 'alarm', 'TBAT' => 'tbat',
                       // 0.9.48 (Issue #3): Energiezaehler, wieder hinten angehaengt
                       'EGELADEN' => 'egeladen', 'EENTLADEN' => 'eentladen') as $feld => $thema) {
            if (!$geraetOk && isset($nurBeiAntwort[$thema])) {
                continue;
            }
            $w = isset($e[$feld]) ? $e[$feld] : null;
            if ($geraetOk && $w === null) {
                $w = bm_mqtt_fehlwert($thema);                       // (a)
            } elseif ($meldeAusfall && $thema !== 'alarm') {
                $w = bm_mqtt_fehlwert($thema);                       // (c)
            }
            $paare[$vor . '/' . $thema] = $w;
        }
        $paare[$vor . '/alarmtext'] = isset($e['alarmtext']) ? $e['alarmtext'] : null;
        /* Der Geraetealarm neben dem Sammelmerker (Klasse E, 19.09.2026).
         * alarm/alarmtext enthalten bei ok=0 den eigenen Abruffehler und gehen
         * deshalb fluechtig; was das BMS meldet oder seine Messwerte zeigen
         * (Fehler- und Warnbits, Zelldrift, Temperatur - bm_alarm_geraet()),
         * steht retained daneben, und zwar nur, wenn der Abruf gelang. */
        if ($geraetOk) {
            $ga = bm_alarm_geraet($e, $cfg);
            $paare[$vor . '/bmsalarm'] = $ga ? 1 : 0;
            $paare[$vor . '/bmsalarmtext'] = $ga ? bm_text_sauber(implode(' | ', $ga)) : '';
        }
        $paare[$vor . '/sollquelle'] = isset($e['sollwert_quelle']) ? $e['sollwert_quelle'] : null;
        $paare[$vor . '/ok'] = (int) (isset($e['ok']) ? $e['ok'] : 0);
        /* Zeitstempel des letzten ERFOLGREICHEN Abrufs dieses Speichers.
         * Steht ein Geraet in der Ausfallpause, altert dieser Wert, waehrend
         * seine Messwerte im Broker unveraendert stehen bleiben. */
        $paare[$vor . '/ts'] = (int) (isset($e['ok_ts']) ? $e['ok_ts'] : 0);
        /* Der Fehlertext im Klartext. Die Zahlen FEHLER und WARNUNG sind
         * Geraetebits; was der Abruf selbst gemeldet hat, stand bisher nur in
         * der Logdatei. bm_mqtt_senden() bereinigt Zeilenumbrueche. */
        $paare[$vor . '/fehlertext'] = isset($e['fehlertext']) ? $e['fehlertext'] : null;
        $soll = isset($e['sollwert']) ? (string) $e['sollwert'] : '';
        $paare[$vor . '/sollwert'] = $soll !== '' ? $soll : 'automatik';
        $paare[$vor . '/sollwert_alter'] = (int) (isset($e['sollwert_alter'])
            ? $e['sollwert_alter'] : -1);
        $paare[$vor . '/sollart'] = bm_sollart($soll);
        /* Gruppe 31: Temperaturschutz (0 frei, 1 TEMP_MIN, 2 TEMP_MAX, -1 ungeprueft) aus dem letzten Durchlauf,
         * fuer die Aktion "laden"; Ausgleichsladen (0 bereit, 1 laeuft, 2 abgebrochen, -1 aus) und
         * Spotpreis-Laden (0 wartet, 1 laedt, 2 gesperrt, -1 aus/ohne Preis) - Zustaende, retained. */
        $paare[$vor . '/temp_schutz'] = bm_temp_schutz_zahl($e, $cfg);
        if (empty($cfg['ausgleich_ein'])) {
            $paare[$vor . '/ausgleich'] = -1;
        } elseif (!empty($ag['laeuft'])) {
            $paare[$vor . '/ausgleich'] = ((int) $ag['geraet'] === (int) $nr) ? 1 : 0;
        } else {
            $paare[$vor . '/ausgleich'] = isset($ag['wert']) ? max(-1, min(2, (int) $ag['wert'])) : 0;
        }
        $paare[$vor . '/spotladen'] = (!empty($cfg['spotladen_ein']) && isset($sp['geraet'], $sp['wert'])
            && (int) $sp['geraet'] === (int) $nr) ? max(-1, min(2, (int) $sp['wert'])) : -1;
        foreach ((array) (isset($e['module']) ? $e['module'] : array()) as $m => $md) {
            $mv = $vor . '/modul/' . (int) $m;
            $paare[$mv . '/uzmax'] = isset($md['uzmax']) ? $md['uzmax'] : null;
            $paare[$mv . '/uzmin'] = isset($md['uzmin']) ? $md['uzmin'] : null;
            $paare[$mv . '/uzdiff'] = isset($md['uzdiff']) ? $md['uzdiff'] : null;
            $paare[$mv . '/tmax'] = isset($md['tmax']) ? $md['tmax'] : null;
            $zl = (array) (isset($md['zellen']) ? $md['zellen'] : array());
            foreach ($zl as $z => $wert) {
                $paare[$mv . '/zelle/' . (int) $z] = $wert;
            }
            /* Gruppe 31 (Entscheidung 4, E-E6): die Zellansicht kompakt je Modul - "3312;3315;3309;..." (mV in der
             * Reihenfolge der Zellnummern, eine fehlende Zelle "-", hoechstens 32 Werte). Fuer das Dashboard
             * (abonniert <praefix>/+/modul/+/zellen direkt am Broker: 8 Themen statt 128); nicht in der
             * V2-Hakenliste. Die Einzelthemen bleiben. */
            if ($zl) {
                $hoechste = min(32, max(array_map('intval', array_keys($zl))));
                $liste = array();
                for ($z = 1; $z <= $hoechste; $z++) {
                    $liste[] = (isset($zl[$z]) && is_numeric($zl[$z])) ? (string) (0 + $zl[$z]) : '-';
                }
                $paare[$mv . '/zellen'] = implode(';', $liste);
            }
        }
        /* 0.9.48 (Issue #1/#4): je Turm Ladezustand, Gesundheitszustand, Modulzahl und Zelldrift - nur bei
         * zwei und mehr Tuermen (der Dienst legt 'tuerme' sonst nicht an). Wie die Modulthemen fluechtig und
         * ohne -1 (wechselnde Menge); ein Turm ohne Wert schickt null wie ein Modul ohne Wert. */
        foreach ((array) (isset($e['tuerme']) ? $e['tuerme'] : array()) as $t => $td) {
            $tv = $vor . '/turm/' . (int) $t;
            /* 0.9.50 (Issue #5): dazu Energie geladen und entladen des Turms - Messwerte, nicht retained
             * (bm_mqtt_retained() entscheidet am letzten Namensteil, und der ist kein Zustand). */
            foreach (array('soc', 'soh', 'module', 'uzdiff', 'egeladen', 'eentladen') as $bm_tk) {
                $paare[$tv . '/' . $bm_tk] = (is_array($td) && isset($td[$bm_tk])) ? $td[$bm_tk] : null;
            }
        }
    }
    /* Der EVCC-Zweig. Dieselben Werte, eine Anschrift ohne Geraetenummer und
     * das Vorzeichen umgedreht - siehe bm_evcc_leistung(). Nur wenn
     * eingeschaltet: wer EVCC nicht benutzt, soll die Themen nicht im Broker
     * stehen haben. */
    if (!empty($cfg['evcc_ein'])) {
        $nr = max(1, (int) $cfg['evcc_geraet']);
        if (isset($geraete[$nr])) {
            $e = $geraete[$nr];
            $paare['evcc/soc']      = isset($e['SOC']) ? $e['SOC'] : null;
            $paare['evcc/capacity'] = isset($e['KAPAZ']) ? $e['KAPAZ'] : null;
            $paare['evcc/power']    = bm_evcc_leistung(isset($e['PBAT']) ? $e['PBAT'] : null);
            $soll = isset($e['sollwert']) ? (string) $e['sollwert'] : '';
            $paare['evcc/mode'] = (strpos($soll, 'sperren') === 0) ? 'hold'
                : ((strpos($soll, 'laden') === 0) ? 'charge' : 'normal');
        } elseif ($melden) {
            bm_log_gebremst('evcc_geraet_fehlt', 'EVCC: Speicher Nummer ' . $nr
                . ' ist eingestellt, aber nicht eingerichtet - es wird nichts '
                . 'unter evcc/ veroeffentlicht.');
        }
    }
    return $paare;
}

/**
 * Welche Themen tragen einen ZUSTAND und gehen deshalb retained hinaus?
 *
 * Hausstandard seit 03.09.2026 (Regeln/07): Zustaende retained, damit Loxone
 * nach einem Neustart des Miniservers oder des Gateways sofort den Stand hat;
 * Messwerte mit Zeitbezug NICHT retained, damit kein alter Wert als aktuell
 * erscheint; das Lebenszeichen nie.
 *
 * Bis 0.9.16 sendete dieses Plugin ausnahmslos 'publish' - also nichts
 * retained. Gemessen am 06.09.2026 am Geraet: der UDP-Eingang des Gateways
 * kennt genau vier Befehle (`sbin/mqttgateway.pl` des LoxBerry, Zeile 293),
 * darunter `retain <thema> <wert>`; Geschwisterplugins benutzen ihn laengst
 * (Midea2Lox 133-mal, Intercom 12-mal). Wirkung des alten Standes: nach einem
 * Neustart stand in Loxone kein `ok`, kein `alarm` und kein `sollart`, bis der
 * naechste Durchlauf sendete - und lief der Dienst nicht, gar nicht mehr.
 *
 * Entschieden wird am LETZTEN Namensteil, nicht am ganzen Thema: dieselbe
 * Groesse heisst je Speicher `geraet1/ok`, `geraet2/ok`, und die Modulthemen
 * liegen zwei Ebenen tiefer. `sollwert_alter` ist ein eigener Name und faellt
 * deshalb nicht unter `sollwert` - es ist ein Alter, kein Zustand.
 *
 * `ok` steht seit 0.9.22 NICHT mehr in dieser Liste. Es sagt, ob der letzte
 * Abruf gelang, und gehoert damit zum Lebenszeichen: retained zeigte es nach
 * dem Tod des Dienstes fuer immer den letzten Stand. Entscheidung des
 * Hausherrn vom 17.09.2026 (Regeln/07, 'zum Lebenszeichen gehoert auch
 * status/ok - nie retained'); 0.9.17 bis 0.9.21 sandten es retained.
 *
 * `fehlertext`, `alarm` und `alarmtext` stehen seit 0.9.28 NICHT mehr in
 * dieser Liste: sie tragen (ganz bzw. bei ok=0) die Aussage des Dienstes ueber
 * seinen eigenen Abruf - Entscheidung des Hausherrn vom 19.09.2026, Regeln/07
 * Abschnitt 3. Die Geraeteseite des Alarms steht als `bmsalarm` und
 * `bmsalarmtext` daneben. Altwerte raeumt bm_mqtt_altlast_pruefen() ab.
 * Prueffrage je Thema: wer stellt es fest, das Geraet oder der Dienst?
 */
function bm_mqtt_zustandsthemen()
{
    return array(
        'geraete',      // wie viele Speicher eingerichtet sind
        'fehler',       // Fehlerbits des BMS
        'warnung',      // Warnbits
        'bmsalarm',     // Geraetealarm: Bits, Zelldrift, Temperatur
        'bmsalarmtext', // dazu der Klartext
        'modus',        // Betriebsart des Speichers
        'sollwert',     // laufender Zwang als Text
        'sollart',      // derselbe als Zahl
        'sollquelle',   // wer ihn gesetzt hat
        'mode',         // evcc/mode
        'temp_schutz',  // Gruppe 31: Temperaturschutz (0/1/2, -1)
        'ausgleich',    // Gruppe 31: Ausgleichsladen (0/1/2, -1)
        'spotladen',    // Gruppe 31: Spotpreis-Laden im Plugin (0/1/2, -1)
    );
}

/** Geht dieses Thema retained hinaus? */
function bm_mqtt_retained($thema)
{
    $teile = explode('/', (string) $thema);
    return in_array(end($teile), bm_mqtt_zustandsthemen(), true);
}

/** Alle Themen, die der Dienst veroeffentlicht, mit ihrer Bedeutung. */
function bm_mqtt_themen()
{
    return array(
        // Gruppe 31: das Lebenszeichen des Dienstes im festen 60-s-Takt (nie retained; status/ok Noncached).
        'status/zaehler'           => 'BM_MQTT.S_ZAEHLER',
        'status/ok'                => 'BM_MQTT.S_OK',
        'status/alter'             => 'BM_MQTT.S_ALTER',
        'status/ts'                => 'BM_MQTT.S_TS',
        'ok'                       => 'BM_MQTT.OK',
        'geraete'                  => 'BM_MQTT.GERAETE',
        'ts'                       => 'BM_MQTT.TS',
        'geraetN/soc'              => 'BM_MQTT.SOC',
        'geraetN/soh'              => 'BM_MQTT.SOH',
        'geraetN/ubat'             => 'BM_MQTT.UBAT',
        'geraetN/ibat'             => 'BM_MQTT.IBAT',
        'geraetN/pbat'             => 'BM_MQTT.PBAT',
        'geraetN/tmax'             => 'BM_MQTT.TMAX',
        'geraetN/tmin'             => 'BM_MQTT.TMIN',
        'geraetN/tbat'             => 'BM_MQTT.TBAT',
        'geraetN/egeladen'         => 'BM_MQTT.EGELADEN',      // 0.9.48
        'geraetN/eentladen'        => 'BM_MQTT.EENTLADEN',     // 0.9.48, Stand bei BYD unbestaetigt
        'geraetN/uzmax'            => 'BM_MQTT.UZMAX',
        'geraetN/uzmin'            => 'BM_MQTT.UZMIN',
        'geraetN/uzdiff'           => 'BM_MQTT.UZDIFF',
        'geraetN/zyklen'           => 'BM_MQTT.ZYKLEN',
        'geraetN/kapaz'            => 'BM_MQTT.KAPAZ',
        'geraetN/module'           => 'BM_MQTT.MODULE',
        'geraetN/zellen'           => 'BM_MQTT.ZELLEN',
        'geraetN/fehler'           => 'BM_MQTT.FEHLER',
        'geraetN/warnung'          => 'BM_MQTT.WARNUNG',
        'geraetN/modus'            => 'BM_MQTT.MODUS',
        'geraetN/ok'               => 'BM_MQTT.GOK',
        'geraetN/alter'            => 'BM_MQTT.GALTER',
        'geraetN/ts'               => 'BM_MQTT.GTS',
        'geraetN/fehlertext'       => 'BM_MQTT.FEHLERTEXT',
        'geraetN/sollwert'         => 'BM_MQTT.SOLLWERT',
        'geraetN/sollwert_alter'   => 'BM_MQTT.SOLLALTER',
        'geraetN/sollart'          => 'BM_MQTT.SOLLART',
        'geraetN/sollquelle'       => 'BM_MQTT.SOLLQUELLE',
        'geraetN/uzminmod'         => 'BM_MQTT.UZMINMOD',
        'geraetN/uzminzelle'       => 'BM_MQTT.UZMINZELLE',
        'geraetN/restkwh'          => 'BM_MQTT.RESTKWH',
        'geraetN/restzeit'         => 'BM_MQTT.RESTZEIT',
        'geraetN/alarm'            => 'BM_MQTT.ALARM',
        'geraetN/alarmtext'        => 'BM_MQTT.ALARMTEXT',
        'geraetN/bmsalarm'         => 'BM_MQTT.BMSALARM',
        'geraetN/bmsalarmtext'     => 'BM_MQTT.BMSALARMTEXT',
        'geraetN/temp_schutz'      => 'BM_MQTT.TEMP_SCHUTZ',
        'geraetN/ausgleich'        => 'BM_MQTT.AUSGLEICH',
        'geraetN/spotladen'        => 'BM_MQTT.SPOTLADEN',
        'geraetN/modul/M/uzmax'    => 'BM_MQTT.M_UZMAX',
        'geraetN/modul/M/uzmin'    => 'BM_MQTT.M_UZMIN',
        'geraetN/modul/M/uzdiff'   => 'BM_MQTT.M_UZDIFF',
        'geraetN/modul/M/tmax'     => 'BM_MQTT.M_TMAX',
        'geraetN/modul/M/zelle/Z'  => 'BM_MQTT.M_ZELLE',
        'geraetN/modul/M/zellen'   => 'BM_MQTT.M_ZELLEN',
        // 0.9.48: je Turm, nur bei zwei und mehr Tuermen (Einstellung "Anzahl Tuerme")
        'geraetN/turm/T/soc'       => 'BM_MQTT.T_SOC',
        'geraetN/turm/T/soh'       => 'BM_MQTT.T_SOH',
        'geraetN/turm/T/module'    => 'BM_MQTT.T_MODULE',
        'geraetN/turm/T/uzdiff'    => 'BM_MQTT.T_UZDIFF',
        'geraetN/turm/T/egeladen'  => 'BM_MQTT.T_EGELADEN',    // 0.9.50, Stand: aus Quelltext, nicht gemessen
        'geraetN/turm/T/eentladen' => 'BM_MQTT.T_EENTLADEN',   // 0.9.50, Stand: aus Quelltext, nicht gemessen
        // Nur wenn EVCC eingeschaltet ist. Eigener Zweig, weil EVCC genau
        // diese Groessen liest und das Vorzeichen ANDERS zaehlt - siehe
        // bm_evcc_leistung().
        'evcc/soc'                 => 'BM_MQTT.EVCC_SOC',
        'evcc/power'               => 'BM_MQTT.EVCC_POWER',
        'evcc/capacity'            => 'BM_MQTT.EVCC_CAPACITY',
        'evcc/mode'                => 'BM_MQTT.EVCC_MODE',
    );
}

/* ==================================================================
 * EVCC
 *
 * EVCC steuert das Laden von Elektroautos und will dabei wissen, was der
 * Hausspeicher gerade tut - und ihn waehrend einer Schnellladung anhalten
 * koennen, damit der Speicher nicht ins Auto entlaedt.
 *
 * DREI DINGE, DIE MAN VORHER WISSEN MUSS:
 *
 * 1. DAS VORZEICHEN IST GENAU ANDERSHERUM. Dieses Plugin fuehrt PBAT nach
 *    der Hausvorgabe "positiv = laden". EVCC zaehlt bei einem
 *    Batteriezaehler "negativ = laden, positiv = entladen". Wer PBAT
 *    unveraendert nach EVCC gibt, bekommt dort eine Anlage, die genau dann
 *    laedt, wenn sie entlaedt - und EVCC trifft daraufhin die falschen
 *    Entscheidungen, ohne dass irgendwo ein Fehler auftaucht.
 *
 *    Deshalb gibt es evcc/power: dasselbe wie pbat, nur mit umgedrehtem
 *    Vorzeichen. Wer lieber pbat nimmt, schreibt in der EVCC-Konfiguration
 *    "scale: -1" dazu. Beides ist richtig, eines von beiden ist Pflicht.
 *
 * 2. SOC, LEISTUNG UND KAPAZITAET GAB ES SCHON. Sie stehen seit jeher unter
 *    geraetN/soc, geraetN/pbat und geraetN/kapaz. Der Zweig evcc/ ist keine
 *    neue Messgroesse, sondern eine zweite Anschrift fuer dieselben Werte -
 *    an EINER Stelle, ohne Geraetenummer, im Vorzeichen von EVCC.
 *
 * 3. ANHALTEN IST NICHT ABSCHALTEN. EVCC kennt drei Betriebsarten:
 *      1 normal   der Speicher regelt selbst
 *      2 hold     nicht entladen (laden darf er)
 *      3 charge   aus dem Netz laden
 *
 *    "hold" wird hier als erzwungenes Entladen mit NULL WATT umgesetzt. Das
 *    ist kein Kunstgriff, sondern der einzige Weg, der ohne ein einziges
 *    neues Register auskommt: gefahren wird die Schrittfolge "entladen" des
 *    Profils mit @watt = 0. Ein Geraet, das erzwungenes Entladen kennt, kann
 *    auch null Watt entladen - und genau das heisst "nicht entladen".
 *    Erfundene Register waeren die Alternative gewesen; die gibt es hier
 *    nicht.
 *
 *    Die Totmannschaltung gilt unveraendert: bleibt das Lebenszeichen aus,
 *    faellt der Speicher nach der eingestellten Zeit in die Automatik
 *    zurueck. Ein Hausspeicher, der stehen bleibt, weil ein anderes Programm
 *    abgestuerzt ist, waere im Winter teuer.
 * ================================================================== */

/** Die Leistung in der Zaehlweise von EVCC: negativ = laden. */
function bm_evcc_leistung($pbat)
{
    if ($pbat === null || $pbat === '' || !is_numeric($pbat)) {
        return null;
    }
    $w = -(float) $pbat;
    // Die Null bekommt kein Vorzeichen: -0 laesst sich in JSON darstellen und
    // sieht in einem Protokoll aus wie ein Fehler.
    return $w == 0 ? 0 : $w;
}

/**
 * Die Werte, die EVCC von einem Batteriezaehler liest.
 *
 * Rueckgabe: array('soc','power','capacity','controllable','mode','ok','name')
 * Fehlende Groessen sind null - EVCC bekommt lieber nichts als eine erfundene 0.
 */
function bm_evcc_werte($nr = null)
{
    $cfg = bm_config();
    if ($nr === null) {
        $nr = (int) $cfg['evcc_geraet'];
    }
    $nr = max(1, (int) $nr);
    $alle = bm_werte();
    $aus = array('soc' => null, 'power' => null, 'capacity' => null,
                 'controllable' => 0, 'mode' => 'normal', 'ok' => 0, 'name' => '');
    if (!isset($alle[$nr])) {
        return $aus;
    }
    $g = $alle[$nr];
    $aus['ok']   = (int) $g['ok'];
    $aus['name'] = isset($g['name']) ? (string) $g['name'] : '';
    $aus['soc']      = (isset($g['SOC'])   && is_numeric($g['SOC']))   ? 0 + $g['SOC']   : null;
    $aus['capacity'] = (isset($g['KAPAZ']) && is_numeric($g['KAPAZ'])) ? 0 + $g['KAPAZ'] : null;
    $aus['power']    = bm_evcc_leistung(isset($g['PBAT']) ? $g['PBAT'] : null);

    /* Steuerbar ist der Speicher nur, wenn beide Haken stehen UND das Profil
     * ueberhaupt eine Schrittfolge fuers Entladen kennt. Ohne diese Pruefung
     * meldete das Plugin eine Steuerung, die es nicht gibt - EVCC schickte
     * dann Betriebsartwechsel, die nichts bewirken, und nichts davon waere
     * von aussen zu sehen. */
    $geraet = bm_geraet($nr);
    $profil = $geraet ? bm_profil($geraet['profil']) : null;
    $aus['controllable'] = (!empty($cfg['steuerung_ein'])
        && $geraet && !empty($geraet['schreiben'])
        && $profil && !empty($profil['steuerung']['entladen']['schritte'])) ? 1 : 0;

    $soll = isset($g['sollwert']) ? (string) $g['sollwert'] : '';
    if (strpos($soll, 'sperren') === 0) {
        $aus['mode'] = 'hold';
    } elseif (strpos($soll, 'laden') === 0) {
        $aus['mode'] = 'charge';
    }
    return $aus;
}

/**
 * Eine EVCC-Betriebsart in eine Aktion dieses Plugins uebersetzen.
 *
 * EVCC schickt je nach Anbindung die Zahl oder das Wort. Beides wird
 * angenommen; alles andere ergibt einen leeren Rueckgabewert und wird vom
 * Endpunkt abgewiesen - nicht auf "normal" zurechtgebogen. Ein
 * missverstandener Betriebsartwechsel waere schlimmer als ein abgelehnter.
 */
function bm_evcc_modus($eingabe)
{
    $tabelle = array(
        '1' => 'automatik', 'normal' => 'automatik', 'unknown' => 'automatik',
        '2' => 'sperren',   'hold'   => 'sperren',
        '3' => 'laden',     'charge' => 'laden',
    );
    $e = strtolower(trim((string) $eingabe));
    return isset($tabelle[$e]) ? $tabelle[$e] : '';
}

/* ==================================================================
 * Neu in 0.9.8
 * ================================================================== */

/**
 * Ab welchem Alter des Abbilds gilt der Dienst als stehengeblieben?
 *
 * EINE Quelle fuer zwei Verbraucher: der Waechter in bin/dienst.sh holt den
 * Wert ueber 'php -r' hier ab, der Reiter Test zeigt ihn an. Bis 0.9.7 stand
 * die Formel an beiden Stellen ausgeschrieben, jeweils mit einem Kommentar,
 * der auf die andere verwies - genau die Bauart, aus der Widersprueche
 * entstehen (Hausregel: Widersprueche in der eigenen Dokumentation sind
 * Fehlerquellen).
 *
 * Fuenffacher Takt, mindestens 180 s. Die Grenze muss deutlich ueber dem Takt
 * liegen, damit ein einzelner langsamer Durchlauf nichts ausloest.
 */
function bm_waechter_grenze($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    $takt = max(5, min(3600, (int) $cfg['intervall']));
    return max(180, $takt * 5);
}

/**
 * Restenergie und Restzeit.
 *
 * Rueckgabe: array(kWh, Minuten). Beides null, wo es sich nicht belegen
 * laesst - eine Reichweite, die niemand rechnen kann, wird nicht geraten.
 *
 * Die Kapazitaet kommt vom Geraet (KAPAZ), sonst aus der vom Anwender
 * eingetragenen Nennkapazitaet. Fehlt beides, gibt es keine Zahl. Unter 25 W
 * Leistung wird keine Restzeit gebildet: bei einem fast ruhenden Speicher
 * ergaeben sich Tausende von Stunden, und das sieht in Loxone aus wie ein
 * Messwert.
 */
function bm_restwerte(array $e, array $g)
{
    $kapaz = (isset($e['KAPAZ']) && is_numeric($e['KAPAZ']) && $e['KAPAZ'] > 0)
        ? (float) $e['KAPAZ']
        : ((isset($g['nennkapaz']) && $g['nennkapaz'] > 0) ? (float) $g['nennkapaz'] : 0.0);
    $soc = (isset($e['SOC']) && is_numeric($e['SOC'])) ? (float) $e['SOC'] : null;
    $p   = (isset($e['PBAT']) && is_numeric($e['PBAT'])) ? (float) $e['PBAT'] : null;
    if ($kapaz <= 0 || $soc === null) {
        return array(null, null);
    }
    $restkwh = round($kapaz * $soc / 100.0, 2);
    if ($p === null || abs($p) < 25) {
        return array($restkwh, null);
    }
    $offen = ($p > 0) ? ($kapaz * (100.0 - $soc) / 100.0) : $restkwh;
    $min = (int) round($offen * 1000.0 / abs($p) * 60.0);
    return array($restkwh, max(0, min(6000, $min)));
}

/**
 * Sammelmerker: liegt an diesem Speicher etwas an?
 *
 * Rueckgabe: Liste von Klartextgruenden, leer wenn nichts anliegt. Es wird
 * NUR gemeldet, was gemessen vorliegt - ein fehlender Wert erzeugt keinen
 * Alarm und auch keine Entwarnung.
 *
 * Die Schwellen fuer Drift und Temperatur stehen im Reiter Einstellungen.
 * Der Merker ersetzt die Meldewege der Baustein-Liste in Loxone nicht (seit 0.9.36
 * #13 bis #19 und #31 bis #39 im Abschnitt "Werte und Meldungen"), er ergaenzt
 * sie fuer alles, was ohne Loxone auskommen muss.
 */
/** Die Schluessel der Sprachansagen in der Hauptkonfiguration. */
function bm_ansage_schluessel()
{
    return array('tts', 'ansage_regeln', 'ansage_haken', 'meldung', 'ansage_token_herkunft', 'ansage_aus_datei');
}

/** Die Vorgaben: nie gesetzt = ab Werk EIN. Ein gespeicherter Block bleibt, auch 'aus'. */
function bm_ansage_vorgaben()
{
    return array('tts' => ansage_werk_block(), 'ansage_regeln' => ansage_regeln_vorgaben(), 'ansage_haken' => array('alarm' => 1, 'ausgleich' => 1), 'meldung' => meld_vorgaben(bm_meld_haken_vorgabe(), bm_meld_haken_vorgabe()), 'ansage_token_herkunft' => array(), 'ansage_aus_datei' => 0);
}

/** Der Satz, warum ein Schluessel der Sprachansagen nicht gilt (nie ein Wert); ohne Kennung des Moduls der allgemeine Satz. */
function bm_ansage_warum($k, $w)
{
    $g = '';
    if ($k === 'tts' && is_array($w)) { ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, bm_ansage_modi()); }
    if ($k === 'ansage_regeln' && is_array($w)) { ansage_regeln_wert($w, $g); }
    if ($g === '') { return bm_t('ANSAGEPLUGIN.M_FEHL'); }
    $t = ansage_kennung_text($g, bm_ansage_k());
    return strpos($t, $k . '.') === 0 ? $t : $k . ': ' . $t;
}

/** Wertpruefung fuer die Sprachansagen: null = nicht meine Schluessel, sonst tauglich ja/nein. */
function bm_ansage_wert($k, $w)
{
    if (!in_array((string) $k, bm_ansage_schluessel(), true)) { return null; }
    if ((string) $k === 'meldung') { return !meld_block_pruefen($w, bm_ansage_anlaesse()); }     // 0.9.57
    $g = '';
    switch ((string) $k) {
        case 'tts':
            return is_array($w) && ansage_wert_pruefen($w, $g, bm_ansage_modi()) !== null;
        case 'ansage_regeln':
            return is_array($w) && ansage_regeln_wert($w, $g) !== null;
        case 'ansage_haken':
            if (!is_array($w)) { return false; }
            foreach ($w as $a => $v) {
                if (!array_key_exists($a, array('alarm' => 1, 'ausgleich' => 1)) || !in_array($v, array(0, 1, '0', '1'), true)) { return false; }
            }
            return true;
        case 'ansage_token_herkunft':
            return is_array($w);
        case 'ansage_aus_datei':
            return in_array($w, array(0, 1, '0', '1'), true);
    }
    return false;
}

/**
 * Die Hauptkonfiguration. Liegt eine ansage.json aus einer Probe vom 01.11., wird sie EINMAL uebernommen (Vermerk ansage_aus_datei) und bleibt liegen.
 */
function bm_ansage_cfg()
{
    $c = bm_config();
    if (empty($c['ansage_aus_datei'])) {
        $f = rtrim(dirname(bm_paths()['config']), '/') . '/ansage.json';
        if (is_file($f)) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d)) {
                foreach (array('tts', 'ansage_regeln', 'ansage_haken', 'ansage_token_herkunft') as $k) {
                    if (array_key_exists($k, $d) && bm_ansage_wert($k, $d[$k]) === true) { $c[$k] = $d[$k]; }
                }
            }
            $c['ansage_aus_datei'] = 1;
            bm_ansage_cfg_schreiben($c);
        }
    }
    return $c;
}

function bm_ansage_cfg_schreiben(array $cfg)
{
    return bm_config_speichern($cfg);
}

/** Die Ausgabearten dieser Linie. */
function bm_ansage_modi()
{
    return array_values(array_diff(ansage_modi(), array('audioserver')));
}

/** Der Block tts: gespeichert bleibt, auch 'aus'; ungueltig gilt als 'aus'. */
function bm_tts($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    return ansage_block_oder_aus(isset($cfg['tts']) ? $cfg['tts'] : ansage_werk_block(), bm_ansage_modi());
}

/** Der Kontext des Moduls. */
function bm_ansage_k()
{
    $d = bm_paths()['datadir'];
    return array(
        'port' => ansage_webport(ansage_lbhome() . '/config/system/general.json'),
        'home' => ansage_lbhome(),
        'kopf' => array('User-Agent: LoxBerry BatterieBMS'),
        'ordner' => @is_dir($d) ? $d : '',
        't' => function ($s) { return bm_t($s); },
        'werk' => ansage_werk_modus(),
    );
}

/** Die Anlaesse: Name => Beschriftung. */
function bm_ansage_anlaesse()
{
    return array('alarm' => bm_t('ANSAGEPLUGIN.L_ALARM'), 'ausgleich' => bm_t('ANSAGEPLUGIN.L_AUSGLEICH'));
}

/** Ist der Haken dieses Anlasses gesetzt? Fehlt er, gilt die Vorgabe der Linie. */
/** 0.9.57: Will die Ansage ODER die Meldung an SignalBot diesen Anlass? So legt die Erkennung ihn fuer beide Wege hin;
 * bm_ansage_senden() trennt sie wieder (bm_meld_nur_ansage()). */
function bm_ansage_anlass_an($a, $cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    return (bm_ansage_anlass_sprache($a, $cfg) && ansage_hoerbar(bm_tts($cfg), bm_ansage_regeln($cfg), bm_ansage_k())) || meld_anlass_an(bm_meld_block($cfg), (string) $a);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? (bis 0.9.57 hiess das bm_ansage_anlass_an()) */
function bm_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $h = (isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken'])) ? $cfg['ansage_haken'] : array();
    $v = array('alarm' => 1, 'ausgleich' => 1);
    return !empty(array_key_exists($a, $h) ? $h[$a] : (isset($v[$a]) ? $v[$a] : 0));
}

/** Die Eingaben nach einer Beanstandung bis zur naechsten Seite aufheben, nie ein Sprechtoken. */
function bm_ansage_eingaben($setzen = null)
{
    $f = bm_paths()['datadir'] . '/ansage_eingaben.json';
    if (is_array($setzen)) {
        if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
        @file_put_contents($f, (string) json_encode($setzen));
        @chmod($f, 0600);
        return $setzen;
    }
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (is_array($d) && $d) { @file_put_contents($f, '{}'); return $d; }
    return array();
}

/** Das Formular lesen und speichern: array(gelungen, Fehlertexte, Hinweise). */
function bm_ansage_post(array $post)
{
    $cfg = bm_ansage_cfg();
    $k = bm_ansage_k();
    $m = array();
    $b = array();
    $h = array();
    $neu = ansage_formular_lesen($post, bm_tts($cfg), $m, $b, array('modi' => bm_ansage_modi(), 'ziele' => true, 'token_vor_ort' => true, 'aus_gewinnt' => true), $k, $h);
    list($r, $hk) = ansage_regeln_formular($post, bm_ansage_regeln($cfg), bm_ansage_anlaesse(), $m, $b, $k);
    // 0.9.57: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das ganze Formular an, wie die Regeln)
    $meld = meld_formular_lesen($post, array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, bm_ansage_anlaesse(), $m, $b, bm_meld_k(), bm_meld_haken_vorgabe());
    if ($m) {
        $t = array();
        foreach ($m as $x) { $t[] = $x['text']; }
        $e = array('_bean' => array_values($b));
        foreach ($post as $n => $w) {
            if (strncmp((string) $n, 'tts_', 4) === 0 || strncmp((string) $n, 'ansage_', 7) === 0 || strncmp((string) $n, 'meld_', 5) === 0) {
                if ((string) $n !== 'tts_alexa_token' && (string) $n !== 'tts_google_token') { $e[$n] = $w; }
            }
        }
        bm_ansage_eingaben($e);
        return array(false, $t, array());
    }
    $cfg['tts'] = $neu;
    // 0.9.43: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 0.9.42 ueberschrieb es der naechste Abgleich.
    $cfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($post, isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array());
    $cfg['ansage_regeln'] = $r;
    $cfg['ansage_haken'] = $hk;
    $cfg['meldung'] = $meld;
    $t = array();
    foreach ($h as $x) { $t[] = $x['text']; }
    return array(bm_ansage_cfg_schreiben($cfg), array(), $t);
}

/** Der Abschnitt im Reiter Einstellungen, eigenes Formular. $felder: die versteckten Felder (Formularmerkmal, Reiter). Nach einer Beanstandung traegt er das Eingetippte. */
function bm_ansage_form_html($felder)
{
    $cfg = bm_ansage_cfg();
    $k = bm_ansage_k();
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $ein = bm_ansage_eingaben();
    $bean = isset($ein['_bean']) && is_array($ein['_bean']) ? $ein['_bean'] : array();
    $h = array(
        'w' => function ($n, $g) use ($ein) { return (isset($ein[$n]) && is_string($ein[$n])) ? $ein[$n] : $g; },
        'm' => function ($n) use ($bean) { return in_array($n, $bean, true) ? ' class="sm-beanstandet"' : ''; },
        'c' => function ($n, $g) use ($ein) { return $ein ? !empty($ein[$n]) : (bool) $g; },
    );
    $o = array();
    $o[] = '<h2>' . $e(bm_t('ANSAGEPLUGIN.H')) . '</h2>';
    $o[] = '<form action="index.php" method="post" autocomplete="off">' . $felder;
    $o[] = ansage_formular_html(bm_tts($cfg), $h + array('modi' => bm_ansage_modi(), 'ziele' => true, 'ziele_post' => isset($ein['tts_ziel_art']) ? $ein : null), $k);
    $o[] = ansage_regeln_html(bm_ansage_regeln($cfg), isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken']) ? $cfg['ansage_haken'] : array('alarm' => 1, 'ausgleich' => 1), bm_ansage_anlaesse(), $h + array('token_vor_ort' => true), $k);
    // 0.9.57: Statusmeldungen an SignalBot (gemeinsames Modul meldung.php), im selben Formular
    $o[] = '<h3>' . $e(bm_t('SIGNALMELDUNG.TITEL')) . '</h3>';
    $o[] = meld_formular_html(bm_meld_block($cfg), bm_ansage_anlaesse(), $h, bm_meld_k());
    list(, $meld_lage) = meld_pruefzeile(bm_meld_block($cfg), bm_meld_bean($cfg), bm_meld_k());
    $o[] = '<div class="sm-hilfe">' . $e(bm_t('SIGNALMELDUNG.F_TEST') . ' ' . $meld_lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_speichern" value="1">' . $e(bm_t('ANSAGEPLUGIN.K_SPEICHERN')) . '</button>';
    $o[] = '<button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_test" value="1">' . $e(bm_t('ANSAGEPLUGIN.K_TEST')) . '</button></div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">' . $e(bm_t('SIGNALMELDUNG.K_TEST')) . '</button></div>';     // 0.9.57
    $o[] = '</form>';
    $o[] = bm_ansage_lage_html($cfg);
    return implode("\n", $o) . "\n";
}

/** Die Testansage (der Knopf spricht immer). Rueckgabe: array(gesendet, Grund). */
function bm_ansage_test()
{
    $k = bm_ansage_k();
    bm_ansage_token_pflegen();
    $r = ansage_testansage(bm_ansage_vor_ort(), $k);
    bm_log('Testansage: ' . ansage_kurz($r));
    return array($r['stand'] === 1, $r['stand'] === 1 ? '' : ansage_kennung_text($r['kennung'], $k));
}

/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.40, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('BM_ANSAGE_HOECHSTALTER')) { define('BM_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function bm_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $g = '';
    if (!empty($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function bm_ansage_warte($fn)
{
    $d = bm_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function bm_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    bm_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; bm_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function bm_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    list($neu, $her2, $g) = ansage_token_abgleich(bm_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), bm_ansage_k());
    if (!$g) { return false; }
    $cfg = bm_ansage_cfg();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!bm_ansage_cfg_schreiben($cfg)) { return false; }
    bm_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function bm_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(bm_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), bm_ansage_k()), bm_ansage_regeln($cfg), bm_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function bm_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $t = bm_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(bm_ansage_vor_ort($cfg), bm_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function bm_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $k = bm_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(bm_tts($cfg), bm_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function bm_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function bm_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = bm_ansage_cfg();
    $k = bm_ansage_k();
    $t = $tts === null ? bm_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, bm_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function bm_ansage_senden($jetzt = null, $noch = 20)
{
    $d = bm_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = bm_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= BM_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = bm_ansage_cfg();
        bm_ansage_token_pflegen($conf);
        $conf = bm_ansage_cfg();
        bm_meld_senden($frisch, $conf);     // 0.9.57: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = bm_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, bm_tts($conf), bm_ansage_regeln($conf), bm_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { bm_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            bm_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && bm_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { bm_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

/**
 * 0.9.49 (Entscheidung des Hausherrn, 12.11.2026): die Zelldrift, nach der Warnschwelle (bm_alarm_geraet(),
 * bm_ansage_arten(), Reiter Test) und Ausgleichsladen (bm_ausgleich_lauf()) urteilen.
 *
 * Ein Turm (Vorgabe; Eintrag ohne 'tuerme_n' oder mit weniger als 2): UZDIFF, Wort fuer Wort wie bis 0.9.48,
 * Turm 0. Ab zwei Tuermen die groesste Drift INNERHALB eines Turms (tuerme[T]['uzdiff']) und dieser Turm (bei
 * Gleichstand der kleinere). UZDIFF zaehlt dann ueber alle Tuerme und mischt Zellen, die verschiedene BMU
 * ausgleichen; es bleibt Wert und Anzeige und loest nichts mehr aus. Liegt noch kein Turmwert vor (etwa im ersten
 * Durchlauf nach dem Umstellen auf mehrere Tuerme), ist 'mv' null: dann urteilt nichts ueber die Drift - auch
 * UZDIFF nicht.
 * Rueckgabe: 'mv' (Zahl oder null), 'turm' (0 bei einem Turm), 'ueber' (Turm => mV fuer jeden Turm STRENG
 * ueber $schwelle, aufsteigend; bei einem Turm Schluessel 0), 'tuerme' (true ab zwei Tuermen).
 */
function bm_drift_lage(array $e, $schwelle = null)
{
    if (!isset($e['tuerme_n']) || (int) $e['tuerme_n'] < 2) {
        $d = (isset($e['UZDIFF']) && is_numeric($e['UZDIFF'])) ? $e['UZDIFF'] : null;
        return array('mv' => $d, 'turm' => 0, 'tuerme' => false,
                     'ueber' => ($d !== null && $schwelle !== null && $d > $schwelle) ? array(0 => $d) : array());
    }
    $mv = null;
    $turm = 0;
    $ueber = array();
    foreach ((array) (isset($e['tuerme']) ? $e['tuerme'] : array()) as $t => $td) {
        $t = (int) $t;
        if ($t < 1 || $t > (int) $e['tuerme_n'] || !is_array($td) || !isset($td['uzdiff'])
            || !is_numeric($td['uzdiff'])) {
            continue;
        }
        $d = $td['uzdiff'];
        if ($mv === null || $d > $mv || ($d == $mv && $t < $turm)) {
            $mv = $d;
            $turm = $t;
        }
        if ($schwelle !== null && $d > $schwelle) {
            $ueber[$t] = $d;
        }
    }
    ksort($ueber);
    return array('mv' => $mv, 'turm' => $turm, 'tuerme' => true, 'ueber' => $ueber);
}

/** 0.9.49: der Ansagesatz zu einem Grund. Bei der Drift mehrerer Tuerme nennt er den Turm mit der groessten Drift. */
function bm_ansage_satz($art, $name, array $e, array $cfg)
{
    if ($art === 'drift') {
        $dl = bm_drift_lage($e, max(1, (int) $cfg['drift_warnung']));
        if ($dl['turm'] > 0) {
            return sprintf(bm_t('ANSAGEPLUGIN.SATZ_DRIFT_TURM'), $name, (int) $dl['turm']);
        }
    }
    return sprintf(bm_t('ANSAGEPLUGIN.SATZ_' . strtoupper($art)), $name);
}

/** Welche Gruende liegen an? Dieselben Bedingungen wie bm_alarm(): Name => 1. */
function bm_ansage_arten(array $e, array $cfg)
{
    $a = array();
    if (empty($e['ok'])) { $a['stumm'] = 1; }
    $dl = bm_drift_lage($e, max(1, (int) $cfg['drift_warnung']));     // 0.9.49: je Turm
    if ($dl['ueber']) { $a['drift'] = 1; }
    if (isset($e['FEHLER']) && is_numeric($e['FEHLER']) && (int) $e['FEHLER'] > 0) { $a['fehler'] = 1; }
    if (isset($e['WARNUNG']) && is_numeric($e['WARNUNG']) && (int) $e['WARNUNG'] > 0) { $a['warnung'] = 1; }
    if (isset($e['TMAX']) && is_numeric($e['TMAX']) && $e['TMAX'] > (int) $cfg['temp_max']) { $a['warm'] = 1; }
    if (isset($e['TMIN']) && is_numeric($e['TMIN']) && $e['TMIN'] < (int) $cfg['temp_min']) { $a['kalt'] = 1; }
    return $a;
}

/** Antwortet ein Speicher nicht mehr? Eine Regel fuer Meldung und Healthcheck: der letzte Erfolg ist aelter als bm_ok_grenze(), und der Dienst laeuft selbst laenger ($seit, -1 = unbekannt). */
function bm_speicher_stumm($ok_ts, array $cfg, $seit, $jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $g = bm_ok_grenze($cfg);
    return ((int) $seit < 0 || (int) $seit > $g) && ((int) $ok_ts <= 0 || $jetzt - (int) $ok_ts > $g);
}

/** Die Gruende, ueber die dieser gelungene Abruf nichts sagt, weil sein Messwert fehlt. */
function bm_ansage_ohne_wert(array $e)
{
    $o = array();
    foreach (array('fehler' => 'FEHLER', 'warnung' => 'WARNUNG', 'warm' => 'TMAX', 'kalt' => 'TMIN') as $art => $feld) {
        if (!isset($e[$feld]) || !is_numeric($e[$feld])) { $o[] = $art; }
    }
    if (bm_drift_lage($e)['mv'] === null) { $o[] = 'drift'; }
    return $o;
}

/**
 * Aus dem Dienst, je Speicher und Durchlauf: Eintritt eines Grundes ansagen. Ein anhaltender Grund spricht nur noch einmal, wenn sein Eintritt in die Sperre fiel (bm_meld_nachholen()). Ist kein Weg eingeschaltet, bleibt der Merker leer:
 * wer einschaltet, hoert einen anhaltenden Grund einmal. Ohne Merker (allererster Lauf, Datei unlesbar) wird je Speicher nur gemerkt; ein spaeter eingetragener spricht gleich, ein ausgetragener wird vergessen. Ein gescheiterter Abruf laesst
 * die gemerkten Messgruende stehen; "stumm" gilt erst nach bm_speicher_stumm(), fuer einen neuen oder aufgerueckten Speicher ab dem ersten Versuch ('ab'), und nicht, waehrend der LoxBerry hochfaehrt. $seit: Laufzeit des Dienstes in s.
 * Rueckgabe: die Zahl der gelegten Anlaesse.
 */
function bm_ansage_alarm($nr, $name, array $e, array $cfg, $seit = null, $zeit = null)
{
    $zeit = $zeit === null ? time() : (int) $zeit;
    if ($seit === null) { $seit = max(-1, $zeit - (int) $_SERVER['REQUEST_TIME']); }
    $d = bm_paths()['datadir'];
    if (!is_dir($d)) { return 0; }
    $f = $d . '/ansage_alarm.json';
    $m = json_decode(meld_merker_lesen($f), true);
    $davor = is_array($m) ? $m : array();
    $k = (string) (int) $nr;
    $alle = array();     // 0: noch kein Lauf
    foreach (array_values((array) $cfg['geraete']) as $i => $g) {
        $x = bm_meld_kennung($g);
        $alle[$x] = 0;
        if ($i + 1 === (int) $nr) { $k = $x; }
        if (isset($m[$i + 1])) { $m[$x] = $m[$i + 1]; }     // unter der Nummer: Merker einer frueheren Fassung
    }
    $alle += array($k => 0);
    $m = is_array($m) ? array_intersect_key($m, $alle) : $alle;
    $neu = !isset($m[$k]);
    $erst = !$neu && !is_array($m[$k]);
    $alt = $neu || $erst ? array() : $m[$k];
    if (isset($alt['nr']) && $alt['nr'] !== (int) $nr) { $neu = true; }     // aufgerueckt: ok_ts gehoert noch dem frueheren Speicher dieser Nummer
    $jetzt = bm_ansage_arten($e, $cfg);
    if (empty($e['ok'])) {
        $l = gesund_laufzeit();
        $ok = isset($e['ok_ts']) ? (int) $e['ok_ts'] : 0;
        if ($ok > $zeit) { $ok = 0; $neu = true; }     // Uhr zurueckgestellt: die Frist laeuft ab jetzt
        $ab = isset($alt['ab']) ? min($zeit, (int) $alt['ab']) : ($neu ? $zeit : 0);
        $stumm = $erst || !empty($alt['stumm']) || (!meld_anlauf(0, GESUND_HOCHFAHREN, $zeit, $l >= 0 ? $l : null)
            && bm_speicher_stumm(max($ab, $ok), $cfg, $seit, $zeit));
        $jetzt = array_diff_key($alt, array('stumm' => 1, 'ab' => 1)) + ($stumm ? array('stumm' => 1) : ($ab > 0 ? array('ab' => $ab) : array()));
    } else {
        foreach (bm_ansage_ohne_wert($e) as $art) {
            if (!empty($alt[$art])) { $jetzt[$art] = 1; }
        }
    }
    $legen = array();
    $will = bm_ansage_anlass_an('alarm', $cfg);
    $an = !$erst && $will;
    $arten = array('stumm' => false, 'drift' => false, 'fehler' => true, 'warnung' => false, 'warm' => true, 'kalt' => false);
    foreach (array_keys(array_diff_key($davor, $m)) as $x) {
        foreach ($arten as $art => $u) { bm_meld_nachholen('alarm|' . $x . '|' . $art, 0, $zeit); }
    }
    foreach ($arten as $art => $dringend) {
        $s = 'alarm|' . $k . '|' . $art;
        $stand = $an && isset($jetzt[$art]) ? (empty($alt[$art]) ? 2 : 1) : 0;
        $weg = bm_meld_nachholen($s, $stand, $zeit);
        if ($stand === 2 || $weg !== '') {
            $legen[] = array('schluessel' => $s, 'text' => bm_ansage_satz($art, $name, $e, $cfg), 'dringend' => $dringend) + ($weg !== '' ? array('weg' => $weg) : array());
        }
    }
    $m[$k] = array('nr' => (int) $nr) + ($will ? $jetzt : array());
    if ($erst || $alt != $m[$k] || count($m) !== count($davor)) { meld_merker_schreiben($f, json_encode($m), 0600); }
    if ($legen) {
        bm_ansage_token_pflegen($cfg);
        bm_ansage_legen($legen);
    }
    return count($legen);
}

/** Kein Speicher mehr eingetragen: vergessen, was gemeldet ist. Der naechste eingetragene spricht gleich ('[]'), anders als der allererste (''). */
function bm_ansage_alarm_leer(array $cfg)
{
    $p = bm_paths();
    $f = $p['datadir'] . '/ansage_alarm.json';
    if ($cfg['geraete'] || in_array(meld_merker_lesen($f), array('', '[]'), true)) { return; }
    if (bm_konfig_taugt((string) @file_get_contents($p['config']))) { meld_merker_schreiben($f, '[]', 0600); }     // eine kaputte Datei liest sich ebenfalls leer
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function bm_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = bm_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = bm_ansage_cfg();
        $a = (string) strtok($s, '|:');
        return array('block' => bm_meld_block($c), 'm' => bm_meld_block($c)['sperre_min'], 'a' => bm_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => bm_ansage_anlass_sprache($a, $c) && ansage_hoerbar(bm_tts($c), bm_ansage_regeln($c), bm_ansage_k()));
    });
}

/** Aus dem Dienst: Ausgleichsladen zu Ende ($satz: SATZ_AUSGLEICH_ENDE oder _ABBRUCH). */
function bm_ansage_ausgleich($nr, $satz)
{
    if (!bm_ansage_anlass_an('ausgleich')) { return 'aus'; }
    return bm_ansage_legen(array(array('schluessel' => 'ausgleich|' . (int) $nr, 'text' => sprintf(bm_t('ANSAGEPLUGIN.' . $satz), (int) $nr))));
}

function bm_alarm(array $e, ?array $cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    $g = array();
    if (empty($e['ok'])) {
        $t = isset($e['fehlertext']) ? trim((string) $e['fehlertext']) : '';
        $g[] = $t !== '' ? $t : bm_t('ALARM.STUMM');
    }
    return array_merge($g, bm_alarm_geraet($e, $cfg));
}

/**
 * Der Teil des Sammelmerkers, den das GERAET feststellt: Fehler- und
 * Warnbits des BMS, Zelldrift und Zelltemperaturen gegen die Schwellen - ohne
 * den eigenen Abruffehler. Geht als bmsalarm/bmsalarmtext retained hinaus
 * (bm_mqtt_paare()), waehrend alarm/alarmtext fluechtig sind.
 */
function bm_alarm_geraet(array $e, $cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    $g = array();
    /* 0.9.49: ab zwei Tuermen je Turm (bm_drift_lage()), ein Grund je Turm ueber der Schwelle, mit Turmnummer.
     * Bei einem Turm Wort fuer Wort wie bis 0.9.48 (UZDIFF, Text ALARM.DRIFT). */
    foreach (bm_drift_lage($e, max(1, (int) $cfg['drift_warnung']))['ueber'] as $bm_dt => $bm_dmv) {
        $g[] = $bm_dt > 0 ? sprintf(bm_t('ALARM.DRIFT_TURM'), (int) $bm_dt, (int) $bm_dmv, (int) $cfg['drift_warnung'])
                          : sprintf(bm_t('ALARM.DRIFT'), (int) $bm_dmv, (int) $cfg['drift_warnung']);
    }
    if (isset($e['FEHLER']) && is_numeric($e['FEHLER']) && (int) $e['FEHLER'] > 0) {
        $g[] = sprintf(bm_t('ALARM.FEHLERBITS'), (int) $e['FEHLER']);
    }
    if (isset($e['WARNUNG']) && is_numeric($e['WARNUNG']) && (int) $e['WARNUNG'] > 0) {
        $g[] = sprintf(bm_t('ALARM.WARNBITS'), (int) $e['WARNUNG']);
    }
    if (isset($e['TMAX']) && is_numeric($e['TMAX']) && $e['TMAX'] > (int) $cfg['temp_max']) {
        $g[] = sprintf(bm_t('ALARM.WARM'), $e['TMAX'], (int) $cfg['temp_max']);
    }
    if (isset($e['TMIN']) && is_numeric($e['TMIN']) && $e['TMIN'] < (int) $cfg['temp_min']) {
        $g[] = sprintf(bm_t('ALARM.KALT'), $e['TMIN'], (int) $cfg['temp_min']);
    }
    return $g;
}

/* ---------------- Mitschnitt des Datenverkehrs ----------------
 *
 * Traegt ein Profil nicht, gab es bis 0.9.7 keinen Weg, die gesendeten und
 * empfangenen Bytes zu sehen - der Rohregister-Leser zeigt nur ausgewertete
 * Werte. Der Mitschnitt ist AB WERK AUS und laeuft immer nur eine begrenzte
 * Zeit; er endet von selbst, damit ihn niemand versehentlich stehen laesst.
 */
function bm_mitschnitt_datei()
{
    return bm_paths()['datadir'] . '/mitschnitt.log';
}

function bm_mitschnitt_laeuft($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bm_config();
    }
    return ((int) $cfg['mitschnitt_bis'] > time()) ? ((int) $cfg['mitschnitt_bis'] - time()) : 0;
}

/** Mitschnitt fuer $sekunden einschalten. 0 schaltet ihn sofort ab. */
function bm_mitschnitt_schalten($sekunden)
{
    $cfg = bm_config();
    $sekunden = max(0, min(600, (int) $sekunden));
    $cfg['mitschnitt_bis'] = $sekunden > 0 ? (time() + $sekunden) : 0;
    if ($sekunden > 0) {
        @file_put_contents(bm_mitschnitt_datei(),
            '[' . date('Y-m-d H:i:s') . '] ' . sprintf(bm_t('MITSCHNITT.START'), $sekunden) . "
");
    }
    return bm_config_speichern($cfg);
}

/** Eine Zeile in den Mitschnitt. Tut nichts, solange er nicht laeuft. */
function bm_mitschnitt($richtung, $roh, array $g = array())
{
    static $an = null, $bis = 0, $gelesen = 0;
    if ($an === null || time() > $bis || time() - $gelesen >= 2) {
        $cfg = bm_config();
        $bis = (int) $cfg['mitschnitt_bis'];
        $an = ($bis > time());
        $gelesen = time();
    }
    if (!$an) {
        return;
    }
    $d = bm_mitschnitt_datei();
    // Harte Obergrenze: ein Mitschnitt darf die Ramdisk nicht vollschreiben.
    // Ohne diese Zeile oeffnet das Tor unten in einem langlebigen
    // Prozess nie: filesize() sieht die erste Groesse und danach keine
    // neue. Das clearstatcache UNTER der Sperre hilft dann nicht mehr,
    // weil es nie erreicht wird. Gemessen 29.08.2026 unter PHP 7.4.33.
    clearstatcache(true, $d);
    if (is_file($d) && filesize($d) > 262144) {
        return;
    }
    $ziel = isset($g['name']) ? $g['name'] : '';
    @file_put_contents($d, '[' . date('H:i:s') . '] ' . $richtung . ' ' . $ziel . ' '
        . strlen((string) $roh) . ' B  ' . strtoupper(bin2hex(substr((string) $roh, 0, 128)))
        . "\n", FILE_APPEND | LOCK_EX);
}

/* ---------------- Modbus: Bits lesen (FC 1 und FC 2) ----------------
 *
 * Spulen und Eingaenge kommen bitweise statt wortweise: ein Byte je acht
 * Adressen, niedrigstes Bit zuerst. Bis 0.9.7 kannte das Plugin nur FC 3
 * und FC 4; ein Profil mit Statusbits war damit nicht abbildbar.
 */
function bm_bits_auspacken($daten, $start, $anzahl)
{
    $out = array();
    for ($i = 0; $i < $anzahl; $i++) {
        $byte = $i >> 3;
        if (!isset($daten[$byte])) {
            return array('_fehler' => 'Die Bitantwort ist zu kurz: Bit ' . $i . ' von '
                . $anzahl . ' liegt hinter dem Ende.');
        }
        $out[$start + $i] = (ord($daten[$byte]) >> ($i & 7)) & 1;
    }
    return $out;
}

function bm_bits_lesen($s, array $g, $fc, $start, $anzahl)
{
    $out = array();
    $offen = (int) $anzahl;
    $adr = (int) $start;
    while ($offen > 0) {
        $jetzt = min(2000, $offen);
        $antwort = bm_modbus_anfrage($s, $g, pack('Cnn', (int) $fc, $adr, $jetzt));
        if (is_array($antwort)) {
            return $antwort;
        }
        $bytes = strlen($antwort) > 0 ? ord($antwort[0]) : 0;
        $daten = substr($antwort, 1);
        $soll = intdiv($jetzt + 7, 8);
        if ($bytes !== $soll || strlen($daten) < $bytes) {
            return array('_fehler' => 'Die Bitantwort enthaelt ' . strlen($daten)
                . ' Datenbytes, erwartet waren ' . $soll . ' fuer ' . $jetzt . ' Bits ab '
                . 'Adresse ' . $adr . '.');
        }
        $teil = bm_bits_auspacken($daten, $adr, $jetzt);
        if (isset($teil['_fehler'])) {
            return $teil;
        }
        $out += $teil;
        $adr += $jetzt;
        $offen -= $jetzt;
    }
    return $out;
}

/**
 * Trockenlauf: was WUERDE ein Schaltbefehl tun?
 *
 * Es wird nichts gesendet und keine Verbindung geoeffnet. Ausgegeben werden
 * erst die Sperren, die greifen wuerden, dann die Schrittfolge des Profils
 * mit eingesetztem Wattwert.
 *
 * Vor dem ersten Zwangsbefehl an eine fremde Anlage ist das die Stufe VOR
 * 'mit kleiner Leistung anfangen und am Geraet nachsehen'.
 */
function bm_trockenlauf($nr, $aktion, $watt)
{
    $cfg = bm_config();
    $g = bm_geraet($nr);
    if ($g === null) {
        return array(0, sprintf(bm_t('DIENST.GERAET_UNBEKANNT'), (int) $nr));
    }
    $pr = bm_profil($g['profil']);
    if ($pr === null) {
        return array(0, sprintf(bm_t('DIENST.PROFIL_FEHLT'), $g['profil']));
    }
    $z = array();
    $z[] = sprintf(bm_t('TROCKEN.KOPF'), $g['name'], $g['profil'], $aktion, (int) $watt);
    $z[] = '';
    /* O8 (Durchgang 29.09.2026): "laden 0 W" und "entladen 0 W" gibt der
     * Dienst als Automatik weiter (bm_befehl_ausfuehren(), 0 Watt heisst Regie
     * zurueckgeben). Bis 0.9.29 zeigte der Trockenlauf hier die Schritte von
     * "laden" mit 0 W - eine Schrittfolge, die nie gefahren wird. Die
     * Ruecknahme haengt an keiner Freigabe (C3), deshalb keine Sperren. */
    $null_automatik = ($aktion === 'laden' || $aktion === 'entladen') && (int) $watt === 0;
    if ($null_automatik) {
        $z[] = bm_t('TROCKEN.NULL_AUTOMATIK');
        $z[] = '';
    }
    if (!$null_automatik) {
    $z[] = bm_t('TROCKEN.SPERREN');
    $z[] = '  ' . (!empty($cfg['steuerung_ein']) ? '[OK]  ' : '[HALT]') . ' '
         . bm_t('TROCKEN.S_GLOBAL');
    $z[] = '  ' . (!empty($g['schreiben']) ? '[OK]  ' : '[HALT]') . ' '
         . bm_t('TROCKEN.S_GERAET');
    $grenze = ($aktion === 'laden') ? (int) $g['max_laden'] : (int) $g['max_entladen'];
    $z[] = '  ' . (($grenze > 0 && $watt > $grenze) ? '[HALT]' : '[OK]  ') . ' '
         . sprintf(bm_t('TROCKEN.S_GRENZE'), $grenze > 0 ? $grenze : 0);
    $werte = bm_werte();
    $soc = isset($werte[(int) $nr]['SOC']) ? $werte[(int) $nr]['SOC'] : null;
    if ($soc !== null) {
        $sperrt = ($aktion === 'laden' && $soc >= (int) $cfg['soc_max'])
               || ($aktion === 'entladen' && $soc <= (int) $cfg['soc_min']);
        $z[] = '  ' . ($sperrt ? '[HALT]' : '[OK]  ') . ' '
             . sprintf(bm_t('TROCKEN.S_FENSTER'), $soc, (int) $cfg['soc_min'], (int) $cfg['soc_max']);
    } else {
        $z[] = '  [?]   ' . bm_t('TROCKEN.S_FENSTER_UNBEKANNT');
    }
    }
    if ($g['transport'] === 'pylontech_rs485') {
        $z[] = '  [HALT] ' . bm_t('DIENST.STEUERUNG_SERIELL');
    }
    $z[] = '';
    /* 0.9.43 (BM-1): gesperrtes Profil - es gibt keine Schritte zu zeigen. */
    if (!empty($pr['steuerung_gesperrt'])) {
        $z[] = sprintf(bm_t('DIENST.STEUERUNG_GESPERRT'), $pr['name']);
        return array(0, implode("\n", $z));
    }
    $st = isset($pr['steuerung']) && is_array($pr['steuerung']) ? $pr['steuerung'] : array();
    $wirk = $null_automatik ? 'automatik' : $aktion;
    $wwatt = (int) $watt;
    if ($aktion === 'sperren' && !isset($st['sperren']['schritte'])) {
        $wirk = 'entladen';
        $wwatt = 0;
        $z[] = bm_t('TROCKEN.SPERREN_ERSATZ');
    }
    if (!isset($st[$wirk]['schritte']) || !is_array($st[$wirk]['schritte'])) {
        $z[] = sprintf(bm_t('DIENST.STEUERUNG_UNBEKANNT'), $aktion, $pr['name']);
        return array(0, implode("
", $z));
    }
    $z[] = sprintf(bm_t('TROCKEN.SCHRITTE'), count($st[$wirk]['schritte']));
    $n = 0;
    foreach ($st[$wirk]['schritte'] as $schritt) {
        $n++;
        $w = ($schritt['wert'] === '@watt') ? $wwatt : (int) $schritt['wert'];
        $typ = isset($schritt['typ']) ? $schritt['typ'] : 'u16';
        if ($typ === 'u32' || $typ === 's32') {
            $z[] = sprintf('  %d. FC 16  Register %5d (0x%04X)  %s = %d  ->  0x%04X 0x%04X',
                $n, (int) $schritt['reg'], (int) $schritt['reg'], $typ, $w,
                ($w >> 16) & 0xFFFF, $w & 0xFFFF);
        } else {
            $z[] = sprintf('  %d. FC 6   Register %5d (0x%04X)  %s = %d  ->  0x%04X',
                $n, (int) $schritt['reg'], (int) $schritt['reg'], $typ, $w, $w & 0xFFFF);
        }
    }
    $z[] = '';
    $z[] = bm_t('TROCKEN.FUSS');
    if (isset($pr['steuerung_stand']) && $pr['steuerung_stand'] !== 'dokumentiert') {
        $z[] = bm_t('TROCKEN.UNGEPRUEFT');
    }
    return array(1, implode("
", $z));
}

/**
 * Den eigenen Endpunkt WIRKLICH aufrufen.
 *
 * Alle uebrigen Pruefungen sehen sich Dateien an. Diese eine spricht die
 * Stelle an, die spaeter der Miniserver anspricht - und nur sie findet die
 * Fehlerklasse, bei der html/ und htmlauth/ installiert in getrennten
 * Baeumen liegen. Der Endpunkt gibt dann HTTP 500 aus, und niemand merkt es,
 * weil ihn sonst nur der Miniserver aufruft und der kein Protokoll liest.
 *
 * Rueckgabe: array(stand, code, text, url).
 *   stand  1 = geantwortet und plausibel
 *          0 = geantwortet, aber falsch
 *         -1 = NICHT FESTSTELLBAR (weder curl noch allow_url_fopen)
 *
 * Der dritte Ausgang ist Pflicht: 'ich kann es nicht messen' darf nicht wie
 * 'es ist in Ordnung' aussehen.
 */
function bm_selbsttest_endpunkt($aktion = 'status')
{
    $p = bm_paths();
    $url = 'http://' . bm_webhost_lokal() . '/plugins/' . $p['plugin'] . '/index.php?token='
         . rawurlencode(bm_token()) . '&aktion=' . rawurlencode($aktion);
    list($code, $text, $fehler) = bm_http_lokal_holen($url);
    if ($code === -1) {
        return array(-1, 0, bm_t('TEST.A_EP_NICHT_MESSBAR'), $url);
    }
    if ($code === 0) {
        return array(-1, 0, $fehler !== '' ? $fehler : bm_t('TEST.A_EP_KEINE_ANTWORT'), $url);
    }
    $erste = trim(strtok($text, "\n"));
    $gut = ($code === 200) && (strpos($erste, 'BMS;') === 0 || strpos($erste, 'LISTE;') === 0
                               || strpos($erste, 'SUMME;') === 0);
    /* Seit B51 antwortet der Endpunkt ohne Daten mit 503 und nennt den Grund.
     * Das ist die vorgesehene Antwort, keine falsche - sonst stuende auf jeder
     * Anlage ohne eingerichteten Speicher hier ein Kreuz. Gruppe 31: ebenso 403
     * ENDPUNKT_AUS, wenn der Lesezweig abgeschaltet ist (endpunkt_ein = 0). */
    if (!$gut && $code === 503 && strpos($erste, ';GRUND=') !== false
        && (strpos($erste, 'BMS;') === 0 || strpos($erste, 'SUMME;') === 0)) {
        $gut = true;
    }
    if (!$gut && $code === 403 && $erste === 'BMS;OK=0;GRUND=ENDPUNKT_AUS') {
        $gut = true;
    }
    return array($gut ? 1 : 0, $code, $erste !== '' ? $erste : bm_t('TEST.A_EP_LEER'), $url);
}

/**
 * Ein GET an den eigenen Webserver (seit 0.9.60 eine Stelle fuer den Endpunkt und die Speicheransicht).
 * Rueckgabe array(code, text, fehler): code -1 = nicht messbar (weder curl noch allow_url_fopen), 0 = keine Antwort.
 */
function bm_http_lokal_holen($url, $zeit = 8)
{
    $text = '';
    $code = 0;
    $zeit = max(1, (int) $zeit);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $zeit);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(4, $zeit));
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        $text = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fehler = curl_error($ch);
        // C11: curl_close() tut seit PHP 8.0 nichts mehr und ist in 8.5
        // verfallen; nur noch unter 7.x rufen.
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        return array($code, $text, (string) $fehler);
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(array('http' => array('timeout' => $zeit,
            'ignore_errors' => true, 'follow_location' => 0)));
        $text = (string) @file_get_contents($url, false, $ctx);
        $code = 0;
        /* C11: die vordefinierte Variable der Antwortkopfzeilen ist in PHP 8.5
         * verfallen (php8.5 -l meldete es fuer diese Stelle). Ab 8.4 gibt es
         * http_get_last_response_headers(); darunter wird die Variable ueber
         * get_defined_vars() gelesen, ohne ihren Namen im Quelltext zu
         * nennen. Ausgewertet wird wie bisher die erste Zeile. */
        $bm_kopf = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : (isset(get_defined_vars()['http_response_header'])
               ? get_defined_vars()['http_response_header'] : null);
        if (is_array($bm_kopf) && isset($bm_kopf[0])
            && preg_match('#HTTP/\S+\s+(\d{3})#', (string) $bm_kopf[0], $m)) {
            $code = (int) $m[1];
        }
        return array($code, $text, '');
    }
    return array(-1, '', '');
}

/**
 * 0.9.60: Das Ansichtstoken fuer die Oberflaeche. Fehlt der Schluessel in der Datei, entsteht es hier einmal unter
 * derselben Sperre wie das Aktionstoken (bm_config_speichern() wuerfelt es); steht er dort, auch leer, bleibt er.
 */
function bm_ansicht_token()
{
    $cfg = bm_config();
    $roh = bm_lade_roh();
    if (!bm_nur_lesen() && is_array($roh) && !array_key_exists('ansicht_token', $roh)) {
        $p = bm_paths();
        $fp = @fopen($p['datadir'] . '/token.lock', 'c+');
        if ($fp !== false) {
            if (@flock($fp, LOCK_EX)) {
                $roh = bm_lade_roh();
                if (is_array($roh) && !array_key_exists('ansicht_token', $roh)) {
                    bm_config_speichern(bm_config());
                }
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
        $cfg = bm_config();
    }
    return (isset($cfg['ansicht_token']) && is_string($cfg['ansicht_token'])) ? $cfg['ansicht_token'] : '';
}

/** 0.9.60: Ist die Speicheransicht ohne Anmeldung eingeschaltet? Nur 1 oder "1" (geschlossen). */
function bm_ansicht_an(array $cfg)
{
    return isset($cfg['ansicht_ein']) && ($cfg['ansicht_ein'] === 1 || $cfg['ansicht_ein'] === '1');
}

/**
 * 0.9.60: Selbstpruefung der Speicheransicht ohne Anmeldung ueber HTTP am eigenen Geraet. Rueckgabe
 * array(stand, text): stand 1 = mit Token 200 samt Kennung, ohne Token 403, kein Token im Rumpf; 0 = falsch;
 * -1 = nicht feststellbar. Der zweite Abruf nur, wenn der erste eine Antwort bekam.
 */
function bm_selbsttest_ansicht($token)
{
    $p = bm_paths();
    $basis = 'http://' . bm_webhost_lokal() . '/plugins/' . $p['plugin'] . '/ansicht.php';
    list($c1, $t1, $f1) = bm_http_lokal_holen($basis . '?token=' . rawurlencode($token) . '&aktualisieren=0', 3);
    if ($c1 <= 0) {
        return array(-1, $c1 === -1 ? bm_t('TEST.A_EP_NICHT_MESSBAR') : ($f1 !== '' ? $f1 : bm_t('TEST.A_EP_KEINE_ANTWORT')));
    }
    list($c2, $t2) = bm_http_lokal_holen($basis, 3);
    $cfg = bm_config();
    $verraet = false;
    foreach (array($token, is_string($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '') as $g) {
        if ($g !== '' && (strpos($t1, $g) !== false || strpos($t2, $g) !== false)) {
            $verraet = true;
        }
    }
    $kennung = strpos($t1, 'data-bm-ansicht="1"') !== false;
    $gut = ($c1 === 200 && $kennung && $c2 === 403 && !$verraet);
    return array($gut ? 1 : 0, sprintf(bm_t('ANSICHTSEITE.T_ERGEBNIS'), $c1,
        bm_t($kennung ? 'ALLG.JA' : 'ALLG.NEIN'), $c2, bm_t($verraet ? 'ALLG.JA' : 'ALLG.NEIN')));
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem Original. Wortgleich uebernommen aus
 * LoxBerry-Plugin-APC-UPS-1.0.0 (ap_xml_virtual_in_http) - nicht neu
 * geschrieben, weil die Fassung dort geprueft ist.
 *
 * Maskieren ist Pflicht: ein Anfuehrungszeichen im Geraetenamen zerlegt sonst
 * die Datei, und Loxone Config meldet dazu nichts Brauchbares.
 * ================================================================== */

function bm_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function bm_xml_virtual_in_http($kopf, $cmds)
{
    /* O11 (Durchgang 29.09.2026): Form der Weissware-Ausfuhr
     * (XML_Vorlagen_0.9.10/VI_weissware_*.xml, aus Loxone Config exportiert):
     * HintText an Wurzel und Befehl, <Info templateType="2">, Unit je Befehl.
     * Regeln/07: "Unit ist Pflicht". Signed, Skalierung und Grenzen bleiben,
     * wie sie waren. */
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . bm_x($kopf['title']) . '" ';
    $o .= 'Comment="' . bm_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . bm_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . bm_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . bm_x($c['title']) . '" ';
        $o .= 'Comment="' . bm_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . bm_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="true" ';
        $o .= 'Analog="true" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="100" ';
        $o .= 'DestValHigh="100" ';
        $o .= 'DefVal="0" ';
        // Grenzen realistisch, nicht pauschal +/-2147483647: Loxone zieht
        // daraus die Reglergrenzen und die Plausibilitaetspruefung.
        $o .= 'MinVal="' . bm_x(isset($c['min']) ? $c['min'] : '-2147483647') . '" ';
        $o .= 'MaxVal="' . bm_x(isset($c['max']) ? $c['max'] : '2147483647') . '" ';
        $o .= 'Unit="' . bm_x(isset($c['unit']) ? $c['unit'] : '<v.1>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * O11: ein Kommentar fuer Loxone Config - hoechstens 40 Zeichen (Bauliste
 * 0.9.30, Hausstandard; nicht selbst gemessen). Gekuerzt wird an einer
 * Wortgrenze; die ganze Bedeutung steht im Reiter "Einbindung in Loxone".
 */
function bm_vorlage_kommentar($text, $hoechstens = 40)
{
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    if (function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') <= $hoechstens : strlen($text) <= $hoechstens) {
        return $text;
    }
    $kurz = function_exists('mb_substr') ? mb_substr($text, 0, $hoechstens, 'UTF-8') : substr($text, 0, $hoechstens);
    $leer = strrpos($kurz, ' ');
    return rtrim($leer !== false && $leer > 10 ? substr($kurz, 0, $leer) : $kurz, " ,.;:-");
}

/**
 * Virtueller Ausgang.
 *
 * O11 (Durchgang 29.09.2026): Form der Weissware-Ausfuhr
 * (XML_Vorlagen_0.9.10/VQ_weissware_*.xml, aus Loxone Config exportiert):
 * HintText, CmdInit, <Info templateType="3">, je Befehl CmdOnMethod und
 * CmdOffMethod (GET), Repeat und RepeatRate. Bis 0.9.29 fehlten die Methoden
 * mit der Begruendung, in den UDP-Mustern kaemen sie nicht vor - fuer einen
 * HTTP-Ausgang liegt mit der Weissware-Ausfuhr jetzt ein Muster vor.
 * CloseAfterSend und Analog bleiben, wie sie waren.
 */
function bm_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . bm_x($kopf['title']) . '" ';
    $o .= 'Comment="' . bm_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . bm_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'CmdInit="" ';
    $o .= 'CloseAfterSend="true" ';
    $o .= 'CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . bm_x($c['title']) . '" ';
        $o .= 'Comment="' . bm_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        // Der Wertplatzhalter in einem Analogbefehl heisst <v.0>. Er wandert
        // maskiert ins Attribut - genau wie im geprueften Govee-Muster, wo aus
        // <v.0> ein &lt;v.0&gt; wird.
        $o .= 'CmdOnMethod="GET" ';
        $o .= 'CmdOn="' . bm_x(isset($c['on']) ? $c['on'] : '') . '" ';
        $o .= 'CmdOffMethod="GET" ';
        $o .= 'CmdOff="' . bm_x(isset($c['off']) ? $c['off'] : '') . '" ';
        $o .= 'Analog="' . (empty($c['analog']) ? 'false' : 'true') . '" ';
        $o .= 'Repeat="0" ';
        $o .= 'RepeatRate="0" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/**
 * Beruht die Feldauswahl fuer diesen Speicher auf einer MESSUNG?
 *
 * false heisst: das Geraet hat noch nie erfolgreich geantwortet. Dann laesst
 * sich nur aufzaehlen, was das Profil erklaert - und das ist bei den Profilen,
 * deren Werte der Code bildet (Pylontech), gar nichts. In diesem Fall wird
 * bewusst ALLES ausgeliefert und der Anwender darauf hingewiesen, die Vorlage
 * nach dem ersten erfolgreichen Abruf erneut zu holen.
 */
function bm_felder_gemessen($nummer)
{
    $werte = bm_werte();
    $nummer = (int) $nummer;
    return (isset($werte[$nummer]) && !empty($werte[$nummer]['ok'])) ? true : false;
}

/**
 * Welche Messgroessen dieser Speicher tatsaechlich liefert.
 *
 * Bis 0.9.6 legte die Importdatei fuer Loxone ALLE 21 Messgroessen als
 * virtuelle Eingaenge an - auch die, die kein Profil und kein Codepfad je
 * fuellt. Ausgezaehlt ueber alle eingebauten Profile waren das WARNUNG,
 * LADENMAX und ENTLMAX; bei einem Huawei-Speicher standen sogar 15 von 19
 * Eingaengen dauerhaft leer. Loxone traegt fuer einen virtuellen Eingang ohne
 * Wert die DefVal 0 ein - und eine 0 sieht aus wie ein Messwert. Genau die
 * stille Falschaussage, die dieses Plugin sonst ueberall vermeidet, indem es
 * einen Strich statt einer 0 sendet.
 *
 * Gebildet wird die Menge aus ZWEI Quellen, und das mit Absicht:
 *
 *   - was das Profil an Registern erklaert (felder, rechnung),
 *   - was in der letzten erfolgreichen Messung wirklich einen Wert trug.
 *
 * Die zweite Quelle ist noetig, weil etliche Groessen kein Profil erklaert,
 * sondern der Code bildet: saemtliche Pylontech-Werte, die aus den Moduldaten
 * abgeleitete Zelldrift, Zell- und Modulzahl, der aus der Nennkapazitaet
 * gerechnete Gesundheitszustand.
 *
 * Eine von Hand gepflegte Liste waere eine dritte Stelle, die mit dem Code
 * auseinanderlaeuft. Deshalb wird gemessen statt erklaert.
 *
 * ALTER und OK sind immer dabei - die bildet der Endpunkt selbst.
 */
function bm_felder_geliefert($nummer)
{
    $felder = bm_status_felder();
    $nummer = (int) $nummer;
    if (!bm_felder_gemessen($nummer)) {
        return $felder;
    }
    $hat = array('ALTER' => 1, 'OK' => 1);
    $g = bm_geraet($nummer);
    $pr = ($g !== null) ? bm_profil($g['profil']) : null;
    if ($pr !== null) {
        foreach (array('felder', 'rechnung') as $abschnitt) {
            $teil = isset($pr[$abschnitt]) && is_array($pr[$abschnitt])
                ? $pr[$abschnitt] : array();
            foreach ($teil as $feld => $unbenutzt) {
                if (isset($felder[$feld])) {
                    $hat[$feld] = 1;
                }
            }
        }
    }
    $werte = bm_werte();
    foreach ($felder as $feld => $unbenutzt) {
        if (isset($werte[$nummer][$feld]) && $werte[$nummer][$feld] !== null) {
            $hat[$feld] = 1;
        }
    }
    // Die Reihenfolge aus bm_status_felder() bleibt massgeblich - siehe den
    // Hinweis zur Suchreihenfolge in webfrontend/html/index.php.
    $aus = array();
    foreach ($felder as $feld => $info) {
        if (isset($hat[$feld])) {
            $aus[$feld] = $info;
        }
    }
    return $aus;
}

/**
 * Der Suchtext einer Befehlserkennung - die EINE Quelle.
 *
 * Loxone nimmt bei einem virtuellen HTTP-Eingang die ERSTE Fundstelle des
 * Suchtextes in der Zeile. Ohne fuehrendes Trennzeichen trifft \iKM=\i\v
 * deshalb auch INSPKM= - genau das ist am 20.08.2026 an Volkswagen ID und
 * Skoda Connect aufgetreten: der Kilometerstand las die Inspektionsvorgabe,
 * 15000 statt 48210. Beide Zahlen sehen aus wie ein Kilometerstand, und der
 * Fehler meldet sich nie.
 *
 * In diesem Plugin gibt es dasselbe Paar: ALTER ist Endstueck von SOLLALTER.
 * Bisher hat allein die REIHENFOLGE in der Statuszeile gerettet, dass der
 * Baustein den richtigen Wert bekam - ALTER steht vor SOLLALTER. Das ist eine
 * Zusicherung, die beim naechsten neuen Feld unbemerkt faellt.
 *
 * Mit dem Semikolon davor ist die Frage strukturell erledigt: jedes Feld der
 * Statuszeile steht hinter einem ';', denn die Zeile beginnt mit 'BMS;' und
 * trennt mit ';'. Bestehende Loxone-Projekte laufen unveraendert weiter - die
 * ausgegebene Zeile aendert sich nicht, nur der empfohlene Suchtext.
 */
function bm_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/**
 * Titel der Vorlage fuer Speicher $nummer: "BMS <n> <Name>" (ohne eingerichteten Speicher
 * "BMS <n> Speicher <n>"), mit $steuerung der des virtuellen Ausgangs ("... Steuerung").
 *
 * Welle Bild 9 VOLL (0.9.36): bis 0.9.35 standen dieselben Ausdruecke fest in
 * bm_vorlage_eingaenge() und bm_vorlage_ausgang(). Die Baustein-Listen im Reiter
 * "Einbindung in Loxone" nennen den Titel im Typ - aus derselben Quelle wie die Vorlage.
 */
function bm_vorlage_titel($nummer = 1, $steuerung = false)
{
    $g = bm_geraet($nummer);
    $bez = $g !== null ? $g['name'] : sprintf(bm_t('ALLG.SPEICHER_NAME'), (int) $nummer);
    return 'BMS ' . (int) $nummer . ' ' . $bez . ($steuerung ? ' ' . bm_t('VORLAGE.VQ_STEUERUNG') : '');
}

/** Titel eines Befehls der Eingangsvorlage: BMS_<n>_<FELD> (Welle Bild 9 VOLL, wie oben). */
function bm_vorlage_eingang_titel($nummer, $feld)
{
    return 'BMS_' . (int) $nummer . '_' . $feld;
}

/** Vorlage der virtuellen Eingaenge. Rueckgabe: array(name, inhalt) */
function bm_vorlage_eingaenge($nummer = 1)
{
    $p = bm_paths();
    $host = bm_hostname();
    $token = bm_token();
    $cmds = array();
    $bm_vg = bm_geraet($nummer);
    $bm_vpr = ($bm_vg !== null) ? bm_profil($bm_vg['profil']) : null;
    foreach (bm_felder_geliefert($nummer) as $feld => $info) {
        // Der Text laeuft gleich durch bm_x() und wuerde dort ein zweites Mal
        // maskiert. Deshalb erst Auszeichnung entfernen und Entitaeten
        // aufloesen - sonst stuende in Loxone Config wortwoertlich 'l&auml;dt'.
        // O11: hoechstens 40 Zeichen, die Einheit steht in Unit.
        $bedeutung = trim(strip_tags(html_entity_decode(bm_t($info[1]), ENT_QUOTES, 'UTF-8')));
        /* 0.9.48: ein Feld mit eigenem Stand "unbestaetigt" traegt den Vermerk auch im Kommentar des Eingangs -
         * innerhalb der 40 Zeichen, der Vermerk wird nicht abgeschnitten. Seit 0.9.50 gibt es auch 'gemessen'
         * (bei BYD EGELADEN und EENTLADEN); der Vermerk haengt deshalb an 'unbestaetigt', nicht an "nicht
         * dokumentiert" - fuer die Staende bis 0.9.49 ist das dasselbe. */
        if ($bm_vpr !== null && isset($bm_vpr['felder'][$feld]) && bm_feld_stand($bm_vpr, $feld) === 'unbestaetigt') {
            $bm_vm = '(' . bm_t('EINST.STAND_UNBESTAETIGT') . ')';
            $bm_vl = function_exists('mb_strlen') ? mb_strlen($bm_vm, 'UTF-8') : strlen($bm_vm);
            $bedeutung = bm_vorlage_kommentar($bedeutung, 39 - $bm_vl) . ' ' . $bm_vm;
        }
        $cmds[] = array(
            'title'   => bm_vorlage_eingang_titel($nummer, $feld),
            'comment' => bm_vorlage_kommentar($bedeutung),
            'check'   => bm_check($feld),
            'min'     => (string) $info[2],
            'max'     => (string) $info[3],
            'unit'    => '<v.1>' . ($info[0] !== '' ? ' ' . $info[0] : ''),
        );
    }
    /* Der Zwangszustand gehoert in die Importdatei.
     *
     * Der Endpunkt sendet SOLL, SOLLALTER und SOLLART seit jeher mit der
     * Begruendung, Loxone muesse wissen, ob ein Zwang laeuft - in die Vorlage
     * kamen sie bis 0.9.6 nicht, weil die Schleife nur ueber
     * bm_status_felder() lief. Wer die Vorlage benutzte, hatte den
     * Zwangszustand also gerade nicht.
     *
     * SOLL selbst bleibt draussen: das ist ein Text ('laden:500') und taugt
     * nicht als Analogwert. Dafuer gibt es SOLLART als Zahl.
     *
     * Beide stehen am ENDE der Statuszeile. Neue Felder werden immer hinten
     * angehaengt - das bleibt so, weil bestehende Projekte sonst an anderer
     * Stelle suchen muessten.
     *
     * Bis 0.9.10 war die Reihenfolge darueber hinaus die einzige Rettung:
     * \iALTER=\i\v steckt auch in SOLLALTER=, und nur weil ALTER vorher
     * steht, fand der Baustein den richtigen Wert. Seit bm_check() das
     * Trennzeichen setzt, traegt die Reihenfolge diese Last nicht mehr. */
    $cmds[] = array(
        'title'   => bm_vorlage_eingang_titel($nummer, 'SOLLART'),
        'comment' => bm_vorlage_kommentar(strip_tags(html_entity_decode(bm_t('BM_FELD.SOLLART'),
                          ENT_QUOTES, 'UTF-8'))),
        'check'   => bm_check('SOLLART'),
        'min'     => '0',
        // O3: 4 = unvollstaendig (bm_sollart()); bis 0.9.29 stand hier 3,
        // und Loxone kappte die 4 auf 3 = "gesperrt".
        'max'     => '4',
        'unit'    => '<v>',
    );
    $cmds[] = array(
        'title'   => bm_vorlage_eingang_titel($nummer, 'SOLLALTER'),
        'comment' => bm_vorlage_kommentar(strip_tags(html_entity_decode(bm_t('BM_FELD.SOLLALTER'),
                          ENT_QUOTES, 'UTF-8'))),
        'check'   => bm_check('SOLLALTER'),
        'min'     => '-1',
        'max'     => '86400',
        'unit'    => '<v> s',
    );
    /* 0.9.48 (Issue #1/#4): je Turm vier Eingaenge, nur bei zwei und mehr Tuermen - in derselben Reihenfolge
     * wie hinten in der Statuszeile. Aus den Einstellungen, nicht aus der Messung: die Felder stehen in der
     * Zeile, sobald "Anzahl Tuerme" gespeichert ist (ein Strich, solange kein Wert da ist). */
    foreach (bm_turm_felder_geraet($nummer) as $feld => $info) {
        $bm_tb = sprintf(trim(strip_tags(html_entity_decode(bm_t($info[1]), ENT_QUOTES, 'UTF-8'))), (int) $info[4]);
        /* 0.9.50 (Issue #5): die Energie je Turm traegt den Stand "ungeprueft" im Kommentar wie ein unbestaetigtes
         * Feld oben; die Turmfelder von 0.9.48 haben keinen eigenen Stand und bleiben, wie sie waren. */
        if (bm_turm_feld_stand($bm_vpr, $info[5]) === 'unbestaetigt') {
            $bm_vm = '(' . bm_t('EINST.STAND_UNBESTAETIGT') . ')';
            $bm_vl = function_exists('mb_strlen') ? mb_strlen($bm_vm, 'UTF-8') : strlen($bm_vm);
            $bm_tb = bm_vorlage_kommentar($bm_tb, 39 - $bm_vl) . ' ' . $bm_vm;
        }
        $cmds[] = array(
            'title'   => bm_vorlage_eingang_titel($nummer, $feld),
            'comment' => bm_vorlage_kommentar($bm_tb),
            'check'   => bm_check($feld),
            'min'     => (string) $info[2],
            'max'     => (string) $info[3],
            // SOC wie 0.9.48 mit einer Nachkommastelle; die Energie je Turm wie EGELADEN/EENTLADEN (0.9.50)
            'unit'    => in_array($info[5], array('soc', 'egeladen', 'eentladen'), true) ? '<v.1>' . ' ' . $info[0]
                         : ('<v>' . ($info[0] !== '' ? ' ' . $info[0] : '')),
        );
    }
    $adresse = 'http://' . $host . '/plugins/' . $p['plugin']
             . '/index.php?token=' . $token . '&aktion=status&geraet=' . (int) $nummer;
    return array(
        'VI_BMS_' . (int) $nummer . '.xml',
        bm_xml_virtual_in_http(array(
            'title'   => bm_vorlage_titel($nummer),
            'address' => $adresse,
            'polling' => '60',
            'comment' => sprintf(bm_t('VORLAGE.KOPF'), date('Y-m-d')),
        ), $cmds),
    );
}

/** Vorlage des virtuellen Ausgangs (Lade- und Entladezwang). */
function bm_vorlage_ausgang($nummer = 1)
{
    $p = bm_paths();
    $host = bm_hostname();
    $token = bm_token();
    $basis = '/plugins/' . $p['plugin'] . '/index.php?token=' . $token;
    $n = (int) $nummer;
    /* O11: Titel und Kommentare aus der Sprachdatei - bis 0.9.29 stand hier
     * fest Deutsch, auch in der englischen Vorlage. Kommentare hoechstens
     * 40 Zeichen; der ganze Satz steht im Reiter "Einbindung in Loxone".
     * Energie-1 C1: jede Adresse traegt von=loxone, damit die Schreiber-Wache
     * den Miniserver von anderen Schreibern unterscheidet. Wer die Vorlage
     * nicht neu einliest, erscheint dort als "ohne Kennung" - kein Fehler. */
    $cmds = array(
        array('title' => bm_t('VORLAGE.VQ_LADEN_T'), 'analog' => 1,
              'comment' => bm_vorlage_kommentar(bm_t('VORLAGE.VQ_WATT_K')),
              'on' => $basis . '&aktion=laden&geraet=' . $n . '&watt=<v.0>&von=loxone', 'off' => ''),
        array('title' => bm_t('VORLAGE.VQ_ENTLADEN_T'), 'analog' => 1,
              'comment' => bm_vorlage_kommentar(bm_t('VORLAGE.VQ_WATT_K')),
              'on' => $basis . '&aktion=entladen&geraet=' . $n . '&watt=<v.0>&von=loxone', 'off' => ''),
        array('title' => bm_t('VORLAGE.VQ_AUTO_T'), 'analog' => 0,
              'comment' => bm_vorlage_kommentar(bm_t('VORLAGE.VQ_AUTO_K')),
              'on' => $basis . '&aktion=automatik&geraet=' . $n . '&von=loxone', 'off' => ''),
        array('title' => bm_t('VORLAGE.VQ_LEBEN_T'), 'analog' => 0,
              'comment' => bm_vorlage_kommentar(bm_t('VORLAGE.VQ_LEBEN_K')),
              'on' => $basis . '&aktion=lebenszeichen&geraet=' . $n . '&von=loxone', 'off' => ''),
    );
    return array(
        'VQ_BMS_' . $n . '.xml',
        bm_xml_virtual_out(array(
            'title'   => bm_vorlage_titel($n, true),
            'address' => 'http://' . $host,
            'comment' => sprintf(bm_t('VORLAGE.KOPF'), date('Y-m-d')),
        ), $cmds),
    );
}

/**
 * Der Rechnername, unter dem der Miniserver den LoxBerry erreicht.
 *
 * gethostname() liefert nicht zwingend den richtigen - deshalb wird die
 * Adresse in der Oberflaeche ausdruecklich als Vorschlag bezeichnet.
 */
function bm_hostname()
{
    if (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '') {
        return preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST']);
    }
    $h = gethostname();
    return $h ? $h : 'loxberry';
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini immer
 * vollstaendig sein.
 *
 * Die Funktion setzt kein bm_paths() voraus, damit derselbe Block in jedes
 * Plugin passt. Der Pfad wird zweistufig gesucht:
 *   installiert: <home>/templates/plugins/<ordner>/lang
 *   Archiv:      <pluginwurzel>/templates/lang
 * ================================================================== */

function bm_sprache($bm_fest = null)
{
    static $bm_gesetzt = null;
    if ($bm_fest === 'de' || $bm_fest === 'en') {
        $bm_gesetzt = $bm_fest;
    }
    if ($bm_gesetzt !== null) {
        return $bm_gesetzt;
    }
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

function bm_t($schluessel, $bm_sp = null)
{
    static $bm_alle = array();
    static $bm_erste = null;
    if ($bm_sp !== 'de' && $bm_sp !== 'en') {
        if ($bm_erste === null) {
            $bm_erste = bm_sprache();
        }
        $bm_sp = $bm_erste;
    }
    $texte = isset($bm_alle[$bm_sp]) ? $bm_alle[$bm_sp] : null;
    if ($texte === null) {
        /* Installiert die Sprachdateien der Anlage, sonst NUR die eigenen.
         * Bis 0.9.27 wurde der Installationspfad auch ohne Wurzel gebildet und
         * abgefragt - aus einem ausgepackten Archiv also
         * /templates/plugins/html/lang ab der Laufwerkswurzel, dahinter der
         * feste Standardort /home/loxberry/loxberry; lag dort etwas, zeigte
         * die Oberflaeche fremde Texte (in WSL gemessen,
         * Pruefung-BatterieBMS-0.9.28, Fall T1; Bauart ZendureSolarFlow 0.9.26,
         * zd_t()). */
        $bm_tp = bm_paths();
        $pfad = '';
        if ($bm_tp['home'] !== ''
            && is_dir($bm_tp['home'] . '/templates/plugins/' . $bm_tp['plugin'] . '/lang')) {
            $pfad = $bm_tp['home'] . '/templates/plugins/' . $bm_tp['plugin'] . '/lang';
        }
        if ($pfad === '') {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . $bm_sp . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        // INI_SCANNER_RAW liefert die Werte samt der Anfuehrungszeichen
        // zurueck, in die sie in der Datei stehen muessen. Die gehoeren nicht
        // in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
        $bm_alle[$bm_sp] = $texte;
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : $schluessel;
}


/* ==================================================================
 * WACHPOSTEN GEGEN FREMDE FORMULARE
 * ==================================================================
 *
 * htmlauth/ schuetzt gegen den UNANGEMELDETEN Aufruf. Es schuetzt nicht
 * dagegen, dass der Browser eines angemeldeten Bedieners ein Formular
 * abschickt, das auf einer fremden Seite steht - die Anmeldung schickt er
 * automatisch mit.
 *
 * Gemessen an Schwesterlinien (Skoda Connect 0.9.12, Midea 4.2.12, beide
 * am 27.08.2026): ein einziger fremder POST genuegte, um das Aktionstoken
 * neu zu wuerfeln. Danach beantwortet der Endpunkt jeden Virtuellen Eingang
 * mit 403 - und ein Virtueller Eingang wertet die Antwort NICHT aus. Der
 * Ausfall bleibt still.
 *
 * Der leere Fall wird eigens abgefangen: hash_equals('', '') ist in PHP
 * TRUE. Wer das Feld nicht vor dem Vergleich auf leer prueft, hat einen
 * Posten gebaut, den jeder passiert, der das Feld leer laesst.
 *
 * Das Merkmal wird aus $_POST und $_GET gelesen, nie aus $_REQUEST:
 * $_REQUEST enthaelt je nach variables_order auch Cookies.
 * ================================================================== */

function bm_merkwort()
{
    static $wort = null;
    if ($wort !== null) {
        return $wort;
    }
    $pfade = bm_paths();
    $verz  = isset($pfade['datadir']) ? $pfade['datadir'] : '';
    if ($verz === '') {
        return '';
    }
    $datei = $verz . '/formmerkwort';
    if (is_readable($datei)) {
        $roh = trim((string) @file_get_contents($datei));
        if (preg_match('/^[0-9a-f]{32,64}$/', $roh)) {
            $wort = $roh;
            return $wort;
        }
    }
    if (function_exists('random_bytes')) {
        $neu = bin2hex(random_bytes(24));
    } else {
        $neu = substr(hash('sha256', uniqid((string) mt_rand(), true) . microtime(true)), 0, 48);
    }
    if (!is_dir($verz)) {
        @mkdir($verz, 0775, true);
    }
    /* Rechte VOR dem Inhalt: zwischen Anlegen und chmod laege sonst ein
     * Fenster, in dem das Merkwort fuer alle lesbar ist. */
    $tmp = $datei . '.tmp';
    // Leer anlegen, schuetzen, dann fuellen - so, wie der Kommentar darueber
    // es verlangt (B33).
    $fh = @fopen($tmp, 'c');
    if ($fh !== false) {
        fclose($fh);
        @chmod($tmp, 0600);
    }
    // C11: die volle Laenge zaehlt - ein gekuerztes Merkwort galt bis 0.9.29
    // als geschrieben, und der naechste Aufruf wuerfelte ein neues.
    if (@file_put_contents($tmp, $neu) === strlen($neu)) {
        @chmod($tmp, 0600);
        if (@rename($tmp, $datei)) {
            @chmod($datei, 0600);
        } else {
            @unlink($tmp);
        }
    }
    $wort = $neu;
    return $wort;
}

function bm_formtoken()
{
    $grund = bm_merkwort();
    return $grund === '' ? '' : hash_hmac('sha256', 'formular-v1', $grund);
}

/* Das versteckte Feld. Bewusst OHNE den Escape-Helfer des Plugins: der
 * steht bei einigen Linien in index.php und waere von hier aus nicht da.
 * Der Wert ist hexadezimal. */
function bm_fmt()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
         . htmlspecialchars(bm_formtoken(), ENT_QUOTES, 'UTF-8') . '">';
}

/** Rueckgabe: '' wenn die Anfrage durchgelassen wird, sonst der Grund. */
function bm_wachposten()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return '';
    }
    $soll = bm_formtoken();
    $ist = isset($_POST['fmt']) ? $_POST['fmt']
         : (isset($_GET['fmt']) ? $_GET['fmt'] : null);
    if (!is_string($ist) || $ist === '' || $soll === '') {
        return bm_t('WACHE.FEHLT');
    }
    if (!hash_equals($soll, $ist)) {
        return bm_t('WACHE.FALSCH');
    }
    return '';
}

/* ==================================================================
 * Gruppe 31 (0.9.38): Temperaturschutz beim Zwang (Entscheidung 2, Vorrang)
 *
 * Zweite Linie hinter dem BMS: ein Lade- oder Entladezwang wird abgewiesen
 * bzw. zurueckgenommen, wenn die gemessene Zelltemperatur ausserhalb der
 * Grenzen temp_min/temp_max liegt. Bauart marstek_schutz_pruefen() (Marstek
 * Venus E 1.1.27): NUR ein frischer, plausibler Messwert sperrt; ein
 * fehlender, alter oder unplausibler Wert sperrt NICHT und gibt auch nichts
 * frei (er wird nur genannt).
 *   laden    : TMIN < temp_min  -> TEMP_MIN ;  TMAX > temp_max -> TEMP_MAX
 *   entladen : TMAX > temp_max  -> TEMP_MAX   (Entladen bei Kaelte bleibt frei)
 * Fehlt TMIN bzw. TMAX, gilt TBAT (Sungrow und Victron melden teils nur die
 * Pack-Temperatur - ohne Ersatz waere der Schutz dort stumm). sperren und
 * automatik entnehmen bzw. laden nichts zusaetzlich und bleiben aussen vor.
 * Vergleich streng (<, >) wie bm_alarm_geraet(): dieselbe Grenze meldet und
 * sperrt. Kein Haken - der Schutz ist immer an; wer ihn praktisch abschalten
 * will, setzt die Grenzen weit (temp_min -30, temp_max 100).
 * ================================================================== */

/** Eine Temperatur des Abbilds als Zahl - nur, wenn sie im Bereich von bm_status_felder() liegt (0x7FFF ist
 *  3276,7 Grad und kein Messwert, N4). Sonst null. */
function bm_temp_wert(array $e, $feld)
{
    if (!isset($e[$feld]) || !is_numeric($e[$feld])) {
        return null;
    }
    $f = bm_status_felder();
    $v = (float) $e[$feld];
    return ($v < $f[$feld][2] || $v > $f[$feld][3]) ? null : $v;
}

/** Ist der Abbild-Eintrag frisch? ok = 1 und der letzte Erfolg hoechstens bm_ok_grenze() (3 Takte) alt. */
function bm_temp_frisch(array $e, array $cfg, $jetzt = null)
{
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    $ts = isset($e['ok_ts']) ? (int) $e['ok_ts'] : 0;
    return !empty($e['ok']) && $ts > 0 && ($jetzt - $ts) >= 0 && ($jetzt - $ts) <= bm_ok_grenze($cfg);
}

/** Die Temperatur fuer Meldungen: eine Nachkommastelle, ohne ".0". */
function bm_temp_zahl($v)
{
    $t = rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');
    return $t === '-0' ? '0' : $t;
}

/**
 * Das Urteil. Rueckgabe array(code, text, ascii):
 *   code  '' frei | 'TEMP_MIN' | 'TEMP_MAX'
 *   text  bei einer Sperre die Meldung (DIENST.TEMP_ZU_KALT/_WARM, mit Gradzeichen); sonst '' oder der Merker
 *         'TEMP_UNGEPRUEFT' (Wert alt oder Abruf gescheitert) bzw. 'TEMP_UNBEKANNT' (keine Temperatur geliefert)
 *   ascii dieselbe Meldung ohne Gradzeichen fuer die Quittung der Befehlsbruecke (N6: bb_grund_ascii() machte aus
 *         dem Gradzeichen "__")
 */
function bm_temp_schutz($aktion, array $e, array $cfg, $frisch)
{
    if ($aktion !== 'laden' && $aktion !== 'entladen') {
        return array('', '', '');
    }
    if (!$frisch) {
        return array('', 'TEMP_UNGEPRUEFT', '');
    }
    $tmin = bm_temp_wert($e, 'TMIN');
    $tmax = bm_temp_wert($e, 'TMAX');
    $tbat = bm_temp_wert($e, 'TBAT');
    if ($tmin === null) {
        $tmin = $tbat;
    }
    if ($tmax === null) {
        $tmax = $tbat;
    }
    if ($tmax !== null && $tmax > (int) $cfg['temp_max']) {
        return array('TEMP_MAX', sprintf(bm_t('DIENST.TEMP_ZU_WARM'), bm_temp_zahl($tmax), (int) $cfg['temp_max']),
            sprintf(bm_t('DIENST.TEMP_ZU_WARM_ASCII'), bm_temp_zahl($tmax), (int) $cfg['temp_max']));
    }
    if ($aktion === 'laden' && $tmin !== null && $tmin < (int) $cfg['temp_min']) {
        return array('TEMP_MIN', sprintf(bm_t('DIENST.TEMP_ZU_KALT'), bm_temp_zahl($tmin), (int) $cfg['temp_min']),
            sprintf(bm_t('DIENST.TEMP_ZU_KALT_ASCII'), bm_temp_zahl($tmin), (int) $cfg['temp_min']));
    }
    if ($tmin === null && $tmax === null) {
        return array('', 'TEMP_UNBEKANNT', '');
    }
    return array('', '', '');
}

/** Der Wert fuer geraetN/temp_schutz aus dem letzten Durchlauf, fuer die Aktion "laden": 0 frei, 1 TEMP_MIN,
 *  2 TEMP_MAX, -1 ungeprueft (Wert alt, Abruf gescheitert) oder keine Temperatur geliefert. */
function bm_temp_schutz_zahl(array $e, array $cfg)
{
    list($code, $text) = bm_temp_schutz('laden', $e, $cfg, bm_temp_frisch($e, $cfg));
    if ($code === 'TEMP_MIN') {
        return 1;
    }
    if ($code === 'TEMP_MAX') {
        return 2;
    }
    return ($text === '') ? 0 : -1;
}

/* ==================================================================
 * Gruppe 31 (N1, Pflicht): die Warteschlange des Dienstes liegt in einem
 * EIGENEN Ordner data/plugins/<ordner>/auftraege/. Bis 0.9.37 war es
 * befehle/ - genau der Datenordner der Befehlsbruecke 1.0.1 (zustand.json,
 * waechter.json, mosquitto/). bm_warteschlange() nahm JEDE *.json, loeschte
 * sie und beantwortete sie: in der Probe probe_n1_g31 war nach EINEM Durchgang
 * nur noch mosquitto/ da - die Bruecke haette alle 300 ms ihren Zustand und
 * der Waechter seine Neustartbremse verloren (gleicher Befund wie Anker N1).
 * Doppelt gesichert: eigener Ordner UND nur Dateinamen der eigenen Form
 * (bin2hex(random_bytes(8)) = 16 Hexzeichen).
 * ================================================================== */
if (!defined('BM_AUFTRAG_MUSTER')) {
    define('BM_AUFTRAG_MUSTER', '/^[0-9a-f]{16}\.json\z/');
}

function bm_auftraege_ordner()
{
    return bm_paths()['datadir'] . '/auftraege';
}

/** Gehoert diese Datei zur Warteschlange? Nur der Dateiname der eigenen Form. */
function bm_auftrag_datei_gilt($datei)
{
    return preg_match(BM_AUFTRAG_MUSTER, basename((string) $datei)) === 1;
}

/* ==================================================================
 * Gruppe 31 (B4d): die letzten Zeilen einer Datei, ohne sie ganz zu lesen.
 * Bis 0.9.37 lasen der Reiter Logdateien und der Mitschnitt mit file() die
 * GANZE Datei in den Speicher. Jetzt hoechstens die letzten $bytes, ab der
 * ersten vollstaendigen Zeile. Rueckgabe: Zeilen in Dateireihenfolge, ohne
 * Leerzeilen.
 * ================================================================== */
function bm_datei_ende($pfad, $bytes = 262144)
{
    $groesse = @filesize($pfad);
    if ($groesse === false || $groesse <= 0) {
        return array();
    }
    $fh = @fopen($pfad, 'rb');
    if ($fh === false) {
        return array();
    }
    $ab = max(0, $groesse - (int) $bytes);
    if ($ab > 0) {
        fseek($fh, $ab);
    }
    $roh = (string) stream_get_contents($fh);
    fclose($fh);
    if ($ab > 0) {
        $nl = strpos($roh, "\n");
        $roh = ($nl === false) ? '' : (string) substr($roh, $nl + 1);
    }
    $zeilen = array();
    foreach (preg_split('/\r?\n/', $roh) as $z) {
        if ($z !== '') {
            $zeilen[] = $z;
        }
    }
    return $zeilen;
}

/* ==================================================================
 * Schluessel, die eine Sicherung aus einer Vorfassung nicht kennt (Regeln/05
 * Punkt 6; Entscheidung des Hausherrn 14.11.2026 fuer diese Linie). Fehlen sie
 * beim Zurueckspielen, gilt der GELTENDE Wert, nicht der Werkswert, und die
 * Meldung nennt sie ('fehlt' => 'behalten' im Sicherungsmodul). Stehen sie in
 * der Sicherung, gelten sie (das Zurueckspielen soll die Anlage
 * wiederherstellen - auch die eingreifenden Haken).
 *
 * Gemessen 14.11.2026 an bm_vorgaben() aller Fassungen mit Kopf (0.9.30 bis
 * 0.9.51): 0.9.30 kennt 22 Schluessel, 0.9.51 kennt 47. Hinzugekommen sind die
 * Schreiber-Wache (0.9.33), die Schalter und Werte der Gruppe 31 (0.9.38) und
 * die Sprachansagen (0.9.40); deren Vermerke ansage_token_herkunft und
 * ansage_aus_datei kommen nie aus einer Datei. Dazu mqtt_praefix_alt: in 0.9.30
 * neu und in einer Konfiguration aus 0.9.29, die seither niemand gespeichert
 * hat, nicht vorhanden; der Vermerk wirkt nicht auf den Betrieb. Bis 0.9.50
 * fielen die Schreiber-Wache und mqtt_praefix_alt still auf die
 * Werkseinstellung, und die Sprachansagen behielten still den geltenden Wert.
 * Die uebrigen 21 Schluessel hat jede Fassung mit Kopf geschrieben ('pflicht').
 * ================================================================== */
function bm_sicherung_spaete_schluessel()
{
    return array('mqtt_praefix_alt',
        'wache_ein', 'wache_fenster_min', 'wache_lb_melden', 'wache_sperren_ein', 'wache_erlaubt', 'fuehrung',
        'befehle_mqtt_ein', 'endpunkt_ein',
        'spotladen_ein', 'spotladen_geraet', 'spotladen_grenze_ct', 'spotladen_rang', 'spotladen_ziel',
        'spotladen_watt',
        'ausgleich_ein', 'ausgleich_start_mv', 'ausgleich_rueck_mv', 'ausgleich_watt', 'ausgleich_max_min',
        'ausgleich_abstand_tage',
        'tts', 'ansage_regeln', 'ansage_haken',
        'ansicht_ein', 'ansicht_token', 'schaubild');
}

/** Die Haken der 0.9.38 (0/1). */
function bm_haken_g31()
{
    return array('befehle_mqtt_ein', 'endpunkt_ein', 'spotladen_ein', 'ausgleich_ein');
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, E-E2): MQTT-Gateway V2 - Namenstabelle,
 * V2-Hakenliste, Noncached, Lebenszeichen status/*, -1-Regel.
 *
 * Gesendet wird wie bisher ueber den UDP-Eingang des MQTT-Gateways V2
 * (bm_mqtt_senden()). Das Gateway V2 reicht nur Datenpunkte an den
 * Miniserver weiter, die in seiner Hakenliste angehakt sind (Opt-In je
 * Thema); Werte, die sich nicht aendern, kommen nach einem Neustart des
 * Miniservers erst mit der naechsten Aenderung - ausser der Datenpunkt ist
 * "Noncached". Deshalb gehoeren Namenstabelle und Hakenliste ins Plugin.
 * Die Abo-Datei <praefix>/# bleibt der Rueckfall fuer Anlagen auf Gateway V1.
 * ================================================================== */

/** Der Name, unter dem das MQTT-Gateway (V2 wie V1) einen Wert an Loxone gibt: Praefix + "_" + Thema, "/", "%"
 *  und Leerzeichen werden "_" (build_vi_name). EINE Stelle fuer Namenstabelle, Hakenliste und Bausteinliste. */
function bm_gateway_name($praefix, $thema)
{
    return str_replace(array('/', '%', ' '), '_', (string) $praefix . '_' . (string) $thema);
}

/** Die Text-Themen (letzter Namensteil; Fehlwert "-" statt -1). Alles andere ist Zahl. */
function bm_mqtt_textthemen()
{
    return array('alarmtext', 'bmsalarmtext', 'fehlertext', 'sollwert', 'sollquelle', 'mode');
}

/** Ist dieses Thema (ohne Praefix) ein Text? Modul-Zelllisten "modul/M/zellen" sind Text, geraetN/zellen
 *  (die Zellzahl) ist eine Zahl. */
function bm_mqtt_ist_text($thema)
{
    $thema = (string) $thema;
    if (preg_match('#^geraet[0-9]+/modul/[0-9]+/zellen\z#', $thema) || preg_match('#modul/M/zellen\z#', $thema)) {
        return true;
    }
    $teile = explode('/', $thema);
    return in_array(end($teile), bm_mqtt_textthemen(), true);
}

/** Der Fehlwert "keine Aussage" eines Zahlenthemas: Temperaturen -999, sonst -1 (Hausform G16 ff.). */
function bm_mqtt_fehlwert($thema)
{
    $teile = explode('/', (string) $thema);
    return in_array(end($teile), array('tmax', 'tmin', 'tbat'), true) ? -999 : -1;
}

/** Die 16 Haken der V2-Hakenliste fuer das Musterprojekt (Speicher 1, Entwurf 2.7). */
function bm_v2_haken()
{
    return array('status/zaehler', 'status/ok', 'geraetN/ok', 'geraetN/alter', 'geraetN/soc', 'geraetN/soh',
        'geraetN/uzdiff', 'geraetN/tmax', 'geraetN/tmin', 'geraetN/pbat', 'geraetN/zyklen', 'geraetN/restkwh',
        'geraetN/restzeit', 'geraetN/sollart', 'geraetN/fehler', 'geraetN/warnung');
}

/** Datenpunkte, die im Gateway V2 "Noncached" angehakt werden (Hausform "ok Noncached"). */
function bm_v2_noncached()
{
    return array('status/ok', 'geraetN/ok');
}

/** Wo der Wert im Musterprojekt steht (Seiten "BatterieBMS" und "BatterieBMS Spotpreis-Laden"), Speicher 1. */
function bm_mp_stellen()
{
    return array(
        'status/zaehler' => 'BatterieBMS #40', 'geraetN/ok' => 'BatterieBMS #1, Spotpreis-Laden #1',
        'geraetN/alter' => 'BatterieBMS #2', 'geraetN/soc' => 'BatterieBMS #3, Spotpreis-Laden #2',
        'geraetN/soh' => 'BatterieBMS #4', 'geraetN/uzdiff' => 'BatterieBMS #5', 'geraetN/tmax' => 'BatterieBMS #6',
        'geraetN/pbat' => 'BatterieBMS #22', 'geraetN/zyklen' => 'BatterieBMS #23',
        'geraetN/restkwh' => 'BatterieBMS #24', 'geraetN/restzeit' => 'BatterieBMS #25',
        'geraetN/sollart' => 'BatterieBMS #26, Spotpreis-Laden #19', 'geraetN/fehler' => 'BatterieBMS #27',
        'geraetN/warnung' => 'BatterieBMS #28', 'geraetN/tmin' => 'BatterieBMS #29',
    );
}

/** Wertebereich und Fehlwert je Stamm fuer die Namenstabelle (Text, kein HTML). */
function bm_mqtt_bereich($stamm)
{
    if (bm_mqtt_ist_text($stamm)) {
        return bm_t('MQTT.B_TEXT');
    }
    $fest = array(
        'status/zaehler' => '0 … 999', 'status/ok' => '0 / 1', 'ok' => '0 / 1', 'geraetN/ok' => '0 / 1',
        'status/alter' => bm_t('MQTT.B_SEKUNDEN'), 'geraetN/alter' => bm_t('MQTT.B_SEKUNDEN'),
        'status/ts' => bm_t('MQTT.B_UNIX'), 'ts' => bm_t('MQTT.B_UNIX'), 'geraetN/ts' => bm_t('MQTT.B_UNIX'),
        'geraetN/temp_schutz' => '0 / 1 / 2 (-1)', 'geraetN/ausgleich' => '0 / 1 / 2 (-1)',
        'geraetN/spotladen' => '0 / 1 / 2 (-1)', 'geraetN/sollart' => '0 … 4',
    );
    if (isset($fest[$stamm])) {
        return $fest[$stamm];
    }
    $teile = explode('/', $stamm);
    return in_array(end($teile), array('tmax', 'tmin', 'tbat'), true) ? bm_t('MQTT.B_TEMPERATUR') : bm_t('MQTT.B_ZAHL');
}

/**
 * Die Namenstabelle (Entwurf 2.7): je Thema aus bm_mqtt_themen() (EINE Quelle fuer Sendeliste, Reiter,
 * Hakenliste und Bausteinliste) der Gateway-Name, die Bauform (Virtueller Eingang bzw. Texteingang), die
 * Bedeutung, Wertebereich und Fehlwert, ob zurueckbehalten, ob in der V2-Hakenliste des Musterprojekts (16 Haken
 * bei Speicher 1), ob "Noncached" und die Stelle im Musterprojekt. Speicher konkret aus dem Abbild (ohne Abbild
 * Speicher 1 als Muster); Modul- und Zellthemen als Musterzeile ohne Kopierknopf.
 */
function bm_mqtt_namenstabelle($cfg)
{
    $w = (is_array($cfg) && isset($cfg['mqtt_topic'])) ? bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']) : '';
    if ($w === '') {
        $w = 'batteriebms';
    }
    $haken = bm_v2_haken();
    $nc = bm_v2_noncached();
    $mp = bm_mp_stellen();
    $nummern = array_keys(bm_werte());
    if (!$nummern) {
        $nummern = array_keys(bm_geraete());
    }
    if (!$nummern) {
        $nummern = array(1);
    }
    $aus = array();
    foreach (bm_mqtt_themen() as $stamm => $bez) {
        $konkret = array();
        $muster = (strpos($stamm, '/modul/M/') !== false || strpos($stamm, '/turm/T/') !== false);
        if (strpos($stamm, 'geraetN/') === 0) {
            foreach ($nummern as $n) {
                $konkret[] = array('geraet' . (int) $n . '/' . substr($stamm, 8), (int) $n === 1);
            }
        } else {
            $konkret[] = array($stamm, true);
        }
        $text = bm_mqtt_ist_text($stamm);
        foreach ($konkret as $k) {
            $aus[] = array(
                'thema' => $k[0], 'stamm' => $stamm, 'voll' => $w . '/' . $k[0],
                'name' => bm_gateway_name($w, $k[0]), 'text' => $text, 'bez' => $bez,
                'bereich' => bm_mqtt_bereich($stamm), 'fehlwert' => $text ? '-' : (string) bm_mqtt_fehlwert($stamm),
                'retain' => bm_mqtt_retained($k[0]),
                'haken' => $k[1] && in_array($stamm, $haken, true),
                'noncached' => $k[1] && in_array($stamm, $nc, true),
                'alt' => in_array($stamm, array('ok', 'ts', 'geraete'), true),
                'muster' => $muster,
                'mp' => ($k[1] && isset($mp[$stamm])) ? $mp[$stamm] : '',
            );
        }
    }
    return $aus;
}

/** Die Gatewayfassung aus der general.json: 2 (V2), 1 (V1) oder 0 (nicht feststellbar). */
function bm_gateway_fassung()
{
    $m = bm_mqtt_zustand();
    return isset($m['fassung']) ? max(0, (int) $m['fassung']) : 0;
}

/** Die Weiche fuer die Reiter (Regeln/07 xx_mqtt_gateway_info()): unter Gateway V1 das Abo <praefix>/#, unter
 *  Gateway V2 die Datenpunkte der Hakenliste anhaken; unbekannt nennt beides. Rueckgabe HTML (Texte aus der
 *  Sprachdatei, Praefix maskiert). */
function bm_gateway_info($praefix)
{
    $f = bm_gateway_fassung();
    $p = bm_e(bm_mqtt_thema_saeubern((string) $praefix));
    if ($f >= 2) {
        return sprintf(bm_t('MQTT.WEICHE_V2'), $p);
    }
    if ($f === 1) {
        return sprintf(bm_t('MQTT.WEICHE_V1'), $p);
    }
    return sprintf(bm_t('MQTT.WEICHE_UNBEKANNT'), $p, $p);
}

/** Die Hakenliste fuer das MQTT-Gateway V2 (Reiter MQTT) als Soll des Healthchecks: thema, name, noncached. */
function bm_v2_haken_soll($cfg)
{
    $aus = array();
    foreach (bm_mqtt_namenstabelle($cfg) as $z) {
        if ($z['haken']) {
            $aus[] = array('thema' => $z['voll'], 'name' => $z['name'], 'noncached' => (bool) $z['noncached']);
        }
    }
    return $aus;
}

/**
 * Das Lebenszeichen status/* (Entwurf 2.3, Hausform Anker N4) im FESTEN 60-s-Takt - unabhaengig vom Abruftakt
 * (5 bis 3600 s). Bei intervall 600 s meldete ein Zaehler je Durchlauf in der Validierung des Musterprojekts
 * (Tmc 300 s) faelschlich "Lebenszeichen fehlt"; ob der Speicher liefert, sagen geraetN/ok und geraetN/alter.
 *   status/zaehler  0 ... 999 umlaufend, je Lebenszeichen +1 (nur im Speicher des Dienstes)
 *   status/ok       1 nur, wenn das Abbild ok = 1 meldet UND nicht aelter als bm_ok_grenze() ist
 *   status/alter    Sekunden seit dem letzten Abbild, -1 noch keins
 *   status/ts       Unixzeit des Lebenszeichens
 *   geraetN/alter   Sekunden seit dem letzten erfolgreichen Abruf dieses Speichers, -1 nie
 * Nie retained, am Aenderungsfilter vorbei. Rueckgabe: die Paare (Thema ohne Praefix => Wert).
 */
function bm_lebenszeichen_paare(array $cfg, $zaehler, $jetzt = null)
{
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    $l = bm_loxone();
    $ts = (is_array($l) && isset($l['ts'])) ? (int) $l['ts'] : 0;
    $alter = $ts > 0 ? max(0, $jetzt - $ts) : -1;
    $ok = (is_array($l) && !empty($l['ok']) && $alter >= 0 && $alter <= bm_ok_grenze($cfg)) ? 1 : 0;
    $paare = array('status/zaehler' => ((int) $zaehler) % 1000, 'status/ok' => $ok,
                   'status/alter' => $alter, 'status/ts' => $jetzt);
    $geraete = (is_array($l) && isset($l['geraete']) && is_array($l['geraete'])) ? $l['geraete'] : array();
    foreach ($geraete as $nr => $e) {
        $okts = isset($e['ok_ts']) ? (int) $e['ok_ts'] : 0;
        $paare['geraet' . (int) $nr . '/alter'] = $okts > 0 ? min(86400, max(0, $jetzt - $okts)) : -1;
    }
    return $paare;
}

/** Zeilen roh an den UDP-Eingang des MQTT-Gateways V2 schicken (publish, nie retain) - fuer das Lebenszeichen.
 *  Rueckgabe: Zahl der gesendeten Zeilen, -1 ohne Sockets/Port. */
function bm_mqtt_udp_publish(array $paare, $praefix)
{
    if (!function_exists('socket_create')) {
        return -1;
    }
    $z = bm_mqtt_zustand();
    if (!$z['udpport']) {
        return -1;
    }
    $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!$s) {
        return -1;
    }
    $n = 0;
    foreach ($paare as $k => $v) {
        $thema = bm_mqtt_thema_saeubern($praefix . '/' . $k);
        $wert = bm_mqtt_wert_saeubern($v);
        if ($thema === '' || $wert === '') {
            continue;
        }
        $msg = 'publish ' . $thema . ' ' . $wert;
        @socket_sendto($s, $msg, strlen($msg), 0, '127.0.0.1', $z['udpport']);
        usleep(BM_MQTT_PAUSE_US);
        $n++;
    }
    socket_close($s);
    return $n;
}

/** Das Lebenszeichen senden (nur mit "Werte ueber MQTT"). $zaehler zaehlt der Dienst weiter. */
function bm_lebenszeichen_senden(array $cfg, &$zaehler)
{
    if (empty($cfg['mqtt_ein'])) {
        return 0;
    }
    $w = bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']);
    if ($w === '') {
        $w = 'batteriebms';
    }
    $n = bm_mqtt_udp_publish(bm_lebenszeichen_paare($cfg, $zaehler), $w);
    $zaehler = ((int) $zaehler + 1) % 1000;
    return $n;
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, E-E13): endpunkt_ein - der Lesezweig des
 * HTTP-Endpunkts fuer Loxone (status, zellen, liste, summe, roh). Lese-Regel
 * fuer den Bestand: eine Datei, die schon etwas ausser aktionstoken und
 * Merkern (_...) traegt, ist eine BESTEHENDE Anlage - ohne den Schluessel gilt
 * dort 1. Keine Datei oder "{}" (Neuinstallation): die Vorgabe 0.
 * Kriterium Anker N11: bm_token() speichert beim ersten Oeffnen die volle
 * Konfiguration mit den NEUEN Vorgaben - "Token vorhanden" ist deshalb kein
 * Merkmal einer bestehenden Anlage.
 * ================================================================== */
function bm_endpunkt_lese_regel(array $d)
{
    if (array_key_exists('endpunkt_ein', $d)) {
        return $d;
    }
    $eingerichtet = 0;
    foreach (array_keys($d) as $k) {
        $k = (string) $k;
        if ($k !== 'aktionstoken' && !($k !== '' && $k[0] === '_')) {
            $eingerichtet = 1;
            break;
        }
    }
    $d['endpunkt_ein'] = $eingerichtet;
    return $d;
}

/** Die lesenden Aktionen, die endpunkt_ein sperrt (evcc bleibt offen - N8: EVCC liest den Speicher als
 *  Batteriezaehler ueber HTTP; selftest und die schaltenden Aufrufe mit Token ebenso). */
function bm_endpunkt_lesezweig()
{
    return array('status', 'zellen', 'liste', 'summe', 'roh');
}

/* ==================================================================
 * Gruppe 31 (B9): die Adresse des eigenen Webservers - der Port aus der
 * general.json (Webserverport), sonst 80. Bis 0.9.37 stand
 * http://127.0.0.1/... fest; auf einer Anlage mit anderem Port pruefte der
 * Selbsttest einen fremden Dienst bzw. nichts. Bauart ACTi/Marstek M4.
 * ================================================================== */
function bm_webport()
{
    $p = bm_paths();
    if ($p['home'] === '') {
        return 80;
    }
    $gen = bm_json_lesen($p['home'] . '/config/system/general.json');
    $port = 0;
    if (is_array($gen)) {
        foreach (array('Webserver', 'webserver') as $ab) {
            if (isset($gen[$ab]) && is_array($gen[$ab])) {
                foreach (array('Port', 'port') as $k) {
                    if (isset($gen[$ab][$k]) && is_numeric($gen[$ab][$k])) {
                        $port = (int) $gen[$ab][$k];
                    }
                }
            }
        }
    }
    return ($port > 0 && $port <= 65535) ? $port : 80;
}

/** "127.0.0.1" bzw. "127.0.0.1:8080" fuer die Pruefadresse; dazu der Port fuer die Adresse in Loxone. */
function bm_webhost_lokal()
{
    $port = bm_webport();
    return '127.0.0.1' . ($port === 80 ? '' : ':' . $port);
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, E-E11): EINE Annahme fuer den HTTP-Endpunkt
 * und die Befehlsbruecke 1.0.1.
 *
 * Der Ablauf stand bis 0.9.37 im Endpunkt (webfrontend/html/index.php ab
 * der Uebersetzung von batteriemodus): Ziel der EVCC-Betriebsart,
 * Wattpflicht, Freigabe 403 STEUERUNG_AUS (nie fuer abruf und die
 * Ruecknahmen, C3), Schreiber-Wache 409, Dienst 503, Merkmal "gleichwert"
 * (X-7), Einreihen ueber bm_befehl_absetzen() und die Antwortzeile. Jetzt
 * hier, wortgleich; der Endpunkt prueft weiter Token, Aktion und Parameter
 * und gibt danach nur Code und Zeile aus - die Ausgaben sind byte-gleich mit
 * 0.9.37 (im Bau je Fall mit php-cgi verglichen).
 *
 * $roh: array('aktion', 'geraet' (Zahl), 'watt' ('' = nicht angegeben),
 *       'modus' (nur batteriemodus))
 * $von: die Kennung der Schreiber-Wache ('' ohne; die Bruecke uebergibt
 *       'mqtt' - die Rolle bleibt dabei die des Weges: batteriemodus EVCC,
 *       alles andere Loxone)
 * $quelle: '' (HTTP) oder 'mqtt' - fuer die Herkunft im Sollwert
 *       ("MQTT/Loxone", "MQTT/EVCC") und das Protokoll
 * Rueckgabe array(HTTP-Code, Antwortzeile(n), OK (0/1/2), Zusatz):
 *   Zusatz array('art' => 'bremse'|'keine_antwort'|'', 'meldung' =>
 *   Meldung des Dienstes, 'quittung' => ASCII-Grund fuer die Bruecke)
 * ================================================================== */

/** Eine Ablehnung der Annahme ins Protokoll - fuer HTTP wie bm_ep_log() des Endpunkts (gebremst je Grund und
 *  Absender), fuer die Bruecke mit der Kennung mqtt. */
function bm_annahme_log($grund, $zusatz, $quelle)
{
    if ((string) $quelle === 'mqtt') {
        bm_log_gebremst('bb_' . $grund, 'Befehlsbruecke: Befehl abgewiesen - ' . $grund
            . ($zusatz !== '' ? ' (' . $zusatz . ')' : ''), 3600);
        return;
    }
    $von = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '?';
    $von = preg_replace('/[^0-9a-fA-F:.]/', '', $von);
    bm_log_gebremst('ep_' . $grund . '_' . $von,
        ((string) $quelle === 'web' ? 'Schaubild' : 'Endpunkt') . ': Aufruf von ' . ($von === '' ? '?' : $von) . ' abgewiesen - '
        . $grund . ($zusatz !== '' ? ' (' . $zusatz . ')' : ''), 3600);
}

/**
 * Die Schreiber-Wache fuer einen Befehl (aus bm_ep_wache() des Endpunkts, ohne Ausgabe): merken und melden, und
 * nur mit "Fremde Schreiber abweisen" einen Sollwert abweisen. Ruecknahmen nie.
 * Rueckgabe array(abweisen, zusatz fuer die Antwortzeile, Antwortzeilen bei abweisen).
 */
function bm_wache_anwenden($nr, $von, $evcc_weg, $aktion, $ruecknahme, $watt, $quelle = '')
{
    $w = bm_wache_einstellungen(bm_config());
    $ip = ((string) $quelle === 'mqtt') ? '' : bm_wache_absender();
    // Ueber die Bruecke heisst der Schreiber "mqtt"; die Rolle ist die des Weges (EVCC ueber batteriemodus).
    $rolle = bm_wache_rolle((string) $von === 'mqtt' ? '' : $von, $evcc_weg);
    list($aktiv, $erlaubt, $fehler, $grund) = bm_wache_sperre_urteil($w, $von, $ip, $rolle);
    if ($fehler !== '') {
        bm_log_gebremst('wache_liste', 'Schreiber-Wache: "Fremde Schreiber abweisen" ist eingeschaltet, '
            . 'aber weder eine Fuehrung gewaehlt noch eine brauchbare Liste erlaubter Schreiber da - die '
            . 'Sperre wirkt NICHT, bis das im Reiter Einstellungen berichtigt ist.', 3600);
    }
    $abweisen = $aktiv && !$erlaubt && !$ruecknahme;
    $art = $ruecknahme ? 'ruecknahme'
        : ($aktion . (($aktion === 'laden' || $aktion === 'entladen') ? ' ' . (int) $watt . ' W' : ''));
    $wer = ($von !== '' ? $von : 'ohne Kennung') . '@' . ($ip !== '' ? $ip : '?');
    $zusatz = '';
    if ((int) $w['wache_ein'] === 1) {
        $m = bm_wache_merken((int) $nr, $von, $ip, $rolle, $art, $abweisen, $w);
        if ($m['anzahl'] > 1) {
            $zusatz .= ';SCHREIBER=' . (int) $m['anzahl'];
        }
        if (!$m['merker']) {
            $zusatz .= ';WACHE=MERKER';
        }
        if (!$ruecknahme && !bm_wache_fuehrt($w['fuehrung'], $rolle)) {
            bm_log_gebremst('wache_fuehrung_' . (int) $nr . '_' . $rolle, 'Schreiber-Wache, Speicher '
                . (int) $nr . ': ' . $art . ' von ' . $wer . ' (Rolle ' . bm_wache_rollenname($rolle)
                . '), eingestellt ist "Fuehrung: ' . bm_wache_rollenname($w['fuehrung']) . '" - '
                . ($abweisen ? 'abgewiesen (409).' : ((int) $w['wache_sperren_ein'] === 1
                    ? 'nicht abgewiesen (die Sperre wirkt nicht, siehe die Zeile dazu).'
                    : 'nicht abgewiesen (Sperren aus).')),
                60 * (int) $w['wache_fenster_min']);
        }
    } else {
        bm_wache_lb_runde(bm_wache_runde_datei($nr), false, array(), time());
    }
    if (!$abweisen) {
        return array(false, $zusatz, '');
    }
    $zeilen = sprintf("SET;OK=0;GRUND=FREMDSCHREIBER;AKTION=%s;GERAET=%d%s\n", $aktion, (int) $nr, $zusatz)
        . (($grund === 'FUEHRUNG')
            ? 'Die Fuehrung steht auf ' . bm_wache_rollenname($w['fuehrung']) . '; dieser Sollwert hat die Rolle '
              . bm_wache_rollenname($rolle) . ". Nichts eingereiht (Reiter Einstellungen, Schreiber-Wache).\n"
            : "Dieser Schreiber steht nicht in der Liste der erlaubten Schreiber. Nichts eingereiht "
              . "(Reiter Einstellungen, Schreiber-Wache).\n");
    bm_annahme_log('FREMDSCHREIBER', $art . ', ' . $wer . ', ' . $grund, $quelle);
    return array(true, $zusatz, $zeilen);
}

function bm_befehl_annehmen(array $roh, $von, $quelle)
{
    $cfg = bm_config();
    $aktion = isset($roh['aktion']) ? (string) $roh['aktion'] : '';
    $nr = isset($roh['geraet']) ? (int) $roh['geraet'] : 1;
    $watt = (isset($roh['watt']) && (string) $roh['watt'] !== '') ? (string) (int) $roh['watt'] : '';
    $mqtt = ((string) $quelle === 'mqtt');
    $z = array('art' => '', 'meldung' => '', 'quittung' => '');

    /* Betriebsart von EVCC in eine Aktion dieses Plugins uebersetzen. Abgewiesen wird, was nicht in der Tabelle
     * steht - nicht auf 'normal' zurechtgebogen. */
    $war_modus = ($aktion === 'batteriemodus');
    if ($war_modus) {
        $ziel = bm_evcc_modus(isset($roh['modus']) ? (string) $roh['modus'] : '');
        if ($ziel === '') {
            return array(400, "SET;OK=0;GRUND=MODUS_UNBEKANNT\nErlaubt sind 1/normal, 2/hold und 3/charge.\n", 0, $z);
        }
        if ($ziel === 'laden' && $watt === '') {
            // Aus dem Netz laden ohne Leistungsangabe waere geraten.
            $vorgabe = (int) $cfg['evcc_ladewatt'];
            if ($vorgabe <= 0) {
                return array(400, "SET;OK=0;GRUND=WATT_FEHLT\n"
                    . "Fuer modus=3 braucht es watt=W oder eine Vorgabe in den Einstellungen.\n", 0, $z);
            }
            $watt = (string) $vorgabe;
        }
        $aktion = $ziel;
    }
    /* Woher kam der Befehl? 'batteriemodus' ist der Weg, den EVCC benutzt, alles uebrige kommt vom Miniserver -
     * ueber HTTP oder (seit 0.9.38) ueber die Befehlsbruecke. */
    $befehl = array('aktion' => $aktion, 'geraet' => $nr,
                    'quelle' => ($mqtt ? 'MQTT/' : '') . ($war_modus ? 'EVCC' : ((string) $quelle === 'web' ? 'Schaubild' : 'Loxone')));
    if ($aktion === 'laden' || $aktion === 'entladen') {
        if ($watt === '') {
            return array(400, "SET;OK=0;GRUND=WATT_FEHLT\n"
                . "Fuer laden und entladen ist watt Pflicht. watt=0 gibt die Regie zurueck.\n", 0, $z);
        }
        $befehl['watt'] = (int) $watt;
    }
    $ruecknahme = ($aktion === 'automatik')
        || (($aktion === 'laden' || $aktion === 'entladen') && (int) $watt === 0);
    if ($aktion !== 'abruf' && !$ruecknahme && empty($cfg['steuerung_ein'])) {
        return array(403, "SET;OK=0;GRUND=STEUERUNG_AUS\nSchreibende Befehle sind gesperrt. Reiter Einstellungen, "
            . "Haken 'Schreibende Befehle zulassen'.\n", 0, $z);
    }
    // Schreiber-Wache - nach der Freigabe, vor dem Dienst und vor dem Einreihen. abruf schreibt nichts.
    $wz = '';
    if ($aktion !== 'abruf') {
        list($abweisen, $wz, $zeilen) = bm_wache_anwenden($nr, (string) $von, $war_modus, $aktion, $ruecknahme,
            isset($befehl['watt']) ? $befehl['watt'] : 0, $quelle);
        if ($abweisen) {
            return array(409, $zeilen, 0, $z);
        }
    }
    if (bm_dienst_pid() === 0) {
        bm_annahme_log('DIENST_LAEUFT_NICHT', $aktion, $quelle);
        return array(503, "SET;OK=0;GRUND=DIENST_LAEUFT_NICHT\n"
            . "Der Abrufdienst laeuft nicht. Reiter Einstellungen, Knopf 'Dienst starten'.\n", 0, $z);
    }
    // X-7: Sollwerte tragen das Merkmal "gleichwert"; Ruecknahmen nie.
    if ($aktion === 'sperren'
        || (($aktion === 'laden' || $aktion === 'entladen') && (int) $watt > 0)) {
        $befehl['gleichwert'] = 1;
    }
    $antwort = bm_befehl_absetzen($befehl);
    list($erg, $meldung) = $antwort;
    $z['art'] = isset($antwort[3]) ? (string) $antwort[3] : '';
    $z['meldung'] = (string) $meldung;
    $z['quittung'] = isset($antwort[4]) ? (string) $antwort[4] : '';
    $zeile = sprintf("SET;OK=%d;AKTION=%s;GERAET=%d;MELDUNG=%s%s%s\n", $erg, $aktion, $nr,
        str_replace(array("\r", "\n", ';'), ' ', $meldung),
        !empty($antwort[2]) ? ';UNVERAENDERT=1' : '', $wz);
    return array($erg === 0 ? 500 : 200, $zeile, (int) $erg, $z);
}

/**
 * Die Quittung der Befehlsbruecke aus der Antwort von bm_befehl_annehmen() (N7):
 *   OK=1 (auch UNVERAENDERT=1)            -> array(true, '')
 *   OK=2 aus der Schreibbremse            -> array(true, 'eingereiht (Schreibbremse) - der Dienst holt nach')
 *   OK=2 ohne Antwort binnen Wartezeit    -> array(false, 'KEINE_ANTWORT')
 *   sonst                                 -> array(false, GRUND bzw. die ASCII-Meldung des Dienstes)
 */
function bm_befehl_quittung($r)
{
    $ok = isset($r[2]) ? (int) $r[2] : 0;
    $z = (isset($r[3]) && is_array($r[3])) ? $r[3] : array();
    if ($ok === 1) {
        return array(true, '');
    }
    if ($ok === 2) {
        return (isset($z['art']) && $z['art'] === 'bremse')
            ? array(true, 'eingereiht (Schreibbremse) - der Dienst holt nach')
            : array(false, 'KEINE_ANTWORT');
    }
    if (isset($z['quittung']) && (string) $z['quittung'] !== '') {
        return array(false, (string) $z['quittung']);
    }
    $erste = (string) strtok((string) (isset($r[1]) ? $r[1] : ''), "\n");
    if (preg_match('/;GRUND=([A-Z_]+)/', $erste, $m)) {
        return array(false, $m[1]);
    }
    if (preg_match('/;MELDUNG=(.*)\z/', $erste, $m)) {
        $t = trim((string) preg_replace('/;(UNVERAENDERT|SCHREIBER|WACHE)=.*\z/', '', $m[1]));
        return array(false, $t !== '' ? $t : 'abgelehnt');
    }
    return array(false, 'HTTP ' . (int) (isset($r[0]) ? $r[0] : 0));
}

/* ---------------- Befehlsbruecke 1.0.1 (Entscheidung 3) ---------------- */

/** Die Bruecke als Bibliothek laden (BB_NUR_LADEN) - installiert oder im Archiv. */
function bm_bruecke_laden()
{
    if (function_exists('bb_waechter')) {
        return true;
    }
    $p = bm_paths();
    $kand = array();
    if ($p['home'] !== '') {
        $kand[] = $p['bindir'] . '/befehlsbruecke.php';
    }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) {
                define('BB_NUR_LADEN', true);
            }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste(): EINE Quelle fuer Reiter und Vorlage). array(Liste|null, Fehler). */
function bm_bruecke_liste()
{
    if (!bm_bruecke_laden()) {
        return array(null, bm_t('BEFEHL.T_NICHT_DA'));
    }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) {
        return array(null, $fehler);
    }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) {
        return array(null, $fehl[0]);
    }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/**
 * Die Bruecke sofort schalten - nach dem Speichern im Reiter MQTT und nach dem Zurueckspielen einer Sicherung
 * (Bauart fer_bruecke_schalten()). Soll sie laufen (befehle_mqtt_ein UND mqtt_ein): befehlsbruecke.sh start;
 * sonst, wenn sie laeuft: stop. Rueckgabe array(rc oder null = nichts zu tun, 'start'|'stop'|'', Ausgabe).
 */
function bm_bruecke_schalten($cfg)
{
    if (!bm_bruecke_laden()) {
        return array(1, '', bm_t('BEFEHL.T_NICHT_DA'));
    }
    $p = bb_pfade();
    if (!$p) {
        return array(1, '', bm_t('BEFEHL.T_KEINE_WURZEL'));
    }
    if (!empty($cfg['befehle_mqtt_ein']) && !empty($cfg['mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) {
        return array(null, '', '');
    }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/** Meldungen fuer die Oberflaeche nach bm_bruecke_schalten(): array(ok-Meldungen, Fehlermeldungen), maskiert. */
function bm_bruecke_meldungen($r)
{
    list($rc, $art, $aus) = $r;
    if ($art === 'start') {
        return $rc === 0 ? array(array(bm_t('BEFEHL.M_EIN') . ' ' . bm_e($aus)), array())
                         : array(array(), array(sprintf(bm_t('BEFEHL.M_START_FEHL'), bm_e($aus))));
    }
    if ($art === 'stop') {
        return $rc === 0 ? array(array(bm_t('BEFEHL.M_AUS')), array())
                         : array(array(), array(sprintf(bm_t('BEFEHL.M_STOP_FEHL'), bm_e($aus))));
    }
    if ($rc !== null && $rc !== 0) {
        return array(array(), array(sprintf(bm_t('BEFEHL.M_START_FEHL'), bm_e($aus))));
    }
    return array(array(), array());
}

/**
 * Lage der Befehlsbruecke fuer den Reiter Test: Dienst laeuft (argumentweise), zustand.json juenger
 * als die Waechtergrenze der Bruecke, Abo steht. Rueckgabe array(true|false|null, Text als HTML) - null heisst
 * "aus" (Haken).
 */
function bm_bruecke_lage()
{
    if (!bm_bruecke_laden()) {
        return array(false, bm_e(bm_t('BEFEHL.T_NICHT_DA')));
    }
    if (!bb_pfade()) {
        return array(null, bm_e(bm_t('BEFEHL.T_KEINE_WURZEL')));
    }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) {
        return array(null, bm_e(bm_t('BEFEHL.T_AUS')));
    }
    if ($soll !== 0) {
        return array(false, sprintf(bm_e(bm_t('BEFEHL.T_DEFEKT')), bm_e($grund)));
    }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(bm_e(bm_t('BEFEHL.T_ZUSTAND')), bm_e(implode(' ', $pids)),
            bm_e(is_string($zu['abo']) ? $zu['abo'] : ''),
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = (isset($zu['letzter']) && is_array($zu['letzter'])) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(bm_e(bm_t('BEFEHL.T_LETZTER')), bm_e((string) $lz['name']),
                bm_e(isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-'),
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        }
        return array(true, $txt);
    }
    return array(false, sprintf(bm_e(bm_t('BEFEHL.T_HAENGT')), $pids ? bm_e(implode(' ', $pids)) : '-',
        $alter === null ? '-' : (int) $alter));
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, Nr. 15, E-E7): Abnehmer haus/strompreis -
 * EINE Dauerverbindung im Dienst, ohne Kindprozess.
 *
 * haus/strompreis/zaehler kommt einmal je Minute und ist nicht retained;
 * eine kurze Sitzung je Durchlauf saehe ihn nur zufaellig (Phasenfalle). Der
 * Dienst ist ein Dauerlaeufer: er haelt die Verbindung selbst, MQTT 3.1.1
 * von Hand (Paketbausteine wie bm_mqtt_behalten_fragen(), uebernommen aus
 * Zendure 0.9.26), nicht blockierend in der 300-ms-Schleife. Kein
 * Kindprozess - die Sperre dienst.lock vererbt sich nicht. Das Kennwort steht
 * nur im CONNECT-Paket, nie im Protokoll und nie auf einer Befehlszeile.
 * ================================================================== */

function bm_mqtt_paket_zk($t)
{
    return pack('n', strlen($t)) . $t;
}

function bm_mqtt_paket_laenge($n)
{
    $o = '';
    do {
        $b = $n % 128;
        $n = intdiv($n, 128);
        if ($n > 0) {
            $b |= 128;
        }
        $o .= chr($b);
    } while ($n > 0);
    return $o;
}

/** Ein Paket aus dem Puffer nehmen: array(Kopfbyte, Rumpf) oder null (unvollstaendig); false = kaputt. */
function bm_mqtt_paket_nehmen(&$puffer)
{
    $l = strlen($puffer);
    if ($l < 2) {
        return null;
    }
    $n = 0;
    $mult = 1;
    $i = 1;
    for (; $i <= 4; $i++) {
        if ($i >= $l) {
            return null;
        }
        $b = ord($puffer[$i]);
        $n += ($b & 127) * $mult;
        $mult *= 128;
        if (!($b & 128)) {
            break;
        }
    }
    if ($i > 4) {
        return false;
    }
    if ($l < $i + 1 + $n) {
        return null;
    }
    $k = ord($puffer[0]);
    $rumpf = (string) substr($puffer, $i + 1, $n);
    $puffer = (string) substr($puffer, $i + 1 + $n);
    return array($k, $rumpf);
}

/** Die sechs Themen der Nr. 15 unter haus/strompreis/ (Anbieter Spotpreis aWATTar). */
function bm_haus_themen()
{
    return array('aktuell', 'vorschau', 'ab', 'raster', 'zaehler', 'anbieter');
}

/** Die Verbindung aufbauen (blockierend nur fuer CONNECT/CONNACK/SUBACK, hoechstens 3 s). Rueckgabe array(
 *  Verbindungszustand oder null, Grund). */
function bm_haus_verbinden()
{
    $m = bm_mqtt_zustand();
    if (!$m['gefunden']) {
        return array(null, 'in der general.json steht kein MQTT-Abschnitt');
    }
    $host = trim((string) $m['broker']);
    if ($host === '' || $host === 'localhost') {
        $host = '127.0.0.1';
    }
    $port = (int) $m['brokerport'];
    if ($port <= 0 || $port > 65535) {
        $port = 1883;
    }
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) {
        return array(null, 'keine Verbindung zum Broker ' . $host . ':' . $port . ' ('
            . bm_text_sauber((string) $errstr, 120) . ')');
    }
    stream_set_timeout($s, 2);
    $benutzer = (string) $m['user'];
    $kennwort = (string) $m['pw'];
    $flags = 0x02;
    $nutz = bm_mqtt_paket_zk('batteriebms-' . bm_paths()['plugin'] . '-preis-' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        if ($kennwort !== '') {
            $flags |= 0x40;
        }
        $nutz .= bm_mqtt_paket_zk($benutzer);
        if ($kennwort !== '') {
            $nutz .= bm_mqtt_paket_zk($kennwort);
        }
    }
    $kopf = bm_mqtt_paket_zk('MQTT') . chr(4) . chr($flags) . pack('n', 60);
    if (@fwrite($s, chr(0x10) . bm_mqtt_paket_laenge(strlen($kopf . $nutz)) . $kopf . $nutz) === false) {
        fclose($s);
        return array(null, 'CONNECT liess sich nicht senden');
    }
    $puffer = '';
    $ende = microtime(true) + 3.0;
    $verbunden = false;
    $abonniert = false;
    while (microtime(true) < $ende && !$abonniert) {
        $t = @fread($s, 4096);
        if ($t === false || ($t === '' && feof($s))) {
            break;
        }
        $puffer .= (string) $t;
        while (($pk = bm_mqtt_paket_nehmen($puffer)) !== null) {
            if ($pk === false) {
                fclose($s);
                return array(null, 'unlesbare Antwort des Brokers');
            }
            $art = $pk[0] >> 4;
            if ($art === 2) {
                if (strlen($pk[1]) < 2 || ord($pk[1][1]) !== 0) {
                    $cn = strlen($pk[1]) >= 2 ? ord($pk[1][1]) : -1;
                    $ct = array(1 => 'Protokollfassung abgelehnt', 2 => 'Client-Kennung abgelehnt',
                                3 => 'Broker nicht verfuegbar', 4 => 'Benutzername oder Kennwort falsch',
                                5 => 'nicht autorisiert');
                    fclose($s);
                    return array(null, 'CONNACK ' . $cn . ' (' . (isset($ct[$cn]) ? $ct[$cn] : 'unbekannter Code')
                        . ')' . ($benutzer === '' ? ', ohne Anmeldung' : ', mit Anmeldung'));
                }
                $verbunden = true;
                $sub = pack('n', 1) . bm_mqtt_paket_zk('haus/strompreis/#') . chr(0);
                @fwrite($s, chr(0x82) . bm_mqtt_paket_laenge(strlen($sub)) . $sub);
            } elseif ($art === 9) {
                $rc = (string) substr($pk[1], 2);
                if ($rc === '' || ord($rc[0]) >= 0x80) {
                    fclose($s);
                    return array(null, 'SUBACK: der Broker hat das Abonnement abgelehnt');
                }
                $abonniert = true;
            }
        }
    }
    if (!$verbunden || !$abonniert) {
        fclose($s);
        return array(null, $verbunden ? 'der Broker hat das Abonnement nicht bestaetigt'
                                       : 'der Broker hat auf CONNECT nicht geantwortet');
    }
    stream_set_blocking($s, false);
    $jetzt = time();
    return array(array('s' => $s, 'puffer' => $puffer, 'werte' => array(), 'zaehler_ts' => 0,
                       'zaehler_wert' => null, 'ping' => $jetzt, 'pong' => $jetzt, 'seit' => $jetzt), '');
}

/** Die Verbindung pflegen - in JEDEM Schleifendurchgang, nicht blockierend: lesen, was anliegt (stream_select
 *  0 s), PUBLISH zerlegen (nur QoS 0, nur die sechs Themen, Nutzlast <= 4096 Byte), PINGREQ alle 30 s; ohne
 *  PINGRESP binnen 90 s oder bei EOF: false (der Dienst trennt und verbindet gebremst neu). */
function bm_haus_pflegen(array &$v, $jetzt = null)
{
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    if (!isset($v['s']) || !is_resource($v['s'])) {
        return false;
    }
    $r = array($v['s']);
    $w = null;
    $e = null;
    $n = @stream_select($r, $w, $e, 0, 0);
    if ($n === false) {
        return false;
    }
    if ($n > 0) {
        $t = @fread($v['s'], 65536);
        if ($t === false || ($t === '' && feof($v['s']))) {
            return false;
        }
        $v['puffer'] .= (string) $t;
        if (strlen($v['puffer']) > 65536) {
            return false;     // Puffer uebervoll - lieber neu verbinden
        }
        while (($pk = bm_mqtt_paket_nehmen($v['puffer'])) !== null) {
            if ($pk === false) {
                return false;
            }
            $art = $pk[0] >> 4;
            if ($art === 13) {
                $v['pong'] = $jetzt;
            } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                if ((($pk[0] >> 1) & 3) !== 0) {
                    continue;   // nur QoS 0
                }
                $tl = unpack('n', substr($pk[1], 0, 2));
                $thema = (string) substr($pk[1], 2, $tl[1]);
                $wert = (string) substr($pk[1], 2 + $tl[1]);
                if (strpos($thema, 'haus/strompreis/') !== 0 || strlen($wert) > 4096) {
                    continue;
                }
                $k = substr($thema, 16);
                if (!in_array($k, bm_haus_themen(), true)) {
                    continue;
                }
                $v['werte'][$k] = $wert;
                // Der Zaehler zaehlt nur LIVE: nicht zurueckbehalten und gewechselt.
                if ($k === 'zaehler' && !($pk[0] & 1) && $wert !== $v['zaehler_wert']) {
                    $v['zaehler_wert'] = $wert;
                    $v['zaehler_ts'] = $jetzt;
                }
            }
        }
    }
    if ($jetzt - (int) $v['ping'] >= 30) {
        @fwrite($v['s'], chr(0xC0) . chr(0));
        $v['ping'] = $jetzt;
    }
    if ($jetzt - (int) $v['pong'] > 90) {
        return false;
    }
    return true;
}

function bm_haus_trennen(array &$v)
{
    if (isset($v['s']) && is_resource($v['s'])) {
        @fwrite($v['s'], chr(0xE0) . chr(0));
        @fclose($v['s']);
    }
    $v = array();
}

/** Die Vorschau als Stundenliste ts => ct/kWh (Abschrift marstek_haus_preisliste(), aber in ct statt EUR):
 *  Raster 900 -> Stundenmittel, eine angebrochene Randstunde faellt weg. null = unbrauchbar. */
function bm_haus_preisliste($vorschau, $ab, $raster)
{
    if (!is_string($vorschau) || strlen($vorschau) > 4096
            || !preg_match('/^-?\d{1,4}(\.\d{1,3})?(;-?\d{1,4}(\.\d{1,3})?)*\z/', $vorschau)) {
        return null;
    }
    if (!is_numeric($ab) || !is_numeric($raster)) {
        return null;
    }
    $ab = (int) $ab;
    $raster = (int) $raster;
    if (!in_array($raster, array(900, 3600), true) || $ab <= 0 || $ab % $raster !== 0) {
        return null;
    }
    $summe = array();
    $zahl = array();
    foreach (explode(';', $vorschau) as $i => $ct) {
        $ts = $ab + $i * $raster;
        $h = $ts - ($ts % 3600);
        if (!isset($summe[$h])) {
            $summe[$h] = 0.0;
            $zahl[$h] = 0;
        }
        $summe[$h] += (float) $ct;
        $zahl[$h]++;
    }
    $out = array();
    foreach ($summe as $h => $s) {
        if ($raster === 900 && $zahl[$h] < 4) {
            continue;
        }
        $out[$h] = round($s / $zahl[$h], 3);
    }
    ksort($out);
    return $out;
}

/**
 * Die Lage der Preisquelle (Abschrift marstek_preis_quelle(), Entwurf 2.6.2). Rueckgabe array(lage, liste):
 *   'haus'                 der Zaehler wechselte binnen 120 s live, raster 900|3600, ab <= jetzt im Raster, die
 *                          Vorschau taugt und deckt die laufende Stunde
 *   'schweigt'             kein Live-Zaehler binnen 120 s (oder keine Verbindung)
 *   'unbrauchbar'          Werte da, aber nicht im Muster
 *   'deckt_stunde_nicht'   die Liste beginnt zu spaet oder endet vor dem Ende der laufenden Stunde
 */
function bm_preis_quelle($v, $jetzt = null)
{
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    if (!is_array($v) || !isset($v['zaehler_ts']) || (int) $v['zaehler_ts'] <= 0
        || $jetzt - (int) $v['zaehler_ts'] > 120) {
        return array('schweigt', array());
    }
    $w = (isset($v['werte']) && is_array($v['werte'])) ? $v['werte'] : array();
    $ab = (isset($w['ab']) && is_numeric($w['ab'])) ? (int) $w['ab'] : 0;
    $r = (isset($w['raster']) && is_numeric($w['raster'])) ? (int) $w['raster'] : 0;
    $vs = isset($w['vorschau']) ? (string) $w['vorschau'] : '';
    $liste = ($vs !== '' && $vs !== '-') ? bm_haus_preisliste($vs, $ab, $r) : null;
    if ($liste === null || !$liste) {
        return array('unbrauchbar', array());
    }
    $hstart = $jetzt - ($jetzt % 3600);
    $n = count(explode(';', $vs));
    if ($ab > $hstart || $ab + $n * $r < $hstart + 3600 || !isset($liste[$hstart])) {
        return array('deckt_stunde_nicht', $liste);
    }
    return array('haus', $liste);
}

/** Preis jetzt, Rang der laufenden Stunde und die drei guenstigsten Stunden aus einer Stundenliste (ab der
 *  laufenden Stunde bis zum Ende der Vorschau). */
function bm_preis_rang(array $liste, $jetzt = null)
{
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    $hstart = $jetzt - ($jetzt % 3600);
    $rest = array();
    foreach ($liste as $ts => $ct) {
        if ((int) $ts >= $hstart) {
            $rest[(int) $ts] = (float) $ct;
        }
    }
    if (!isset($rest[$hstart])) {
        return array(null, 0, 0, array());
    }
    $cur = $rest[$hstart];
    $rang = 1;
    foreach ($rest as $ct) {
        if ($ct < $cur) {
            $rang++;
        }
    }
    asort($rest);
    return array($cur, $rang, count($rest), array_slice(array_keys($rest), 0, 3));
}

/** Den Zustand der Preisquelle fuer Reiter Test und healthcheck ablegen (data/.../haus_strompreis.json) - keine
 *  Zugangsdaten. */
function bm_haus_preis_schreiben(array $d)
{
    $js = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($js) && bm_datei_schreiben(bm_paths()['datadir'] . '/haus_strompreis.json', $js, 0644);
}

function bm_haus_preis_lesen()
{
    $d = bm_json_lesen(bm_paths()['datadir'] . '/haus_strompreis.json');
    return is_array($d) ? $d : array();
}

/* ==================================================================
 * Gruppe 31: Zustandsdateien des Spotpreis-Ladens und des Ausgleichsladens
 * (geschrieben vom Dienst, gelesen von Reiter Test, healthcheck und MQTT).
 * ================================================================== */
function bm_spotladen_lesen()
{
    $d = bm_json_lesen(bm_paths()['datadir'] . '/spotladen.json');
    return is_array($d) ? $d : array();
}

function bm_ausgleich_lesen()
{
    $d = json_decode(meld_merker_lesen(bm_paths()['datadir'] . '/ausgleich.json'), true);
    return is_array($d) ? $d : array();
}

/* ==================================================================
 * Gruppe 31 (E2, Entscheidung 1): ein offener Zwang, den dieses Plugin
 * NICHT zuruecknehmen kann, wird erkennbar - und laesst sich nach einer
 * Pruefung am Geraet verwerfen.
 *
 * Aufloesbar ist ein Zwang, wenn der Speicher unter dieser Nummer in der Liste
 * steht (und ihm die Datei gehoert) ODER die Sollwertdatei Anschrift UND
 * Ruecknahme-Schrittfolge traegt (dann nimmt bm_zwang_verwaist() ihn zurueck).
 * Unaufloesbar ist eine Datei ohne Ruecknahme-Schritte oder ohne Anschrift fuer
 * einen entfernten Speicher (Pruefbericht B13: "keine Ruecknahme-Schrittfolge
 * gespeichert"). Fuer solche Zwaenge startet der Waechter den Dienst nicht mehr
 * neu (bin/dienst.sh stop rc 4) - bis 0.9.37 lief er dafuer jede Minute an.
 * ================================================================== */
function bm_soll_aufloesbar($nr, $soll, $geraete = null)
{
    if ($geraete === null) {
        $geraete = bm_geraete();
    }
    if (!is_array($soll)) {
        return false;
    }
    // Dieselbe Regel wie bm_soll_gehoert() im Dienst (C4) - hier ohne den Dienst, damit Oberflaeche und
    // bin/dienst.sh sie auch nutzen koennen.
    if (isset($geraete[$nr]) && (!isset($soll['anschrift']) || !is_array($soll['anschrift'])
            || bm_anschrift_gleich($soll['anschrift'], bm_geraet_anschrift($geraete[$nr])))) {
        return true;
    }
    return isset($soll['anschrift']) && is_array($soll['anschrift'])
        && isset($soll['ruecknahme']) && is_array($soll['ruecknahme']) && $soll['ruecknahme'];
}

/** Die offenen Zwaenge getrennt: array(aufloesbar nr => soll, unaufloesbar nr => soll). */
function bm_zwang_aufteilen()
{
    $geraete = bm_geraete();
    $auf = array();
    $un = array();
    foreach (bm_zwang_offen() as $nr => $soll) {
        if (bm_soll_aufloesbar($nr, $soll, $geraete)) {
            $auf[$nr] = $soll;
        } else {
            $un[$nr] = $soll;
        }
    }
    return array($auf, $un);
}

/** Fuer bin/dienst.sh: die Namen der AUFLOESBAREN offenen Zwaenge (leer = keiner). */
function bm_zwang_aufloesbar_namen()
{
    list($auf) = bm_zwang_aufteilen();
    return $auf ? bm_zwang_namen($auf) : '';
}

/**
 * "Zwang am Geraet geprueft - Sollwert verwerfen" (Reiter Einstellungen, nur mit Bestaetigungshaken). Das Plugin
 * schreibt dabei NICHTS an den Speicher. Die Datei wird umbenannt in soll_geraetN.verworfen.json (ein Stand,
 * ueberschreibt den vorigen; kein stilles Loeschen), Protokollzeile mit Inhalt und Zeit, LoxBerry-Meldung Stufe
 * Info. Rueckgabe array(ok, Text).
 */
function bm_soll_verwerfen($nr)
{
    $nr = (int) $nr;
    $datei = bm_paths()['datadir'] . '/soll_geraet' . $nr . '.json';
    if (!is_file($datei)) {
        return array(0, sprintf(bm_t('EINST.VERWERFEN_KEINE'), $nr));
    }
    $inhalt = (string) @file_get_contents($datei);
    $ziel = bm_paths()['datadir'] . '/soll_geraet' . $nr . '.verworfen.json';
    if (!@rename($datei, $ziel)) {
        return array(0, sprintf(bm_t('EINST.VERWERFEN_FEHL'), $nr));
    }
    @unlink(bm_paths()['datadir'] . '/nachhol_geraet' . $nr . '.json');
    $text = sprintf(bm_t('EINST.VERWERFEN_LOG'), $nr, bm_text_sauber($inhalt, 300));
    bm_log($text);
    $skript = dirname(dirname(__DIR__)) . '/bin/bm_notify.php';
    $p = bm_paths();
    if ($p['home'] !== '') {
        $skript = $p['bindir'] . '/bm_notify.php';
    }
    if (is_file($skript)) {
        $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
        @exec(escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' 6 ' . bm_shell_arg($text) . ' '
            . escapeshellarg((string) $p['plugin']) . ' 2>&1', $aus, $rc);
    }
    return array(1, sprintf(bm_t('EINST.VERWERFEN_OK'), $nr));
}

/* ---------------- Healthcheck ---------------- */

/** Der Waechter startete den Dienst in den letzten 24 h neu; nach dem Hochfahren des LoxBerry ist das ueblich. */
function bm_gesund_waechter()
{
    $alter = gesund_dateialter(bm_paths()['datadir'] . '/waechter_neustart');
    $seit = gesund_laufzeit();
    $spanne = $seit >= 0 ? min(86400, $seit - 600) : 86400;
    return $alter >= 0 && $alter < $spanne ? array(4, bm_t('GESUND.WAECHTER')) : null;
}

/** Was ein antwortender Speicher selbst meldet: gescheiterte Ruecknahme, Alarm, Temperaturschutz. */
function bm_gesund_speicher($name, array $e, array $cfg)
{
    $b = array();
    if (isset($e['sollwert_ruecknahme']) && $e['sollwert_ruecknahme'] === 'gescheitert') {
        $b[] = array(3, sprintf(bm_t('GESUND.RUECKNAHME'), $name));
    }
    if (empty($e['ok'])) {
        return $b;
    }
    $alarm = bm_alarm_geraet($e, $cfg);
    if ($alarm) {
        $b[] = array(4, $name . ': ' . implode(', ', $alarm));
    }
    if (in_array(bm_temp_schutz_zahl($e, $cfg), array(1, 2), true)) {
        $b[] = array(4, sprintf(bm_t('GESUND.TEMP_SPERRT'), $name));
    }
    return $b;
}

/** Fakten fuer den Healthcheck; Rueckgabe siehe Kopf von gesund.php. bin/gesund_linie.php schaltet Heilen und Protokoll ab. */
function bm_gesund_lage()
{
    $p = bm_paths();
    $cfg = bm_config();
    $geraete = bm_geraete();
    $b = array();
    $jung = -1;
    $ohne = array();   // eingetragen, aber von bm_geraete() uebergangen
    foreach (array_values((array) $cfg['geraete']) as $i => $g) {
        if (is_array($g) && !isset($geraete[$i + 1])) {
            $ohne[] = isset($g['name']) && is_string($g['name']) && trim($g['name']) !== '' ? trim($g['name'])
                : sprintf(bm_t('ALLG.SPEICHER_NAME'), $i + 1);
        }
    }
    if ($ohne) {
        $b[] = array(4, sprintf(bm_t('GESUND.UEBERGANGEN'), gesund_aufzaehlung($ohne)));
    } elseif (!$geraete) {
        $b[] = gesund_b_einrichten(bm_t('GESUND.KEIN_SPEICHER'));
    }
    list(, $offen) = bm_zwang_aufteilen();
    if ($offen) {
        $b[] = array(3, sprintf(bm_t('GESUND.ZWANG_UNAUFLOESBAR'), bm_zwang_namen($offen)));
    }
    if ($geraete) {
        $laeuft = bm_dienst_pid() > 0;
        $b[] = gesund_b_dienst(bm_dienst_soll() === 1 || bm_start_gescheitert(), $laeuft);
        $l = bm_loxone();
        $stumm = array();
        $seit = gesund_dateialter($p['datadir'] . '/dienst.pid');
        foreach ($geraete as $n => $g) {
            $e = isset($l['geraete'][$n]) && is_array($l['geraete'][$n]) ? $l['geraete'][$n] : array();
            $a = isset($e['ok_ts']) && (int) $e['ok_ts'] > 0 ? max(0, time() - (int) $e['ok_ts']) : -1;
            if ($a >= 0 && ($jung < 0 || $a < $jung)) {
                $jung = $a;
            }
            if (bm_speicher_stumm($a < 0 ? 0 : (int) $e['ok_ts'], $cfg, $seit)) {
                $stumm[] = $g['name'];
            }
            if ($laeuft) {
                $b = array_merge($b, bm_gesund_speicher($g['name'], $e, $cfg));
            }
        }
        if ($laeuft) {
            $alt = gesund_b_alter('ABRUF', $jung, bm_waechter_grenze($cfg), null, $seit);
            $b[] = $alt;
            if ($alt === null) {
                $b[] = gesund_b_stumm($stumm);
            }
            $b[] = bm_gesund_waechter();
            $preis = bm_haus_preis_lesen();
            if (!empty($cfg['spotladen_ein']) && (!isset($preis['lage']) || $preis['lage'] !== 'haus')) {
                $b[] = array(6, bm_t('GESUND.PREIS_FEHLT'));
            }
            $aus = bm_ausgleich_lesen();
            if (!empty($cfg['ausgleich_ein']) && !empty($aus['laeuft'])) {
                $b[] = array(6, sprintf(bm_t('GESUND.AUSGLEICH'), gesund_dauer(time() - (int) $aus['start'])));
            }
        }
    }
    $mqtt = !empty($cfg['mqtt_ein']);
    return array('bereit' => (bool) $geraete, 'befunde' => $b, 'gut' => gesund_gut('ABRUF', $jung),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt ? bm_v2_haken_soll($cfg) : null);
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, E-E11): die Vorlage der Befehle ueber das
 * MQTT-Gateway V2 - aus bb_liste() der Befehlsbruecke (EINE Quelle fuer Reiter
 * und Vorlage), als Virtueller Ausgang am UDP-Eingang des Gateways
 * (/dev/udp/<LoxBerry>/<Udpinport>). Rueckgabe array(Dateiname, XML) oder
 * array('', Fehlertext).
 * ================================================================== */
function bm_vorlage_ausgang_mqtt()
{
    list($liste, $fehler) = bm_bruecke_liste();
    if ($liste === null) {
        return array('', $fehler);
    }
    $m = bm_mqtt_zustand();
    $port = !empty($m['udpport']) ? (int) $m['udpport'] : 11884;
    return array('VQ_BMS_MQTT.xml', bb_vorlage($liste, bm_hostname(), $port));
}

/**
 * 0.9.57 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function bm_pruef_praefix_haus($cfg)
{
    $p = (bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']) !== '' ? bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']) : 'batteriebms');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(bm_t('HAUSBEREICH.A_AUS'), bm_e($p), bm_e($b)));
        }
        return array(0, sprintf(bm_t('HAUSBEREICH.A_NEIN'), bm_e($p), bm_e($b)));
    }
    return array(1, sprintf(bm_t('HAUSBEREICH.A_JA'), bm_e($p)));
}

/**
 * 0.9.57: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function bm_praefix_haus_melden($cfg, $merk = null)
{
    $p = (bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']) !== '' ? bm_mqtt_thema_saeubern((string) $cfg['mqtt_topic']) : 'batteriebms');
    if ($merk === null) {
        $merk = bm_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        bm_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('bm_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.57, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23.11.2026 ("haus/meldung (Empfehlung)", "Wie empfohlen"): dieselben
 * Anlaesse wie die Ansage, eigener Haken je Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung legt
 * einen Anlass hin, wenn Ansage ODER Meldung ihn will (bm_ansage_anlass_an()); der Sender trennt die Wege wieder.
 */

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function bm_meld_haken_vorgabe()
{
    return array('alarm' => 1, 'ausgleich' => 1);
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function bm_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    list($b) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, bm_ansage_anlaesse(), bm_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function bm_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    list(, $f) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, bm_ansage_anlaesse(), bm_meld_haken_vorgabe());
    return $f;
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function bm_meld_k()
{
    return bm_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function bm_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $anl = bm_ansage_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !bm_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function bm_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = bm_ansage_cfg(); }
    $b = bm_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, bm_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        bm_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function bm_meld_test()
{
    $r = meld_testmeldung(bm_meld_k());
    bm_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}
}
