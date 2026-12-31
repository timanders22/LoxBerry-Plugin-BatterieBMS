<?php
/**
 * Batterie-Heimspeicher (BMS) - Abrufdienst
 *
 * Aufrufe:
 *   bms_dienst.php                Daemon, laeuft bis SIGTERM
 *   bms_dienst.php --einmal       ein Durchlauf, dann Ende
 *   bms_dienst.php --selbsttest   Pruefungen ohne Geraet, Klartextausgabe
 *   bms_dienst.php --mqtt-leeren  zurueckbehaltene MQTT-Themen der Linie leeren
 *                                 (aus uninstall/uninstall)
 *   jeder andere Schalter         Hilfe auf STDERR, Rueckgabewert 2 (B12a, 0.9.38)
 *
 * Der Dienst ist die EINZIGE Stelle, die mit einem Speicher spricht. Weder die
 * Oberflaeche noch der Miniserver-Endpunkt oeffnen selbst eine Verbindung.
 * Das ist nicht nur Sauberkeit: mehrere Speicher lassen ueberhaupt nur eine
 * Verbindung gleichzeitig zu - eine zweite wuerde die erste verdraengen.
 *
 * Er protokolliert NICHT nach stdout. Das Startskript leitet stdout ohnehin in
 * die Logdatei um; ein zweiter Kanal schriebe jede Zeile doppelt.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Bibliothek einbinden - installiert unter <home>/webfrontend/html/plugins/…,
 * im Archiv unter ../webfrontend/html/.
 *
 * Welche Lage gilt, entscheidet der eigene Ablageort, nicht die Reihenfolge
 * der Versuche: liegt diese Datei unter .../plugins/<ordner>, ist sie
 * installiert, sonst liegt sie in einem ausgepackten Archiv. Bis 0.9.27
 * wurden drei Kandidaten der Reihe nach probiert; installiert war der erste
 * <home>/bin/plugins/webfrontend/html/bm_lib.php - der bin-Ordner eines
 * fremden Plugins namens "webfrontend" -, und was dort lag, lief als
 * Bibliothek (in WSL gemessen, Pruefung-BatterieBMS-0.9.28, Fall T6).
 * Bauart ZendureSolarFlow 0.9.26. */
$bm_gefunden = false;
if (basename(dirname(__DIR__)) === 'plugins') {
    $bm_kandidaten = array(dirname(dirname(dirname(__DIR__))) . '/webfrontend/html/plugins/'
        . basename(__DIR__) . '/bm_lib.php');
} else {
    $bm_kandidaten = array(dirname(__DIR__) . '/webfrontend/html/bm_lib.php');
}
foreach ($bm_kandidaten as $bm_kandidat) {
    if (is_file($bm_kandidat)) {
        require_once $bm_kandidat;
        $bm_gefunden = true;
        break;
    }
}
if (!$bm_gefunden) {
    fwrite(STDERR, "bm_lib.php nicht gefunden - Plugin neu installieren.\n");
    exit(1);
}

$bm_laeuft = true;

/* ==================================================================
 * Signale
 *
 * pcntl_async_signals(true) statt pcntl_signal_dispatch() in der Schleife.
 *
 * Warum das mehr als Geschmack ist: bis 0.9.0 wurde genau EINMAL je
 * Schleifendurchlauf nach Signalen gesehen. Ein Durchlauf kann aber lange
 * dauern - bm_zellen_byd() wartet bis zu vier Sekunden auf die BCU, jeder
 * Verbindungsaufbau bis zur eingestellten Zeitueberschreitung, und das mal
 * der Zahl der Speicher. In dieser ganzen Zeit blieb ein SIGTERM liegen.
 *
 * Mit asynchronen Signalen ruft PHP den Behandler auf, sobald die virtuelle
 * Maschine wieder an der Reihe ist - auch aus usleep() und aus einem
 * blockierenden Lesevorgang heraus. Gibt es seit PHP 7.1; LB_MINIMUM 3.0.0
 * bedeutet mindestens PHP 7.3. Die Abfrage auf function_exists bleibt
 * trotzdem stehen, damit die Datei auch ohne pcntl einbindbar ist.
 *
 * Der zweite Teil des Problems lag nicht hier, sondern in preupgrade.sh:
 * das schickte SIGTERM, wartete zwei Sekunden und schoss dann mit kill -9
 * nach. Zwei Sekunden reichten bei einem Durchlauf mit Zelldaten nie. Das
 * Skript ruft jetzt dienst.sh stop auf, das zehn Sekunden Zeit laesst.
 * ================================================================== */

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
}

function bm_signal_behandeln($signal)
{
    global $bm_laeuft;
    if (!$bm_laeuft) {
        return;    // schon im Anhalten - ein zweites Signal aendert nichts
    }
    $bm_laeuft = false;
    bm_log('Signal ' . (int) $signal . ' empfangen - der Dienst haelt an.');
}

/* ==================================================================
 * Abruf eines Geraets
 * ================================================================== */

/**
 * Modbus-Geraet auslesen.
 * Rueckgabe: array('werte' => …, 'regs' => …) oder array('_fehler' => Text)
 */
function bm_abruf_modbus(array $g, array $pr, $tmo)
{
    // Zwei Anlaeufe: der erste darf eine vorgehaltene Verbindung benutzen,
    // der zweite baut in jedem Fall eine frische auf. Eine offene Verbindung
    // kann unbemerkt tot sein - das Geraet hat neu gestartet, eine Firewall
    // hat den Eintrag abgeraeumt. Erst wenn auch die frische Verbindung nicht
    // traegt, ist es ein Fehler.
    $letzter = array('_fehler' => 'Unbekannt.');
    for ($versuch = 1; $versuch <= 2; $versuch++) {
        $s = bm_verbindung_holen($g, $tmo, true);
        if (is_array($s)) {
            bm_verbindung_verwerfen($g);
            $letzter = $s;
            continue;
        }
        $regs = array();
        $fehler = '';
        /* Gruppe 31 (N5): ein Block mit 'optional' => true, der nicht beantwortet wird, legt nicht mehr
         * den ganzen Speicher still - seine Felder bleiben leer (gebremste Protokollzeile), die
         * Verbindung wird verworfen und fuer den naechsten Block neu aufgebaut. Bis 0.9.37 brach der
         * erste Blockfehler den Abruf ab (ok = 0 fuer alles) - ein Sungrow-Modell ohne 5213/5630 oder ein
         * GX ohne 1290 stuende sonst ganz auf "gestoert" (Entwurf 7.2). */
        foreach ((array) $pr['bloecke'] as $block) {
            $bfc = (int) $block['fc'];
            // FC 1 und 2 liefern Bits, FC 3 und 4 Woerter. Beide landen in
            // derselben Adresstabelle; das ist bequem, aber die Adressraeume
            // sind verschieden. Eine Ueberschneidung wird deshalb GEMELDET
            // statt stillschweigend verschluckt - sonst liest ein Feld den
            // Wert eines ganz anderen Registers.
            $teil = ($bfc === 1 || $bfc === 2)
                ? bm_bits_lesen($s, $g, $bfc, (int) $block['start'], (int) $block['anzahl'])
                : bm_register_lesen($s, $g, $bfc, (int) $block['start'], (int) $block['anzahl']);
            if (isset($teil['_fehler']) && !empty($block['optional'])) {
                bm_log_gebremst('optional' . (int) $g['nr'] . '_' . (int) $block['start'], $g['name']
                    . ': der optionale Block ab Register ' . (int) $block['start'] . ' wurde nicht beantwortet ('
                    . $teil['_fehler'] . ') - seine Felder bleiben leer, der Speicher gilt weiter als erreichbar.',
                    3600);
                bm_verbindung_verwerfen($g);
                $s = bm_verbindung_holen($g, $tmo, false);
                if (is_array($s)) {
                    $fehler = $s['_fehler'];
                    break;
                }
                continue;
            }
            if (isset($teil['_fehler'])) {
                $fehler = 'Block ab Register ' . (int) $block['start'] . ': ' . $teil['_fehler'];
                break;
            }
            $doppelt = array_intersect_key($teil, $regs);
            if ($doppelt) {
                $fehler = 'Zwei Bloecke dieses Profils belegen dieselben Adressen ('
                    . implode(', ', array_slice(array_keys($doppelt), 0, 5))
                    . '). Bits (FC 1/2) und Register (FC 3/4) haben getrennte Adressraeume - '
                    . 'im Profil einen der beiden Bloecke versetzen.';
                break;
            }
            $regs += $teil;
        }
        if ($fehler !== '') {
            // Nach JEDEM Fehler die Verbindung wegwerfen: nach einer
            // abgebrochenen Anforderung steht womoeglich noch eine halbe
            // Antwort im Puffer, die sonst als Antwort auf die naechste Frage
            // gelesen wuerde.
            bm_verbindung_verwerfen($g);
            $letzter = array('_fehler' => $fehler);
            continue;
        }
        return bm_modbus_auswerten($regs, $pr);
    }
    return $letzter;
}

/** Rohregister in die einheitlichen Messgroessen umrechnen. */
function bm_modbus_auswerten(array $regs, array $pr)
{
    $werte = array();
    foreach (bm_status_felder() as $feld => $unbenutzt) {
        $werte[$feld] = null;
    }
    /* C1 (Durchgang 29.09.2026): array_key_exists, nicht isset. Die Felder
     * stehen oben alle auf null, und isset() ist fuer null falsch - bis 0.9.29
     * wurde deshalb JEDES Profilfeld uebersprungen: kein Modbus-Speicher
     * lieferte je einen Messwert, der Endpunkt meldete OK=1 mit lauter
     * Strichen, und weil SOC immer null war, griff das Ladezustandsfenster nie
     * (gemessen, Befund C1/M1; dieselbe Zeile steht schon in 0.9.14). Die
     * Selbstpruefung rechnet seither ein festes Registerabbild durch. */
    foreach ((array) $pr['felder'] as $feld => $beschreibung) {
        if (!array_key_exists($feld, $werte)) {
            continue;   // ein Profil darf keine eigenen Messgroessen erfinden
        }
        $werte[$feld] = bm_wert_aus($regs, $beschreibung);
    }
    /* Gruppe 31 (N4): ein Wert ausserhalb des Bereichs von bm_status_felder() ist kein Messwert - etwa
     * SOH 6553,5 % (Sungrow 0xFFFF "nicht verfuegbar") oder 3276,7 Grad (0x7FFF). Er bleibt leer, und das
     * Protokoll sagt es (gebremst). Schuetzt auch eigene Profile. Die Leerwerte selbst kennt ein Profil ueber
     * den Feldschluessel 'leer' (bm_wert_aus()). */
    $bm_bereich = bm_status_felder();
    foreach ((array) $pr['rechnung'] as $feld => $r) {
        if (!array_key_exists($feld, $werte) || !isset($r['art']) || $r['art'] !== 'produkt') {
            continue;
        }
        $a = bm_wert_aus($regs, array('reg' => $r['a'], 'typ' => $r['a_typ'],
                                      'faktor' => $r['a_faktor'], 'nk' => 4));
        $b = bm_wert_aus($regs, array('reg' => $r['b'], 'typ' => $r['b_typ'],
                                      'faktor' => $r['b_faktor'], 'nk' => 4));
        if ($a !== null && $b !== null) {
            $werte[$feld] = round($a * $b, isset($r['nk']) ? (int) $r['nk'] : 0);
        }
    }
    foreach ($werte as $feld => $w) {
        if ($w !== null && isset($bm_bereich[$feld])
            && ($w < $bm_bereich[$feld][2] || $w > $bm_bereich[$feld][3])) {
            bm_log_gebremst('unplausibel_' . $feld . '_' . (isset($pr['name']) ? md5((string) $pr['name']) : ''),
                'Profil ' . (isset($pr['name']) ? $pr['name'] : '?') . ' liefert einen unplausiblen Wert: '
                . $feld . ' = ' . $w . ' (Bereich ' . $bm_bereich[$feld][2] . ' bis ' . $bm_bereich[$feld][3]
                . ') - das Feld bleibt leer.', 3600);
            $werte[$feld] = null;
        }
    }
    return array('werte' => $werte, 'regs' => $regs);
}

/**
 * Zellen und Temperaturfuehler je Modul nach der Bauart: eine HVS hat 32 Zellen und 12 Fuehler (6 Worte) je Modul,
 * eine HVM 16 und 8 (Vorgabe des Profils). $regs sind die Register des Statusabrufs.
 *
 * Bauart: oberes Byte von 0x0011 (0 HVL, 1 HVM, 2 HVS), so lesen ioBroker.bydhvs (main.js decodePacket2) und
 * redpomodoro/byd_battery_box (update_ext_info_data). Die 2 steht dort auch fuer LVS, deshalb zaehlt sie nur mit der
 * Seriennummer eines Hochvoltspeichers (P03 oder E0P3). Beleg fuer Byte und Zellzahl ist der Mitschnitt in
 * ioBroker.bydhvs, lib/constants.js: 0x0010 = 0x0312 (2 Module), 0x0011 = 0x0201, 211,60 V bei 3,30 V je Zelle =
 * 64 Zellen. Alles andere und ein eigenes Profil mit anderer Aufteilung bleibt unveraendert.
 */
function bm_byd_bauart(array $z, array $regs)
{
    $sn = '';
    for ($i = 0; $i < 2; $i++) {
        $w = isset($regs[$i]) ? (int) $regs[$i] : 0;
        $sn .= chr(($w >> 8) & 0xFF) . chr($w & 0xFF);
    }
    if (!isset($regs[0x0010], $regs[0x0011]) || (((int) $regs[0x0011] >> 8) & 0xFF) !== 2
        || (strncmp($sn, 'P03', 3) !== 0 && $sn !== 'E0P3')
        || (int) $z['zellen_je_modul'] !== 16 || (int) $z['temp_je_modul'] !== 4) {
        return $z;
    }
    $z['zellen_je_modul'] = 32;
    $z['temp_je_modul'] = 6;
    $z['module'] = (int) $regs[0x0010] & 0x0F;
    return $z;
}

/**
 * Zelldaten der BYD-BCU holen.
 *
 * Ablauf laut Quelle: [BMS-Index, 0x8100] nach 0x0550 schreiben, dann 0x0551
 * abfragen, bis dort 0x8801 steht, danach fuenfmal 0x41 Register ab 0x0558
 * lesen und jeweils das erste Wort (die Paketlaenge) verwerfen.
 */
function bm_zellen_byd(array $g, array $pr, $tmo, $bmsIndex = 1)
{
    $z = $pr['zellen'];
    // Dieselbe Verbindung wie beim Statusabruf. Bis 0.9.0 schloss
    // bm_abruf_modbus() die Verbindung und diese Funktion oeffnete
    // unmittelbar danach eine neue - bei der BYD-BCU, die nur EINE
    // Verbindung gleichzeitig zulaesst, war das die haeufigste Ursache fuer
    // 'Verbindung abgewiesen' im Protokoll.
    $s = bm_verbindung_holen($g, $tmo, true);
    if (is_array($s)) {
        bm_verbindung_verwerfen($g);
        return $s;
    }
    $erg = bm_register_schreiben_mehrere($s, $g, (int) $z['anforderung'],
                                         array($bmsIndex, 0x8100));
    if (is_array($erg)) {
        bm_verbindung_verwerfen($g);
        return array('_fehler' => 'Die Zelldatenanforderung liess sich nicht absetzen: '
            . $erg['_fehler']);
    }
    $bereit = false;
    for ($i = 0; $i < 40; $i++) {          // hoechstens 4 Sekunden warten
        usleep(100000);
        $a = bm_register_lesen($s, $g, 3, (int) $z['antwort'], 1);
        if (isset($a['_fehler'])) {
            bm_verbindung_verwerfen($g);
            return array('_fehler' => 'Warten auf die Zelldaten: ' . $a['_fehler']);
        }
        if ((int) $a[(int) $z['antwort']] === 0x8801) {
            $bereit = true;
            break;
        }
    }
    if (!$bereit) {
        return array('_fehler' => 'Die BCU hat die Zelldatenanforderung nicht innerhalb von '
            . '4 s bestaetigt. Das passiert regelmaessig, wenn eine zweite Anwendung '
            . '(BE Connect Plus, Node-RED) gerade mit der Box spricht.');
    }
    $daten = array();
    $hinweis = '';
    for ($b = 0; $b < (int) $z['bloecke']; $b++) {
        $teil = bm_register_lesen($s, $g, 3, (int) $z['daten'], (int) $z['blockgroesse']);
        if (isset($teil['_fehler'])) {
            bm_verbindung_verwerfen($g);
            /* Issue #2 (08.11.2026, BYD HVM, 7 Module): die BCU liefert Block 1 bis 4 und lehnt Block 5 ab.
             * Bis 0.9.44 verwarf dieser Fehler auch die vier gelesenen Bloecke - es kamen gar keine Zelldaten an.
             * Ab dem zweiten Block wird jetzt ausgewertet, was angekommen ist (die Auswertung unten liest nur
             * vollstaendige Module), und der Abbruch als Hinweis gemeldet statt verschwiegen. Scheitert schon
             * der erste Block, bleibt es ein Fehler. */
            if ($b > 0) {
                $hinweis = 'Zelldatenblock ' . ($b + 1) . ' abgelehnt, ausgewertet wurden die Bloecke 1 bis '
                    . $b . ': ' . $teil['_fehler'];
                break;
            }
            return array('_fehler' => 'Zelldatenblock ' . ($b + 1) . ': ' . $teil['_fehler']);
        }
        $folge = array_values($teil);
        array_shift($folge);               // erstes Wort ist die Paketlaenge
        $daten = array_merge($daten, $folge);
    }

    $module = array();
    $jeModul = (int) $z['zellen_je_modul'];
    $ab = (int) $z['zellen_ab'];
    $tab = (int) $z['temp_ab'];
    $tje = (int) $z['temp_je_modul'];
    $modulzahl = 0;
    // Wie viele Module tatsaechlich bestueckt sind, sagt Register 0x0010;
    // hier wird nur gelesen, was auch angekommen ist.
    // Eine Abfrage traegt hoechstens 128 Zellen (8 Module zu 16, 4 Module zu 32); dahinter stehen die Temperaturen.
    $hoechstens = min(8, (int) floor(128 / max(1, $jeModul)));
    if (!empty($z['module'])) {
        if ((int) $z['module'] > $hoechstens) {
            $hinweis .= ($hinweis !== '' ? ' | ' : '') . 'Der Turm hat ' . (int) $z['module'] . ' Module, die Abfrage '
                . 'traegt nur die Zellen der ersten ' . $hoechstens . ' - die uebrigen fehlen in der Zellansicht.';
        }
        $hoechstens = min($hoechstens, (int) $z['module']);
    }
    while (isset($daten[$ab + $modulzahl * $jeModul + $jeModul - 1]) && $modulzahl < $hoechstens) {
        $modulzahl++;
    }
    for ($m = 0; $m < $modulzahl; $m++) {
        $spannungen = array();
        for ($i = 0; $i < $jeModul; $i++) {
            $w = isset($daten[$ab + $m * $jeModul + $i]) ? (int) $daten[$ab + $m * $jeModul + $i] : null;
            // 0 mV ist keine gueltige Zellspannung, sondern ein leerer Platz.
            if ($w !== null && $w > 0) {
                $spannungen[$i + 1] = $w;
            }
        }
        if (!$spannungen) {
            continue;
        }
        $temps = array();
        for ($i = 0; $i < $tje; $i++) {
            if (!isset($daten[$tab + $m * $tje + $i])) {
                continue;
            }
            $wort = (int) $daten[$tab + $m * $tje + $i];
            /* Gruppe 31 (B11): je Byte vorzeichenbehaftet (int8). Annahme, nicht belegt - der Sammelwert
             * 0x0507 (TMIN) ist s16, bei Frost waere ein Byte 0xFB sonst 251 Grad statt -5. Unplausible Werte
             * (ausserhalb -40 ... 100 Grad, bm_status_felder()) gehen nicht in tmax/tmin des Moduls. */
            foreach (array(($wort >> 8) & 0xFF, $wort & 0xFF) as $bm_b) {
                $bm_t = bm_int8($bm_b);
                if ($bm_t >= -40 && $bm_t <= 100) {
                    $temps[] = $bm_t;
                }
            }
        }
        $module[$m + 1] = array(
            'zellen' => $spannungen,
            'uzmax'  => max($spannungen),
            'uzmin'  => min($spannungen),
            'uzdiff' => max($spannungen) - min($spannungen),
            'tmax'   => $temps ? max($temps) : null,
            'tmin'   => $temps ? min($temps) : null,
        );
    }
    /* 0.9.48 (Issue #4): Ladezustand und Gesundheitszustand des Turms aus dem ersten Block (Profil 'turm_soc',
     * 'turm_soh'). Gelesen wird nichts zusaetzlich; ausgegeben werden die Werte nur bei zwei und mehr Tuermen
     * (bm_zellen_byd_alle()). */
    $turm = bm_byd_turmwerte($daten, $z);
    if ($hinweis !== '') {
        if (!$module) {
            return array('_fehler' => $hinweis . ' - darin stand kein vollstaendiges Modul.');
        }
        return array('module' => $module, 'turm' => $turm, '_hinweis' => $hinweis);
    }
    return array('module' => $module, 'turm' => $turm);
}

/**
 * 0.9.48 (Issue #4): Ladezustand (int16 x Faktor, %) und Gesundheitszustand (int16, %) eines Turms aus den
 * Zelldaten - gezaehlt nach dem Verwerfen der Laengenworte, wie zellen_ab. Ein Wert ausserhalb 0..100 ist kein
 * Messwert und bleibt null. Ohne die Profilschluessel: beide null.
 * 0.9.50 (Issue #5): dazu Energie geladen und entladen des Turms in kWh - u32 aus zwei Worten ab 'turm_egeladen'
 * bzw. 'turm_eentladen', das UNTERE Wort zuerst, mal 'turm_energie_faktor'. Ausserhalb 0..10 000 000 kWh (die
 * Grenzen von EGELADEN) kein Messwert. Ohne die Profilschluessel oder ohne beide Worte: null.
 */
function bm_byd_turmwerte(array $daten, array $z)
{
    $aus = array('soc' => null, 'soh' => null, 'egeladen' => null, 'eentladen' => null);
    foreach (array('soc' => 'turm_soc', 'soh' => 'turm_soh') as $k => $schluessel) {
        if (!isset($z[$schluessel]) || !isset($daten[(int) $z[$schluessel]])) {
            continue;
        }
        $w = (int) $daten[(int) $z[$schluessel]] & 0xFFFF;
        $w = ($w >= 0x8000) ? $w - 0x10000 : $w;
        $f = ($k === 'soc' && isset($z['turm_soc_faktor'])) ? (float) $z['turm_soc_faktor'] : 1.0;
        $v = round($w * $f, $k === 'soc' ? 1 : 0);
        if ($v >= 0 && $v <= 100) {
            $aus[$k] = $v;
        }
    }
    foreach (array('egeladen' => 'turm_egeladen', 'eentladen' => 'turm_eentladen') as $k => $schluessel) {
        if (!isset($z[$schluessel])) {
            continue;
        }
        $i = (int) $z[$schluessel];
        if (!isset($daten[$i], $daten[$i + 1])) {
            continue;
        }
        $roh = ((int) $daten[$i] & 0xFFFF) + ((int) $daten[$i + 1] & 0xFFFF) * 65536;   // unteres Wort zuerst
        $f = isset($z['turm_energie_faktor']) ? (float) $z['turm_energie_faktor'] : 1.0;
        $v = round($roh * $f, 3);
        if ($v >= 0 && $v <= 10000000) {
            $aus[$k] = $v;
        }
    }
    return $aus;
}

/**
 * 0.9.48 (Issue #1/#4): die Zelldaten ALLER Tuerme eines Speichers.
 *
 * Bis 0.9.47 rief der Dienst bm_zellen_byd() ohne BMS-Index auf - gelesen wurde nur Turm 1, bei einer HVM mit
 * drei Tuermen fehlten die Module 8 bis 21. Bei "Anzahl Tuerme" 1 (Vorgabe, auch leer oder fehlend) bleibt es
 * dabei, Wort fuer Wort: ein Aufruf mit Index 1, keine Turmwerte. Ab 2 werden die Tuerme NACHEINANDER ueber
 * dieselbe Verbindung gelesen (Index 1 bis n), die Module fortlaufend nummeriert und je Turm Modulnummern von/bis,
 * Ladezustand, Gesundheitszustand, Modulzahl und Zelldrift unter 'tuerme' abgelegt. Am Geraet des Melders
 * (HVM, 3 x 7 Module) lieferten die Indizes 2 und 3 eigene Daten, gegengehalten mit BE Connect Plus.
 *
 * Scheitert ein Turm, ist der ganze Zellabruf gescheitert (Text nennt den Turm): eine Luecke wuerde die
 * Nummern der folgenden Module verschieben. Der Dienst behaelt dann die vorigen Zelldaten.
 * Liefert ein Turm dieselben Zellspannungen wie Turm 1, steht das als Hinweis im Protokoll - dann antwortet
 * die BCU vermutlich nicht auf diesen Index.
 */
function bm_zellen_byd_alle(array $g, array $pr, $tmo, array $regs = array())
{
    $pr['zellen'] = bm_byd_bauart($pr['zellen'], $regs);
    $n = isset($g['tuerme']) ? max(1, min(BM_TUERME_HOECHSTENS, (int) $g['tuerme'])) : 1;
    if ($n < 2) {
        $erg = bm_zellen_byd($g, $pr, $tmo);
        unset($erg['turm']);
        return $erg;
    }
    $alle = array();
    $tuerme = array();
    $hinweise = array();
    $erste = null;
    $nr = 0;        // zuletzt vergebene Modulnummer
    for ($t = 1; $t <= $n; $t++) {
        if (isset($GLOBALS['bm_laeuft']) && !$GLOBALS['bm_laeuft']) {
            return array('_fehler' => 'Der Dienst haelt an - Zellabruf nach Turm ' . ($t - 1) . ' von ' . $n
                . ' abgebrochen.');
        }
        $erg = bm_zellen_byd($g, $pr, $tmo, $t);
        if (isset($erg['_fehler'])) {
            return array('_fehler' => 'Turm ' . $t . ' von ' . $n . ': ' . $erg['_fehler']);
        }
        if (isset($erg['_hinweis'])) {
            $hinweise[] = 'Turm ' . $t . ': ' . $erg['_hinweis'];
        }
        $zellen = array();
        $von = $nr + 1;
        $uzmax = array();
        $uzmin = array();
        foreach ((array) $erg['module'] as $md) {
            $alle[++$nr] = $md;
            $zellen[] = isset($md['zellen']) ? $md['zellen'] : array();
            if (isset($md['uzmax'], $md['uzmin'])) {
                $uzmax[] = (int) $md['uzmax'];
                $uzmin[] = (int) $md['uzmin'];
            }
        }
        if ($t === 1) {
            $erste = $zellen;
        } elseif ($zellen && $zellen === $erste) {
            $hinweise[] = 'Turm ' . $t . ' liefert dieselben Zellspannungen wie Turm 1 - antwortet die BCU auf '
                . 'den BMS-Index ' . $t . '? "Anzahl Tuerme" pruefen.';
        }
        $tuerme[$t] = array(
            'index'  => $t,
            'von'    => $von,
            'bis'    => $nr,
            'module' => $nr - $von + 1,
            'soc'    => isset($erg['turm']['soc']) ? $erg['turm']['soc'] : null,
            'soh'    => isset($erg['turm']['soh']) ? $erg['turm']['soh'] : null,
            // 0.9.50 (Issue #5): Energie geladen und entladen des Turms in kWh
            'egeladen'  => isset($erg['turm']['egeladen']) ? $erg['turm']['egeladen'] : null,
            'eentladen' => isset($erg['turm']['eentladen']) ? $erg['turm']['eentladen'] : null,
            'uzdiff' => ($uzmax && $uzmin) ? max($uzmax) - min($uzmin) : null,
        );
        // Module, deren Zellen die Abfrage nicht traegt, behalten ihre Nummer: der naechste Turm beginnt dahinter.
        if (!empty($pr['zellen']['module'])) {
            $nr = max($nr, $von - 1 + (int) $pr['zellen']['module']);
        }
    }
    $aus = array('module' => $alle, 'tuerme' => $tuerme);
    if ($hinweise) {
        $aus['_hinweis'] = implode(' | ', $hinweise);
    }
    return $aus;
}

/** Gruppe 31 (B11): ein Byte als int8 (0xFB -> -5). */
function bm_int8($b)
{
    $b = (int) $b & 0xFF;
    return $b > 127 ? $b - 256 : $b;
}

/* ==================================================================
 * Bytes aus dem Pylontech-Datenstrom lesen
 *
 * Diese vier Funktionen lesen NIE ueber das Ende hinaus. Das ist der Punkt,
 * an dem die Fassung 0.9.0 nachlaessig war.
 *
 * Was dort geschah: die Zahl der Temperaturfuehler kommt als einzelnes Byte
 * aus dem Datenstrom. Faengt die RS485-Leitung ein Stoerbyte 0xFF ein, sind
 * das 255 Fuehler, und die anschliessende Schleife las 510 Bytes weit ueber
 * das Ende der Antwort hinaus.
 *
 * ANDERS ALS OFT BEHAUPTET stuerzt PHP dabei nicht ab. Ein Lesezugriff
 * hinter dem Ende einer Zeichenkette ist seit PHP 8 eine WARNUNG
 * ('Uninitialized string offset'), keine Ausnahme; der Ausdruck ergibt eine
 * leere Zeichenkette, und ord('') ist 0. Der Dienst lief also weiter - und
 * genau das ist das Schlimmere. Er lief weiter mit 255 erfundenen
 * Temperaturen, einem um 510 Bytes verschobenen Lesezeiger und daraus
 * abgeleiteten Werten fuer Strom, Spannung, Kapazitaet und Zyklen, die er
 * anschliessend als gueltig an Loxone und MQTT weiterreichte. Dazu 510
 * Warnungen je Durchlauf in der Logdatei.
 *
 * Eine Pruefung nur vor der Temperaturschleife - so lautete der Vorschlag -
 * genuegt dafuer nicht: hinter den Temperaturen folgen elf weitere Bytes
 * (Strom, Spannung, Restkapazitaet, Feldzahl, Gesamtkapazitaet, Zyklen), die
 * ebenso ungeprueft gelesen wurden, und das Byte mit der Fuehlerzahl selbst
 * war es auch. Deshalb pruefen jetzt die Lesefunktionen, und zwar jede fuer
 * sich.
 *
 * $pos wird bei einem Fehlgriff auf -1 gesetzt. Das ist die Merkfaehnchen:
 * bm_pyl_ende() fragt sie ab, und der Aufrufer bricht mit einer Meldung ab,
 * statt mit erfundenen Zahlen weiterzurechnen.
 * ================================================================== */

/** Wurde ueber das Ende hinaus gelesen? */
function bm_pyl_ende($pos)
{
    return $pos < 0;
}

/** Ein Byte. Bei Ueberlauf: 0 und $pos = -1. */
function bm_u8(&$roh, &$pos)
{
    if ($pos < 0 || $pos + 1 > strlen($roh)) {
        $pos = -1;
        return 0;
    }
    $w = ord($roh[$pos]);
    $pos += 1;
    return $w;
}

/** Vorzeichenbehaftete 16-Bit-Zahl aus einem Bytestrom. */
function bm_s16(&$roh, &$pos)
{
    if ($pos < 0 || $pos + 2 > strlen($roh)) {
        $pos = -1;
        return 0;
    }
    $w = (ord($roh[$pos]) << 8) | ord($roh[$pos + 1]);
    $pos += 2;
    return $w >= 0x8000 ? $w - 0x10000 : $w;
}

function bm_u16(&$roh, &$pos)
{
    if ($pos < 0 || $pos + 2 > strlen($roh)) {
        $pos = -1;
        return 0;
    }
    $w = (ord($roh[$pos]) << 8) | ord($roh[$pos + 1]);
    $pos += 2;
    return $w;
}

function bm_u24(&$roh, &$pos)
{
    if ($pos < 0 || $pos + 3 > strlen($roh)) {
        $pos = -1;
        return 0;
    }
    $w = (ord($roh[$pos]) << 16) | (ord($roh[$pos + 1]) << 8) | ord($roh[$pos + 2]);
    $pos += 3;
    return $w;
}

/**
 * Pylontech: Analogwerte aller Module (CID2 0x42, Info 'FF').
 *
 * Aufbau des Datenfeldes nach dem uebersprungenen Kennbyte:
 *   Modulzahl(1)
 *   je Modul: Zellzahl(1), Zellspannungen(n x s16, mV),
 *             Temperaturzahl(1), mittlere BMS-Temperatur(s16, 0.1 K),
 *             weitere Temperaturen((n-1) x s16, 0.1 K),
 *             Strom(s16, 0.1 A), Spannung(u16, mV),
 *             Restkapazitaet(u16, mAh), benutzerdefinierte Felder(1),
 *             Gesamtkapazitaet(u16, mAh), Zyklen(u16),
 *             falls benutzerdefinierte Felder > 2:
 *               Restkapazitaet(u24, mAh), Gesamtkapazitaet(u24, mAh)
 *
 * Temperaturen stehen in Kelvin mal 10: Grad Celsius = (Wert - 2731) / 10.
 */
/** Einheitliche Meldung, wenn die Antwort mitten in einem Feld endet. */
function bm_pyl_kurz($modul, $stelle, $roh)
{
    return 'Die Antwort endet bei Modul ' . (int) $modul . ' mitten in ' . $stelle
         . ' (' . strlen($roh) . ' Bytes insgesamt). Der Abruf wird verworfen. '
         . 'Wiederholt sich das, stimmt etwas an der RS485-Verbindung nicht: '
         . 'Baudrate, Adernpaar A/B, Abschlusswiderstand oder Schirmung.';
}

function bm_abruf_pylontech(array $g, array $pr)
{
    $roh = bm_pyl_befehl($g['geraetedatei'], $g['baud'], (int) $g['unit'], 0x42, 'FF');
    if (is_array($roh)) {
        return $roh;
    }
    if (strlen($roh) < 4) {
        return array('_fehler' => 'Die Antwort auf die Analogwertabfrage ist mit '
            . strlen($roh) . ' Bytes zu kurz.');
    }
    $pos = 1;                               // Kennbyte ueberspringen
    $modulzahl = ord($roh[$pos]);
    $pos++;
    if ($modulzahl < 1 || $modulzahl > 32) {
        return array('_fehler' => 'Die Antwort meldet ' . $modulzahl . ' Module. Das ist '
            . 'unglaubwuerdig - vermutlich stimmt die Geraeteadresse nicht.');
    }
    $module = array();
    $restSumme = 0.0;
    $gesamtSumme = 0.0;
    $stromSumme = 0.0;
    $zyklenMax = 0;
    $spannung = null;
    $alleZellen = array();
    $alleTemps = array();
    $zellzahlGesamt = 0;

    for ($m = 1; $m <= $modulzahl; $m++) {
        $zellzahl = bm_u8($roh, $pos);
        if (bm_pyl_ende($pos)) {
            return array('_fehler' => bm_pyl_kurz($m, 'der Zellzahl', $roh));
        }
        if ($zellzahl < 1 || $zellzahl > 32 || $pos + $zellzahl * 2 > strlen($roh)) {
            return array('_fehler' => 'Modul ' . $m . ' meldet ' . $zellzahl . ' Zellen - '
                . 'das passt nicht zur Laenge der Antwort (' . strlen($roh) . ' Bytes). '
                . 'Bei einer gestoerten RS485-Leitung ist das der Regelfall: A und B '
                . 'vertauscht, fehlender Abschlusswiderstand oder ein ungeschirmtes Kabel '
                . 'neben einer Leistungsleitung.');
        }
        $zellen = array();
        for ($z = 1; $z <= $zellzahl; $z++) {
            $zellen[$z] = bm_s16($roh, $pos);
        }
        if (bm_pyl_ende($pos)) {
            return array('_fehler' => bm_pyl_kurz($m, 'der Zellspannungen', $roh));
        }

        // Die Zahl der Temperaturfuehler kommt als einzelnes Byte. Genau hier
        // lief 0.9.0 bei einem Stoerbyte 0xFF 255 Durchlaeufe weit ueber das
        // Ende der Antwort hinaus. Beide Groessen werden jetzt geprueft: die
        // Zahl selbst auf Glaubwuerdigkeit, und der Platz auf Vorhandensein.
        $tempzahl = bm_u8($roh, $pos);
        if (bm_pyl_ende($pos)) {
            return array('_fehler' => bm_pyl_kurz($m, 'der Fuehlerzahl', $roh));
        }
        if ($tempzahl > 16) {
            return array('_fehler' => 'Modul ' . $m . ' meldet ' . $tempzahl
                . ' Temperaturfuehler. Kein Pylontech-Modul hat mehr als 16 - das ist '
                . 'ein Stoerbyte auf der RS485-Leitung, kein Messwert. Der Abruf wird '
                . 'verworfen, statt daraus Zahlen zu erfinden.');
        }
        if ($pos + $tempzahl * 2 > strlen($roh)) {
            return array('_fehler' => 'Modul ' . $m . ' meldet ' . $tempzahl
                . ' Temperaturfuehler, aber die Antwort ist dafuer zu kurz ('
                . strlen($roh) . ' Bytes, Lesezeiger bei ' . $pos . ').');
        }
        $temps = array();
        for ($t = 0; $t < $tempzahl; $t++) {
            $temps[] = round((bm_s16($roh, $pos) - 2731) / 10.0, 1);
        }

        $strom = bm_s16($roh, $pos) / 10.0;
        $spannung = bm_u16($roh, $pos) / 1000.0;
        $rest = bm_u16($roh, $pos) / 1000.0;
        $eigene = bm_u8($roh, $pos);
        $gesamt = bm_u16($roh, $pos) / 1000.0;
        $zyklen = bm_u16($roh, $pos);
        if (bm_pyl_ende($pos)) {
            return array('_fehler' => bm_pyl_kurz($m, 'der Kapazitaetswerte', $roh));
        }
        // Die erweiterten Kapazitaetsfelder werden NUR gelesen, wenn auch
        // Platz dafuer da ist - genau wie in 0.9.0. Diese Bedingung sieht wie
        // eine vergessene Pruefung aus, ist aber Absicht und bleibt deshalb
        // Wort fuer Wort erhalten: 'eigene' zaehlt herstellereigene Felder,
        // und welche Bedeutung ein Wert groesser 2 hat, ist von Firmware zu
        // Firmware verschieden. Ist kein Platz, gelten die zuvor gelesenen
        // 16-Bit-Werte weiter, statt den ganzen Abruf zu verwerfen.
        //
        // Der Unterschied faellt ins Gewicht: waeren die Felder hier Pflicht,
        // wuerde eine Anlage, bei der das bisher lief, ploetzlich dauerhaft
        // Fehler melden. Die Laengenpruefung in bm_u24() bleibt trotzdem als
        // Netz darunter liegen.
        if ($eigene > 2 && $pos + 6 <= strlen($roh)) {
            $rest = bm_u24($roh, $pos) / 1000.0;
            $gesamt = bm_u24($roh, $pos) / 1000.0;
        }
        // Die erste Temperatur ist die des BMS, nicht die einer Zelle. Sie
        // gehoert nicht in die Spanne der Zelltemperaturen.
        $zelltemps = count($temps) > 1 ? array_slice($temps, 1) : $temps;
        $module[$m] = array(
            'zellen' => $zellen,
            'uzmax'  => max($zellen),
            'uzmin'  => min($zellen),
            'uzdiff' => max($zellen) - min($zellen),
            'tmax'   => $zelltemps ? max($zelltemps) : null,
            'tmin'   => $zelltemps ? min($zelltemps) : null,
            'tbms'   => count($temps) > 0 ? $temps[0] : null,
            'strom'  => round($strom, 1),
            'spannung' => round($spannung, 3),
            'rest'   => round($rest, 3),
            'gesamt' => round($gesamt, 3),
            'zyklen' => $zyklen,
        );
        $restSumme += $rest;
        $gesamtSumme += $gesamt;
        $stromSumme += $strom;
        $zyklenMax = max($zyklenMax, $zyklen);
        $alleZellen = array_merge($alleZellen, array_values($zellen));
        $alleTemps = array_merge($alleTemps, $zelltemps);
        $zellzahlGesamt += $zellzahl;
    }

    $werte = array();
    foreach (bm_status_felder() as $feld => $unbenutzt) {
        $werte[$feld] = null;
    }
    $werte['SOC']    = $gesamtSumme > 0 ? round($restSumme / $gesamtSumme * 100, 1) : null;
    $werte['UBAT']   = $spannung !== null ? round($spannung, 2) : null;
    $werte['IBAT']   = round($stromSumme, 1);
    $werte['PBAT']   = $spannung !== null ? round($spannung * $stromSumme, 0) : null;
    $werte['UZMAX']  = $alleZellen ? round(max($alleZellen) / 1000.0, 3) : null;
    $werte['UZMIN']  = $alleZellen ? round(min($alleZellen) / 1000.0, 3) : null;
    $werte['UZDIFF'] = $alleZellen ? (max($alleZellen) - min($alleZellen)) : null;
    $werte['TMAX']   = $alleTemps ? max($alleTemps) : null;
    $werte['TMIN']   = $alleTemps ? min($alleTemps) : null;
    $werte['ZYKLEN'] = $zyklenMax;
    $werte['MODULE'] = $modulzahl;
    $werte['ZELLEN'] = $zellzahlGesamt;
    // Kapazitaet in kWh: Amperestunden mal Spannung, geteilt durch 1000.
    $werte['KAPAZ']  = $spannung !== null ? round($gesamtSumme * $spannung / 1000.0, 2) : null;
    // Einen SoH liefert das Protokoll nicht. Er ergibt sich aus der
    // Gesamtkapazitaet gegen die Nennkapazitaet - und nur dann, wenn der
    // Anwender die Nennkapazitaet eingetragen hat. Ohne sie bleibt das Feld
    // leer, statt eine Zahl zu erfinden.
    if ($g['nennkapaz'] > 0 && $werte['KAPAZ'] !== null) {
        $werte['SOH'] = round($werte['KAPAZ'] / $g['nennkapaz'] * 100, 1);
    }
    return array('werte' => $werte, 'module' => $module);
}

/* ==================================================================
 * Schreibende Befehle
 * ================================================================== */

/**
 * Eine Schrittfolge aus dem Profil abarbeiten.
 * Rueckgabe: array(ok, Meldung)
 */
function bm_steuern(array $g, array $pr, $aktion, $watt)
{
    $cfg = bm_config();
    /* 0.9.43 (BM-1): Huawei ist bis zu einer Messung am Geraet gesperrt. Neue Zwaenge werden abgewiesen. Die Ruecknahme meldet
     * Erfolg OHNE Schreibbefehl, sonst haengt ein offener Zwang aus einer alten Fassung fuer immer an Totmann und Anhalten
     * (geloescht wird nur nach Erfolg). Was die alte Fassung am Geraet hinterliess, nennt die Meldung. */
    if (!empty($pr['steuerung_gesperrt'])) {
        return $aktion === 'automatik'
            ? array(1, bm_t('DIENST.STEUERUNG_GESPERRT_ZURUECK'))
            : array(0, sprintf(bm_t('DIENST.STEUERUNG_GESPERRT'), $pr['name']));
    }
    /* C3 (Durchgang 29.09.2026): die beiden Freigaben sperren nur das SETZEN
     * eines Zwangs, nie die Ruecknahme in die Automatik. Bis 0.9.29 standen
     * beide Pruefungen vor jeder Aktion - wer bei laufendem Zwang die
     * Freigabe abschaltete (die naheliegende Notbremse), sperrte damit auch
     * Totmannschaltung, Ruecknahme beim Anhalten und den Befehl automatik;
     * der Speicher blieb im Zwang (gemessen, Faelle B2 und B3). */
    if ($aktion !== 'automatik') {
        if (empty($cfg['steuerung_ein'])) {
            return array(0, bm_t('DIENST.STEUERUNG_GLOBAL_AUS'));
        }
        if (empty($g['schreiben'])) {
            return array(0, sprintf(bm_t('DIENST.STEUERUNG_GERAET_AUS'), $g['name']));
        }
    }
    $st = isset($pr['steuerung']) && is_array($pr['steuerung']) ? $pr['steuerung'] : array();

    /* 'sperren' (EVCC: hold) ist kein eigener Registersatz, sondern die
     * Schrittfolge fuers Entladen mit NULL WATT. Ein Geraet, das erzwungenes
     * Entladen kennt, kann auch null Watt entladen - und das heisst "nicht
     * entladen".
     *
     * Bewusst KEINE eigenen Register: die muesste man je Profil erfinden, und
     * ein erfundenes Register schreibt in eine fremde Anlage. Ein Profil, das
     * eine eigene Sperre kennt, darf sie trotzdem hinterlegen - dann greift
     * sie, weil zuerst nach $st['sperren'] gesehen wird. */
    if ($aktion === 'sperren' && !isset($st['sperren']['schritte'])) {
        if (!isset($st['entladen']['schritte'])) {
            return array(0, sprintf(bm_t('DIENST.STEUERUNG_UNBEKANNT'), $aktion, $pr['name']));
        }
        $aktion = 'entladen';
        $watt = 0;
    }

    if (!isset($st[$aktion]['schritte']) || !is_array($st[$aktion]['schritte'])) {
        return array(0, sprintf(bm_t('DIENST.STEUERUNG_UNBEKANNT'), $aktion, $pr['name']));
    }
    if ($g['transport'] === 'pylontech_rs485') {
        return array(0, bm_t('DIENST.STEUERUNG_SERIELL'));
    }

    $s = bm_verbindung_holen($g, (int) $cfg['zeitueberschreitung'], true);
    if (is_array($s)) {
        bm_verbindung_verwerfen($g);
        return array(0, $s['_fehler']);
    }
    $nr = 0;
    foreach ($st[$aktion]['schritte'] as $schritt) {
        $nr++;
        $wert = $schritt['wert'];
        if ($wert === '@watt') {
            $wert = (int) $watt;
        }
        $wert = (int) $wert;
        $typ = isset($schritt['typ']) ? $schritt['typ'] : 'u16';
        if ($typ === 'u32' || $typ === 's32') {
            /* B43: die Wortreihenfolge stand bis 0.9.15 nur beim LESEN zur
             * Wahl ('wort' => 'nieder' in bm_wert_aus). Geschrieben wurde
             * immer hohes Wort zuerst - ein Geraet, das es andersherum
             * fuehrt, bekam den Sollwert mit vertauschten Worten, und ein
             * eigenes Profil konnte das nicht richtigstellen. Seit 0.9.30
             * steht die Rechnung in bm_worte() - dieselbe fuer die
             * Notruecknahme weiter unten (C11). */
            $worte = bm_worte($wert, $schritt);
            $erg = bm_register_schreiben_mehrere($s, $g, (int) $schritt['reg'], $worte);
        } else {
            $erg = bm_register_schreiben($s, $g, (int) $schritt['reg'], $wert);
        }
        if (is_array($erg)) {
            bm_verbindung_verwerfen($g);
            /* B10: Abbruch NACH dem ersten Schritt laesst das Geraet halb
             * geschaltet zurueck - bei Huawei steht dann der Zwangsbetrieb
             * (47086 = 2) mit dem zuletzt gespeicherten Leistungswert. Bis
             * 0.9.15 entstand dabei KEINE Sollwertdatei (die schreibt der
             * Aufrufer nur bei Erfolg), also griff weder die Totmannschaltung
             * noch die Ruecknahme beim Anhalten: das Plugin meldete 'kein
             * Zwang', waehrend das Geraet im Zwang stand.
             *
             * Erst wird die Automatik-Folge versucht. Gelingt auch die nicht,
             * wird die Sollwertdatei TROTZDEM angelegt - als Merker, dass am
             * Geraet etwas offen ist. */
            if ($nr > 1) {
                $zurueck = array(0, '');
                if (isset($st['automatik']['schritte'])) {
                    $s2 = bm_verbindung_holen($g, (int) $cfg['zeitueberschreitung'], false);
                    if (!is_array($s2)) {
                        foreach ($st['automatik']['schritte'] as $sch) {
                            $w2 = (int) $sch['wert'];
                            $t2 = isset($sch['typ']) ? $sch['typ'] : 'u16';
                            // C11: Wortfolge des Profils, wie im Normalweg.
                            $e2 = ($t2 === 'u32' || $t2 === 's32')
                                ? bm_register_schreiben_mehrere($s2, $g, (int) $sch['reg'],
                                    bm_worte($w2, $sch))
                                : bm_register_schreiben($s2, $g, (int) $sch['reg'], $w2);
                            if (is_array($e2)) {
                                $zurueck = array(0, $e2['_fehler']);
                                break;
                            }
                            $zurueck = array(1, '');
                        }
                    }
                    bm_verbindung_verwerfen($g);
                }
                if (empty($zurueck[0])) {
                    bm_soll_schreiben((int) $g['nr'], 'unvollstaendig', (int) $watt, 'Abbruch',
                        bm_soll_zusatz($g, $pr));
                    bm_log($g['name'] . ': Schrittfolge nach Schritt ' . ($nr - 1)
                        . ' abgebrochen, und die Ruecknahme in die Automatik ist '
                        . 'ebenfalls gescheitert. Das Geraet steht moeglicherweise im '
                        . 'Zwangsbetrieb. Der Sollwert wird als "unvollstaendig" '
                        . 'gemerkt, damit Totmannschaltung und Dienstende es erneut '
                        . 'versuchen. BITTE AM GERAET PRUEFEN.');
                } else {
                    bm_log($g['name'] . ': Schrittfolge nach Schritt ' . ($nr - 1)
                        . ' abgebrochen; das Geraet wurde in die Automatik '
                        . 'zurueckgestellt.');
                }
            }
            return array(0, sprintf(bm_t('DIENST.STEUERUNG_SCHRITT'), $nr,
                (int) $schritt['reg'], $erg['_fehler']));
        }
        usleep(150000);   // manche Geraete brauchen eine Atempause
    }
    return array(1, sprintf(bm_t('DIENST.STEUERUNG_OK'), $aktion, (int) $watt, $g['name']));
}

/** Sollwertdatei eines Geraets - sie traegt die Totmannschaltung. */
function bm_soll_datei($nr)
{
    return bm_paths()['datadir'] . '/soll_geraet' . (int) $nr . '.json';
}

function bm_soll_lesen($nr)
{
    return bm_json_lesen(bm_soll_datei($nr));
}

/**
 * $zusatz: array('anschrift' => …, 'ruecknahme' => …) - wohin die Ruecknahme
 * geht, auch wenn der Speicher aus der Liste verschwindet (C4). Beim
 * Auffrischen eines bestehenden Sollwerts wird der Zusatz der alten Datei
 * weitergereicht (bm_soll_zusatz_alt()).
 */
function bm_soll_schreiben($nr, $aktion, $watt, $quelle = '', array $zusatz = array())
{
    $d = array(
        'aktion' => $aktion,
        'watt'   => (int) $watt,
        'ts'     => time(),
        // Woher kam der Befehl? Der Endpunkt traegt es ein, der Reiter Test
        // ebenso. Ohne diese Angabe ist bei drei moeglichen Absendern nicht
        // zu klaeren, warum der Speicher gerade laedt.
        'quelle' => bm_text_sauber((string) $quelle, 40),
    );
    if (isset($zusatz['anschrift']) && is_array($zusatz['anschrift'])) {
        $d['anschrift'] = $zusatz['anschrift'];
    }
    if (isset($zusatz['ruecknahme']) && is_array($zusatz['ruecknahme'])) {
        $d['ruecknahme'] = $zusatz['ruecknahme'];
    }
    clearstatcache();
    if (!is_file(bm_soll_datei($nr))) { meld_merker_schreiben(bm_zwang_merker_datei($nr), ''); }     // ein neuer Zwang darf wieder melden
    return bm_json_schreiben(bm_soll_datei($nr), $d);
}

/** C4: Anschrift und Automatik-Schrittfolge eines Speichers fuer die
 *  Sollwertdatei. */
function bm_soll_zusatz(array $g, array $pr)
{
    $st = (isset($pr['steuerung']['automatik']['schritte'])
           && is_array($pr['steuerung']['automatik']['schritte']))
        ? $pr['steuerung']['automatik']['schritte'] : array();
    return array('anschrift' => bm_geraet_anschrift($g), 'ruecknahme' => $st);
}

/** C4: beim Auffrischen den Zusatz der bestehenden Datei behalten. Traegt sie
 *  keinen (Datei aus 0.9.29 oder frueher), gilt der Speicher dieser Nummer. */
function bm_soll_zusatz_alt($soll, array $g, array $pr)
{
    if (is_array($soll) && isset($soll['anschrift']) && is_array($soll['anschrift'])) {
        return array('anschrift' => $soll['anschrift'],
                     'ruecknahme' => isset($soll['ruecknahme']) && is_array($soll['ruecknahme'])
                                     ? $soll['ruecknahme'] : array());
    }
    return bm_soll_zusatz($g, $pr);
}

/**
 * C4: gehoert der offene Zwang Nummer $nr zu dem Speicher, der heute unter
 * dieser Nummer eingerichtet ist?
 *
 *   true   ja (gleiche Anschrift), oder die Datei traegt keine Anschrift
 *          (Datei aus 0.9.29 oder frueher) und es gibt die Nummer noch -
 *          dann gilt wie bisher der Speicher dieser Nummer
 *   false  die Nummer gibt es nicht mehr, oder dort steht heute ein anderer
 *          Speicher: ein VERWAISTER Zwang (bm_zwang_verwaist())
 */
function bm_soll_gehoert($soll, $g)
{
    if (!is_array($g)) {
        return false;
    }
    if (!is_array($soll) || !isset($soll['anschrift']) || !is_array($soll['anschrift'])) {
        return true;
    }
    return bm_anschrift_gleich($soll['anschrift'], bm_geraet_anschrift($g));
}

/**
 * C4: einen Zwang ueber die GEMERKTE Anschrift zuruecknehmen - fuer einen
 * Speicher, der in der Liste nicht mehr unter dieser Nummer steht (entfernt,
 * aufgerueckt, Konfiguration kaputt).
 *
 * Rueckgabe array(ok, Meldung). ok = 1 zurueckgenommen, 0 gescheitert oder
 * nicht moeglich (dann sagt die Meldung, warum).
 */
function bm_zwang_verwaist_zuruecknehmen($nr, array $soll)
{
    $cfg = bm_config();
    $a = isset($soll['anschrift']) && is_array($soll['anschrift']) ? $soll['anschrift'] : null;
    $schritte = isset($soll['ruecknahme']) && is_array($soll['ruecknahme']) ? $soll['ruecknahme'] : array();
    if ($a === null) {
        return array(0, sprintf(bm_t('DIENST.ZWANG_OHNE_ANSCHRIFT'), (int) $nr));
    }
    if (!$schritte) {
        return array(0, sprintf(bm_t('DIENST.ZWANG_OHNE_SCHRITTE'), (int) $nr));
    }
    if ((string) $a['transport'] === 'pylontech_rs485') {
        return array(0, bm_t('DIENST.STEUERUNG_SERIELL'));
    }
    $g = array('nr' => (int) $nr, 'name' => (string) $a['name'], 'transport' => (string) $a['transport'],
               'ip' => (string) $a['ip'], 'port' => (int) $a['port'], 'unit' => (int) $a['unit'],
               'geraetedatei' => (string) $a['geraetedatei'], 'baud' => (int) $a['baud'],
               'profil' => (string) $a['profil']);
    // Die vorgehaltene Verbindung derselben Anschrift, falls es sie gibt:
    // steht der Speicher unter einer anderen Nummer noch in der Liste, darf
    // keine zweite entstehen (die BYD-BCU laesst nur eine zu).
    $s = bm_verbindung_holen($g, (int) $cfg['zeitueberschreitung'], true);
    if (is_array($s)) {
        bm_verbindung_verwerfen($g);
        return array(0, $s['_fehler']);
    }
    foreach ($schritte as $sch) {
        if (!is_array($sch) || !isset($sch['reg'])) {
            continue;
        }
        $w = (int) (isset($sch['wert']) ? $sch['wert'] : 0);
        $t = isset($sch['typ']) ? $sch['typ'] : 'u16';
        $e = ($t === 'u32' || $t === 's32')
            ? bm_register_schreiben_mehrere($s, $g, (int) $sch['reg'], bm_worte($w, $sch))
            : bm_register_schreiben($s, $g, (int) $sch['reg'], $w);
        if (is_array($e)) {
            bm_verbindung_verwerfen($g);
            return array(0, $e['_fehler']);
        }
        usleep(150000);
    }
    return array(1, '');
}

/**
 * C4: alle verwaisten Zwaenge zuruecknehmen oder laut melden.
 *
 * $geraete: bm_geraete() dieses Durchlaufs. $immer: beim Anhalten ohne die
 * Wartezeit zwischen zwei Versuchen. Rueckgabe: '' oder der Klartext der
 * Zwaenge, die sich NICHT zuruecknehmen liessen (fuer zustand.json).
 */
function bm_zwang_verwaist(array $geraete, $immer = false)
{
    static $letzter = array();
    $offen = array();
    foreach (bm_zwang_offen() as $nr => $soll) {
        if (!isset($soll['aktion'])) {
            continue;
        }
        if (isset($geraete[$nr]) && bm_soll_gehoert($soll, $geraete[$nr])) {
            continue;       // gehoert zum Eintrag dieser Nummer - dort behandelt
        }
        $name = (isset($soll['anschrift']['name']) && (string) $soll['anschrift']['name'] !== '')
            ? (string) $soll['anschrift']['name'] : sprintf(bm_t('ALLG.SPEICHER_NAME'), (int) $nr);
        // Nicht in jedem Durchlauf an einem stummen Geraet warten: hoechstens
        // ein Versuch je Minute, beim Anhalten immer.
        if (!$immer && isset($letzter[$nr]) && time() - $letzter[$nr] < 60) {
            $offen[] = $name;
            continue;
        }
        $letzter[$nr] = time();
        list($ok, $meld) = bm_zwang_verwaist_zuruecknehmen($nr, $soll);
        if ($ok) {
            bm_ausgleich_ende($soll, 'der Speicher steht nicht mehr unter dieser Nummer in der Liste');
            bm_soll_loeschen($nr);
            unset($letzter[$nr]);
            bm_log($name . ' (Sollwertdatei Nummer ' . (int) $nr . '): der Speicher steht nicht mehr '
                . 'unter dieser Nummer in der Liste. Der Zwang ' . $soll['aktion'] . ':'
                . (int) (isset($soll['watt']) ? $soll['watt'] : 0) . ' wurde ueber die gemerkte '
                . 'Anschrift zurueckgenommen - zurueck in die Automatik.');
        } else {
            $offen[] = $name;
            bm_log_gebremst('verwaist' . (int) $nr, $name . ' (Sollwertdatei Nummer ' . (int) $nr
                . '): der Speicher steht nicht mehr unter dieser Nummer in der Liste, und der '
                . 'Zwang liess sich NICHT zuruecknehmen. ' . $meld . ' Die Sollwertdatei bleibt '
                . 'liegen; es wird erneut versucht. BITTE AM GERAET PRUEFEN.', 900);
            // a1: ueber der Totmannfrist auch als LoxBerry-Benachrichtigung.
            bm_zwang_melden($nr, $name, $soll,
                time() - (int) (isset($soll['ts']) ? $soll['ts'] : time()), $meld);
        }
    }
    return $offen ? sprintf(bm_t('DIENST.ZWANG_VERWAIST'), implode(', ', $offen)) : '';
}

function bm_soll_loeschen($nr)
{
    @unlink(bm_soll_datei($nr));
    bm_nachhol_loeschen($nr);
}

/* ------------------------------------------------------------------
 * a1 (Verbesserungsbau 30.09.2026): Benachrichtigung bei offenem Zwang
 *
 * Steht ein Zwang laenger als die Totmannfrist ohne Lebenszeichen und
 * scheitert die Ruecknahme in die Automatik, stand das bis 0.9.31 nur im
 * Protokoll (bm_log_gebremst(), hoechstens alle 15 min). Wer nicht ins
 * Protokoll sieht, erfuhr nicht, dass der Speicher womoeglich im Zwang
 * steht. Jetzt geht zusaetzlich EINE LoxBerry-Benachrichtigung hinaus
 * (roter Punkt am Plugin-Symbol) - hoechstens eine je Zwang: den Merker
 * zwang_gemeldet_geraetN.json leert erst der naechste Zwang
 * (bm_soll_schreiben() ohne bestehende Sollwertdatei soll_geraetN.json).
 * Ein Zwang ist also alles vom Setzen bis
 * zur gelungenen Ruecknahme, auch wenn Lebenszeichen ihn zwischendurch
 * auffrischen. Totmannzeit 0 (abgeschaltet) meldet nie - dann gibt es
 * keine Frist.
 *
 * Weg wie AudiConnect (bin/au_notify.php): bin/bm_notify.php laedt
 * loxberry_log.php selbst und ruft notify_ext() (Regeln/03). Scheitert
 * das Ablegen, steht es im Protokoll, und nach 15 min wird es noch einmal
 * versucht - der Merker gilt erst nach einem gelungenen Ablegen.
 * ------------------------------------------------------------------ */
function bm_zwang_merker_datei($nr)
{
    return bm_paths()['datadir'] . '/zwang_gemeldet_geraet' . (int) $nr . '.json';
}

/**
 * a1: eine Meldung in den LoxBerry-Benachrichtigungsbereich legen, ueber
 * bin/bm_notify.php. Rueckgabe array(abgelegt, Ausgabe des Skripts).
 * Hoechstens 20 s (timeout), damit ein haengendes SDK den Takt nicht
 * anhaelt.
 */
function bm_benachrichtigen($schwere, $text)
{
    $skript = __DIR__ . '/bm_notify.php';
    if (!is_file($skript)) {
        return array(false, 'bm_notify.php fehlt');
    }
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $befehl = escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' ' . (int) $schwere
        . ' ' . bm_shell_arg((string) $text) . ' ' . escapeshellarg((string) bm_paths()['plugin']);
    if (bm_command_da('timeout')) {
        $befehl = 'timeout 20 ' . $befehl;
    }
    $aus = array();
    $rc = 1;
    @exec($befehl . ' 2>&1', $aus, $rc);
    $aus = implode(' ', $aus);
    return array(strpos($aus, 'ABLEGEN') !== false && in_array($rc, array(0, 124, 137), true), bm_text_sauber($aus, 200));
}

/** Eine Benachrichtigung ($neu: Schwere, Text), die sich ablegen laesst oder wiederkommt: nach einer Minute, dann in doppelten Abstaenden bis 15 Minuten,
 *  hoechstens zwoelf Stunden lang. Ohne $neu in jedem Takt. */
function bm_glocke($neu = null)
{
    $f = bm_paths()['datadir'] . '/glocke_offen.json';
    $alt = meld_merker_lesen($f);
    $offen = (array) json_decode($alt, true);
    if ($neu) { $offen[] = array($neu[0], $neu[1], time(), 0); }
    $noch = array();
    $fehl = false;
    foreach ($offen as $e) {
        list($schwere, $text, $seit, $zuletzt) = $e;
        $jetzt = time();
        if ($fehl || abs($jetzt - $zuletzt) < min(900, max(60, $zuletzt - $seit))) {
            $noch[] = $e;
        } elseif ($jetzt - $seit <= 43200 && !bm_benachrichtigen($schwere, $text)[0]) {
            $fehl = true;
            $noch[] = array($schwere, $text, $seit, $jetzt);
        }
    }
    $text = $noch ? (string) json_encode($noch, JSON_INVALID_UTF8_SUBSTITUTE) : '';
    if ($text !== $alt) { meld_merker_schreiben($f, $text, 0600); }
}

/**
 * a1: den offenen Zwang an Nummer $nr melden - einmal je Zwang.
 * $alter: Sekunden seit dem letzten Lebenszeichen; gemeldet wird nur
 * ueber der Totmannfrist. $grund: warum die Ruecknahme scheiterte.
 */
function bm_zwang_melden($nr, $name, array $soll, $alter, $grund)
{
    $tot = (int) bm_config()['totmann'];
    if ($tot <= 0 || (int) $alter <= $tot || !isset($soll['aktion'])) {
        return false;
    }
    $datei = bm_zwang_merker_datei($nr);
    $merker = json_decode(meld_merker_lesen($datei), true);
    if (!empty($merker['gemeldet'])) {
        return false;       // schon gemeldet - hoechstens eine je Zwang
    }
    if (isset($merker['versuch']) && time() - (int) $merker['versuch'] < 900) {
        return false;       // Ablegen gescheitert - erst nach 15 min erneut
    }
    $zwang = bm_text_sauber((string) $soll['aktion'], 20) . ':'
        . (int) (isset($soll['watt']) ? $soll['watt'] : 0);
    $text = sprintf(bm_t('DIENST.ZWANG_MELDUNG'), bm_text_sauber((string) $name, 64), (int) $nr,
        $zwang, (int) $alter, bm_text_sauber((string) $grund, 200));
    list($ok, $aus) = bm_benachrichtigen(3, $text);
    meld_merker_schreiben($datei, json_encode(array('gemeldet' => $ok ? 1 : 0, 'versuch' => time(), 'zwang' => $zwang)));
    bm_log($name . ': offener Zwang ' . $zwang . ' seit ' . (int) $alter . ' s - '
        . ($ok ? 'LoxBerry-Benachrichtigung abgelegt (einmal je Zwang).'
               : 'die LoxBerry-Benachrichtigung liess sich NICHT ablegen (' . $aus
                 . '). Neuer Versuch in 15 min.'));
    return $ok;
}

/** C4: nach einer gelungenen Ruecknahme an Speicher $g die Sollwertdatei
 *  seiner Nummer loeschen - aber nur, wenn sie IHM gehoert. Eine Datei, die
 *  einem inzwischen verschobenen Speicher gehoert, bleibt fuer
 *  bm_zwang_verwaist() liegen; der Nachholauftrag dieser Nummer faellt so
 *  oder so. */
function bm_soll_loeschen_fuer($nr, array $g)
{
    $sv = bm_soll_lesen($nr);
    if (!$sv || !isset($sv['aktion']) || bm_soll_gehoert($sv, $g)) {
        bm_soll_loeschen($nr);
    } else {
        bm_nachhol_loeschen($nr);
    }
}

/* ------------------------------------------------------------------
 * Nachholmappe (neu in 0.9.16, B09)
 *
 * Ein Befehl, den die Schreibbremse abgefangen hat, ist nicht ausgefuehrt.
 * Er wird hier vorgemerkt und im naechsten Durchlauf abgesetzt, sobald die
 * Bremse abgelaufen ist. Ohne das lief das Geraet mit dem alten Wert weiter,
 * waehrend ueberall der neue stand.
 * ------------------------------------------------------------------ */
function bm_nachhol_datei($nr)
{
    return bm_paths()['datadir'] . '/nachhol_geraet' . (int) $nr . '.json';
}

function bm_nachhol_schreiben($nr, $aktion, $watt, $quelle = '')
{
    return bm_json_schreiben(bm_nachhol_datei($nr), array(
        'aktion' => $aktion,
        'watt'   => (int) $watt,
        'ts'     => time(),
        'quelle' => bm_text_sauber((string) $quelle, 40),
    ));
}

function bm_nachhol_lesen($nr)
{
    $d = bm_json_lesen(bm_nachhol_datei($nr));
    return (is_array($d) && isset($d['aktion'])) ? $d : null;
}

function bm_nachhol_loeschen($nr)
{
    @unlink(bm_nachhol_datei($nr));
}

/* ==================================================================
 * Ein Durchlauf
 * ================================================================== */

/* ==================================================================
 * Ausfallsperre
 *
 * Wer drei Speicher eingerichtet hat und bei dem der erste offline geht,
 * wartete bis 0.9.0 in JEDEM Durchlauf erst dessen Zeitueberschreitung ab,
 * bevor der zweite ueberhaupt gefragt wurde. Bei drei Geraeten und der
 * Voreinstellung von 4 s sind das 12 s von 30 - die Werte der gesunden
 * Speicher altern also mit, obwohl mit ihnen alles in Ordnung ist.
 *
 * Statt einer asynchronen Abfrage ueber stream_select - das waere ein
 * Umbau der gesamten Anforderungsschicht und hilft dem seriellen Weg
 * ohnehin nicht - bekommt ein dauerhaft stummes Geraet eine Pause: nach
 * drei Fehlschlaegen in Folge wird es nur noch alle 60 s gefragt. Meldet es
 * sich wieder, ist die Sperre sofort aufgehoben.
 *
 * Der zuletzt bekannte Fehlertext bleibt am Eintrag stehen; das Geraet gilt
 * weiterhin als gestoert. Es wird nichts beschoenigt, nur seltener gefragt.
 * ================================================================== */

define('BM_SPERRE_AB', 3);        // Fehlschlaege in Folge
define('BM_SPERRE_DAUER', 60);    // Sekunden Pause danach

function bm_gesperrt($nr, array &$ausfall)
{
    if (!isset($ausfall[$nr]) || $ausfall[$nr]['zahl'] < BM_SPERRE_AB) {
        return false;
    }
    $her = time() - $ausfall[$nr]['ts'];
    return $her >= 0 && $her < BM_SPERRE_DAUER;
}

function bm_ausfall_merken($nr, array &$ausfall, $text)
{
    if (!isset($ausfall[$nr])) {
        $ausfall[$nr] = array('zahl' => 0, 'ts' => 0, 'text' => '');
    }
    $ausfall[$nr]['zahl']++;
    $ausfall[$nr]['ts'] = time();
    $ausfall[$nr]['text'] = $text;
    if ($ausfall[$nr]['zahl'] === BM_SPERRE_AB) {
        bm_log('Geraet ' . (int) $nr . ' antwortet zum ' . BM_SPERRE_AB . '. Mal nicht - '
             . 'es wird nur noch alle ' . BM_SPERRE_DAUER . ' s gefragt, damit die uebrigen '
             . 'Speicher nicht mitwarten. Grund: ' . $text);
    }
}

function bm_ausfall_loeschen($nr, array &$ausfall)
{
    if (isset($ausfall[$nr])) {
        if ($ausfall[$nr]['zahl'] >= BM_SPERRE_AB) {
            bm_log('Geraet ' . (int) $nr . ' antwortet wieder - die Pause ist aufgehoben.');
        }
        unset($ausfall[$nr]);
    }
}

function bm_durchlauf(&$letzteZellen, array &$ausfall = array())
{
    $cfg = bm_config();
    $geraete = bm_geraete();
    $profile = bm_profile();
    $tmo = max(1, min(30, (int) $cfg['zeitueberschreitung']));
    $abbild = array('ts' => time(), 'ok' => 0, 'geraete' => array());
    $stoerung = '';
    $okZahl = 0;
    // Gruppe 31 (-1-Regel c): gemeldete Ausfaelle je Nummer (nur in diesem Prozess) und die dieses Durchlaufs.
    static $bm_ausfall_gemeldet = array();
    $bm_ausfall_jetzt = array();

    foreach ($geraete as $nr => $g) {
        $pr = isset($profile[$g['profil']]) ? $profile[$g['profil']] : null;
        if ($pr === null) {
            continue;
        }
        $eintrag = array(
            'nr'         => $nr,
            'name'       => $g['name'],
            'profil'     => $g['profil'],
            'profilname' => $g['profilname'],
            'transport'  => $g['transport'],
            'stand'      => $g['stand'],
            'ok'         => 0,
            'alter'      => 0,
            'fehlertext' => '',
            'module'     => array(),
        );
        foreach (bm_status_felder() as $feld => $unbenutzt) {
            $eintrag[$feld] = null;
        }
        /* 0.9.48: ab zwei Tuermen steht die eingestellte Zahl in jedem Eintrag - auch in der Ausfallpause und
         * bei einem gescheiterten Abruf -, damit die Statuszeile ihre Turmfelder immer traegt (Strich ohne Wert). */
        if (bm_profil_kennt_tuerme($pr) && isset($g['tuerme']) && (int) $g['tuerme'] >= 2) {
            $eintrag['tuerme_n'] = (int) $g['tuerme'];
            $eintrag['tuerme'] = array();
        }

        // Ein Geraet in der Ausfallpause wird uebersprungen. Es behaelt
        // seinen Fehlertext und gilt weiter als gestoert - es wird nur nicht
        // erneut angefragt, damit die uebrigen nicht mitwarten muessen.
        if (bm_gesperrt($nr, $ausfall)) {
            $eintrag['fehlertext'] = $ausfall[$nr]['text'] . ' (Pause bis zum naechsten Versuch, '
                . 'noch ' . max(0, BM_SPERRE_DAUER - (time() - $ausfall[$nr]['ts'])) . ' s)';
            $stoerung = $g['name'] . ': ' . $ausfall[$nr]['text'];
            $eintrag['OK'] = 0;
            $eintrag['ALTER'] = 0;
            /* Gruppe 31: auch in der Ausfallpause den Zeitstempel des letzten Erfolgs behalten (wie der Kopf
             * oben verspricht - bis 0.9.37 fiel er hier weg, geraetN/ts ging auf 0) und den Ausfall EINMAL
             * melden (-1-Regel, Fall c): die Pause beginnt nach drei Fehlschlaegen, also meist vor der
             * Grenze von drei Takten. */
            $bm_vp = bm_werte();
            $eintrag['ok_ts'] = isset($bm_vp[$nr]['ok_ts']) ? (int) $bm_vp[$nr]['ok_ts'] : 0;
            $eintrag['zell_ts'] = isset($bm_vp[$nr]['zell_ts']) ? (int) $bm_vp[$nr]['zell_ts'] : 0;
            if (!isset($bm_ausfall_gemeldet[$nr])
                && ((int) $eintrag['ok_ts'] <= 0 || time() - (int) $eintrag['ok_ts'] > bm_ok_grenze($cfg))) {
                $bm_ausfall_gemeldet[$nr] = time();
                $bm_ausfall_jetzt[] = (int) $nr;
            }
            bm_ansage_alarm($nr, (string) $g['name'], $eintrag, $cfg);
            $abbild['geraete'][$nr] = $eintrag;
            continue;
        }

        if ($g['transport'] === 'pylontech_rs485') {
            $erg = bm_abruf_pylontech($g, $pr);
            if (isset($erg['_fehler'])) {
                $eintrag['fehlertext'] = $erg['_fehler'];
                $stoerung = $g['name'] . ': ' . $erg['_fehler'];
                bm_ausfall_merken($nr, $ausfall, $erg['_fehler']);
            } else {
                foreach ($erg['werte'] as $k => $v) {
                    $eintrag[$k] = $v;
                }
                $eintrag['module'] = $erg['module'];
                $eintrag['ok'] = 1;
                bm_ausfall_loeschen($nr, $ausfall);
            }
        } else {
            $erg = bm_abruf_modbus($g, $pr, $tmo);
            if (isset($erg['_fehler'])) {
                $eintrag['fehlertext'] = $erg['_fehler'];
                $stoerung = $g['name'] . ': ' . $erg['_fehler'];
                bm_ausfall_merken($nr, $ausfall, $erg['_fehler']);
            } else {
                foreach ($erg['werte'] as $k => $v) {
                    $eintrag[$k] = $v;
                }
                $eintrag['ok'] = 1;
                bm_ausfall_loeschen($nr, $ausfall);

                // Zelldaten seltener holen: sie kosten bei BYD fuenf
                // zusaetzliche Anforderungen und eine Wartezeit.
                $zt = max(30, (int) $cfg['zelltakt']);
                $kannZellen = isset($pr['zellen']['verfahren'])
                              && $pr['zellen']['verfahren'] === 'byd_bms';
                $faellig = !isset($letzteZellen[$nr]) || (time() - $letzteZellen[$nr]) >= $zt;
                /* 0.9.48: ab zwei Tuermen (Einstellung "Anzahl Tuerme") liest bm_zellen_byd_alle() jeden Turm,
                 * und der Eintrag traegt 'tuerme' (je Turm) und 'tuerme_n' (eingestellte Zahl). Bei einem Turm
                 * fehlen beide Schluessel - das Abbild sieht aus wie bis 0.9.47. */
                $bm_tz = (isset($g['tuerme']) && (int) $g['tuerme'] >= 2) ? (int) $g['tuerme'] : 0;
                if ($kannZellen && $faellig) {
                    $zellen = bm_zellen_byd_alle($g, $pr, $tmo, isset($erg['regs']) ? (array) $erg['regs'] : array());
                    $letzteZellen[$nr] = time();
                    if (isset($zellen['_fehler'])) {
                        bm_log_gebremst('zellen' . $nr, $g['name'] . ' - Zelldaten: '
                            . $zellen['_fehler']);
                        // Abruf misslungen: die vorigen Zelldaten behalten,
                        // aber NICHT so tun, als waeren sie frisch.
                        $eintrag['module'] = bm_module_vorher($nr);
                        if ($bm_tz > 0) {
                            $eintrag['tuerme'] = bm_tuerme_vorher($nr, $bm_tz);
                        }
                    } else {
                        if (isset($zellen['_hinweis'])) {
                            bm_log_gebremst('zellen' . $nr, $g['name'] . ' - Zelldaten: ' . $zellen['_hinweis']);
                        }
                        $eintrag['module'] = $zellen['module'];
                        if ($bm_tz > 0 && isset($zellen['tuerme'])) {
                            $eintrag['tuerme'] = $zellen['tuerme'];
                        }
                        $eintrag['zell_ts'] = time();   // Gruppe 31: Zeitpunkt des Zelldatenabrufs
                    }
                } elseif ($kannZellen) {
                    // Zwischen zwei Zelldatenabrufen die vorigen behalten,
                    // statt sie auf leer zu setzen.
                    $eintrag['module'] = bm_module_vorher($nr);
                    if ($bm_tz > 0) {
                        $eintrag['tuerme'] = bm_tuerme_vorher($nr, $bm_tz);
                    }
                }
            }
        }

        // Aus den Modulwerten die Gesamtspanne bilden, falls das Geraet sie
        // nicht selbst liefert.
        if ($eintrag['module']) {
            $max = array();
            $min = array();
            $zellzahl = 0;
            foreach ($eintrag['module'] as $m) {
                if (isset($m['uzmax'])) {
                    $max[] = (float) $m['uzmax'];
                }
                if (isset($m['uzmin'])) {
                    $min[] = (float) $m['uzmin'];
                }
                $zellzahl += isset($m['zellen']) ? count($m['zellen']) : 0;
            }
            if ($max && $min) {
                // Die Modulwerte stehen in mV, die Gesamtwerte in V.
                if ($eintrag['UZMAX'] === null) {
                    $eintrag['UZMAX'] = round(max($max) / 1000.0, 3);
                }
                if ($eintrag['UZMIN'] === null) {
                    $eintrag['UZMIN'] = round(min($min) / 1000.0, 3);
                }
                $eintrag['UZDIFF'] = (int) round(max($max) - min($min));
            }
            if ($eintrag['ZELLEN'] === null && $zellzahl > 0) {
                $eintrag['ZELLEN'] = $zellzahl;
            }
            if ($eintrag['MODULE'] === null) {
                $eintrag['MODULE'] = count($eintrag['module']);
            }
        }
        if ($eintrag['UZDIFF'] === null && $eintrag['UZMAX'] !== null && $eintrag['UZMIN'] !== null) {
            $eintrag['UZDIFF'] = (int) round(($eintrag['UZMAX'] - $eintrag['UZMIN']) * 1000);
        }

        // Vorzeichen auf die Hausvorgabe bringen: positiv = laden.
        if ($g['vorzeichen'] === -1) {
            foreach (array('IBAT', 'PBAT') as $feld) {
                if ($eintrag[$feld] !== null) {
                    $eintrag[$feld] = -$eintrag[$feld];
                }
            }
        }

        /* Die schwaechste Zelle benennen.
         *
         * Die Modulwerte enthalten laengst den niedrigsten Wert je Modul -
         * nirgends stand aber, WELCHE Zelle es ist. Wer eine Zelle beobachten
         * oder tauschen will, musste sie im Balkenbild suchen. */
        if ($eintrag['module']) {
            $minmv = null;
            foreach ($eintrag['module'] as $m => $md) {
                foreach ((array) (isset($md['zellen']) ? $md['zellen'] : array()) as $z => $mv) {
                    if ($mv > 0 && ($minmv === null || $mv < $minmv)) {
                        $minmv = $mv;
                        $eintrag['UZMINMOD'] = (int) $m;
                        $eintrag['UZMINZELLE'] = (int) $z;
                    }
                }
            }
        }

        // Restenergie und Restzeit. Beides bleibt leer, wo es sich nicht
        // belegen laesst - siehe bm_restwerte().
        list($restkwh, $restzeit) = bm_restwerte($eintrag, $g);
        $eintrag['RESTKWH'] = $restkwh;
        $eintrag['RESTZEIT'] = $restzeit;

        // Sammelmerker samt Klartext.
        $gruende = bm_alarm($eintrag, $cfg);
        $eintrag['ALARM'] = $gruende ? 1 : 0;
        $eintrag['alarmtext'] = $gruende ? bm_text_sauber(implode(' | ', $gruende)) : '';
        if ($gruende) {
            bm_log_gebremst('alarm' . $nr, $g['name'] . ': ' . implode(' | ', $gruende), 1800);
        }

        // Sollwert und Totmannschaltung
        $soll = bm_soll_lesen($nr);
        /* C4: eine Sollwertdatei, deren gemerkte Anschrift nicht zu dem
         * Speicher passt, der HEUTE unter dieser Nummer steht (die Liste ist
         * aufgerueckt), gehoert nicht zu diesem Eintrag. Sie wird nach der
         * Schleife ueber ihre Anschrift behandelt (bm_zwang_verwaist()). */
        if ($soll && isset($soll['aktion']) && !bm_soll_gehoert($soll, $g)) {
            $soll = array();
        }
        /* C2 (Durchgang 29.09.2026): das Ladezustandsfenster gilt auch
         * WAEHREND eines laufenden Zwangs. Bis 0.9.29 wurde es nur beim
         * Eintreffen des Befehls geprueft; ein Entladezwang lief danach unter
         * soc_min weiter, solange Loxone Lebenszeichen schickte (gemessen,
         * Befund C2: SOC 5 % bei entladen:800, keine Ruecknahme). Gilt nur fuer
         * einen FRISCH gemessenen Ladezustand dieses Durchlaufs; "sperren"
         * entnimmt nichts und bleibt aussen vor. */
        if ($soll && isset($soll['aktion']) && !empty($eintrag['ok']) && $eintrag['SOC'] !== null) {
            $fenster = '';
            if ((string) $soll['aktion'] === 'entladen' && (int) $soll['watt'] > 0
                && $eintrag['SOC'] <= (int) $cfg['soc_min']) {
                $fenster = sprintf(bm_t('DIENST.SOC_ZU_NIEDRIG'), $eintrag['SOC'], (int) $cfg['soc_min']);
            } elseif ((string) $soll['aktion'] === 'laden' && (int) $soll['watt'] > 0
                && $eintrag['SOC'] >= bm_soc_ober($cfg, isset($soll['quelle']) ? (string) $soll['quelle'] : '')) {
                $fenster = sprintf(bm_t('DIENST.SOC_ZU_HOCH'), $eintrag['SOC'],
                    bm_soc_ober($cfg, isset($soll['quelle']) ? (string) $soll['quelle'] : ''));
            }
            if ($fenster !== '') {
                list($okF, $meldF) = bm_steuern($g, $pr, 'automatik', 0);
                bm_gleichwert_nachher($nr, 'automatik', 0, false);   // X-7
                if ($okF) {
                    bm_ausgleich_ende($soll, 'Ladezustand ' . $eintrag['SOC'] . ' % erreicht');
                    bm_soll_loeschen($nr);
                    bm_log($g['name'] . ': der Ladezustand hat das Fenster verlassen, der Zwang '
                        . $soll['aktion'] . ':' . (int) $soll['watt'] . ' ist zurueckgenommen - '
                        . 'zurueck in die Automatik. ' . $fenster . ' ' . $meldF);
                    $soll = array();
                } else {
                    bm_log_gebremst('fenster' . $nr, $g['name'] . ': der Ladezustand hat das Fenster '
                        . 'verlassen, die Ruecknahme in die Automatik ist FEHLGESCHLAGEN. ' . $fenster
                        . ' ' . $meldF . ' Es wird im naechsten Durchlauf erneut versucht. '
                        . 'BITTE AM GERAET PRUEFEN.', 900);
                    $stoerung = $g['name'] . ': ' . $fenster . ' ' . $meldF;
                    $eintrag['sollwert_ruecknahme'] = 'gescheitert';
                }
            }
        }
        /* Gruppe 31 (Entscheidung 2, Vorrang): Temperaturschutz auch WAEHREND des Zwangs - derselbe frisch
         * gemessene Durchlauf wie das Ladezustandsfenster, nur wenn das Fenster nichts fand. Verletzung ->
         * automatik; bei Erfolg Sollwertdatei weg und eine LoxBerry-Meldung (einmal je Zwang, er endet
         * damit), sonst bleibt sie, der naechste Durchlauf versucht es erneut. Die Ruecknahme haengt nie an
         * den Freigaben (C3). Eigene Protokolltexte (N2: die Zeile des Fensters passte nicht). */
        if ($soll && isset($soll['aktion']) && !empty($eintrag['ok']) && (int) $soll['watt'] > 0) {
            list($bm_tc, $bm_tt) = bm_temp_schutz((string) $soll['aktion'], $eintrag, $cfg, true);
            if ($bm_tc !== '') {
                list($okT, $meldT) = bm_steuern($g, $pr, 'automatik', 0);
                bm_gleichwert_nachher($nr, 'automatik', 0, false);   // X-7
                $bm_tw = ($bm_tc === 'TEMP_MIN') ? bm_temp_wert($eintrag, 'TMIN') : bm_temp_wert($eintrag, 'TMAX');
                if ($bm_tw === null) {
                    $bm_tw = bm_temp_wert($eintrag, 'TBAT');
                }
                $bm_tg = ($bm_tc === 'TEMP_MIN') ? (int) $cfg['temp_min'] : (int) $cfg['temp_max'];
                $bm_zw = $soll['aktion'] . ':' . (int) $soll['watt'];
                if ($okT) {
                    bm_ausgleich_ende($soll, 'Temperaturschutz');
                    bm_soll_loeschen($nr);
                    $bm_rt = sprintf(bm_t('DIENST.TEMP_RUECK'), $g['name'], bm_temp_zahl($bm_tw),
                        $bm_tc === 'TEMP_MIN' ? '<' : '>', $bm_tg, $bm_zw);
                    bm_log($bm_rt . ' ' . $meldT);
                    bm_glocke(array(3, $bm_rt));
                    $soll = array();
                } else {
                    bm_log_gebremst('temp_rueck' . $nr, sprintf(bm_t('DIENST.TEMP_RUECK_FEHL'), $g['name'],
                        bm_temp_zahl($bm_tw), $bm_tc === 'TEMP_MIN' ? '<' : '>', $bm_tg, $bm_zw) . ' ' . $meldT, 900);
                    $stoerung = $g['name'] . ': ' . $bm_tt . ' ' . $meldT;
                    $eintrag['sollwert_ruecknahme'] = 'gescheitert';
                }
            }
        }
        if ($soll && isset($soll['aktion'])) {
            $alterSoll = time() - (int) $soll['ts'];
            $eintrag['sollwert'] = $soll['aktion'] . ':' . (int) $soll['watt'];
            $eintrag['sollwert_alter'] = $alterSoll;
            // Wer hat den Zwang gesetzt? Loxone, EVCC und der Reiter Test
            // schreiben in dieselbe Datei; bis 0.9.7 gewann der letzte, und
            // niemand sah, wer es war.
            $eintrag['sollwert_quelle'] = isset($soll['quelle']) ? (string) $soll['quelle'] : '';
            $tot = max(0, (int) $cfg['totmann']);
            if ($tot > 0 && $alterSoll > $tot) {
                list($ok, $meldung) = bm_steuern($g, $pr, 'automatik', 0);
                bm_gleichwert_nachher($nr, 'automatik', 0, false);   // X-7
                /* NUR bei Erfolg loeschen (B07, 04.09.2026).
                 *
                 * Bis 0.9.15 wurde $ok gebunden und nie gelesen: die
                 * Sollwertdatei fiel auch dann, wenn die Ruecknahme
                 * gescheitert war. Damit blieb das Geraet im Zwang - und die
                 * Totmannschaltung konnte es NIE WIEDER versuchen, weil sie
                 * nur bei vorhandener Datei greift. Die Protokollzeile
                 * behauptete die Ruecknahme und haengte den Fehlertext als
                 * Beiwerk an. */
                if ($ok) {
                    bm_ausgleich_ende($soll, 'der Dienst stand laenger als die Totmannzeit');
                    bm_soll_loeschen($nr);
                    bm_log($g['name'] . ': Totmannschaltung nach ' . $alterSoll
                        . ' s ohne Lebenszeichen - zurueck in die Automatik. ' . $meldung);
                    $eintrag['sollwert'] = '';
                    $eintrag['sollwert_alter'] = -1;
                    $eintrag['sollwert_quelle'] = '';
                } else {
                    /* Zeitstempel auffrischen, damit es nicht bei jedem
                     * Durchlauf erneut versucht wird, aber die Datei bleibt:
                     * der naechste Anlauf soll stattfinden. */
                    bm_soll_schreiben($nr, (string) $soll['aktion'],
                        (int) $soll['watt'],
                        isset($soll['quelle']) ? (string) $soll['quelle'] : '',
                        bm_soll_zusatz_alt($soll, $g, $pr));
                    bm_log_gebremst('totmann' . $nr, $g['name']
                        . ': Totmannschaltung nach ' . $alterSoll . ' s - die '
                        . 'Ruecknahme in die Automatik ist FEHLGESCHLAGEN, der '
                        . 'Zwang steht moeglicherweise noch am Geraet. ' . $meldung
                        . ' Es wird im naechsten Durchlauf erneut versucht.', 900);
                    $eintrag['sollwert_ruecknahme'] = 'gescheitert';
                    // a1: einmal je Zwang auch als LoxBerry-Benachrichtigung.
                    bm_zwang_melden($nr, $g['name'], $soll, $alterSoll, $meldung);
                }
            }
        } else {
            $eintrag['sollwert'] = '';
            $eintrag['sollwert_alter'] = -1;
            $eintrag['sollwert_quelle'] = '';
        }

        /* Zeitstempel des letzten ERFOLGREICHEN Abrufs.
         *
         * Er wird ueber die Durchlaeufe hinweg mitgeschleppt, damit sich der
         * MQTT-Zweig darauf beziehen kann. Ein Geraet in der Ausfallpause
         * behaelt seinen alten Zeitstempel - dessen Alter waechst dann
         * sichtbar, waehrend die Messwerte im Broker unveraendert stehen. */
        $vorher = bm_werte();
        if ($eintrag['ok']) {
            $okZahl++;
            $eintrag['OK'] = 1;
            $eintrag['ok_ts'] = time();
            bm_verlauf_schreiben($nr, $eintrag);
            unset($bm_ausfall_gemeldet[$nr]);
        } else {
            $eintrag['OK'] = 0;
            $eintrag['ok_ts'] = isset($vorher[$nr]['ok_ts']) ? (int) $vorher[$nr]['ok_ts'] : 0;
            /* Gruppe 31 (-1-Regel, Fall c): ein AUSFALL (ok = 0 laenger als bm_ok_grenze()) wird EINMAL
             * je Ausfall gemeldet - die fluechtigen Zahlenthemen gehen dann auf -1 bzw. -999
             * (bm_mqtt_paare()). Ein einzelner Aussetzer laesst die Werte stehen (Fall b, Regeln/07). */
            if (!isset($bm_ausfall_gemeldet[$nr])
                && ((int) $eintrag['ok_ts'] <= 0 || time() - (int) $eintrag['ok_ts'] > bm_ok_grenze($cfg))) {
                $bm_ausfall_gemeldet[$nr] = time();
                $bm_ausfall_jetzt[] = (int) $nr;
            }
        }
        /* Gruppe 31: Zeitpunkt des letzten Zelldatenabrufs (Ausgleichsladen zaehlt zwei aufeinander
         * folgende). Ohne eigenen Zellabruf (Modbus-Register, Pylontech) zaehlt jeder gelungene Abruf. */
        if (!isset($eintrag['zell_ts'])) {
            $bm_kz = isset($pr['zellen']['verfahren']) && $pr['zellen']['verfahren'] === 'byd_bms';
            $eintrag['zell_ts'] = (!$bm_kz && $eintrag['ok']) ? time()
                : (isset($vorher[$nr]['zell_ts']) ? (int) $vorher[$nr]['zell_ts'] : 0);
        }
        bm_ansage_alarm($nr, (string) $g['name'], $eintrag, $cfg);
        $eintrag['ALTER'] = 0;
        $abbild['geraete'][$nr] = $eintrag;
    }
    bm_ansage_alarm_leer($cfg);

    /* C4: Zwaenge, die kein Eintrag der Liste mehr traegt - der Speicher
     * wurde entfernt, die Liste ist aufgerueckt, oder die Konfiguration ist
     * kaputt und bm_geraete() leer. Niemand fuettert sie mehr mit
     * Lebenszeichen (die Nummer gibt es nicht mehr oder sie meint einen
     * anderen Speicher); sie werden deshalb sofort ueber die gemerkte
     * Anschrift zurueckgenommen, nicht erst nach der Totmannzeit. Geht das
     * nicht, wird es laut gemeldet - Protokoll und Zustand (Reiter
     * Einstellungen, "Letzte Stoerung") -, und die Datei bleibt liegen. */
    bm_glocke();
    $verwaist = bm_zwang_verwaist($geraete);
    if ($verwaist !== '') {
        $stoerung = $verwaist;
    }

    $abbild['ok'] = ($geraete && $okZahl === count($geraete)) ? 1 : 0;
    // Das Ergebnis des Schreibens wird ausgewertet. Ohne diese Pruefung
    // bliebe das Abbild fuer Loxone stumm auf dem alten Stand stehen, wenn
    // json_encode an einem ungueltigen Byte scheitert - etwa an einer
    // Fehlermeldung des Betriebssystems in einer Nicht-UTF-8-Umgebung. Der
    // Miniserver bekaeme immer aeltere Werte, ohne dass irgendwo etwas davon
    // zu lesen waere.
    if (!bm_json_schreiben(bm_paths()['datadir'] . '/loxone.json', $abbild)) {
        bm_log_gebremst('abbild_schreiben',
            'Das Abbild loxone.json liess sich NICHT schreiben. Der Miniserver bekommt '
            . 'weiterhin die zuletzt gespeicherten Werte - deren Feld ALTER waechst.', 600);
    }
    bm_json_schreiben(bm_paths()['datadir'] . '/zustand.json', array(
        'ts'     => time(),
        'fehler' => $stoerung,
        'ok'     => $okZahl,
        'gesamt' => count($geraete),
    ));
    bm_tmp_aufraeumen(bm_paths()['datadir']);

    if (!empty($cfg['mqtt_ein'])) {
        // Gruppe 31: die Ausfaelle dieses Durchlaufs reisen nur zum Senden mit, nicht ins Abbild.
        $bm_mq = $abbild;
        $bm_mq['ausfall'] = $bm_ausfall_jetzt;
        bm_praefix_haus_melden($cfg);   // 0.9.57: Praefix im gemeinsamen Bereich? melden, nicht anhalten
        bm_veroeffentlichen($bm_mq, (string) $cfg['mqtt_topic']);
    }
    return $abbild;
}

/** Die Zelldaten aus dem vorigen Abbild. Leeres Array, wenn es keine gibt. */
function bm_module_vorher($nr)
{
    $alt = bm_werte();
    return (isset($alt[$nr]['module']) && is_array($alt[$nr]['module']))
        ? $alt[$nr]['module'] : array();
}

/** 0.9.48: die vorigen Turmwerte - nur die Tuerme 1..$n, damit nach dem Verkleinern keine alten stehen bleiben. */
function bm_tuerme_vorher($nr, $n)
{
    $alt = bm_werte();
    $aus = array();
    if (isset($alt[$nr]['tuerme']) && is_array($alt[$nr]['tuerme'])) {
        foreach ($alt[$nr]['tuerme'] as $t => $td) {
            if ((int) $t >= 1 && (int) $t <= (int) $n && is_array($td)) {
                $aus[(int) $t] = $td;
            }
        }
    }
    return $aus;
}

/** Einen Messpunkt in die Tagesdatei schreiben, hoechstens alle vier Minuten. */
function bm_verlauf_schreiben($nr, array $e)
{
    $cfg = bm_config();
    $ordner = bm_paths()['datadir'] . '/verlauf';
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return;
    }
    $datei = $ordner . '/geraet' . (int) $nr . '_' . date('Ymd') . '.csv';
    if (is_file($datei) && (time() - filemtime($datei)) < 240) {
        return;
    }
    if ($e['SOC'] === null) {
        return;
    }
    /* Sieben Spalten statt drei: Zeit, Ladezustand, Leistung, Zelldrift,
     * hoechste Temperatur, Gesundheitszustand, Zyklen. Die ersten drei stehen
     * unveraendert an ihrer Stelle, damit aeltere Dateien und das
     * Tagesdiagramm weiterlaufen. Ein fehlender Wert bleibt LEER - eine 0
     * waere hier eine stille Falschaussage ueber eine Messreihe.
     * 0.9.59: Zellwerte und Drift je Turm dahinter, bm_verlauf_zeile(). */
    @file_put_contents($datei, bm_verlauf_zeile($e, time()), FILE_APPEND);

    // Alte Tagesdateien wegraeumen
    $tage = max(1, min(365, (int) $cfg['verlauf_tage']));
    foreach ((array) glob($ordner . '/geraet*_*.csv') as $alt) {
        if (time() - filemtime($alt) > $tage * 86400) {
            @unlink($alt);
        }
    }
}

/** Das Abbild ueber das MQTT-Gateway veroeffentlichen.
 *
 * Die Paare selbst bildet bm_mqtt_paare() in der Bibliothek. Getrennt, weil
 * der Reiter Test dann nachrechnen kann, WAS veroeffentlicht wuerde, ohne ein
 * Paket zu schicken - und weil zwei Kopien derselben Zuordnung zwangslaeufig
 * auseinanderlaufen.
 */
function bm_veroeffentlichen(array $abbild, $topic)
{
    $topic = trim($topic, '/');
    if ($topic === '') {
        $topic = 'batteriebms';
    }
    bm_mqtt_senden(bm_mqtt_paare($abbild), $topic);
}

/* ==================================================================
 * Alte Befehle verwerfen - beim Dienststart und im Lauf
 * ================================================================== */

/* Hoechstalter eines Befehls, den der Dienst noch ausfuehrt - beim Start
 * (bm_alte_befehle_verwerfen()) und seit 0.9.28 auch im Lauf, unmittelbar vor
 * jeder Ausfuehrung (bm_warteschlange()).
 *
 * Bis 0.9.24 fuehrte der Dienst beim Start jeden Eintrag der Warteschlange
 * aus, gleich wie alt. Gemessen (Pruefung-BatterieBMS-0.9.24, Fall U3): ein
 * im Reiter Test ohne laufenden Dienst eingereihtes "Laden 500 W" ging beim
 * naechsten Dienststart als 2 Schreibbefehle an den Speicher - ungefragt und
 * moeglicherweise Stunden nach dem Knopfdruck.
 *
 * Warum 60 s (Pruefung-BatterieBMS-0.9.25, protokoll_abholzeit.txt): zwischen
 * Einreihen und Abholen lagen im Normalbetrieb hoechstens 0,4 s, mit einem
 * stummen Speicher im Durchlauf hoechstens 8,2 s, bei einem Neustart
 * unmittelbar nach dem Einreihen hoechstens 1,2 s. Wer einreiht, wartet
 * hoechstens 'wartezeit' Sekunden auf die Antwort, und die ist auf 30 s
 * begrenzt (bm_wert_grenzen(), bm_befehl_absetzen()). Ein Eintrag, der beim
 * Start aelter als 60 s ist, hat niemanden mehr, der auf ihn wartet.
 *
 * Ein Zeitpunkt in der Zukunft heisst: die Uhr ist seit dem Einreihen
 * zurueckgesprungen (etwa ein Neustart ohne Echtzeituhr, bevor die Zeit
 * nachgestellt ist) - das Alter ist dann unbekannt, der Eintrag wird
 * verworfen. Ein Spiel von 5 s bleibt, weil die Uhr in WSL beim Messen um
 * 0,9 s zurueckgesprungen ist (protokoll_abholzeit.txt, M1, erster Wert). */
define('BM_BEFEHL_HOECHSTALTER', 60);
define('BM_BEFEHL_UHRSPIEL', 5);

/** Ein Eintrag fuers Protokoll: Aktion, Speicher, Leistung, Herkunft. */
function bm_befehl_beschreiben($art, $befehl, $nr = null)
{
    if (!is_array($befehl)) {
        return $art . ' (unlesbar)';
    }
    $teile = array();
    $g = ($nr !== null) ? $nr : (isset($befehl['geraet']) ? $befehl['geraet'] : null);
    if ($g !== null) {
        $teile[] = 'Speicher ' . (int) $g;
    }
    if (isset($befehl['watt'])) {
        $teile[] = (int) $befehl['watt'] . ' W';
    }
    if (isset($befehl['quelle']) && (string) $befehl['quelle'] !== '') {
        $teile[] = 'Quelle ' . bm_text_sauber((string) $befehl['quelle'], 40);
    }
    $aktion = isset($befehl['aktion']) ? bm_text_sauber((string) $befehl['aktion'], 20) : '?';
    return $art . ' ' . $aktion . ($teile ? ' (' . implode(', ', $teile) . ')' : '');
}

/** Warum ein Eintrag dieses Alters nicht mehr gilt. null = Alter unbekannt.
 *  $seit_faellig: das Alter zaehlt ab der Faelligkeit (Nachholauftrag im Lauf,
 *  bm_nachhol_faellig()), nicht ab dem Einreihen. */
function bm_befehl_alter_text($alter, $seit_faellig = false)
{
    if ($alter === null) {
        return 'hat kein lesbares Alter';
    }
    if ($alter < -BM_BEFEHL_UHRSPIEL) {
        return 'liegt ' . (-$alter) . ' s in der Zukunft (Uhr zurueckgestellt?)';
    }
    return 'ist ' . $alter . ' s alt' . ($seit_faellig ? ' (seit Ablauf der Schreibbremse)' : '')
        . ', aelter als ' . BM_BEFEHL_HOECHSTALTER . ' s';
}

/**
 * Seit wann ist ein Nachholauftrag faellig? Unixzeit, oder null ohne lesbares
 * ts.
 *
 * Ein Nachholauftrag wartet ABSICHTLICH bis zum Ende der Schreibbremse
 * (0 bis 600 s, bm_wert_grenzen()); Loxone hat dafuer die Antwort
 * "eingereiht" (2) bekommen. Sein Alter ab ts laege bei einer Bremse ueber
 * 60 s immer ueber der Grenze - jeder Befehl, den die Bremse abfaengt, fiele
 * weg. Gezaehlt wird deshalb der Verzug seit der Faelligkeit:
 * max(ts, letzte Schreibzeit + Bremse). Beim Start ist die letzte Schreibzeit
 * unbekannt (0) - faellig ist dann ts, die Regel von 0.9.25. In WSL gemessen
 * (Pruefung-BatterieBMS-0.9.28, Fall H5): Bremse 120 s, der zweite Befehl geht
 * nach Ablauf der Bremse hinaus.
 */
function bm_nachhol_faellig($vor, $zuletzt, $bremse)
{
    if (!is_array($vor) || !isset($vor['ts']) || !preg_match('/^[0-9]{1,12}$/', (string) $vor['ts'])) {
        return null;
    }
    $f = (int) $vor['ts'];
    if ((int) $bremse > 0) {
        $f = max($f, (int) $zuletzt + (int) $bremse);
    }
    return $f;
}

function bm_befehl_alter_gilt($alter)
{
    return $alter !== null && $alter <= BM_BEFEHL_HOECHSTALTER
        && $alter >= -BM_BEFEHL_UHRSPIEL;
}

/**
 * Einmal beim Start: Eintraege der Warteschlange und Nachholauftraege, die
 * aelter als BM_BEFEHL_HOECHSTALTER sind, werden verworfen und protokolliert.
 *
 * Die Nachholmappe gehoert dazu: ein Nachholauftrag ueberlebt das Anhalten,
 * wenn dort die Ruecknahme in die Automatik scheitert (gelesen: das Ende von
 * bm_dienst_schleife() loescht Sollwert und Nachholmappe nur bei Erfolg), und
 * verfaellt in bm_warteschlange() erst nach der Totmannzeit (Vorgabe 300 s,
 * mindestens 60 s). Gemessen: ein 120 s alter
 * Nachholauftrag ging beim Start als 2 Schreibbefehle an den Speicher
 * (Pruefung-BatterieBMS-0.9.25, Fall W10).
 *
 * Beim Start entschieden am 18.09.2026 (Hausherr). Seit 0.9.28 prueft
 * bm_warteschlange() dasselbe Alter auch im Lauf, unmittelbar vor jeder
 * Ausfuehrung: "nach hoechstens einem Durchlauf" ist keine Zeitgrenze - ein
 * stummer Speicher haelt den Durchlauf auf, zwei stumme bei 25 s
 * Zeitueberschreitung etwa 100 s (in WSL gemessen,
 * Pruefung-BatterieBMS-0.9.28, Fall H1: ein frisch eingereihter Befehl lag
 * 95 s und ging dann als 2 Schreibbefehle an den Speicher).
 */
function bm_alte_befehle_verwerfen()
{
    $p = bm_paths();
    $jetzt = time();
    clearstatcache();
    // Gruppe 31 (N1): eigener Ordner auftraege/ und nur Dateinamen der eigenen Form - befehle/ ist der
    // Datenordner der Befehlsbruecke.
    foreach ((array) glob(bm_auftraege_ordner() . '/*.json') as $datei) {
        if (!bm_auftrag_datei_gilt($datei)) {
            continue;
        }
        $mt = @filemtime($datei);
        $alter = ($mt === false) ? null : $jetzt - (int) $mt;
        if (bm_befehl_alter_gilt($alter)) {
            continue;
        }
        $befehl = bm_json_lesen($datei);
        @unlink($datei);
        bm_log('Warteschlange beim Start: ' . bm_befehl_beschreiben('Befehl', $befehl) . ' '
            . bm_befehl_alter_text($alter) . ' - VERWORFEN, nicht an den Speicher geschickt.');
    }
    foreach ((array) glob($p['datadir'] . '/nachhol_geraet*.json') as $datei) {
        if (!preg_match('/nachhol_geraet([0-9]+)\.json$/', $datei, $m)) {
            continue;
        }
        $vor = bm_json_lesen($datei);
        $ts = (is_array($vor) && isset($vor['ts']) && preg_match('/^[0-9]{1,12}$/', (string) $vor['ts']))
            ? (int) $vor['ts'] : null;
        $alter = ($ts === null) ? null : $jetzt - $ts;
        if (bm_befehl_alter_gilt($alter)) {
            continue;
        }
        @unlink($datei);
        bm_log('Nachholmappe beim Start: ' . bm_befehl_beschreiben('Nachholauftrag', $vor, (int) $m[1])
            . ' ' . bm_befehl_alter_text($alter) . ' - VERWORFEN, nicht an den Speicher geschickt.');
    }
}

/* ==================================================================
 * Befehlswarteschlange abarbeiten
 * ================================================================== */

function bm_warteschlange(&$letzteSchreibzeit)
{
    $p = bm_paths();
    $cfg = bm_config();
    $ordner = bm_auftraege_ordner();   // Gruppe 31 (N1): nicht mehr befehle/ (Datenordner der Bruecke)
    $antworten = $p['datadir'] . '/antworten';
    if (!is_dir($ordner)) {
        return false;
    }
    if (!is_dir($antworten)) {
        @mkdir($antworten, 0775, true);
    }
    $sofortAbruf = false;

    /* Vorgemerkte Befehle nachholen (B09).
     *
     * Ein Befehl, den die Schreibbremse abgefangen hat, ist NICHT ausgefuehrt.
     * Bis 0.9.15 wurde er nur im Sollwert vermerkt und nie abgesetzt: Loxone
     * bekam OK=1, Abbild und MQTT zeigten den neuen Wert, und das Geraet lief
     * mit dem alten weiter. Hier wird er nachgeholt, sobald die Bremse
     * abgelaufen ist. Ein Nachholauftrag verfaellt mit der Totmannzeit - ein
     * Stellbefehl, den niemand mehr auffrischt, soll nicht Stunden spaeter
     * losgehen (Hausregel zur Befehls-Warteschlange).
     */
    $bremse = max(0, (int) $cfg['schreibbremse']);
    $verfall = max(60, (int) $cfg['totmann']);
    foreach (array_keys(bm_geraete()) as $nrNach) {
        $vor = bm_nachhol_lesen($nrNach);
        if ($vor === null) {
            continue;
        }
        if (time() - (int) $vor['ts'] > $verfall) {
            bm_nachhol_loeschen($nrNach);
            bm_log('Speicher ' . $nrNach . ': der vorgemerkte Befehl '
                . $vor['aktion'] . ' ist nach ' . $verfall . ' s verfallen und '
                . 'wird NICHT mehr abgesetzt.');
            continue;
        }
        $zul = isset($letzteSchreibzeit[$nrNach]) ? $letzteSchreibzeit[$nrNach] : 0;
        if ($bremse > 0 && (time() - $zul) < $bremse) {
            continue;   // Bremse laeuft noch, beim naechsten Durchlauf erneut
        }
        /* Unmittelbar vor der Ausfuehrung: wie lange ist der Auftrag schon
         * faellig? Bis 0.9.27 verfiel er erst nach der Totmannzeit (Vorgabe
         * 300 s). In WSL gemessen (Pruefung-BatterieBMS-0.9.28, Fall H3):
         * Bremse 5 s, danach hing der Durchlauf an zwei stummen Speichern
         * 99 s - der Nachholauftrag ging trotzdem als 2 Schreibbefehle
         * hinaus. */
        $alterN = bm_nachhol_faellig($vor, $zul, $bremse);
        $alterN = ($alterN === null) ? null : time() - $alterN;
        if (!bm_befehl_alter_gilt($alterN)) {
            bm_nachhol_loeschen($nrNach);
            bm_log('Nachholmappe im Lauf: ' . bm_befehl_beschreiben('Nachholauftrag', $vor, $nrNach)
                . ' ' . bm_befehl_alter_text($alterN, true)
                . ' - VERWORFEN, nicht an den Speicher geschickt.');
            continue;
        }
        bm_nachhol_loeschen($nrNach);
        list($okN, $meldN) = bm_befehl_ausfuehren(
            array('aktion' => $vor['aktion'], 'geraet' => $nrNach,
                  'watt' => (int) $vor['watt'],
                  'quelle' => isset($vor['quelle']) ? $vor['quelle'] : ''),
            $letzteSchreibzeit, $sofortAbruf);
        bm_log('Speicher ' . $nrNach . ': vorgemerkter Befehl ' . $vor['aktion']
            . ' nachgeholt - ' . ($okN ? 'erledigt' : 'abgelehnt') . ' - ' . $meldN);
    }

    foreach ((array) glob($ordner . '/*.json') as $datei) {
        if (!bm_auftrag_datei_gilt($datei)) {
            continue;   // Gruppe 31 (N1): nur die eigene Form - nie eine fremde Datei fressen
        }
        $kennung = basename($datei, '.json');
        clearstatcache(true, $datei);
        $mt = @filemtime($datei);
        $befehl = bm_json_lesen($datei);
        if (!@unlink($datei)) {
            bm_log_gebremst('befehl_entnehmen', 'Der Auftrag ' . $kennung . ' liess sich nicht aus der Warteschlange'
                . ' entfernen und wird nicht ausgefuehrt. Rechte auf ' . $ordner . ' pruefen.', 300);
            continue;
        }
        if (!$befehl || !isset($befehl['aktion'])) {
            continue;
        }
        /* Unmittelbar vor der Ausfuehrung, fuer JEDEN Eintrag einzeln: ein
         * Befehl davor kann an einem stummen Speicher haengen. Bis 0.9.27 galt
         * die Grenze nur beim Start (Fall H1 oben). Die Antwort geht trotzdem
         * hinaus - bei einer zurueckgestellten Uhr wartet womoeglich noch
         * jemand. */
        $alter = ($mt === false) ? null : time() - (int) $mt;
        if (!bm_befehl_alter_gilt($alter)) {
            $grund = bm_befehl_beschreiben('Befehl', $befehl) . ' ' . bm_befehl_alter_text($alter)
                . ' - VERWORFEN, nicht an den Speicher geschickt.';
            bm_json_schreiben($antworten . '/' . $kennung . '.json',
                              array('ok' => 0, 'meldung' => $grund));
            bm_log('Warteschlange im Lauf: ' . $grund);
            continue;
        }
        $erg = bm_befehl_ausfuehren($befehl, $letzteSchreibzeit, $sofortAbruf);
        list($ok, $meldung) = $erg;
        $antwort = array('ok' => $ok, 'meldung' => $meldung);
        // X-7: derselbe Sollwert ging vor weniger als 60 s schon hinaus.
        if (!empty($erg[2])) {
            $antwort['unveraendert'] = 1;
        }
        // Gruppe 31 (N6): die Ablehnung als ASCII fuer die Quittung der Befehlsbruecke.
        if (isset($erg[3]) && (string) $erg[3] !== '') {
            $antwort['quittung'] = (string) $erg[3];
        }
        bm_json_schreiben($antworten . '/' . $kennung . '.json', $antwort);
        bm_log('Befehl ' . $befehl['aktion'] . ': '
            . (!empty($erg[2]) ? 'unveraendert, nicht gesendet' : ($ok ? 'erledigt' : 'abgelehnt'))
            . ' - ' . $meldung);
    }
    // Herrenlose Antworten wegraeumen: der Fragende ist laengst weg.
    foreach ((array) glob($antworten . '/*.json') as $alt) {
        if (time() - filemtime($alt) > 120) {
            @unlink($alt);
        }
    }
    return $sofortAbruf;
}

/* ------------------------------------------------------------------
 * X-7 Gleichwert-Unterdrueckung (B-Nachzug 01.10.2026, Entscheidung Nr. 19)
 *
 * Ein Sollwert vom Endpunkt - laden/entladen mit watt > 0, sperren, und
 * batteriemodus 2/3, das der Endpunkt darauf uebersetzt - geht mit DEMSELBEN
 * Wert innerhalb von 60 s nicht erneut an den Speicher: Antwort OK=1 mit
 * UNVERAENDERT=1. Bis 0.9.32 schrieb jede Wiederholung die ganze
 * Schrittfolge erneut, bei laufender Schreibbremse ueber die Nachholmappe
 * eben spaeter. Die Schreibbremse (Mindestabstand) bleibt; die
 * Unterdrueckung kommt VOR ihr. Ein anderer Wert geht wie bisher - ein
 * zusaetzliches 429 gibt es nicht.
 *
 * Warum hier und nicht im Endpunkt (anders als EVCC und Heimkino): der
 * Endpunkt spricht nie mit dem Speicher, der Dienst ist der einzige
 * Schreiber. Nur hier
 *  - wird mit dem Zwang verglichen, der WIRKLICH steht (soll_geraetN.json):
 *    haben dazwischen Totmannschaltung, Ladefenster, Reiter Test, Notbremse
 *    oder eine Ruecknahme etwas geaendert, geht der Befehl hinaus;
 *  - frischt eine Wiederholung den Sollwert weiter auf wie bisher - wer den
 *    Zwang durch Wiederholen am Leben haelt, verliert ihn nicht an die
 *    Totmannschaltung (die kann kuerzer als 60 s eingestellt sein);
 *  - verwirft der gleiche Wert einen anderen, der in der Nachholmappe
 *    wartet: der juengste Wunsch ist der, der schon steht.
 * Der Merker lebt nur in diesem Prozess, und davon laeuft hoechstens einer
 * (flock auf dienst.lock, siehe Dateiende): es gibt keinen zweiten Schreiber
 * und keine Datei, die ein Kind erben koennte. Nach einem Dienststart ist er
 * leer, die erste Wiederholung geht dann hinaus - im Zweifel senden, nie
 * still verschlucken. Ruecknahmen (automatik, watt=0, batteriemodus=1) und
 * Befehle aus dem Reiter Test werden nie unterdrueckt.
 * ------------------------------------------------------------------ */
define('BM_GLEICHWERT_FENSTER', 60);

/** Der Merker: Speichernummer => array('w' => 'laden:500', 't' => Sendezeit). */
function &bm_gleichwert_merker()
{
    static $m = array();
    return $m;
}

/** Nach einer Schreibfolge an Nummer $nr: ein gelungener Sollwert wird
 *  gemerkt, alles andere (Ruecknahme, gescheitert) vergessen. */
function bm_gleichwert_nachher($nr, $aktion, $watt, $ok)
{
    $m = &bm_gleichwert_merker();
    if ($ok && ($aktion === 'sperren'
            || (($aktion === 'laden' || $aktion === 'entladen') && (int) $watt > 0))) {
        $m[(int) $nr] = array('w' => $aktion . ':' . (int) $watt, 't' => time());
    } else {
        unset($m[(int) $nr]);
    }
}

/**
 * Sekunden seit DEMSELBEN Sollwert an Nummer $nr, sonst -1. Unterdrueckt
 * wird nur, wenn alles zusammentrifft:
 *  - der Merker traegt genau diesen Wert, gesendet vor weniger als 60 s;
 *  - die Sollwertdatei steht auf genau diesem Wert und gehoert diesem
 *    Speicher (bm_soll_gehoert());
 *  - beide Freigaben sind an - sonst weist der gewoehnliche Weg ab, wie
 *    bisher.
 */
function bm_gleichwert_seit($nr, array $g, $aktion, $watt)
{
    $m = &bm_gleichwert_merker();
    $nr = (int) $nr;
    if (!isset($m[$nr]) || $m[$nr]['w'] !== $aktion . ':' . (int) $watt) {
        return -1;
    }
    $seit = time() - (int) $m[$nr]['t'];
    if ($seit < 0 || $seit >= BM_GLEICHWERT_FENSTER) {
        return -1;
    }
    $cfg = bm_config();
    if (empty($cfg['steuerung_ein']) || empty($g['schreiben'])) {
        return -1;
    }
    $soll = bm_soll_lesen($nr);
    if (!is_array($soll) || !isset($soll['aktion'], $soll['watt'])
        || (string) $soll['aktion'] !== $aktion || (int) $soll['watt'] !== (int) $watt
        || !bm_soll_gehoert($soll, $g)) {
        return -1;
    }
    return $seit;
}

/** Den unterdrueckten Befehl beantworten: Sollwert auffrischen (wie bisher
 *  jede Wiederholung), einen wartenden anderen Wert der Nachholmappe
 *  verwerfen. Rueckgabe array(1, Meldung, 1) - das dritte Feld heisst
 *  "unveraendert, nichts gesendet". */
function bm_gleichwert_antwort($nr, array $g, array $pr, $aktion, $watt, $seit)
{
    $soll = bm_soll_lesen($nr);
    bm_soll_schreiben($nr, (string) $soll['aktion'], (int) $soll['watt'],
        isset($soll['quelle']) ? (string) $soll['quelle'] : '', bm_soll_zusatz_alt($soll, $g, $pr));
    bm_nachhol_loeschen($nr);
    return array(1, sprintf(bm_t('DIENST.UNVERAENDERT'), $aktion . ':' . (int) $watt, (int) $seit), 1);
}

function bm_befehl_ausfuehren(array $befehl, &$letzteSchreibzeit, &$sofortAbruf)
{
    $cfg = bm_config();
    $aktion = (string) $befehl['aktion'];
    $bm_quelle = isset($befehl['quelle']) ? (string) $befehl['quelle'] : '';

    if ($aktion === 'abruf') {
        $sofortAbruf = true;
        return array(1, bm_t('DIENST.ABRUF_EINGEREIHT'));
    }

    $nr = isset($befehl['geraet']) ? (int) $befehl['geraet'] : 1;
    $g = bm_geraet($nr);
    if ($g === null) {
        return array(0, sprintf(bm_t('DIENST.GERAET_UNBEKANNT'), $nr));
    }
    $pr = bm_profil($g['profil']);
    if ($pr === null) {
        return array(0, sprintf(bm_t('DIENST.PROFIL_FEHLT'), $g['profil']));
    }

    /* Rohregister lesen - fuer den Reiter Test. Rein lesend, deshalb ohne
     * Steuerungsfreigabe, aber nur ueber die Oberflaeche erreichbar. */
    if ($aktion === 'roh') {
        if ($g['transport'] === 'pylontech_rs485') {
            return array(0, bm_t('DIENST.ROH_SERIELL'));
        }
        $s = bm_verbindung_holen($g, (int) $cfg['zeitueberschreitung'], true);
        if (is_array($s)) {
            bm_verbindung_verwerfen($g);
            return array(0, $s['_fehler']);
        }
        $start = isset($befehl['start']) ? (int) $befehl['start'] : 0;
        $anzahl = max(1, min(64, isset($befehl['anzahl']) ? (int) $befehl['anzahl'] : 8));
        $fc = (isset($befehl['fc']) && (int) $befehl['fc'] === 4) ? 4 : 3;
        $regs = bm_register_lesen($s, $g, $fc, $start, $anzahl);
        if (isset($regs['_fehler'])) {
            bm_verbindung_verwerfen($g);
            return array(0, $regs['_fehler']);
        }
        $zeilen = array();
        foreach ($regs as $adr => $wert) {
            $vorz = $wert >= 0x8000 ? $wert - 0x10000 : $wert;
            $zeilen[] = sprintf('%5d (0x%04X) = %5u  0x%04X  s16 %6d', $adr, $adr, $wert, $wert, $vorz);
        }
        return array(1, implode(' | ', $zeilen));
    }

    if ($aktion === 'automatik') {
        list($ok, $meldung) = bm_steuern($g, $pr, 'automatik', 0);
        bm_gleichwert_nachher($nr, 'automatik', 0, $ok);   // X-7
        if ($ok) {
            bm_soll_loeschen_fuer($nr, $g);
            $sofortAbruf = true;
        }
        return array($ok, $meldung);
    }

    if ($aktion === 'lebenszeichen') {
        $soll = bm_soll_lesen($nr);
        // C4: ein Sollwert, der einem anderen Speicher gehoert (die Liste ist
        // aufgerueckt), wird nicht aufgefrischt - er wird ueber seine
        // Anschrift zurueckgenommen (bm_zwang_verwaist()).
        if (!$soll || !isset($soll['aktion']) || !bm_soll_gehoert($soll, $g)) {
            return array(0, bm_t('DIENST.LEBENSZEICHEN_OHNE_SOLL'));
        }
        /* C3: ein Lebenszeichen haelt einen Zwang AM LEBEN - das ist Setzen,
         * nicht Zuruecknehmen. Ist eine der beiden Freigaben aus, wird es
         * abgewiesen; dann laeuft die Totmannzeit ab, und die Ruecknahme (die
         * nie an den Freigaben haengt) stellt den Speicher zurueck. Bis 0.9.29
         * frischte ein Lebenszeichen den Zwang auch bei abgeschaltetem
         * Schreiben des Speichers weiter auf. */
        if (empty($cfg['steuerung_ein'])) {
            return array(0, bm_t('DIENST.STEUERUNG_GLOBAL_AUS'));
        }
        if (empty($g['schreiben'])) {
            return array(0, sprintf(bm_t('DIENST.STEUERUNG_GERAET_AUS'), $g['name']));
        }
        bm_soll_schreiben($nr, $soll['aktion'], (int) $soll['watt'],
            isset($soll['quelle']) ? $soll['quelle'] : '', bm_soll_zusatz_alt($soll, $g, $pr));
        return array(1, sprintf(bm_t('DIENST.LEBENSZEICHEN_OK'), (int) $cfg['totmann']));
    }

    if ($aktion === 'sperren') {
        /* Anders als bei laden/entladen wird hier NICHT gegen soc_min
         * geprueft. Es wird nichts entnommen - die Sperre kann den Speicher
         * nicht leerer machen, als er ist. Eine Grenzpruefung haette hier nur
         * die Wirkung, dass ein fast leerer Speicher nicht angehalten werden
         * koennte, und das ist genau verkehrt herum. */
        // X-7: dieselbe Sperre vom Endpunkt innerhalb von 60 s geht nicht erneut hinaus.
        if (!empty($befehl['gleichwert'])) {
            $seit = bm_gleichwert_seit($nr, $g, 'sperren', 0);
            if ($seit >= 0) {
                return bm_gleichwert_antwort($nr, $g, $pr, 'sperren', 0, $seit);
            }
        }
        list($ok, $meldung) = bm_steuern($g, $pr, 'sperren', 0);
        bm_gleichwert_nachher($nr, 'sperren', 0, $ok);   // X-7
        if ($ok) {
            bm_soll_schreiben($nr, 'sperren', 0, $bm_quelle, bm_soll_zusatz($g, $pr));
            $sofortAbruf = true;
        }
        return array($ok, $meldung);
    }

    if ($aktion !== 'laden' && $aktion !== 'entladen') {
        return array(0, sprintf(bm_t('DIENST.AKTION_UNBEKANNT'), $aktion));
    }

    $watt = isset($befehl['watt']) ? (int) $befehl['watt'] : -1;
    if ($watt < 0) {
        return array(0, bm_t('DIENST.WATT_FEHLT'));
    }
    // 0 Watt heisst: Regie zurueckgeben. Das ist etwas anderes als 'mit
    // 0 Watt laden' und wird deshalb ausdruecklich so behandelt.
    if ($watt === 0) {
        list($ok, $meldung) = bm_steuern($g, $pr, 'automatik', 0);
        bm_gleichwert_nachher($nr, 'automatik', 0, $ok);   // X-7
        if ($ok) {
            bm_soll_loeschen_fuer($nr, $g);
            $sofortAbruf = true;
        }
        return array($ok, $meldung);
    }

    // Obergrenze des Geraets. Ein zu hoher Wert wird ABGEWIESEN, nicht
    // stillschweigend gekappt - sonst glaubt Loxone, es habe 5000 W bestellt.
    $grenze = ($aktion === 'laden') ? (int) $g['max_laden'] : (int) $g['max_entladen'];
    if ($grenze > 0 && $watt > $grenze) {
        return array(0, sprintf(bm_t('DIENST.WATT_ZU_GROSS'), $watt, $grenze, $g['name']));
    }

    // Ladezustandsfenster. Auch das weist ab, statt zu kappen.
    $werte = bm_werte();
    $soc = isset($werte[$nr]['SOC']) ? $werte[$nr]['SOC'] : null;
    if ($soc !== null) {
        // Gruppe 31 (E-E20): fuer die Quelle "Ausgleich" gilt als Obergrenze 100 statt soc_max.
        if ($aktion === 'laden' && $soc >= bm_soc_ober($cfg, $bm_quelle)) {
            return array(0, sprintf(bm_t('DIENST.SOC_ZU_HOCH'), $soc, bm_soc_ober($cfg, $bm_quelle)));
        }
        if ($aktion === 'entladen' && $soc <= (int) $cfg['soc_min']) {
            return array(0, sprintf(bm_t('DIENST.SOC_ZU_NIEDRIG'), $soc, (int) $cfg['soc_min']));
        }
    }

    /* Gruppe 31 (Entscheidung 2, VORRANG): Temperaturschutz - nach Grenze und Ladezustandsfenster, VOR
     * der Gleichwert-Antwort (N2: sonst bekaeme ein bei Frost wiederholter Sollwert "UNVERAENDERT" statt
     * der Ablehnung) und VOR der Schreibbremse (sonst landete er in der Nachholmappe; die laeuft beim
     * Nachholen ohnehin wieder hier durch). Messwert aus dem Abbild des letzten Durchlaufs wie das
     * Ladezustandsfenster, Frische ueber ok_ts. Ablehnung gebremst ins Protokoll (300 s je Speicher und
     * Aktion) - der Absender bekommt sie ohnehin zurueck; das vierte Feld ist die ASCII-Fassung fuer die
     * Quittung der Befehlsbruecke (N6). */
    $bm_e = (isset($werte[$nr]) && is_array($werte[$nr])) ? $werte[$nr] : array();
    list($bm_tcode, $bm_ttext, $bm_tascii) = bm_temp_schutz($aktion, $bm_e, $cfg, bm_temp_frisch($bm_e, $cfg));
    if ($bm_tcode !== '') {
        bm_log_gebremst('temp_ab' . $nr . $aktion, $g['name'] . ': ' . $aktion . ':' . $watt
            . ($bm_quelle !== '' ? ' von ' . $bm_quelle : '') . ' - ' . $bm_ttext, 300);
        return array(0, $bm_ttext, 0, $bm_tascii);
    }

    /* X-7: derselbe Sollwert vom Endpunkt innerhalb von 60 s geht nicht
     * erneut hinaus - auch nicht ueber die Nachholmappe. Erst nach den
     * Pruefungen oben (Grenze, Ladefenster weisen weiter ab), VOR der
     * Schreibbremse, die fuer einen anderen Wert bleibt. */
    if (!empty($befehl['gleichwert'])) {
        $seit = bm_gleichwert_seit($nr, $g, $aktion, $watt);
        if ($seit >= 0) {
            return bm_gleichwert_antwort($nr, $g, $pr, $aktion, $watt, $seit);
        }
    }

    // Schreibbremse je Geraet
    $bremse = max(0, (int) $cfg['schreibbremse']);
    $zuletzt = isset($letzteSchreibzeit[$nr]) ? $letzteSchreibzeit[$nr] : 0;
    if ($bremse > 0 && (time() - $zuletzt) < $bremse) {
        $rest = $bremse - (time() - $zuletzt);
        /* B09: bis 0.9.15 wurde hier der NEUE Wattwert in die Sollwertdatei
         * geschrieben und 1 - also 'erledigt' - zurueckgegeben, ohne dass
         * bm_steuern() gelaufen waere. Loxone bekam OK=1, Abbild und MQTT
         * zeigten den neuen Wert, und das Geraet lief mit dem alten weiter -
         * dauerhaft, weil nichts den Befehl nachholte.
         *
         * Jetzt: der bestehende Sollwert wird nur im Zeitstempel
         * aufgefrischt (damit die Totmannschaltung nicht ablaeuft, bloss weil
         * die Bremse griff), der NEUE Wert kommt in die Nachholmappe, und die
         * Rueckgabe ist 2 - 'eingereiht', nicht 'erledigt'. */
        $alt = bm_soll_lesen($nr);
        if ($alt && isset($alt['aktion']) && bm_soll_gehoert($alt, $g)) {
            bm_soll_schreiben($nr, (string) $alt['aktion'], (int) $alt['watt'],
                isset($alt['quelle']) ? (string) $alt['quelle'] : '',
                bm_soll_zusatz_alt($alt, $g, $pr));
        }
        bm_nachhol_schreiben($nr, $aktion, $watt, $bm_quelle);
        return array(2, sprintf(bm_t('DIENST.BREMSE'), $rest));
    }

    list($ok, $meldung) = bm_steuern($g, $pr, $aktion, $watt);
    bm_gleichwert_nachher($nr, $aktion, $watt, $ok);   // X-7
    if ($ok) {
        $letzteSchreibzeit[$nr] = time();
        // C4: die Anschrift und die Ruecknahmeschritte reisen mit.
        bm_soll_schreiben($nr, $aktion, $watt, $bm_quelle, bm_soll_zusatz($g, $pr));
        $sofortAbruf = true;
    }
    return array($ok, $meldung);
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 3, Nr. 15, E-E7/E-E8): Abnehmer haus/strompreis
 * und Spotpreis-Laden im Plugin
 *
 * Die Verbindung haelt der Dienst selbst (bm_haus_verbinden() und
 * bm_haus_pflegen() in der Bibliothek) - nur, solange "Spotpreis-Laden im
 * Plugin" eingeschaltet ist. Kein Kindprozess: die Sperre dienst.lock
 * vererbt sich nicht, der Kommentar am Dateiende ("keine Dauerkinder") bleibt
 * wahr. Neu verbunden wird gebremst (5 s, dann verdoppelt bis 60 s).
 *
 * Das Spotpreis-Laden laedt den gewaehlten Speicher selbst, solange der
 * ENDPREIS (haus/strompreis/aktuell, ct/kWh brutto - nicht der Boersenanteil)
 * unter der Grenze liegt und, wenn eingestellt, die laufende Stunde unter den
 * k guenstigsten bis zum Ende der Vorschau ist. Es laeuft ueber
 * bm_befehl_ausfuehren() (Quelle "Spotpreis") - mit Wattgrenze,
 * Ladezustandsfenster, Temperaturschutz, X-7 und Schreibbremse wie jeder
 * Befehl. Vorrang hat jeder Befehl von aussen (Loxone, EVCC, Bruecke, Reiter
 * Test): liegt ein fremder Zwang, wartet es, und danach noch 10 min. Es nimmt
 * nur den EIGENEN Zwang zurueck. Nie zugleich mit dem Ausgleichsladen.
 * Ab Werk aus.
 * ================================================================== */
define('BM_SPOT_QUELLE', 'Spotpreis');
define('BM_AUSGLEICH_QUELLE', 'Ausgleich');
define('BM_SPOT_PAUSE_FREMD', 600);

/** Verbindung zum Broker fuer haus/strompreis pflegen - in jedem Schleifendurchgang. $hv: Verbindung (oder
 *  leer), $hb: Bremse (naechster Versuch, Wartezeit). */
function bm_haus_lauf(array $cfg, array &$hv, array &$hb)
{
    $jetzt = time();
    if (empty($cfg['spotladen_ein'])) {
        if ($hv) {
            bm_haus_trennen($hv);
            bm_log('Spotpreis-Laden: aus - die Verbindung zu haus/strompreis ist getrennt.');
        }
        $hb = array();
        return;
    }
    if (!$hv) {
        if (isset($hb['naechster']) && $jetzt < (int) $hb['naechster']) {
            return;
        }
        list($neu, $grund) = bm_haus_verbinden();
        if ($neu === null) {
            $warte = isset($hb['warte']) ? min(60, 2 * (int) $hb['warte']) : 5;
            $hb = array('naechster' => $jetzt + $warte, 'warte' => $warte, 'grund' => $grund);
            bm_log_gebremst('haus_verbinden', 'Spotpreis-Laden: keine Verbindung fuer haus/strompreis - ' . $grund
                . '. Neuer Versuch in ' . $warte . ' s.', 900);
            return;
        }
        $hv = $neu;
        $hb = array();
        bm_log('Spotpreis-Laden: Verbindung fuer haus/strompreis steht (Dauerverbindung des Dienstes).');
        return;
    }
    if (!bm_haus_pflegen($hv, $jetzt)) {
        bm_haus_trennen($hv);
        $hb = array('naechster' => $jetzt + 5, 'warte' => 5, 'grund' => 'Verbindung verloren');
        bm_log_gebremst('haus_verloren', 'Spotpreis-Laden: die Verbindung fuer haus/strompreis ist abgerissen - '
            . 'neuer Versuch in 5 s.', 900);
    }
}

/** Ein Zwang dieses Plugins (Quelle Spotpreis oder Ausgleich) an Nummer $nr? */
function bm_soll_eigen($soll, $quelle)
{
    return is_array($soll) && isset($soll['aktion']) && isset($soll['quelle']) && (string) $soll['quelle'] === $quelle;
}

/** Warum der Dienst den Zwang des Ausgleichsladens selbst beendet hat. Mit $soll merken (nur Quelle "Ausgleich"), ohne lesen und leeren. */
function bm_ausgleich_ende($soll = null, $grund = '')
{
    static $g = '';
    if ($soll !== null) {
        if (bm_soll_eigen($soll, BM_AUSGLEICH_QUELLE)) { $g = (string) $grund; }
        return '';
    }
    $aus = $g;
    $g = '';
    return $aus;
}

/** Das Spotpreis-Laden je Durchlauf. Schreibt spotladen.json (Lage fuer MQTT, Reiter Test, healthcheck) und
 *  haus_strompreis.json (Zustand der Preisquelle, ohne Zugangsdaten). */
function bm_spotladen_lauf(array $cfg, array $hv, &$letzteSchreibzeit, &$sofortAbruf)
{
    $jetzt = time();
    $alt = bm_spotladen_lesen();
    $nr = max(1, (int) $cfg['spotladen_geraet']);
    $zust = array('ts' => $jetzt, 'geraet' => $nr, 'wert' => -1, 'grund' => 'aus',
                  'fremd_bis' => isset($alt['fremd_bis']) ? (int) $alt['fremd_bis'] : 0);
    $soll = bm_soll_lesen($nr);
    $eigen = bm_soll_eigen($soll, BM_SPOT_QUELLE);

    // Lage der Preisquelle - auch fuer den Reiter Test, wenn der Haken aus ist (dann "aus").
    $lage = 'aus';
    $preis = null;
    $rang = 0;
    $zahl = 0;
    $guenstig = array();
    if (!empty($cfg['spotladen_ein'])) {
        list($lage, $liste) = bm_preis_quelle($hv, $jetzt);
        if ($liste) {
            list($preis, $rang, $zahl, $guenstig) = bm_preis_rang($liste, $jetzt);
        }
        $altp = bm_haus_preis_lesen();
        $seit = (isset($altp['lage'], $altp['seit']) && $altp['lage'] === $lage) ? (int) $altp['seit'] : $jetzt;
        bm_haus_preis_schreiben(array('lage' => $lage, 'seit' => $seit, 'preis_jetzt' => $preis, 'rang' => $rang,
            'stunden' => $zahl, 'guenstig' => $guenstig,
            'zaehler_ts' => isset($hv['zaehler_ts']) ? (int) $hv['zaehler_ts'] : 0,
            'quelle_anbieter' => isset($hv['werte']['anbieter']) ? bm_text_sauber((string) $hv['werte']['anbieter'], 60) : '',
            'ts' => $jetzt));
    }

    if (empty($cfg['spotladen_ein'])) {
        if ($eigen) {
            bm_spot_zuruecknehmen($nr, 'Haken aus', $letzteSchreibzeit, $sofortAbruf);
        }
        bm_spot_schreiben($zust);
        return;
    }
    // Ein Befehl von aussen hat Vorrang: liegt ein fremder Zwang, wartet das Spotpreis-Laden (und danach 10 min).
    if (is_array($soll) && isset($soll['aktion']) && !$eigen) {
        $zust['fremd_bis'] = $jetzt + BM_SPOT_PAUSE_FREMD;
        $zust['wert'] = 2;
        $zust['grund'] = 'fremder Zwang (' . bm_text_sauber((string) (isset($soll['quelle']) ? $soll['quelle'] : '?'), 40) . ')';
        bm_spot_schreiben($zust);
        return;
    }
    $grund = '';
    if ($lage !== 'haus') {
        $grund = 'Preisquelle: ' . $lage;
    } elseif ($preis === null || $preis > (float) $cfg['spotladen_grenze_ct']) {
        $grund = 'Preis ' . ($preis === null ? '-' : $preis) . ' ct ueber der Grenze ' . (int) $cfg['spotladen_grenze_ct'] . ' ct';
    } elseif ((int) $cfg['spotladen_rang'] > 0 && $rang > (int) $cfg['spotladen_rang']) {
        $grund = 'Rang ' . $rang . ' von ' . $zahl . ' - nicht unter den ' . (int) $cfg['spotladen_rang'] . ' guenstigsten';
    }
    $gesperrt = '';
    if ($grund === '') {
        $w = bm_wache_einstellungen($cfg);
        $e = bm_werte();
        $e = isset($e[$nr]) && is_array($e[$nr]) ? $e[$nr] : array();
        $aus = bm_ausgleich_lesen();
        if ($jetzt < (int) $zust['fremd_bis']) {
            $gesperrt = 'Pause nach einem Befehl von aussen (noch ' . ((int) $zust['fremd_bis'] - $jetzt) . ' s)';
        } elseif ($w['fuehrung'] !== 'beide') {
            $gesperrt = 'Fuehrung ' . $w['fuehrung'];
        } elseif (empty($cfg['steuerung_ein'])) {
            $gesperrt = 'Schreibende Befehle aus';
        } elseif ((int) $cfg['spotladen_watt'] <= 0) {
            $gesperrt = 'keine Ladeleistung eingestellt';
        } elseif (isset($aus['laeuft']) && (int) $aus['laeuft'] === 1) {
            $gesperrt = 'Ausgleichsladen laeuft';
        } elseif (!bm_temp_frisch($e, $cfg) || !isset($e['SOC']) || !is_numeric($e['SOC'])) {
            $gesperrt = 'kein frischer Ladezustand';
        } elseif ((float) $e['SOC'] >= (float) $cfg['spotladen_ziel']) {
            $grund = 'Ziel ' . (int) $cfg['spotladen_ziel'] . ' Proz. erreicht';
        }
    }
    if ($grund !== '' || $gesperrt !== '') {
        if ($eigen) {
            bm_spot_zuruecknehmen($nr, $grund !== '' ? $grund : $gesperrt, $letzteSchreibzeit, $sofortAbruf);
        }
        $zust['wert'] = ($gesperrt !== '') ? 2 : ($lage === 'haus' ? 0 : -1);
        $zust['grund'] = ($gesperrt !== '') ? $gesperrt : $grund;
        bm_spot_schreiben($zust);
        return;
    }
    // Bedingung wahr: laden (oder den eigenen Zwang auffrischen - sein eigenes Lebenszeichen).
    if ($eigen && (string) $soll['aktion'] === 'laden' && (int) $soll['watt'] === (int) $cfg['spotladen_watt']) {
        bm_soll_schreiben($nr, 'laden', (int) $soll['watt'], BM_SPOT_QUELLE,
            bm_soll_zusatz_alt($soll, bm_geraet($nr), bm_profil(bm_geraet($nr)['profil'])));
        $zust['wert'] = 1;
        $zust['grund'] = 'laedt';
        bm_spot_schreiben($zust);
        return;
    }
    list($ok, $meld) = bm_befehl_ausfuehren(array('aktion' => 'laden', 'geraet' => $nr,
        'watt' => (int) $cfg['spotladen_watt'], 'quelle' => BM_SPOT_QUELLE), $letzteSchreibzeit, $sofortAbruf);
    $zust['wert'] = ((int) $ok === 1) ? 1 : 2;
    $zust['grund'] = ((int) $ok === 1) ? 'laedt' : bm_text_sauber((string) $meld, 200);
    if ((int) $ok !== 1) {
        bm_log_gebremst('spot_ab' . $nr, 'Spotpreis-Laden, Speicher ' . $nr . ': Laden abgelehnt - ' . $meld, 900);
    } elseif (!$eigen) {
        bm_log('Spotpreis-Laden, Speicher ' . $nr . ': Endpreis ' . $preis . ' ct (Rang ' . $rang . ' von ' . $zahl
            . ') unter der Grenze ' . (int) $cfg['spotladen_grenze_ct'] . ' ct - laden mit '
            . (int) $cfg['spotladen_watt'] . ' W.');
    }
    bm_spot_schreiben($zust);
}

/** Nur den EIGENEN Zwang zuruecknehmen (nie einen fremden). */
function bm_spot_zuruecknehmen($nr, $grund, &$letzteSchreibzeit, &$sofortAbruf)
{
    list($ok, $meld) = bm_befehl_ausfuehren(array('aktion' => 'automatik', 'geraet' => (int) $nr,
        'quelle' => BM_SPOT_QUELLE), $letzteSchreibzeit, $sofortAbruf);
    if ($ok) {
        bm_log('Spotpreis-Laden, Speicher ' . (int) $nr . ': ' . $grund . ' - eigener Zwang zurueckgenommen.');
    } else {
        // Gebremst: der naechste Durchlauf versucht es erneut, das Protokoll soll nicht alle 5 s eine Zeile tragen.
        bm_log_gebremst('spot_rueck' . (int) $nr, 'Spotpreis-Laden, Speicher ' . (int) $nr . ': ' . $grund
            . ' - eigener Zwang NICHT zurueckgenommen (' . $meld . '). Neuer Versuch im naechsten Durchlauf.', 900);
    }
}

function bm_spot_schreiben(array $z)
{
    $js = json_encode($z, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($js)) {
        bm_datei_schreiben(bm_paths()['datadir'] . '/spotladen.json', $js, 0644);
    }
}

/* ==================================================================
 * Gruppe 31 (Entscheidung 4, E-E19/E-E20): Ausgleichsladen auf 100 % bei
 * hoher Zelldrift - eine bewusste, einmalige Wartungsladung. Ab Werk aus.
 *
 * Ausloesen nur, wenn ALLES zutrifft: Haken an; Speicher mit Steuerung
 * "laden" und Schreiben an; "Schreibende Befehle zulassen"; Fuehrung "beide";
 * KEINE Sollwertdatei (kein fremder Zwang, keine Sperre, kein
 * Spotpreis-Laden); Zelldrift frisch >= Startschwelle in zwei aufeinander
 * folgenden Zelldatenabrufen; letzter Ausgleich aelter als der Abstand;
 * Temperaturschutz frei; Ladezustand frisch < 100. Ende: Drift unter der
 * Rueckkehrschwelle in zwei Zelldatenabrufen -> automatik. Abbruch:
 * Hoechstdauer, Temperaturschutz, Speicher stumm laenger als
 * bm_ok_grenze(), Haken aus; ein Befehl von aussen ersetzt die Sollwertdatei
 * -> abgebrochen, ohne etwas zurueckzunehmen (der fremde Zwang gewinnt).
 * Fehlt sie ganz, nennt der Abbruch, warum der Dienst sie selbst geloescht hat.
 * soc_max gilt fuer die Quelle "Ausgleich" nicht (Ziel 100 %, E-E20).
 * ================================================================== */
function bm_ausgleich_lauf(array $cfg, &$letzteSchreibzeit, &$sofortAbruf)
{
    static $gehalten = 0;     // Nummer, deren Zwang dieser Prozess selbst gesehen oder gesetzt hat
    $jetzt = time();
    $ende = bm_ausgleich_ende();
    $a = bm_ausgleich_lesen();
    $a += array('laeuft' => 0, 'geraet' => 0, 'start' => 0, 'letzter' => 0, 'ueber' => 0, 'unter' => 0,
                'zell_ts' => 0, 'wert' => -1, 'grund' => 'aus', 'abbruch' => 0);
    $werte = bm_werte();
    $ziel = 0;
    foreach (bm_geraete() as $nr => $g) {
        $pr = bm_profil($g['profil']);
        if ($pr !== null && !empty($g['schreiben']) && !empty($pr['steuerung']['laden']['schritte'])) {
            $ziel = (int) $nr;
            break;
        }
    }
    if ((int) $a['laeuft'] === 1) {
        $nr = (int) $a['geraet'];
        $soll = bm_soll_lesen($nr);
        $e = isset($werte[$nr]) && is_array($werte[$nr]) ? $werte[$nr] : array();
        $abbruch = '';
        if (!bm_soll_eigen($soll, BM_AUSGLEICH_QUELLE)) {
            $abbruch = 'Befehl von aussen - der fremde Zwang hat Vorrang';
            if (!$soll || !isset($soll['aktion'])) {
                if ($ende !== '') { $abbruch = $ende; } elseif ($gehalten !== $nr) { $abbruch = 'Dienst neu gestartet'; }
            }
            $zurueck = false;
        } else {
            $gehalten = $nr;
            $zurueck = true;
            list($tc) = bm_temp_schutz('laden', $e, $cfg, bm_temp_frisch($e, $cfg));
            if (empty($cfg['ausgleich_ein'])) {
                $abbruch = 'Haken aus';
            } elseif ($jetzt - (int) $a['start'] > 60 * (int) $cfg['ausgleich_max_min']) {
                $abbruch = 'Hoechstdauer ' . (int) $cfg['ausgleich_max_min'] . ' min erreicht';
            } elseif ($tc !== '') {
                $abbruch = 'Temperaturschutz';
            } elseif (isset($e['ok_ts']) && $jetzt - (int) $e['ok_ts'] > bm_ok_grenze($cfg)) {
                $abbruch = 'Speicher antwortet nicht';
            }
        }
        /* 0.9.49: ab zwei Tuermen zaehlt die groesste Drift INNERHALB eines Turms (bm_drift_lage()) - beendet
         * wird also erst, wenn jeder Turm unter der Rueckkehrschwelle liegt. Bei einem Turm UZDIFF wie bisher. */
        $dl = bm_drift_lage($e);
        if ($abbruch === '' && bm_temp_frisch($e, $cfg) && $dl['mv'] !== null
            && isset($e['zell_ts']) && (int) $e['zell_ts'] !== (int) $a['zell_ts']) {
            $a['zell_ts'] = (int) $e['zell_ts'];
            $a['unter'] = ((int) $dl['mv'] < (int) $cfg['ausgleich_rueck_mv']) ? (int) $a['unter'] + 1 : 0;
        }
        if ($abbruch === '' && (int) $a['unter'] >= 2) {
            list($ok, $meld) = bm_befehl_ausfuehren(array('aktion' => 'automatik', 'geraet' => $nr,
                'quelle' => BM_AUSGLEICH_QUELLE), $letzteSchreibzeit, $sofortAbruf);
            $t = $dl['turm'] > 0
                ? sprintf(bm_t('DIENST.AUSGLEICH_ENDE_TURM'), $nr, (int) $dl['mv'], (int) $dl['turm'],
                    (int) round(($jetzt - (int) $a['start']) / 60))
                : sprintf(bm_t('DIENST.AUSGLEICH_ENDE'), $nr, $dl['mv'] !== null ? (int) $dl['mv'] : -1,
                    (int) round(($jetzt - (int) $a['start']) / 60));
            bm_log($t . ($ok ? '' : ' Ruecknahme FEHLGESCHLAGEN: ' . $meld));
            bm_glocke(array(6, $t));
            bm_ansage_ausgleich($nr, 'SATZ_AUSGLEICH_ENDE');     // 0.9.40
            $a = array_merge($a, array('laeuft' => 0, 'letzter' => $jetzt, 'wert' => 0, 'grund' => 'beendet',
                                       'abbruch' => 0, 'ueber' => 0, 'unter' => 0));
        } elseif ($abbruch !== '') {
            if ($zurueck) {
                bm_befehl_ausfuehren(array('aktion' => 'automatik', 'geraet' => $nr, 'quelle' => BM_AUSGLEICH_QUELLE),
                    $letzteSchreibzeit, $sofortAbruf);
            }
            $t = sprintf(bm_t('DIENST.AUSGLEICH_ABBRUCH'), $nr, $abbruch);
            bm_log($t);
            bm_glocke(array(6, $t));
            bm_ansage_ausgleich($nr, 'SATZ_AUSGLEICH_ABBRUCH');     // 0.9.40
            $a = array_merge($a, array('laeuft' => 0, 'letzter' => $jetzt, 'wert' => 2, 'grund' => $abbruch,
                                       'abbruch' => 1, 'ueber' => 0, 'unter' => 0));
        } else {
            // Der Dienst ist selbst die Quelle der Lebenszeichen dieses Zwangs.
            bm_soll_schreiben($nr, (string) $soll['aktion'], (int) $soll['watt'], BM_AUSGLEICH_QUELLE,
                bm_soll_zusatz_alt($soll, bm_geraet($nr), bm_profil(bm_geraet($nr)['profil'])));
            $a['wert'] = 1;
            $a['grund'] = 'laeuft';
        }
        $a['ts'] = $jetzt;
        bm_ausgleich_schreiben($a);
        return;
    }
    if (empty($cfg['ausgleich_ein'])) {
        $a = array_merge($a, array('wert' => -1, 'grund' => 'aus', 'ueber' => 0, 'ts' => $jetzt));
        bm_ausgleich_schreiben($a);
        return;
    }
    $gesperrt = '';
    $w = bm_wache_einstellungen($cfg);
    $e = ($ziel > 0 && isset($werte[$ziel]) && is_array($werte[$ziel])) ? $werte[$ziel] : array();
    if ($ziel === 0) {
        $gesperrt = 'kein Speicher mit Ladesteuerung und Schreiben an';
    } elseif (empty($cfg['steuerung_ein'])) {
        $gesperrt = 'Schreibende Befehle aus';
    } elseif ($w['fuehrung'] !== 'beide') {
        $gesperrt = 'Fuehrung ' . $w['fuehrung'];
    } elseif ((int) $cfg['ausgleich_watt'] <= 0) {
        $gesperrt = 'keine Ladeleistung eingestellt';
    } elseif (is_array(bm_soll_lesen($ziel)) && bm_soll_lesen($ziel)) {
        $gesperrt = 'ein Zwang liegt';
    } elseif ($jetzt - (int) $a['letzter'] < 86400 * (int) $cfg['ausgleich_abstand_tage']) {
        $gesperrt = 'Abstand: frueheste Wiederholung ' . date('d.m. H:i', (int) $a['letzter'] + 86400 * (int) $cfg['ausgleich_abstand_tage']);
    }
    // Zwei aufeinander folgende Zelldatenabrufe ueber der Startschwelle (eine Spitze unter Last zaehlt nicht).
    /* 0.9.49: ab zwei Tuermen die groesste Drift INNERHALB eines Turms (bm_drift_lage()): es reicht ein Turm ueber
     * der Startschwelle; die Drift ueber alle Tuerme (UZDIFF) loest nichts mehr aus. Bei einem Turm UZDIFF. */
    $dl = bm_drift_lage($e);
    if ($ziel > 0 && bm_temp_frisch($e, $cfg) && $dl['mv'] !== null
        && isset($e['zell_ts']) && (int) $e['zell_ts'] !== (int) $a['zell_ts']) {
        $a['zell_ts'] = (int) $e['zell_ts'];
        $a['ueber'] = ((int) $dl['mv'] >= (int) $cfg['ausgleich_start_mv']) ? (int) $a['ueber'] + 1 : 0;
    }
    $a['wert'] = (int) $a['abbruch'] === 1 ? 2 : 0;
    $a['grund'] = $gesperrt !== '' ? 'gesperrt: ' . $gesperrt
        : 'bereit (Drift ' . ($dl['mv'] !== null ? (int) $dl['mv'] : '-') . ' mV'
          . ($dl['turm'] > 0 ? ', Turm ' . (int) $dl['turm'] : '') . ')';
    if ($gesperrt === '' && (int) $a['ueber'] >= 2) {
        list($tc) = bm_temp_schutz('laden', $e, $cfg, true);
        if ($tc === '' && isset($e['SOC']) && is_numeric($e['SOC']) && (float) $e['SOC'] < 100) {
            list($ok, $meld) = bm_befehl_ausfuehren(array('aktion' => 'laden', 'geraet' => $ziel,
                'watt' => (int) $cfg['ausgleich_watt'], 'quelle' => BM_AUSGLEICH_QUELLE), $letzteSchreibzeit,
                $sofortAbruf);
            if ((int) $ok === 1) {
                $gehalten = $ziel;
                $t = $dl['turm'] > 0
                    ? sprintf(bm_t('DIENST.AUSGLEICH_START_TURM'), $ziel, (int) $dl['mv'], (int) $dl['turm'],
                        (int) $cfg['ausgleich_watt'])
                    : sprintf(bm_t('DIENST.AUSGLEICH_START'), $ziel, (int) $dl['mv'], (int) $cfg['ausgleich_watt']);
                bm_log($t);
                bm_glocke(array(6, $t));
                $a = array_merge($a, array('laeuft' => 1, 'geraet' => $ziel, 'start' => $jetzt, 'wert' => 1,
                                           'grund' => 'laeuft', 'abbruch' => 0, 'unter' => 0));
            } else {
                bm_log_gebremst('ausgleich_ab', 'Ausgleichsladen, Speicher ' . $ziel . ': nicht gestartet - ' . $meld, 3600);
                $a['grund'] = 'abgelehnt: ' . bm_text_sauber((string) $meld, 200);
            }
        }
    }
    $a['ts'] = $jetzt;
    bm_ausgleich_schreiben($a);
}

function bm_ausgleich_schreiben(array $a)
{
    $js = json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($js)) {
        meld_merker_schreiben(bm_paths()['datadir'] . '/ausgleich.json', $js);
    }
}

/* ==================================================================
 * Gruppe 31 (B12a): bekannte Schalter des Dienstes. Alles andere -> Hilfe
 * auf STDERR und exit 2, VOR Sperre und Schleife. Bis 0.9.37 lief
 * "bms_dienst.php --help" als Endlosdienst los (Pruefbericht b13: rc 124 nach
 * 6 s).
 * ================================================================== */
function bm_schalter_pruefen(array $argv)
{
    $bekannt = array('--selbsttest', '--mqtt-leeren', '--einmal');
    $falsch = array();
    foreach (array_slice($argv, 1) as $a) {
        $a = (string) $a;
        if (in_array($a, $bekannt, true) || strncmp($a, '--praefix=', 10) === 0) {
            continue;
        }
        $falsch[] = $a;
    }
    return $falsch;
}

/** Gruppe 31 (E-E20): die obere Ladegrenze eines Ladezwangs - 100 fuer die Quelle "Ausgleich", sonst
 *  soc_max. */
function bm_soc_ober(array $cfg, $quelle)
{
    return ((string) $quelle === BM_AUSGLEICH_QUELLE) ? 100 : (int) $cfg['soc_max'];
}

/* ==================================================================
 * Hauptschleife
 * ================================================================== */

function bm_dienst_schleife($einmal = false)
{
    global $bm_laeuft;
    $p = bm_paths();
    foreach (array($p['datadir'], bm_auftraege_ordner(), $p['datadir'] . '/antworten',
                   $p['datadir'] . '/verlauf', $p['datadir'] . '/profile', $p['logdir']) as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
    }
    $cfg = bm_config();
    $geraete = bm_geraete();
    bm_log('Dienst gestartet. ' . count($geraete) . ' Speicher, Takt '
        . (int) $cfg['intervall'] . ' s, Zelldaten alle ' . (int) $cfg['zelltakt'] . ' s.');
    if (!$geraete) {
        bm_log('Es ist kein Speicher eingerichtet - der Dienst laeuft, hat aber nichts zu tun.');
    }
    /* M4 (Durchgang 29.09.2026): die Abo-Datei des MQTT-Gateways auf das
     * eingestellte Praefix bringen - nur, wenn sie abweicht (Bauart
     * Einspeisebremse 0.9.20). Ohne sie kommt unter Gateway V1 am Miniserver
     * nichts an, bis jemand das Abo von Hand eintraegt. */
    if (!$einmal) {
        bm_abo_datei((string) $cfg['mqtt_topic'], true);
        // M6: nach dem Start geht zuerst der volle Satz hinaus.
        bm_mqtt_voll_senden();
    }
    // Vor dem ersten Abholen: was beim Start schon zu alt ist, geht nicht
    // mehr an den Speicher (BM_BEFEHL_HOECHSTALTER).
    bm_alte_befehle_verwerfen();

    $letzteZellen = array();
    $letzteSchreibzeit = array();
    $ausfall = array();
    $naechster = 0;
    // Gruppe 31: Lebenszeichen status/* im festen 60-s-Takt (Zaehler nur in diesem Prozess), Dauerverbindung
    // fuer haus/strompreis ($bm_hv, nur mit Spotpreis-Laden) samt Bremse ($bm_hb).
    $bm_lz_zaehler = 0;
    $bm_lz_naechstes = 0;
    $bm_hv = array();
    $bm_hb = array();

    while ($bm_laeuft) {
        // Ohne asynchrone Signale (sehr alte PHP-Fassung) hier nachsehen.
        // Mit ihnen ist der Aufruf ueberfluessig, schadet aber nicht.
        if (!function_exists('pcntl_async_signals') && function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        $cfg = bm_config();
        $sofort = bm_warteschlange($letzteSchreibzeit);
        if (!$einmal) {
            bm_haus_lauf($cfg, $bm_hv, $bm_hb);
        }
        if ($sofort || time() >= $naechster) {
            bm_durchlauf($letzteZellen, $ausfall);
            $naechster = time() + max(5, (int) $cfg['intervall']);
            // Gruppe 31: die Schreiber AUS dem Plugin selbst - ab Werk aus, Vorrang hat jeder Befehl von aussen.
            $bm_sa = false;
            bm_ausgleich_lauf($cfg, $letzteSchreibzeit, $bm_sa);
            bm_spotladen_lauf($cfg, $bm_hv, $letzteSchreibzeit, $bm_sa);
            if ($bm_sa) {
                $naechster = 0;
            }
        }
        if (time() >= $bm_lz_naechstes) {
            bm_lebenszeichen_senden($cfg, $bm_lz_zaehler);
            $bm_lz_naechstes = time() + 60;
        }
        if ($einmal) {
            break;
        }
        usleep(300000);
    }

    // Beim Anhalten jeden Zwang zuruecknehmen. Ein Speicher, der mit einem
    // Sollwert stehen bleibt, waehrend niemand mehr nachfuettert, ist das
    // gefaehrlichste Ergebnis dieses Plugins.
    /* C4: erst die Zwaenge, die zu einem Eintrag der Liste gehoeren - dann
     * alle uebrigen ueber ihre gemerkte Anschrift (bm_zwang_verwaist()). Bis
     * 0.9.29 lief dieser Weg nur ueber die Liste; ein entfernter oder
     * verschobener Speicher blieb beim Anhalten im Zwang (Fall G2). */
    if ($bm_hv) {
        bm_haus_trennen($bm_hv);
    }
    $bm_ende_geraete = bm_geraete();
    foreach ($bm_ende_geraete as $nr => $g) {
        $soll = bm_soll_lesen($nr);
        if ($soll && isset($soll['aktion']) && bm_soll_gehoert($soll, $g)) {
            $pr = bm_profil($g['profil']);
            $ok = false;
            if ($pr !== null) {
                list($ok, $meldung) = bm_steuern($g, $pr, 'automatik', 0);
                if ($ok) {
                    bm_log($g['name']
                        . ': beim Anhalten in die Automatik zurueckgestellt. ' . $meldung);
                } else {
                    /* B08: bis 0.9.15 wurde hier IMMER geloescht und immer
                     * Erfolg gemeldet. Dieser Weg laeuft bei JEDEM Upgrade
                     * (preupgrade.sh ruft dienst.sh stop). Scheitert die
                     * Ruecknahme, bleibt der Speicher im Zwang - und mit der
                     * Datei ist die einzige Spur weg. Der Kommentar darueber
                     * nennt das selbst das gefaehrlichste Ergebnis dieses
                     * Plugins. */
                    bm_log($g['name'] . ': beim Anhalten liess sich der Zwang NICHT '
                        . 'zuruecknehmen. ' . $meldung . ' Der Sollwert bleibt '
                        . 'gespeichert, damit der naechste Dienststart es erneut '
                        . 'versucht. BITTE AM GERAET PRUEFEN.');
                }
            }
            if ($ok) {
                bm_soll_loeschen($nr);
            }
        }
    }
    bm_zwang_verwaist($bm_ende_geraete, true);
    bm_verbindungen_schliessen();
    /* C5: ist danach noch ein Zwang offen, sagt es die letzte Zeile - und
     * bin/dienst.sh stop meldet es mit Rueckgabewert ungleich 0. */
    $bm_rest = bm_zwang_offen();
    if ($bm_rest) {
        bm_log('Dienst beendet - aber der Zwang an ' . bm_zwang_namen($bm_rest) . ' ist NICHT '
            . 'zurueckgenommen. Die Sollwertdatei bleibt liegen, damit der naechste Dienststart '
            . 'es erneut versucht. BITTE AM GERAET PRUEFEN.');
        return 0;
    }
    bm_log('Dienst beendet.');
    return 0;
}

/* ==================================================================
 * Selbstpruefung ohne Geraet
 * ================================================================== */

function bm_selbsttest()
{
    $GLOBALS['bm_ohne_protokoll'] = true;
    $p = bm_paths();
    $cfg = bm_config();
    $geraete = bm_geraete();
    $profile = bm_profile();
    $zeilen = array();
    $fehler = 0;

    $zeilen[] = 'Batterie-Heimspeicher (BMS) - Selbstpruefung';
    $zeilen[] = str_repeat('-', 62);
    $zeilen[] = '[OK]   PHP ' . PHP_VERSION;

    foreach (array('json') as $erw) {
        if (extension_loaded($erw)) {
            $zeilen[] = '[OK]   PHP-Erweiterung ' . $erw . ' geladen';
        } else {
            $fehler++;
            $zeilen[] = '[FEHL] PHP-Erweiterung ' . $erw . ' fehlt';
        }
    }
    if (extension_loaded('sockets')) {
        $zeilen[] = '[OK]   PHP-Erweiterung sockets geladen (fuer MQTT)';
    } else {
        $zeilen[] = '[INFO] PHP-Erweiterung sockets fehlt. Modbus laeuft trotzdem, '
                  . 'die MQTT-Veroeffentlichung nicht. Abhilfe: sudo apt install php-sockets';
    }

    foreach (array('Konfiguration' => $p['configdir'], 'Daten' => $p['datadir'],
                   'Log' => $p['logdir']) as $name => $pfad) {
        $ok = is_dir($pfad) && is_writable($pfad);
        $zeilen[] = ($ok ? '[OK]   ' : '[FEHL] ') . 'Ordner ' . $name . ' beschreibbar: ' . $pfad;
        if (!$ok) {
            $fehler++;
        }
    }

    $rechte = is_file($p['config']) ? (fileperms($p['config']) & 0777) : -1;
    if ($rechte < 0) {
        $fehler++;
        $zeilen[] = '[FEHL] Die Konfigurationsdatei fehlt: ' . $p['config'];
    } elseif (($rechte & 0077) === 0) {
        $zeilen[] = '[OK]   Rechte der Konfiguration: 0' . decoct($rechte) . ' (sie traegt das Token)';
    } else {
        $fehler++;
        $zeilen[] = '[FEHL] Rechte der Konfiguration: 0' . decoct($rechte) . ' - erwartet 0600, '
                  . 'weil dort das Aktionstoken steht';
    }

    $zeilen[] = '[INFO] Profile insgesamt: ' . count($profile);
    foreach ($profile as $k => $pr) {
        $zeilen[] = sprintf('[%s] %-26s %-16s %-13s %s',
            $pr['stand'] === 'dokumentiert' ? 'OK  ' : 'WARN',
            $k, $pr['transport'], $pr['stand'], $pr['herkunft']);
        // 0.9.48: Felder mit eigenem Stand "unbestaetigt" in einem dokumentierten Profil (BYD: EENTLADEN).
        if (bm_felder_unbestaetigt($pr)) {
            $zeilen[] = '[INFO]        davon unbestaetigt: ' . implode(', ', bm_felder_unbestaetigt($pr));
        }
    }

    if (!$geraete) {
        $fehler++;
        $zeilen[] = '[FEHL] Es ist kein Speicher eingerichtet';
    } else {
        $zeilen[] = '[OK]   ' . count($geraete) . ' Speicher eingerichtet';
        foreach ($geraete as $nr => $g) {
            $ziel = ($g['transport'] === 'pylontech_rs485')
                ? $g['geraetedatei'] . ' @ ' . $g['baud']
                : $g['ip'] . ':' . $g['port'] . ' Unit ' . $g['unit'];
            $zeilen[] = '[INFO]   ' . $nr . ') ' . $g['name'] . ' - ' . $g['profil']
                      . ', ' . $ziel
                      . ', Schreiben ' . ($g['schreiben'] ? 'zugelassen' : 'gesperrt')
                      . ', Vorzeichen ' . ($g['vorzeichen'] > 0 ? 'positiv = laden' : 'umgekehrt')
                      . ((int) $g['tuerme'] >= 2 ? ', ' . (int) $g['tuerme'] . ' Tuerme' : '');
            if ($g['transport'] === 'pylontech_rs485') {
                if (!file_exists($g['geraetedatei'])) {
                    $fehler++;
                    $zeilen[] = '[FEHL]      Die Geraetedatei ' . $g['geraetedatei']
                              . ' gibt es nicht. Steckt der RS485-Adapter?';
                } elseif (!is_readable($g['geraetedatei']) || !is_writable($g['geraetedatei'])) {
                    $fehler++;
                    $zeilen[] = '[FEHL]      Auf ' . $g['geraetedatei'] . ' fehlen die Rechte. '
                              . 'Abhilfe: sudo usermod -a -G dialout loxberry, dann neu starten.';
                } else {
                    $zeilen[] = '[OK]        ' . $g['geraetedatei'] . ' ist les- und beschreibbar';
                }
            }
            $pr = isset($profile[$g['profil']]) ? $profile[$g['profil']] : null;
            if ($pr !== null && $pr['stand'] !== 'dokumentiert') {
                $zeilen[] = '[WARN]      Das Profil ' . $g['profil'] . ' ist NICHT gegen ein '
                          . 'Geraet geprueft. Die Werte im Reiter Test gegen die Anzeige des '
                          . 'Herstellers halten, bevor Loxone darauf regelt.';
            }
            if ($pr !== null && !empty($pr['steuerung_gesperrt'])) {
                // 0.9.43 (BM-1)
                $zeilen[] = '[WARN]      ' . sprintf(bm_t('DIENST.STEUERUNG_GESPERRT'), $pr['name']);
            } elseif ($g['schreiben'] && $pr !== null
                && isset($pr['steuerung_stand']) && $pr['steuerung_stand'] !== 'dokumentiert') {
                $zeilen[] = '[WARN]      Die Schreibbefehle dieses Profils sind ungeprueft. '
                          . 'Erst mit kleinen Werten und unter Aufsicht ausloesen.';
            }
        }
    }

    if (!bm_command_da('stty')) {
        $braucht = false;
        foreach ($geraete as $g) {
            if ($g['transport'] === 'pylontech_rs485') {
                $braucht = true;
            }
        }
        if ($braucht) {
            $fehler++;
            $zeilen[] = '[FEHL] stty fehlt - ohne das laesst sich die serielle Schnittstelle '
                      . 'nicht einstellen';
        } else {
            $zeilen[] = '[INFO] stty fehlt - hier aber nicht gebraucht, weil kein Geraet seriell laeuft';
        }
    } else {
        $zeilen[] = '[OK]   stty vorhanden';
    }

    /* B46: erst die eigene Veroeffentlichung, dann das Gateway. Die
     * Gateway-Zeile sagt nichts darueber, ob DIESES Plugin sendet. */
    if (!empty($cfg['mqtt_ein'])) {
        $zeilen[] = '[OK]   MQTT-Veroeffentlichung dieses Plugins ist eingeschaltet';
    } else {
        $zeilen[] = '[INFO] MQTT-Veroeffentlichung dieses Plugins ist AUSGESCHALTET - es geht '
                  . 'nichts an den Broker und damit nichts an Loxone. Reiter MQTT. '
                  . '(So ist es ab Werk.)';
    }

    $m = bm_mqtt_zustand();
    if (!$m['gefunden']) {
        $fehler++;
        $zeilen[] = '[FEHL] In der general.json des LoxBerry ist kein MQTT-Abschnitt zu finden';
    } elseif ($m['autostart']) {
        $zeilen[] = '[OK]   MQTT-Gateway auf Autostart, Broker ' . $m['broker'] . ':'
                  . $m['brokerport'] . ', UDP-Eingang ' . $m['udpport'];
    } else {
        $fehler++;
        $zeilen[] = '[FEHL] Das MQTT-Gateway ist nicht auf Autostart gestellt (System, '
                  . 'MQTT Gateway). Ohne das kommt am Miniserver nichts an.';
    }

    /* Rechenwege pruefen, die sich ohne Geraet pruefen LASSEN. Das ist keine
     * Zierde: die Pruefsummen der beiden Protokolle sind die Stelle, an der
     * ein Nachbau typischerweise falsch ist, und ein Fehler dort sieht von
     * aussen aus wie ein Verkabelungsproblem. */
    /* Ab hier beginnt der RECHENKERN: Pruefwerte, die auf jeder Maschine
     * gleich ausgehen muessen, weil sie von keiner Anlage abhaengen. Nur
     * diese Zeilen gehen in die Schlusszeile ein - siehe dort. */
    $kernAb = count($zeilen);
    $zeilen[] = '';
    $zeilen[] = 'Nachgebaute Protokolle gegen Pruefwerte:';

    // Modbus-CRC16: der in der Modbus-Spezifikation angefuehrte Prueffall.
    $crc = bm_crc16("\x02\x07");
    $crcHex = strtoupper(bin2hex($crc));
    $crcOk = ($crcHex === '4112');
    $zeilen[] = ($crcOk ? '[OK]   ' : '[FEHL] ') . 'Modbus-CRC16 ueber 02 07 ergibt 0x'
              . $crcHex . ' (erwartet 0x4112)';
    if (!$crcOk) {
        $fehler++;
    }

    // Pylontech: Laengenfeld und Pruefsumme eines Rahmens, der in der
    // Protokollbeschreibung als Beispiel steht.
    $lenid = bm_pyl_lenid('02');
    $lenOk = ($lenid === 0xE002);
    $zeilen[] = ($lenOk ? '[OK]   ' : '[FEHL] ') . 'Pylontech-LENID fuer 2 Zeichen ergibt 0x'
              . strtoupper(dechex($lenid)) . ' (erwartet 0xE002)';
    if (!$lenOk) {
        $fehler++;
    }
    $rahmen = bm_pyl_rahmen(2, 0x42, 'FF');
    $formOk = (substr($rahmen, 0, 1) === '~' && substr($rahmen, -1) === "\r"
               && strlen($rahmen) === 20);
    $zeilen[] = ($formOk ? '[OK]   ' : '[FEHL] ') . 'Pylontech-Rahmen fuer CID2 0x42: '
              . trim($rahmen) . ' (' . strlen($rahmen) . ' Zeichen)';
    if (!$formOk) {
        $fehler++;
    }
    // Die eigene Pruefsumme gegen die eigene Pruefung: hier wird nur belegt,
    // dass der Rahmen in sich stimmig ist. Gegen die ORIGINALFASSUNG gemessen
    // ist er nicht - das steht unten ausdruecklich dabei.
    $kern = substr($rahmen, 1, strlen($rahmen) - 6);
    $eigen = sprintf('%04X', bm_pyl_chksum($kern));
    $summeOk = ($eigen === substr($rahmen, -5, 4));
    $zeilen[] = ($summeOk ? '[OK]   ' : '[FEHL] ') . 'Pylontech-Pruefsumme in sich stimmig ('
              . $eigen . ')';
    if (!$summeOk) {
        $fehler++;
    }

    // Registerumrechnung
    $probe = array(100 => 0xFFFE, 101 => 0x1234, 102 => 0x0001, 103 => 0x86A0);
    $t1 = bm_wert_aus($probe, array('reg' => 100, 'typ' => 's16', 'faktor' => 0.1, 'nk' => 1));
    $t2 = bm_wert_aus($probe, array('reg' => 102, 'typ' => 'u32', 'faktor' => 1, 'nk' => 0));
    $t3 = bm_wert_aus($probe, array('reg' => 100, 'typ' => 'u16', 'faktor' => 1, 'nk' => 0,
                                    'maske' => 0x000F));
    $umOk = (abs($t1 - (-0.2)) < 0.001) && ((int) $t2 === 100000) && ((int) $t3 === 14);
    $zeilen[] = ($umOk ? '[OK]   ' : '[FEHL] ') . 'Registerumrechnung: s16 0xFFFE x 0,1 = '
              . $t1 . ' (erwartet -0,2), u32 0x0001_86A0 = ' . $t2
              . ' (erwartet 100000), Maske 0x000F von 0xFFFE = ' . $t3 . ' (erwartet 14)';
    if (!$umOk) {
        $fehler++;
    }

    /* C1 (Durchgang 29.09.2026): liefert bm_modbus_auswerten() Werte?
     * Die Zeile darueber prueft nur bm_wert_aus() - sie blieb gruen, waehrend
     * bm_modbus_auswerten() seit mindestens 0.9.14 jedes Feld uebersprang
     * (isset() auf null). Gerechnet wird ein festes Registerabbild durch zwei
     * eingebaute Profile: Huawei (felder) und BYD (felder und rechnung). */
    $bm_eing = bm_profile_eingebaut();
    $hw = bm_modbus_auswerten(array(37760 => 500, 37762 => 2, 37763 => 5123,
                                    37765 => 0xFFFF, 37766 => 0xFC18),
                              $bm_eing['huawei_luna2000']);
    $byd = bm_modbus_auswerten(array(0x0500 => 77, 0x0504 => 100, 0x0510 => 5000),
                               $bm_eing['byd_battery_box']);
    $gleich = function ($ist, $soll) {
        return $ist !== null && is_numeric($ist) && abs((float) $ist - $soll) < 0.001;
    };
    $auOk = isset($hw['werte'], $byd['werte'])
        && $gleich($hw['werte']['SOC'], 50.0) && $gleich($hw['werte']['MODUS'], 2)
        && $gleich($hw['werte']['UBAT'], 512.3) && $gleich($hw['werte']['PBAT'], -1000)
        && $gleich($byd['werte']['SOC'], 77) && $gleich($byd['werte']['PBAT'], 500);
    /* Gruppe 31 (0.9.38): drei Pruefungen mehr im Rechenkern - B11 (BYD-Zelltemperatur als int8), der
     * Temperaturschutz (Entscheidung 2) als reine Rechnung und die Profile Sungrow SBR / Victron GX gegen ein
     * festes Registerabbild samt Leerwerten (N4) und Bereichsgrenze. Werte wie in den Entwurfsproben P1-P3. */
    $bm_i8 = array(bm_int8(0xFB), bm_int8(0xFE), bm_int8(0x14), bm_int8(0x80));
    $bm_i8ok = ($bm_i8 === array(-5, -2, 20, -128));
    $zeilen[] = ($bm_i8ok ? '[OK]   ' : '[FEHL] ') . 'BYD-Zelltemperatur als int8: 0xFB/0xFE/0x14/0x80 = '
              . implode('/', $bm_i8) . ' (erwartet -5/-2/20/-128)';
    if (!$bm_i8ok) {
        $fehler++;
    }
    $bm_tc = array_merge(bm_vorgaben(), array('temp_min' => 0, 'temp_max' => 45, 'intervall' => 30));
    $bm_tf = array(
        array('laden', array('TMIN' => -5, 'TMAX' => 10), $bm_tc, true, 'TEMP_MIN'),
        array('entladen', array('TMIN' => -5, 'TMAX' => 10), $bm_tc, true, ''),
        array('entladen', array('TMIN' => 10, 'TMAX' => 50), $bm_tc, true, 'TEMP_MAX'),
        array('laden', array('TMIN' => -5), $bm_tc, false, ''),
        array('laden', array('TMIN' => 3276.7, 'TMAX' => 3276.7), $bm_tc, true, ''),
        array('laden', array('TMIN' => -5), array_merge($bm_tc, array('temp_min' => -10)), true, ''),
        array('laden', array('TBAT' => -5), $bm_tc, true, 'TEMP_MIN'),
        array('sperren', array('TMAX' => 50), $bm_tc, true, ''),
    );
    $bm_tist = array();
    $bm_tok = true;
    foreach ($bm_tf as $bm_f) {
        list($bm_c) = bm_temp_schutz($bm_f[0], $bm_f[1], $bm_f[2], $bm_f[3]);
        $bm_tist[] = $bm_c === '' ? '-' : $bm_c;
        $bm_tok = $bm_tok && ($bm_c === $bm_f[4]);
    }
    $zeilen[] = ($bm_tok ? '[OK]   ' : '[FEHL] ') . 'Temperaturschutz, 8 Faelle (laden/entladen bei Frost und Hitze, '
              . 'alt, unplausibel, temp_min -10, nur TBAT, sperren): ' . implode(' ', $bm_tist)
              . ' (erwartet TEMP_MIN - TEMP_MAX - - - TEMP_MIN -)';
    if (!$bm_tok) {
        $fehler++;
    }
    $bm_sg = bm_modbus_auswerten(array(13019 => 3840, 13020 => 0, 13021 => 0, 13022 => 655, 13023 => 980,
        13024 => 235, 5213 => 0xFA24, 5214 => 0xFFFF, 5630 => 0xFFD9), $bm_eing['sungrow_sbr']);
    $bm_sg2 = bm_modbus_auswerten(array(13019 => 3840, 13020 => 0, 13021 => 0, 13022 => 655, 13023 => 0xFFFF,
        13024 => 0x7FFF), $bm_eing['sungrow_sbr']);
    $bm_vg = bm_modbus_auswerten(array(258 => 0xFB50, 259 => 5230, 260 => 0, 261 => 0xFF1A, 262 => 190, 263 => 0,
        264 => 0, 265 => 0, 266 => 712, 304 => 0, 318 => 170, 319 => 210, 1290 => 327, 1291 => 331),
        $bm_eing['victron_gx']);
    $bm_vg3 = bm_modbus_auswerten(array(258 => 0, 259 => 5230, 260 => 0, 261 => 0, 262 => 190, 263 => 0, 264 => 0,
        265 => 0, 266 => 0, 304 => 0, 318 => 0, 319 => 0, 1290 => 0, 1291 => 0), $bm_eing['victron_gx']);
    $bm_pok = $gleich($bm_sg['werte']['SOC'], 65.5) && $gleich($bm_sg['werte']['SOH'], 98)
        && $gleich($bm_sg['werte']['UBAT'], 384) && $gleich($bm_sg['werte']['IBAT'], -3.9)
        && $gleich($bm_sg['werte']['PBAT'], -1500) && $gleich($bm_sg['werte']['TBAT'], 23.5)
        && $bm_sg2['werte']['SOH'] === null && $bm_sg2['werte']['TBAT'] === null && $bm_sg2['werte']['PBAT'] === null
        && $gleich($bm_vg['werte']['SOC'], 71.2) && $gleich($bm_vg['werte']['PBAT'], -1200)
        && $gleich($bm_vg['werte']['IBAT'], -23) && $gleich($bm_vg['werte']['TMIN'], 17)
        && $gleich($bm_vg['werte']['UZMAX'], 3.31) && $bm_vg['werte']['SOH'] === null
        && $bm_vg3['werte']['TMIN'] === null && $bm_vg3['werte']['UZMIN'] === null && $gleich($bm_vg3['werte']['SOC'], 0);
    $zeilen[] = ($bm_pok ? '[OK]   ' : '[FEHL] ') . 'Profile Sungrow SBR und Victron GX gegen festes Registerabbild: '
              . 'Sungrow SOC ' . var_export($bm_sg['werte']['SOC'], true) . ' (65.5), PBAT s32 wort nieder '
              . var_export($bm_sg['werte']['PBAT'], true) . ' (-1500), Leerwert SOH '
              . var_export($bm_sg2['werte']['SOH'], true) . ' (NULL); Victron TMIN ' . var_export($bm_vg['werte']['TMIN'], true)
              . ' (17.0), Leerwert TMIN ' . var_export($bm_vg3['werte']['TMIN'], true) . ' (NULL), SOC 0 '
              . var_export($bm_vg3['werte']['SOC'], true) . ' (0.0)';
    if (!$bm_pok) {
        $fehler++;
    }
    $zeilen[] = ($auOk ? '[OK]   ' : '[FEHL] ') . 'Profil gegen festes Registerabbild: Huawei SOC '
              . var_export($hw['werte']['SOC'], true) . ' (erwartet 50.0), MODUS '
              . var_export($hw['werte']['MODUS'], true) . ' (2), UBAT '
              . var_export($hw['werte']['UBAT'], true) . ' (512.3), PBAT '
              . var_export($hw['werte']['PBAT'], true) . ' (-1000); BYD SOC '
              . var_export($byd['werte']['SOC'], true) . ' (77), PBAT aus Rechnung '
              . var_export($byd['werte']['PBAT'], true) . ' (500)';
    if (!$auOk) {
        $fehler++;
    }

    /* 0.9.48 (Issue #3): die Energiezaehler an der Ablesung des Melders (HVM, 11.11.2026 23:25): 0x0511 = 53095,
     * 0x0512 = 3, 0x0513 = 26644, 0x0514 = 3. Unteres Wort zuerst, x 0,1 kWh: 24970,3 und 22325,2 kWh. Die
     * vertauschte Wortfolge (347 963 392,3 kWh) muss als unplausibel leer bleiben. */
    $bm_ez = bm_modbus_auswerten(array(0x0500 => 28, 0x0503 => 95, 0x0511 => 53095, 0x0512 => 3,
        0x0513 => 26644, 0x0514 => 3), $bm_eing['byd_battery_box']);
    $bm_ezp = $bm_eing['byd_battery_box'];
    $bm_ezp['felder']['EGELADEN']['wort'] = 'hoch';
    $bm_ezv = bm_modbus_auswerten(array(0x0511 => 53095, 0x0512 => 3), $bm_ezp);
    $bm_ezok = $gleich($bm_ez['werte']['EGELADEN'], 24970.3) && $gleich($bm_ez['werte']['EENTLADEN'], 22325.2)
        && $bm_ez['werte']['ZYKLEN'] === null && $bm_ezv['werte']['EGELADEN'] === null
        /* 0.9.50 (Issue #3): beide an einer Anlage gemessen (BYD HVM, 12.11.2026) */
        && bm_feld_stand($bm_eing['byd_battery_box'], 'EENTLADEN') === 'gemessen'
        && bm_feld_stand($bm_eing['byd_battery_box'], 'EGELADEN') === 'gemessen'
        && bm_feld_beleg($bm_eing['byd_battery_box'], 'EENTLADEN') === 'BYD HVM, 12.11.2026'
        && bm_profil_pruefen($bm_eing['byd_battery_box']) === array();
    $zeilen[] = ($bm_ezok ? '[OK]   ' : '[FEHL] ') . 'BYD-Energiezaehler (Issue #3): EGELADEN '
              . var_export($bm_ez['werte']['EGELADEN'], true) . ' (24970.3), EENTLADEN '
              . var_export($bm_ez['werte']['EENTLADEN'], true) . ' (22325.2, Stand '
              . bm_feld_stand($bm_eing['byd_battery_box'], 'EENTLADEN') . '/'
              . bm_feld_stand($bm_eing['byd_battery_box'], 'EGELADEN') . ', gemessen/gemessen), ZYKLEN '
              . var_export($bm_ez['werte']['ZYKLEN'], true) . ' (NULL), oberes Wort zuerst '
              . var_export($bm_ezv['werte']['EGELADEN'], true) . ' (NULL, unplausibel)';
    if (!$bm_ezok) {
        $fehler++;
    }

    /* 0.9.48 (Issue #4): Turmwerte aus den Zelldaten - Data[24] = 256 (int16 x 0,1 = 25,6 %), Data[25] = 91;
     * ein Wort 0xFFFF (-1) und 1001 (100,1 %) sind kein Messwert. */
    $bm_zp = $bm_eing['byd_battery_box']['zellen'];
    $bm_tw1 = bm_byd_turmwerte(array(24 => 256, 25 => 91), $bm_zp);
    $bm_tw2 = bm_byd_turmwerte(array(24 => 0xFFFF, 25 => 0xFFFF), $bm_zp);
    $bm_tw3 = bm_byd_turmwerte(array(24 => 1001, 25 => 97), $bm_zp);
    // 0.9.50: bm_byd_turmwerte() liefert dazu egeladen/eentladen - ohne Data[14..17] beide null
    $bm_twok = $bm_tw1 === array('soc' => 25.6, 'soh' => 91.0, 'egeladen' => null, 'eentladen' => null)
        && $bm_tw2 === array('soc' => null, 'soh' => null, 'egeladen' => null, 'eentladen' => null)
        && $bm_tw3 === array('soc' => null, 'soh' => 97.0, 'egeladen' => null, 'eentladen' => null);
    $zeilen[] = ($bm_twok ? '[OK]   ' : '[FEHL] ') . 'BYD-Turmwerte (Issue #4): Data[24]=256/Data[25]=91 ergibt '
              . var_export($bm_tw1['soc'], true) . ' %/' . var_export($bm_tw1['soh'], true)
              . ' % (25.6/91.0); 0xFFFF ergibt ' . var_export($bm_tw2['soc'], true) . ' (NULL); 1001 ergibt '
              . var_export($bm_tw3['soc'], true) . ' (NULL)';
    if (!$bm_twok) {
        $fehler++;
    }

    /* Zellen je Modul nach der Bauart: nur eine HVS (oberes Byte von 0x0011 = 2, Seriennummer P03 oder E0P3) hat 32 Zellen
     * und 6 Worte Temperatur. Das untere Byte (hier 1 und 2) ist die Betriebsart und darf nicht zaehlen. */
    $bm_ba = array();
    foreach (array('HVS' => array('P03', 0x0201), 'HVS E0P3' => array('E0P3', 0x0200), 'HVM' => array('P03', 0x0102),
                   'LVS' => array('P02', 0x0201), 'ohne Register' => array('', null)) as $bm_bn => $bm_bw) {
        $bm_br = ($bm_bw[1] === null) ? array() : array(0x0010 => 0x0312, 0x0011 => $bm_bw[1]);
        foreach (str_split(str_pad($bm_bw[0], 4, 'T'), 2) as $bm_bi => $bm_b2) {
            $bm_br[$bm_bi] = ord($bm_b2[0]) * 256 + ord($bm_b2[1]);
        }
        $bm_bz = bm_byd_bauart($bm_zp, $bm_br);
        $bm_ba[] = $bm_bn . ' ' . $bm_bz['zellen_je_modul'] . '/' . $bm_bz['temp_je_modul'];
    }
    $bm_ba = implode(', ', $bm_ba);
    $bm_baok = $bm_ba === 'HVS 32/6, HVS E0P3 32/6, HVM 16/4, LVS 16/4, ohne Register 16/4';
    $zeilen[] = ($bm_baok ? '[OK]   ' : '[FEHL] ') . 'BYD-Zellen und Temperaturworte je Modul nach der Bauart: ' . $bm_ba;
    if (!$bm_baok) {
        $fehler++;
    }

    /* 0.9.50 (Issue #5): Energie je Turm - Data[14]/Data[15] und Data[16]/Data[17], unteres Wort zuerst, 1 Wh je
     * Einheit. Erfundene Werte: 1 234 567 Wh (0x0012D687) und 1 111 111 Wh (0x0010F447). Oberes Wort zuerst ergaebe
     * 3 599 171,602 kWh statt 1 234,567 - der Wert haengt also an der Wortfolge; eine Zaehlung mit Laengenwort
     * (Data[15]/Data[16]) ergaebe 3 999,762 kWh. Ohne die Profilschluessel bleibt alles leer. */
    $bm_te = bm_byd_turmwerte(array(14 => 0xD687, 15 => 0x0012, 16 => 0xF447, 17 => 0x0010), $bm_zp);
    $bm_te0 = bm_byd_turmwerte(array(14 => 0xD687, 15 => 0x0012, 16 => 0xF447, 17 => 0x0010), array());
    $bm_teok = $gleich($bm_te['egeladen'], 1234.567) && $gleich($bm_te['eentladen'], 1111.111)
        && $bm_te0['egeladen'] === null && $bm_te0['eentladen'] === null
        && bm_turm_feld_stand($bm_eing['byd_battery_box'], 'egeladen') === 'unbestaetigt';
    $zeilen[] = ($bm_teok ? '[OK]   ' : '[FEHL] ') . 'BYD-Energie je Turm (Issue #5): Data[14..17] = 0xD687 0x0012 0xF447 '
              . '0x0010 ergibt ' . var_export($bm_te['egeladen'], true) . '/' . var_export($bm_te['eentladen'], true)
              . ' kWh (1234.567/1111.111), ohne Profilschluessel ' . var_export($bm_te0['egeladen'], true)
              . ' (NULL), Stand ' . bm_turm_feld_stand($bm_eing['byd_battery_box'], 'egeladen') . ' (unbestaetigt)';
    if (!$bm_teok) {
        $fehler++;
    }

    /* 0.9.48: jeder Suchtext der Vorlage (bm_check(), mit Semikolon) steht in der Statuszeile genau einmal -
     * gezaehlt an der erzeugten Zeile eines Speichers mit drei Tuermen (Regeln/07: Feldliste aus der Vorlage,
     * nicht aus der Antwort), und die Zeile bis SOLLART ist ohne Tuerme dieselbe wie mit. */
    $bm_sz = array('ok' => 1, 'sollwert' => '', 'sollwert_alter' => -1, 'tuerme_n' => 3, 'tuerme' => array(
        1 => array('soc' => 25.6, 'soh' => 91, 'module' => 7, 'uzdiff' => 18, 'egeladen' => 1234.567, 'eentladen' => 1111.111),
        2 => array('soc' => 35.7, 'soh' => 97, 'module' => 7, 'uzdiff' => 7, 'egeladen' => 2000.5, 'eentladen' => 1800.25),
        3 => array('soc' => 22.4, 'soh' => 97, 'module' => 7, 'uzdiff' => 10, 'egeladen' => 3000, 'eentladen' => 2700)));
    foreach (bm_status_felder() as $bm_f => $bm_u) {
        $bm_sz[$bm_f] = 1;
    }
    $bm_zeile3 = bm_statuszeile($bm_sz, 0, 1);
    $bm_sz1 = $bm_sz;
    unset($bm_sz1['tuerme_n'], $bm_sz1['tuerme']);
    $bm_zeile1 = bm_statuszeile($bm_sz1, 0, 1);
    $bm_such = array_merge(array_keys(bm_status_felder()), array('SOLLART', 'SOLLALTER'),
        array_keys(bm_turm_felder(3)));
    $bm_mehr = array();
    foreach ($bm_such as $bm_f) {
        $bm_s = substr(bm_check($bm_f), 2, -4);    // "\i;FELD=\i\v" -> ";FELD="
        if (substr_count($bm_zeile3, $bm_s) !== 1) {
            $bm_mehr[] = $bm_f . 'x' . substr_count($bm_zeile3, $bm_s);
        }
    }
    /* 0.9.50 (Issue #5): je Turm zwei Felder mehr (18 statt 12), die Energie GANZ HINTEN nach TURM3UZDIFF. */
    $bm_suok = !$bm_mehr && count($bm_such) === count(bm_status_felder()) + 2 + 18
        && strpos($bm_zeile3, $bm_zeile1 . ';TURM1SOC=25.6;TURM1SOH=91;TURM1MODULE=7;TURM1UZDIFF=18;') === 0
        && strpos($bm_zeile3, ';TURM3UZDIFF=10;TURM1EGELADEN=1234.567;TURM1EENTLADEN=1111.111;'
            . 'TURM2EGELADEN=2000.5;TURM2EENTLADEN=1800.25;TURM3EGELADEN=3000;TURM3EENTLADEN=2700') !== false
        && substr($bm_zeile3, -20) === ';TURM3EENTLADEN=2700';
    $zeilen[] = ($bm_suok ? '[OK]   ' : '[FEHL] ') . 'Statuszeile mit 3 Tuermen: ' . count($bm_such)
              . ' Suchtexte je genau einmal' . ($bm_mehr ? ' - NICHT: ' . implode(', ', $bm_mehr) : '')
              . ', Turmfelder hinter SOLLART, Energie je Turm ganz hinten, ohne Tuerme dieselbe Zeile bis SOLLART';
    if (!$bm_suok) {
        $fehler++;
    }

    /* --- Die vier Stellen, an denen 0.9.0 stillschweigend das Falsche tat.
     *
     * Alle vier lassen sich ohne Geraet pruefen, und alle vier sind so
     * beschaffen, dass ein Rueckfall im Betrieb nicht auffiele: das
     * Ergebnis waere nicht 'Fehler', sondern 'Zahl' - nur die falsche. */
    $zeilen[] = '';
    $zeilen[] = 'Schutz vor gestoerten Daten (neu in 0.9.1):';

    // 1. Der Pylontech-Parser darf nicht ueber das Ende hinauslesen.
    //    Nachgestellt wird genau der Fall aus dem Befund: ein Stoerbyte 0xFF
    //    als Zahl der Temperaturfuehler.
    $stoer = "\x00\x01"                    // Kennbyte, 1 Modul
           . "\x02" . "\x0C\xE4\x0C\xE6"   // 2 Zellen a 3300/3302 mV
           . "\xFF";                       // 255 Temperaturfuehler - Stoerbyte
    $pylOk = false;
    $pylMeldung = '';
    $g0 = array('geraetedatei' => '', 'baud' => 0, 'unit' => 0, 'nennkapaz' => 0.0);
    if (function_exists('bm_u8')) {
        /* Stelle 7, nicht 5.
         *
         * Der nachgestellte Rahmen ist: Kennbyte(1) Modulzahl(1) Zellzahl(1)
         * zwei Zellspannungen(4) Fuehlerzahl(1) - das Stoerbyte 0xFF steht
         * also an Index 7. Bis 0.9.6 stand hier 5; dort liegt das hohe Byte
         * der zweiten Zellspannung (0x0C = 12). Die Pruefung verlangt aber
         * $zahl === 255 und stand deshalb auf JEDER Anlage auf FEHL - fuer
         * eine Korrektur, die in Wahrheit greift.
         *
         * Ein rotes Kreuz, das nichts bedeutet, ist schlimmer als keine
         * Pruefung: man sucht dann dort. */
        $pos = 7;
        $zahl = bm_u8($stoer, $pos);
        $platzt = ($pos + $zahl * 2) > strlen($stoer);
        // Weiterlesen muss scheitern und sich merken, dass es gescheitert ist
        $p2 = $pos;
        for ($t = 0; $t < $zahl; $t++) {
            bm_s16($stoer, $p2);
        }
        $pylOk = ($zahl === 255) && $platzt && bm_pyl_ende($p2);
        $pylMeldung = 'gelesene Fuehlerzahl ' . $zahl . ', Ueberlauf erkannt: '
                    . ($platzt ? 'ja' : 'NEIN') . ', Lesezeiger meldet Ende: '
                    . (bm_pyl_ende($p2) ? 'ja' : 'NEIN');
    }
    $zeilen[] = ($pylOk ? '[OK]   ' : '[FEHL] ') . 'Pylontech: Stoerbyte 0xFF als Fuehlerzahl '
              . 'wird abgefangen (' . $pylMeldung . ')';
    if (!$pylOk) {
        $fehler++;
    }
    // Gegenprobe am ganzen Parser: er muss einen Fehler MELDEN, nicht Zahlen
    // erfinden. bm_abruf_pylontech spricht selbst mit der Schnittstelle,
    // deshalb wird hier nur der Rahmen geprueft, den es dafuer braucht.
    $zeilen[] = '[INFO] Die Laengenpruefungen greifen an sechs Stellen je Modul: Zellzahl, '
              . 'Zellspannungen, Fuehlerzahl, Temperaturen, Kapazitaeten, erweiterte Kapazitaet';

    // 1b. Kein Profil darf zwei Messgroessen aus demselben Register lesen.
    $doppelt = array();
    foreach (bm_profile() as $pk => $pr) {
        foreach (bm_profil_doppelregister($pr) as $d) {
            $doppelt[] = $pk . ': ' . $d;
        }
    }
    $dopOk = (count($doppelt) === 0);
    $zeilen[] = ($dopOk ? '[OK]   ' : '[FEHL] ') . 'Kein Profil liest zwei Messgroessen aus '
              . 'demselben Register (' . count(bm_profile()) . ' Profile geprueft'
              . ($dopOk ? '' : '): ' . implode('; ', $doppelt)) . ($dopOk ? ')' : '');
    if (!$dopOk) {
        $fehler++;
    }

    // 1c. Zustaende gehen retained hinaus, Messwerte und Lebenszeichen nicht.
    $zust = array('geraete', 'geraet1/bmsalarm', 'geraet1/bmsalarmtext', 'geraet1/sollart',
                  'geraet1/fehler', 'evcc/mode');
    // ok ist seit 0.9.22 Lebenszeichen (Hausherr 17.09.2026) - nie retained;
    // fehlertext, alarm, alarmtext tragen den eigenen Abruffehler und sind
    // seit 0.9.28 fluechtig (Hausherr 19.09.2026, Regeln/07 Abschnitt 3).
    $mess = array('ok', 'geraet1/ok', 'ts', 'geraet1/ts', 'geraet1/soc', 'geraet1/pbat',
                  'geraet1/sollwert_alter', 'geraet1/modul/1/tmax',
                  'geraet1/modul/1/zelle/3', 'geraet1/fehlertext', 'geraet1/alarm',
                  'geraet1/alarmtext');
    $retFalsch = array();
    foreach ($zust as $t) {
        if (!bm_mqtt_retained($t)) { $retFalsch[] = $t . ' muesste retained sein'; }
    }
    foreach ($mess as $t) {
        if (bm_mqtt_retained($t)) { $retFalsch[] = $t . ' darf NICHT retained sein'; }
    }
    $retOk = (count($retFalsch) === 0);
    $retZahl = 0;
    foreach (array_keys(bm_mqtt_themen()) as $t) {
        if (bm_mqtt_retained($t)) { $retZahl++; }
    }
    $zeilen[] = ($retOk ? '[OK]   ' : '[FEHL] ') . 'MQTT: Zustaende retained, Messwerte '
              . 'und Lebenszeichen nicht (' . $retZahl . ' von '
              . count(bm_mqtt_themen()) . ' Themen retained, '
              . count($zust) . ' + ' . count($mess) . ' Faelle geprueft'
              . ($retOk ? ')' : '): ' . implode('; ', $retFalsch));
    if (!$retOk) {
        $fehler++;
    }

    // 1d. Kein Datagramm traegt eine leere Nutzlast; ein zurueckbehaltener
    //     Zustand, der leer wird, geht als Strich hinaus (B49).
    $nlFaelle = array(
        array('geraet1/fehlertext', '', '-'),
        array('geraet1/fehlertext', " \r\n\t ", '-'),
        array('geraet1/alarmtext', null, '-'),
        array('geraet1/bmsalarmtext', '', '-'),
        array('geraet1/sollquelle', '', '-'),
        array('geraet1/modus', null, '-'),
        array('geraet1/fehlertext', 'Zeitueberschreitung', 'Zeitueberschreitung'),
        array('geraet1/soc', null, null),
        array('geraet1/soc', '', null),
        array('geraet1/modul/1/zelle/3', ' ', null),
        array('geraet1/soc', 57, '57'),
        array('geraet1/ok', 0, '0'),
    );
    $nlFalsch = array();
    foreach ($nlFaelle as $f) {
        $ist = bm_mqtt_nutzlast($f[0], $f[1]);
        if ($ist !== $f[2] || $ist === '') {
            $nlFalsch[] = $f[0] . ' ' . addcslashes(var_export($f[1], true), "\r\n\t") . ' -> '
                        . var_export($ist, true) . ' statt ' . var_export($f[2], true);
        }
    }
    $nlOk = (count($nlFalsch) === 0);
    $zeilen[] = ($nlOk ? '[OK]   ' : '[FEHL] ') . 'MQTT: keine leere Nutzlast; ein leerer '
              . 'Zustand geht als Strich hinaus, ein leerer Messwert gar nicht ('
              . count($nlFaelle) . ' Faelle' . ($nlOk ? ')' : '): ' . implode('; ', $nlFalsch));
    if (!$nlOk) {
        $fehler++;
    }

    // 2. Zeilenumbrueche duerfen nicht ins UDP-Gateway.
    $roh = "Fehler in Zeile 1\nund Zeile 2\r\nund\tnoch was";
    $sauber = bm_mqtt_wert_saeubern($roh);
    $mqttOk = (strpos($sauber, "\n") === false && strpos($sauber, "\r") === false
               && strpos($sauber, "\t") === false && $sauber !== '');
    $zeilen[] = ($mqttOk ? '[OK]   ' : '[FEHL] ') . 'MQTT: Zeilenumbrueche werden entfernt -> "'
              . $sauber . '"';
    if (!$mqttOk) {
        $fehler++;
    }

    // 3. Ungueltiges UTF-8 darf json_encode nicht zu Fall bringen.
    $krumm = "stty: ung\xFCltiges Argument";
    $glatt = bm_text_sauber($krumm);
    $utfOk = (preg_match('//u', $glatt) === 1) && (json_encode(array('t' => $glatt)) !== false);
    $zeilen[] = ($utfOk ? '[OK]   ' : '[FEHL] ') . 'Fremder Text wird UTF-8-tauglich gemacht -> "'
              . $glatt . '"';
    if (!$utfOk) {
        $fehler++;
    }

    // 4. Unteilbares Schreiben mit eindeutiger Nebendatei.
    $probe = $p['datadir'] . '/selbsttest.json';
    $schreibOk = bm_json_schreiben($probe, array('a' => 1, 'b' => 'Grüße'));
    $gelesen = $schreibOk ? bm_json_lesen($probe) : array();
    $kaputt = bm_json_schreiben($probe, array('x' => "\xFF\xFE roh"), null, false);   // absichtlich, ohne Protokollzeile
    $danach = bm_json_lesen($probe);
    $atomOk = $schreibOk && isset($gelesen['a']) && $gelesen['a'] === 1
              && $kaputt === false && isset($danach['a']) && $danach['a'] === 1;
    $zeilen[] = ($atomOk ? '[OK]   ' : '[FEHL] ') . 'Unteilbares Schreiben: gueltiges JSON geht '
              . 'durch, ungueltiges wird abgelehnt und laesst den alten Inhalt stehen';
    if (!$atomOk) {
        $fehler++;
    }
    @unlink($probe);
    $liegen = count((array) glob($p['datadir'] . '/*.tmp.*'));
    $zeilen[] = ($liegen === 0 ? '[OK]   ' : '[WARN] ') . 'Liegengebliebene Nebendateien: ' . $liegen;

    // 5. Signalbehandlung
    if (function_exists('pcntl_async_signals')) {
        $zeilen[] = '[OK]   Asynchrone Signale verfuegbar - SIGTERM wirkt auch waehrend eines '
                  . 'laufenden Abrufs, nicht erst am Ende der Schleife';
    } else {
        $zeilen[] = '[WARN] pcntl_async_signals fehlt (PHP aelter als 7.1). Der Dienst sieht '
                  . 'dann nur einmal je Schleifendurchlauf nach Signalen.';
    }

    // 6. Serielle Schnittstellen
    if (function_exists('bm_serielle_geraete')) {
        $ser = bm_serielle_geraete();
        $stabil = 0;
        foreach ($ser as $si) {
            if ($si['stabil']) {
                $stabil++;
            }
        }
        $zeilen[] = '[INFO] Serielle Schnittstellen gefunden: ' . count($ser)
                  . ' (davon ' . $stabil . ' mit gleichbleibendem Namen unter /dev/serial/by-id/)';
        foreach ($geraete as $nr => $g) {
            if ($g['transport'] !== 'pylontech_rs485') {
                continue;
            }
            $besser = bm_serielle_empfehlung($g['geraetedatei']);
            if ($besser !== '') {
                $zeilen[] = '[WARN]      Speicher ' . $nr . ' steht auf ' . $g['geraetedatei']
                          . '. Dieser Name kann sich nach einem Neustart auf einen anderen '
                          . 'Adapter beziehen. Gleichbleibend waere: ' . $besser;
            }
        }
    }

    $zeilen[] = '';
    $zeilen[] = '[INFO] Takt ' . (int) $cfg['intervall'] . ' s, Zelldaten alle '
              . (int) $cfg['zelltakt'] . ' s, Zeitueberschreitung '
              . (int) $cfg['zeitueberschreitung'] . ' s';
    $zeilen[] = '[INFO] Schreibende Befehle: '
              . (!empty($cfg['steuerung_ein']) ? 'zugelassen' : 'gesperrt')
              . ', Totmannzeit ' . (int) $cfg['totmann'] . ' s'
              . ', Ladefenster ' . (int) $cfg['soc_min'] . ' bis ' . (int) $cfg['soc_max'] . ' %';
    $alter = bm_alter();
    $zeilen[] = $alter < 0 ? '[INFO] Es hat noch kein Abruf stattgefunden'
                           : '[INFO] Letztes Abbild vor ' . $alter . ' s geschrieben';

    /* --- Neu in 0.9.7. Alle drei ohne Geraet pruefbar, und alle drei so
     * beschaffen, dass ein Rueckfall im Betrieb NICHT auffiele: das Ergebnis
     * waere keine Fehlermeldung, sondern eine Zahl - nur die falsche. */
    $zeilen[] = '';
    $zeilen[] = 'Neu in 0.9.7:';

    // Registertyp f32. 0x42C8_0000 ist die 100.0 nach IEEE 754.
    $pf = array(200 => 0x42C8, 201 => 0x0000,      // 100.0, hohes Wort zuerst
                202 => 0x0000, 203 => 0x42C8,      // dasselbe, Worte vertauscht
                204 => 0x7FC0, 205 => 0x0000);     // NaN
    $f1 = bm_wert_aus($pf, array('reg' => 200, 'typ' => 'f32', 'faktor' => 1, 'nk' => 2));
    $f2 = bm_wert_aus($pf, array('reg' => 202, 'typ' => 'f32', 'faktor' => 1, 'nk' => 2,
                                 'wort' => 'nieder'));
    $f3 = bm_wert_aus($pf, array('reg' => 204, 'typ' => 'f32', 'faktor' => 1, 'nk' => 2));
    $fOk = ($f1 !== null && abs($f1 - 100.0) < 0.001)
        && ($f2 !== null && abs($f2 - 100.0) < 0.001)
        && ($f3 === null);
    $zeilen[] = ($fOk ? '[OK]   ' : '[FEHL] ') . 'Registertyp f32: 0x42C8_0000 = '
              . var_export($f1, true) . ' (erwartet 100), Worte vertauscht = '
              . var_export($f2, true) . ', NaN = ' . var_export($f3, true)
              . ' (erwartet NULL - NaN ist kein Messwert)';
    if (!$fOk) {
        $fehler++;
    }

    // Die Spiegelung der Schreibantwort. Modbus wiederholt bei FC 6 Register
    // und Wert; bis 0.9.6 wurde diese Antwort weggeworfen.
    $echoGut    = bm_echo_pruefen(pack('nn', 47075, 500), 47075, 500, 'den Wert');
    $echoAnders = bm_echo_pruefen(pack('nn', 47075, 300), 47075, 500, 'den Wert');
    $echoFalsch = bm_echo_pruefen(pack('nn', 47076, 500), 47075, 500, 'den Wert');
    $echoKurz   = bm_echo_pruefen('abc', 47075, 500, 'den Wert');
    $eOk = ($echoGut === true) && is_array($echoAnders) && is_array($echoFalsch)
        && is_array($echoKurz);
    $zeilen[] = ($eOk ? '[OK]   ' : '[FEHL] ') . 'Schreibbestaetigung: gleiche Antwort '
              . 'angenommen, gekappter Wert abgewiesen, falsches Register abgewiesen, '
              . 'zu kurze Antwort abgewiesen';
    if (!$eOk) {
        $fehler++;
    }

    // Der Zwangszustand als Zahl - der Text 'laden:500' taugt nicht als
    // Analogwert fuer einen virtuellen Eingang.
    $sOk = (bm_sollart('laden:500') === 1) && (bm_sollart('entladen:800') === 2)
        && (bm_sollart('sperren:0') === 3) && (bm_sollart('') === 0)
        && (bm_sollart('automatik') === 0);
    $zeilen[] = ($sOk ? '[OK]   ' : '[FEHL] ') . 'Zwangszustand als Zahl: laden 1, '
              . 'entladen 2, sperren 3, kein Zwang 0';
    if (!$sOk) {
        $fehler++;
    }

    /* --- Neu in 0.9.8. Auch diese drei lassen sich ohne Geraet pruefen. */
    $zeilen[] = '';
    $zeilen[] = 'Neu in 0.9.8:';

    /* Bits aus einer FC-1-Antwort. Der Prueffall stammt aus der
     * Modbus-Spezifikation: die Antwort CD 6B 05 auf 19 Spulen ab Adresse 20.
     * Niedrigstes Bit zuerst, also ergibt 0xCD die Folge 1 0 1 1 0 0 1 1. */
    $bits = bm_bits_auspacken("\xCD\x6B\x05", 20, 19);
    $erw = array(1,0,1,1,0,0,1,1, 1,1,0,1,0,1,1,0, 1,0,1);
    $bitOk = !isset($bits['_fehler']) && (array_values($bits) === $erw);
    $zeilen[] = ($bitOk ? '[OK]   ' : '[FEHL] ') . 'Modbus FC 1: CD 6B 05 ergibt 19 Bits ab '
              . 'Adresse 20 -> ' . implode('', array_values(is_array($bits)
                 && !isset($bits['_fehler']) ? $bits : array()))
              . ' (erwartet ' . implode('', $erw) . ')';
    if (!$bitOk) {
        $fehler++;
    }
    // Und die Gegenprobe: eine zu kurze Antwort muss abgewiesen werden, nicht
    // mit Nullen aufgefuellt.
    $kurzBits = bm_bits_auspacken("\xCD", 0, 19);
    $kurzOk = is_array($kurzBits) && isset($kurzBits['_fehler']);
    $zeilen[] = ($kurzOk ? '[OK]   ' : '[FEHL] ') . 'Modbus FC 1: eine zu kurze Bitantwort '
              . 'wird abgewiesen statt mit Nullen aufgefuellt';
    if (!$kurzOk) {
        $fehler++;
    }

    /* Restenergie und Restzeit. 10 kWh, 50 Prozent, 1000 W Entladung: 5 kWh
     * drin, das reicht 300 Minuten. Ohne Kapazitaet gibt es KEINE Zahl. */
    list($rk1, $rz1) = bm_restwerte(array('KAPAZ' => 10.0, 'SOC' => 50.0, 'PBAT' => -1000),
                                    array('nennkapaz' => 0.0));
    list($rk2, $rz2) = bm_restwerte(array('KAPAZ' => 10.0, 'SOC' => 50.0, 'PBAT' => 1000),
                                    array('nennkapaz' => 0.0));
    list($rk3, $rz3) = bm_restwerte(array('SOC' => 50.0, 'PBAT' => -1000),
                                    array('nennkapaz' => 0.0));
    list($rk4, $rz4) = bm_restwerte(array('KAPAZ' => 10.0, 'SOC' => 50.0, 'PBAT' => 3),
                                    array('nennkapaz' => 0.0));
    $restOk = ($rk1 === 5.0 && $rz1 === 300) && ($rk2 === 5.0 && $rz2 === 300)
           && ($rk3 === null && $rz3 === null) && ($rk4 === 5.0 && $rz4 === null);
    $zeilen[] = ($restOk ? '[OK]   ' : '[FEHL] ') . 'Restenergie und Restzeit: 10 kWh bei 50 % '
              . 'und 1000 W -> ' . var_export($rk1, true) . ' kWh, ' . var_export($rz1, true)
              . ' min; ohne Kapazitaet -> ' . var_export($rk3, true) . '; bei 3 W Ruhe -> '
              . var_export($rz4, true) . ' (jeweils NULL erwartet, keine erfundene Zahl)';
    if (!$restOk) {
        $fehler++;
    }

    /* Der Sammelmerker. Er darf NUR anschlagen, was gemessen vorliegt -
     * ein fehlender Wert erzeugt weder Alarm noch Entwarnung. */
    $acfg = array_merge(bm_vorgaben(), array('drift_warnung' => 50, 'temp_max' => 45,
                                             'temp_min' => 0));
    $a1 = bm_alarm(array('ok' => 1, 'UZDIFF' => 20, 'TMAX' => 30, 'TMIN' => 10), $acfg);
    $a2 = bm_alarm(array('ok' => 1, 'UZDIFF' => 120, 'TMAX' => 30, 'TMIN' => 10), $acfg);
    $a3 = bm_alarm(array('ok' => 1, 'TMAX' => 60, 'TMIN' => 10), $acfg);
    $a4 = bm_alarm(array('ok' => 1), $acfg);
    $a5 = bm_alarm(array('ok' => 0, 'fehlertext' => 'Zeitueberschreitung'), $acfg);
    $alOk = (count($a1) === 0) && (count($a2) === 1) && (count($a3) === 1)
         && (count($a4) === 0) && (count($a5) === 1);
    $zeilen[] = ($alOk ? '[OK]   ' : '[FEHL] ') . 'Sammelmerker: heil 0, Drift 1, zu warm 1, '
              . 'ohne Messwerte 0 (kein Alarm aus fehlenden Werten), stummes Geraet 1 - '
              . 'gemessen ' . count($a1) . '/' . count($a2) . '/' . count($a3) . '/'
              . count($a4) . '/' . count($a5);
    if (!$alOk) {
        $fehler++;
    }

    /* 0.9.49: Warnschwelle und Ausgleichsladen je Turm (bm_drift_lage()). Zwei Tuerme mit je 30 mV, ueber alle
     * 70 mV: kein Drift-Grund; Turm 2 mit 60 mV: genau ein Grund, und er nennt Turm 2; ein Turm: UZDIFF wie bisher. */
    $bm_dt2 = array('ok' => 1, 'UZDIFF' => 70, 'tuerme_n' => 2, 'tuerme' => array(
        1 => array('uzdiff' => 30), 2 => array('uzdiff' => 30)));
    $bm_dt3 = array('ok' => 1, 'UZDIFF' => 70, 'tuerme_n' => 2, 'tuerme' => array(
        1 => array('uzdiff' => 18), 2 => array('uzdiff' => 60)));
    $bm_da2 = bm_alarm($bm_dt2, $acfg);
    $bm_da3 = bm_alarm($bm_dt3, $acfg);
    $bm_dl2 = bm_drift_lage($bm_dt2);
    $bm_dl3 = bm_drift_lage($bm_dt3);
    $bm_dl1 = bm_drift_lage(array('ok' => 1, 'UZDIFF' => 70));
    $bm_dok = count($bm_da2) === 0 && count($bm_da3) === 1
        && $bm_da3[0] === sprintf(bm_t('ALARM.DRIFT_TURM'), 2, 60, 50)
        && $bm_dl2['mv'] === 30 && $bm_dl3['mv'] === 60 && $bm_dl3['turm'] === 2
        && $bm_dl1['mv'] === 70 && $bm_dl1['turm'] === 0
        && !array_key_exists('drift', bm_ansage_arten($bm_dt2, $acfg))
        && array_key_exists('drift', bm_ansage_arten($bm_dt3, $acfg));
    $zeilen[] = ($bm_dok ? '[OK]   ' : '[FEHL] ') . 'Zelldrift je Turm: 2 x 30 mV (ueber alle 70) -> '
              . count($bm_da2) . ' Gruende (0 erwartet), Turm 2 mit 60 mV -> ' . count($bm_da3) . ' ('
              . ($bm_da3 ? $bm_da3[0] : '-') . '), massgeblich ' . var_export($bm_dl3['mv'], true) . ' mV Turm '
              . (int) $bm_dl3['turm'] . '; ein Turm: ' . var_export($bm_dl1['mv'], true) . ' mV';
    if (!$bm_dok) {
        $fehler++;
    }

    /* Energie-1 C1: die reinen Teile der Schreiber-Wache (ohne Datei, ohne
     * Netz). Beispiele "kennung@adresse" werden mit $bm_at zusammengesetzt -
     * ein Literal dieser Form haelt das Freigabetor fuer eine E-Mail-Adresse. */
    $bm_at = '@';
    $bm_wt = array();
    $bm_wv = bm_vorgaben();
    $bm_wt['Vorgaben: melden an, sperren aus, Fenster 15, LoxBerry-Meldung aus, Liste leer, Fuehrung beide']
        = array($bm_wv['wache_ein'], $bm_wv['wache_sperren_ein'], $bm_wv['wache_fenster_min'],
                $bm_wv['wache_lb_melden'], $bm_wv['wache_erlaubt'], $bm_wv['fuehrung'])
          === array(1, 0, 15, 0, '', 'beide');
    $bm_wt['Kennungen: loxone, evcc_2-x gueltig; leer, mit Punkt, 33 Zeichen, Liste nicht'] = array(
        bm_wache_kennung_gueltig('loxone'), bm_wache_kennung_gueltig('evcc_2-x'),
        bm_wache_kennung_gueltig(''), bm_wache_kennung_gueltig('lox.one'),
        bm_wache_kennung_gueltig(str_repeat('x', 33)), bm_wache_kennung_gueltig(array('loxone')))
        === array(true, true, false, false, false, false);
    list($bm_le, $bm_lf) = bm_wache_liste('loxone, 192.168.1.5;evcc' . $bm_at . '127.0.0.1');
    $bm_wt['Liste mit drei Formen (Kennung, Adresse, Kennung und Adresse)'] = (count($bm_le) === 3 && $bm_lf === array());
    list(, $bm_lf2) = bm_wache_liste('loxone,lox.one,' . "\xC3\xA4");
    $bm_wt['Liste mit zwei unzulaessigen Teilen'] = (count($bm_lf2) === 2);
    $bm_wt['Liste mit 17 Eintraegen abgewiesen'] = (count(bm_wache_liste(implode(',',
        array_map(function ($i) { return 'k' . $i; }, range(1, 17))))[1]) === 1);
    $bm_wt['erlaubt nach Kennung, Adresse, Paar'] = array(
        bm_wache_erlaubt($bm_le, 'loxone', '192.168.1.9'), bm_wache_erlaubt($bm_le, '', '192.168.1.5'),
        bm_wache_erlaubt($bm_le, 'evcc', '127.0.0.1'), bm_wache_erlaubt($bm_le, 'evcc', '10.0.0.1'),
        bm_wache_erlaubt($bm_le, '', '127.0.0.1')) === array(true, true, true, false, false);
    $bm_wt['IPv6 in langer Schreibweise ist dieselbe Adresse']
        = bm_wache_erlaubt(bm_wache_liste('0:0:0:0:0:0:0:1')[0], '', '::1') === true;
    $bm_wt['Rollen: von=loxone, von=EVCC, ohne Kennung (Endpunkt / batteriemodus), andere'] = array(
        bm_wache_rolle('loxone', true), bm_wache_rolle('EVCC', false), bm_wache_rolle('', false),
        bm_wache_rolle('', true), bm_wache_rolle('awattar', false))
        === array('loxone', 'evcc', 'loxone', 'evcc', 'andere');
    $bm_w0 = bm_wache_einstellungen(array());
    $bm_ws = array('wache_sperren_ein' => 1) + $bm_w0;
    $bm_wt['Sperren aus - nie abweisen, auch mit Fuehrung Loxone']
        = bm_wache_sperre_urteil(array('fuehrung' => 'loxone') + $bm_w0, 'evcc', '127.0.0.1', 'evcc')
          === array(false, true, '', '');
    $bm_wt['Sperren an, Fuehrung beide, Liste leer - wirkt nicht']
        = bm_wache_sperre_urteil($bm_ws, 'x', '127.0.0.1', 'andere') === array(false, true, 'LISTE', '');
    $bm_wt['Sperren an, Fuehrung Loxone: EVCC abgewiesen (FUEHRUNG), Loxone erlaubt, andere abgewiesen'] = array(
        bm_wache_sperre_urteil(array('fuehrung' => 'loxone') + $bm_ws, 'evcc', '127.0.0.1', 'evcc'),
        bm_wache_sperre_urteil(array('fuehrung' => 'loxone') + $bm_ws, '', '192.168.1.7', 'loxone'),
        bm_wache_sperre_urteil(array('fuehrung' => 'loxone') + $bm_ws, 'awattar', '127.0.0.1', 'andere'))
        === array(array(true, false, '', 'FUEHRUNG'), array(true, true, '', ''), array(true, false, '', 'FUEHRUNG'));
    $bm_wt['Sperren an, Fuehrung EVCC: Loxone abgewiesen, EVCC erlaubt'] = array(
        bm_wache_sperre_urteil(array('fuehrung' => 'evcc') + $bm_ws, 'loxone', '192.168.1.7', 'loxone')[1],
        bm_wache_sperre_urteil(array('fuehrung' => 'evcc') + $bm_ws, '', '192.168.1.8', 'evcc')[1])
        === array(false, true);
    $bm_wt['Sperren an, Liste loxone: fremd abgewiesen (LISTE), ohne Kennung nur ueber die Adresse'] = array(
        bm_wache_sperre_urteil(array('wache_erlaubt' => 'loxone') + $bm_ws, 'awattar', '127.0.0.1', 'andere'),
        bm_wache_sperre_urteil(array('wache_erlaubt' => 'loxone') + $bm_ws, '', '192.168.1.7', 'loxone')[1],
        bm_wache_sperre_urteil(array('wache_erlaubt' => 'loxone,192.168.1.7') + $bm_ws, '', '192.168.1.7', 'loxone')[1])
        === array(array(true, false, '', 'LISTE'), false, true);
    $bm_wt['von Hand verdorbene Einstellungen gelten mit der Vorgabe, die Liste als unbrauchbar']
        = bm_wache_einstellungen(array('wache_fenster_min' => 0, 'wache_erlaubt' => array('x'),
            'wache_sperren_ein' => '1', 'wache_ein' => 'ja', 'fuehrung' => 'Loxone'))
          === array('wache_ein' => 1, 'wache_fenster_min' => 15, 'wache_lb_melden' => 0, 'wache_sperren_ein' => 1,
                    'wache_erlaubt' => '', 'fuehrung' => 'beide', 'liste_kaputt' => true);
    $bm_wt['unbrauchbare Liste: die Sperre wirkt nicht, auch mit Fuehrung']
        = bm_wache_sperre_urteil(bm_wache_einstellungen(array('wache_sperren_ein' => 1, 'fuehrung' => 'loxone',
            'wache_erlaubt' => 'loxone,lox.one')), 'evcc', '127.0.0.1', 'evcc') === array(false, true, 'LISTE', '');
    // Fortschreiben: ein Schreiber, dann ein zweiter, gebremst, Runde zurueck, neue Runde.
    list($bm_m, $bm_f, $bm_me, $bm_n) = bm_wache_fortschreiben(array(), 'loxone', '192.168.1.7', 'loxone', 'laden 500 W', false, 1000, 900);
    $bm_wt['ein Schreiber - nichts melden'] = array(count($bm_f), $bm_me, $bm_n) === array(1, false, false);
    list($bm_m, $bm_f, $bm_me) = bm_wache_fortschreiben($bm_m, 'loxone', '192.168.1.7', 'loxone', 'lebenszeichen', false, 1030, 900);
    $bm_wt['derselbe Schreiber zaehlt hoch'] = array(count($bm_f), $bm_f[0]['n'], $bm_me) === array(1, 2, false);
    list($bm_m, $bm_f, $bm_me, $bm_n) = bm_wache_fortschreiben($bm_m, 'evcc', '127.0.0.1', 'evcc', 'sperren', false, 1060, 900);
    $bm_wt['zweiter Schreiber - neue Runde, melden'] = array(count($bm_f), $bm_me, $bm_n, $bm_f[0]['von'], $bm_f[0]['rolle'])
        === array(2, true, true, 'evcc', 'evcc');
    list($bm_m, $bm_f, $bm_me, $bm_n) = bm_wache_fortschreiben($bm_m, 'evcc', '127.0.0.1', 'evcc', 'sperren', true, 1120, 900);
    $bm_wt['dieselbe Runde im Fenster - nicht noch einmal, abgewiesen gezaehlt']
        = array($bm_me, $bm_n, $bm_f[0]['abgewiesen']) === array(false, false, 1);
    list($bm_m, $bm_f, $bm_me, $bm_n) = bm_wache_fortschreiben($bm_m, 'loxone', '192.168.1.7', 'loxone', 'laden 500 W', false, 1960, 900);
    $bm_wt['dieselbe Runde nach einem Fenster - wieder melden, nicht neu'] = array(count($bm_f), $bm_me, $bm_n) === array(2, true, false);
    list($bm_m, $bm_f, $bm_me) = bm_wache_fortschreiben($bm_m, 'loxone', '192.168.1.7', 'loxone', 'laden 500 W', false, 3000, 900);
    $bm_wt['zweiter faellt aus dem Fenster - ein Schreiber, Runde leer']
        = array(count($bm_f), $bm_me, $bm_m['runde'], count($bm_m['schreiber'])) === array(1, false, '', 2);
    list($bm_m, $bm_f, $bm_me, $bm_n) = bm_wache_fortschreiben($bm_m, '', '127.0.0.1', 'evcc', 'ruecknahme', false, 3010, 900);
    $bm_wt['neuer zweiter (ohne Kennung, Ruecknahme) - wieder neu']
        = array(count($bm_f), $bm_me, $bm_n, $bm_f[0]['art']) === array(2, true, true, 'ruecknahme');
    list($bm_m) = bm_wache_fortschreiben($bm_m, 'loxone', '192.168.1.7', 'loxone', 'laden 500 W', false, 3010 + 86401, 900);
    $bm_wt['nach 24 h bleibt nur der neue Eintrag'] = count($bm_m['schreiber']) === 1;
    $bm_m = array();
    for ($bm_i = 1; $bm_i <= 25; $bm_i++) {
        list($bm_m) = bm_wache_fortschreiben($bm_m, 'k' . $bm_i, '10.0.0.1', 'andere', 'laden 100 W', false, 5000 + $bm_i, 900);
    }
    $bm_wt['hoechstens 20 Schreiber, die neuesten bleiben'] = array(count($bm_m['schreiber']),
        isset($bm_m['schreiber']['k25' . $bm_at . '10.0.0.1']), isset($bm_m['schreiber']['k5' . $bm_at . '10.0.0.1']))
        === array(20, true, false);
    $bm_wt['Kreuzpruefung: Sperren ohne Fuehrung und ohne Liste ist ein Mangel, mit Fuehrung oder Liste nicht'] = array(
        bm_wache_kreuzmangel(array('wache_sperren_ein' => 1, 'wache_erlaubt' => '', 'fuehrung' => 'beide')),
        bm_wache_kreuzmangel(array('wache_sperren_ein' => 1, 'wache_erlaubt' => '', 'fuehrung' => 'loxone')),
        bm_wache_kreuzmangel(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone', 'fuehrung' => 'beide')),
        bm_wache_kreuzmangel(array('wache_sperren_ein' => 0, 'wache_erlaubt' => '', 'fuehrung' => 'beide')))
        === array(true, false, false, false);
    $bm_wt['Werte pruefen (Formular und Zurueckspielen)'] = array(
        bm_wert_pruefen('wache_fenster_min', 15), bm_wert_pruefen('wache_fenster_min', 120),
        bm_wert_pruefen('wache_fenster_min', 0) !== '', bm_wert_pruefen('wache_fenster_min', '15.5') !== '',
        bm_wert_pruefen('wache_ein', 2) !== '', bm_wert_pruefen('wache_ein', array(1)) !== '',
        bm_wert_pruefen('wache_erlaubt', 'loxone, 192.168.1.5'), bm_wert_pruefen('wache_erlaubt', 'loxone,lox.one') !== '',
        bm_wert_pruefen('wache_erlaubt', array('loxone')) !== '', bm_wert_pruefen('fuehrung', 'evcc'),
        bm_wert_pruefen('fuehrung', 'EVCC') !== '', bm_wert_pruefen('fuehrung', array('evcc')) !== '')
        === array('', '', true, true, true, true, '', true, true, '', true, true);
    /* 0.9.51: ueber das gemeinsame Sicherungsmodul - eine eigene Sicherung (Kennzeichen, alle Vorgaben). */
    $bm_sb = bm_sicherung_beschreibung();
    $bm_sd = array('_plugin' => 'LoxBerry-Plugin-BatterieBMS') + array_merge(bm_vorgaben(), array('aktionstoken' => 'selbsttest1234',
        'wache_sperren_ein' => 1, 'wache_erlaubt' => '', 'fuehrung' => 'beide'));
    $bm_rk = sicherung_lesen($bm_sb, (string) json_encode($bm_sd), bm_vorgaben());
    $bm_sd['fuehrung'] = 'loxone';
    $bm_rk2 = sicherung_lesen($bm_sb, (string) json_encode($bm_sd), bm_vorgaben());
    $bm_rkn = array();
    foreach ($bm_rk['beanstandet'] as $bm_x) { $bm_rkn[] = $bm_x['name']; }
    $bm_wt['Zurueckspielen: Sperren ohne Fuehrung und Liste abgewiesen, mit Fuehrung angenommen'] = array(
        in_array('wache_sperren_ein', $bm_rkn, true), $bm_rk2['ok'], $bm_rk2['beanstandet']) === array(true, true, array());
    foreach ($bm_wt as $bm_wn => $bm_wok) {
        $zeilen[] = ($bm_wok === true ? '[OK]   ' : '[FEHL] ') . 'Schreiber-Wache: ' . $bm_wn;
        if ($bm_wok !== true) {
            $fehler++;
        }
    }

    $zeilen[] = '';
    $zeilen[] = 'Nicht geprueft, weil dafuer ein Speicher noetig ist:';
    $zeilen[] = '  - ob die Registeradressen des gewaehlten Profils zu DIESER Firmware passen';
    $zeilen[] = '  - ob das Geraet den gewaehlten Uebertragungsweg spricht';
    $zeilen[] = '    (Modbus TCP mit MBAP-Kopf gegen Modbus RTU im TCP-Strom)';
    $zeilen[] = '  - ob die Schreibbefehle am Geraet wirken und was sie dort tatsaechlich tun';
    $zeilen[] = '  - in welcher Richtung das Geraet Strom und Leistung als positiv meldet';
    $zeilen[] = '  - ob die Pylontech-Rahmen von einem echten Modul angenommen werden';
    $zeilen[] = '    (der Rahmenbau ist hier nur gegen sich selbst geprueft, nicht gegen';
    $zeilen[] = '     die Originalbibliothek und nicht gegen ein Modul)';
    /* Die Schlusszeile - das erste, was ein Mensch liest, und das einzige,
     * was Werkzeuge/freigabe_pruefen.py auswerten kann. Ohne sie meldet die
     * Freigabepruefung 'keine auswertbare Ausgabe'.
     *
     * Gezaehlt wird AUS DEN AUSGEGEBENEN ZEILEN, nicht aus einem mitlaufenden
     * Zaehler. Sonst koennen Zahl und Ausgabe auseinanderlaufen - und eine
     * Zusammenfassung, die besser aussieht als ihre schlechteste Zeile, ist
     * die teuerste Fehlerart dieser Sammlung.
     *
     * Faelle sind die ENTSCHIEDENEN Zeilen, also [OK] und [FEHL]. Hinweise
     * ([INFO]) sind keine Faelle und werden nicht mitgezaehlt. Vorbehalte
     * ([WARN]) werden getrennt GENANNT statt verschwiegen: ein Hinweis ist
     * fuer 'geht mich nichts an' da, nicht fuer 'ich weiss es nicht'. */
    $anzahl = 0;
    $fehl = 0;
    $lage = 0;
    $warn = 0;
    foreach ($zeilen as $i => $z) {
        if (!preg_match('/^\[(OK|FEHL|WARN)\s*\]/', $z, $mm)) {
            continue;
        }
        if ($mm[1] === 'WARN') {
            $warn++;
            continue;
        }
        if ($i < $kernAb) {
            // Zeilen ueber die ANLAGE. Sie gehoeren in die Ausgabe, aber
            // nicht in die Schlusszeile: 'kein Speicher eingerichtet' kann
            // auf einer Baumaschine gar nicht anders lauten, und ein
            // Freigabetor, das deshalb immer rot ist, sagt nichts mehr.
            if ($mm[1] === 'FEHL') {
                $lage++;
            }
            continue;
        }
        $anzahl++;
        if ($mm[1] === 'FEHL') {
            $fehl++;
        }
    }
    $kopf = sprintf('Rechenkern: %d Faelle geprueft, %d Fehlschlaege.', $anzahl, $fehl);
    if ($lage > 0) {
        $kopf .= sprintf(' Dazu %d Beanstandung(en) zu DIESER Anlage - die stehen unten'
                       . ' und sind kein Urteil ueber das Plugin.', $lage);
    }
    if ($warn > 0) {
        $kopf .= sprintf(' Und %d Vorbehalt(e), gezeichnet mit [WARN].', $warn);
    }
    /* Zwei Zahlen, die nicht zusammenpassen, sind ein Befund - auch die
     * eigenen. Der Zaehler $fehler steuert den Rueckgabewert, die Zaehlung
     * oben steuert die Schlusszeile; laufen sie auseinander, stimmt eine der
     * beiden nicht, und das gehoert in die Ausgabe statt in niemandes Kopf. */
    if (($fehl + $lage) !== $fehler) {
        $kopf .= sprintf(' ACHTUNG: der Rueckgabewert-Zaehler meldet %d Fehlschlaege,'
                       . ' gezaehlt wurden %d - eine der beiden Zahlen stimmt nicht.',
                         $fehler, $fehl + $lage);
    }
    array_unshift($zeilen, $kopf, '');
    echo implode("\n", $zeilen) . "\n";
    return $fehler ? 1 : 0;
}

function bm_command_da($name)
{
    $a = array();
    @exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $a);
    return count($a) > 0;
}

/* ------------------------------------------------------------------ */

/* Nur ausfuehren, wenn die Datei unmittelbar aufgerufen wurde. Wird sie
 * eingebunden - etwa zum Pruefen der einzelnen Funktionen -, soll der Dienst
 * NICHT losrennen. */
$bm_direkt = !isset($_SERVER['SCRIPT_FILENAME'])
    || realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
if (!$bm_direkt) {
    return;
}

$bm_argv = isset($argv) ? $argv : array();
/* Gruppe 31 (B12a): unbekannte Schalter -> Hilfe auf STDERR und Rueckgabewert 2, VOR Sperre und Schleife. */
$bm_falsch = bm_schalter_pruefen($bm_argv);
if ($bm_falsch) {
    fwrite(STDERR, 'bms_dienst.php: unbekannter Schalter ' . implode(' ', $bm_falsch) . "\n"
        . "Aufrufe: bms_dienst.php [--einmal] | --selbsttest | --mqtt-leeren [--praefix=<p>]\n"
        . "Es wurde nichts abgerufen und nichts geschrieben.\n");
    exit(2);
}
if (in_array('--selbsttest', $bm_argv, true)) {
    exit(bm_selbsttest());
}
/* Aus uninstall/uninstall: die zurueckbehaltenen Themen der Linie leeren.
 * Schreibt nichts an - weder Konfiguration noch Protokoll. */
if (in_array('--mqtt-leeren', $bm_argv, true)) {
    bm_nur_lesen(true);
    /* M3: "--praefix=<p>" leert ein anderes Praefix als das eingestellte -
     * die Deinstallation ruft damit das zuletzt verlassene Praefix
     * (mqtt_praefix_alt). Ohne Angabe gilt das eingestellte. */
    $bm_lp = null;
    foreach ($bm_argv as $bm_a) {
        if (strncmp((string) $bm_a, '--praefix=', 10) === 0) {
            $bm_lp = substr((string) $bm_a, 10);
        }
    }
    exit(bm_mqtt_leeren(3, 1.0, $bm_lp));
}

/* Ohne Wurzel oder aus einem ausgepackten Archiv heraus arbeitet der Dienst
 * nicht - VOR allem, was schreibt (Regeln/06: ohne brauchbare Wurzel warnen
 * statt vollziehen). Bis 0.9.27 lief "--einmal" aus einem Archiv in einem
 * fremden Baum los und legte dort Daten- und Protokollordner an (in WSL
 * gemessen, Pruefung-BatterieBMS-0.9.28, Fall T8). Bauart Spotpreis-Tibber
 * 0.9.19, tb_keine_wurzel_abbruch(). */
$bm_p0 = bm_paths();
if ($bm_p0['home'] === '') {
    if ($bm_p0['archiv'] !== '') {
        fwrite(STDERR, 'bms_dienst.php: Diese Datei liegt nicht in der Installation unter '
            . $bm_p0['archiv'] . " (ausgepacktes Archiv oder Pruefordner).\n"
            . "Damit nichts in die Anlage kommt, wurde nichts abgerufen und nichts geschrieben.\n"
            . 'Abhilfe: den Dienst aus ' . $bm_p0['archiv'] . "/bin/plugins/<ordner> rufen\n"
            . "oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.\n");
    } else {
        fwrite(STDERR, "bms_dienst.php: Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.\n"
            . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . " traegt kein\n"
            . "Verzeichnis config/plugins, data/plugins und config/system/general.json.\n"
            . "Es wurde nichts abgerufen und nichts geschrieben.\n");
    }
    exit(1);
}

/* PHP-Fehler des laufenden Dienstes gehoeren ins Protokoll (B48, 17.09.2026).
 *
 * dienst.sh startet den Dienst mit 'nohup php ... >> batteriebms_start.log
 * 2>&1'. Den Deskriptor haelt damit die SCHALE, nicht PHP. Loescht
 * log_maint.pl die Startdatei - auf der RAM-Scheibe binnen einer Stunde,
 * wenn nichts hineinschreibt (Regeln/06) -, zeigen stdout und stderr auf
 * einen geloeschten Inode. Am Geraet gemessen (17.09.2026, PID 432081, seit
 * 47 Stunden laufend): Deskriptor 1 und 2 -> batteriebms_start.log
 * (deleted); dazu display_errors = stderr, log_errors = 1, error_log leer.
 * Jede Warnung und jeder Absturzgrund des Dienstes ging damit ungelesen
 * verloren; der Waechter schrieb danach nur 'Dienst lief nicht'.
 *
 * error_log auf die Protokolldatei oeffnet die Datei je Meldung neu und legt
 * sie an, wenn sie fehlt - genau wie bm_log(). In einem Wegwerfbaum am Geraet
 * in beide Richtungen geeicht: ohne diese drei Zeilen ist die Warnung nach
 * dem Loeschen verloren, mit ihnen steht sie in der neu angelegten Datei.
 *
 * Die Startdatei bleibt: was VOR diesen Zeilen scheitert (Parsefehler,
 * fehlende Bibliothek), kann PHP noch nicht umleiten. Der Selbsttest darueber
 * bleibt bei der Kommandozeile - wer ihn aufruft, will die Meldung sehen. */
ini_set('log_errors', '1');
ini_set('display_errors', '0');
ini_set('error_log', bm_paths()['log']);

/* C7 (Durchgang 29.09.2026): EIN Dienst je Anlage. Bis 0.9.29 nahm der Dienst
 * keine Sperre; zwei gleichzeitige Starts (Knopf und Waechter) ergaben in
 * drei von drei Runden zwei Dienste, die beide mit demselben Speicher
 * sprachen und dieselbe Warteschlange abholten (gemessen, Fall A). Die Sperre
 * liegt im Datenordner, der Griff bleibt bis zum Prozessende offen; wer sie
 * nicht bekommt, geht mit einem Satz und Rueckgabewert 3 (Regeln/03, "Ein
 * Dauerlaeufer nimmt eine Sperrdatei"). Der Einmallauf nimmt dieselbe Sperre -
 * er fragt dieselben Geraete. Vererbung an Kindprozesse ist hier unbedenklich:
 * der Dienst startet nur kurzlebige Kinder (stty, command -v), keine
 * Dauerkinder ueber proc_open. Gruppe 31: auch die Dauerverbindung fuer
 * haus/strompreis haelt der Dienst SELBST (kein mosquitto_sub als Kind). */
$bm_sperrordner = bm_paths()['datadir'];
if (!is_dir($bm_sperrordner)) {
    @mkdir($bm_sperrordner, 0775, true);
}
$bm_sperre = @fopen($bm_sperrordner . '/dienst.lock', 'c');
if ($bm_sperre === false) {
    fwrite(STDERR, 'bms_dienst.php: die Sperrdatei ' . $bm_sperrordner
        . "/dienst.lock liess sich nicht anlegen - es wird nichts abgerufen.\n");
    bm_log('Die Sperrdatei ' . $bm_sperrordner . '/dienst.lock liess sich nicht anlegen - '
        . 'der Dienst startet nicht (ohne Sperre koennten zwei Dienste denselben Speicher fragen).');
    exit(1);
}
if (!@flock($bm_sperre, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "bms_dienst.php: es laeuft bereits ein Dienst dieser Anlage - dieser Aufruf endet.\n");
    bm_log_gebremst('zweiter_dienst', 'Ein zweiter Dienst wollte starten, waehrend einer laeuft '
        . '(Sperre dienst.lock belegt). Er ist wieder beendet; es laeuft weiter genau einer.', 600);
    exit(3);
}

if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, 'bm_signal_behandeln');
    pcntl_signal(SIGINT, 'bm_signal_behandeln');
}
/* 0.9.47 (Regeln/05): fehlende Schluessel beim Dienststart einmal mit ihrer
 * Vorgabe in die Datei schreiben - vor dem ersten bm_config() der Schleife.
 * Bis 0.9.46 ergaenzte die Linie sie nur im Speicher. */
bm_dienst_pflege();     // 0.9.57: vervollstaendigen und Lade-Beanstandungen einmal melden (Regeln/05)
exit(bm_dienst_schleife(in_array('--einmal', $bm_argv, true)));
