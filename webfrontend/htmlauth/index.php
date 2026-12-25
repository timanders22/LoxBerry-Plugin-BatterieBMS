<?php
/**
 * Batterie-Heimspeicher (BMS) - Bedienoberflaeche
 *
 * Reiter: Einstellungen | Schaubild | MQTT | Einbindung in Loxone | Test | Logdateien
 *
 * Diese Datei ist NUR Oberflaeche. Der Abruf laeuft im Dienst
 * (bin/bms_dienst.php), der Miniserver spricht mit
 * webfrontend/html/index.php. Ein Plugin, das den Abruf hier erledigt, ist
 * falsch gebaut - auch wenn es funktioniert.
 *
 * Praefix 'bm_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

require_once __DIR__ . '/eingaben.php';
eingaben_pruefen(array('g_baud' => 1, 'g_dev' => 1, 'g_ip' => 1, 'g_max_entladen' => 1, 'g_max_laden' => 1, 'g_name' => 1,
    'g_nennkapaz' => 1, 'g_port' => 1, 'g_profil' => 1, 'g_schreiben' => 1, 'g_tuerme' => 1, 'g_unit' => 1, 'g_vorzeichen' => 1,
    'tts_ziel_art' => 1, 'tts_ziel_ein' => 1, 'tts_ziel_laut' => 1, 'tts_ziel_loeschen' => 1, 'tts_ziel_sprache' => 1,
    'tts_ziel_wo' => 1));
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Bibliothek einbinden. Sie liegt unter webfrontend/html/, weil Endpunkt und
 * Dienst sie ebenfalls brauchen - installiert unter
 * <home>/webfrontend/html/plugins/<ordner>/, im Archiv unter ../html/.
 *
 * Welche Lage gilt, entscheidet der eigene Ablageort, nicht die Reihenfolge
 * der Versuche: liegt diese Datei unter .../plugins/<ordner>, ist sie
 * installiert, sonst liegt sie in einem ausgepackten Archiv. Bis 0.9.27
 * wurden drei Kandidaten der Reihe nach probiert, der zweite VOR der eigenen
 * Bibliothek - aus einem Archiv unter / war das
 * /html/plugins/htmlauth/bm_lib.php ab der Laufwerkswurzel, und was dort lag,
 * lief als Bibliothek (in WSL gemessen, Pruefung-BatterieBMS-0.9.28, Fall T4).
 * Bauart ZendureSolarFlow 0.9.26. */
$bm_gefunden = false;
if (basename(dirname(__DIR__)) === 'plugins') {
    $bm_kandidaten = array(dirname(dirname(dirname(__DIR__))) . '/html/plugins/'
        . basename(__DIR__) . '/bm_lib.php');
} else {
    $bm_kandidaten = array(dirname(__DIR__) . '/html/bm_lib.php');
}
foreach ($bm_kandidaten as $bm_kandidat) {
    if (is_file($bm_kandidat)) {
        require_once $bm_kandidat;
        $bm_gefunden = true;
        break;
    }
}
if (!$bm_gefunden) {
    echo '<p><b>Fehler:</b> bm_lib.php wurde nicht gefunden. Bitte das Plugin neu installieren.</p>';
    exit;
}
require_once __DIR__ . '/bm_test.php';
require_once dirname($bm_kandidat) . '/bm_ansicht.php';     // 0.9.60: neben bm_lib.php (auch fuer ansicht.php)

$bm_p = bm_paths();
if ($bm_p['home'] !== '' && is_file($bm_p['home'] . '/libs/phplib/loxberry_system.php')) {
    require_once $bm_p['home'] . '/libs/phplib/loxberry_system.php';
    require_once $bm_p['home'] . '/libs/phplib/loxberry_web.php';
}

/* Aktiver Reiter. Wer einen Reiter hinzufuegt, muss diese Positivliste
 * mitziehen - sonst springt die Seite nach jedem Absenden zurueck auf
 * Einstellungen, obwohl der Reiter sichtbar und anklickbar ist. */
$bm_muster = '/^tab-(settings|schaubild|mqtt|loxone|test|log)\z/';
$bm_tab = 'tab-settings';
if (isset($_POST['activetab']) && preg_match($bm_muster, (string) $_POST['activetab'])) {
    $bm_tab = (string) $_POST['activetab'];
} elseif (isset($_GET['form']) && preg_match($bm_muster, 'tab-' . (string) $_GET['form'])) {
    $bm_tab = 'tab-' . (string) $_GET['form'];
}

$bm_meldungen = array();
$bm_fehler = array();      // gesammelt, nicht ueberschrieben
$bm_warnungen = array();   // Gruppe 31 (B13): gelb - etwa "angehalten, aber ein Zwang ist offen"
$bm_mark = array();       // X-2: beanstandete Felder ('feld' oder 'feld.zeile')
$bm_eingaben = null;      // X-2: die abgewiesenen Eingaben fuer die Einmalmeldung

/* ---------------------------------------------------------------- *
 * Der Wachposten - EIN Posten, vor allen Handlern.
 * Abgewiesen heisst gemeldet, und es wird NICHTS ausgefuehrt: $_POST
 * wird geleert, nur der aktive Reiter bleibt stehen, damit der Bediener
 * nach der Abweisung dort steht, wo er war.
 * ---------------------------------------------------------------- */
$bm_wache = bm_wachposten();
if ($bm_wache !== '') {
    $bm_reiter_merk = isset($_POST['activetab']) && is_string($_POST['activetab'])
        ? (string) $_POST['activetab'] : null;
    $_POST = array();
    if ($bm_reiter_merk !== null) {
        $_POST['activetab'] = $bm_reiter_merk;
    }
    $bm_fehler[] = $bm_wache;
}

$bm_testausgabe = '';
$bm_post = (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'POST';

/**
 * Eine hochgeladene Datei annehmen.
 *
 * Rueckgabe: array('name'=>…, 'inhalt'=>…) oder array('fehler'=>Text).
 * Jeder Fehlerfall bekommt einen eigenen Satz - 'Upload fehlgeschlagen' sagt
 * dem Anwender nichts.
 */
function bm_datei_annehmen($feld, $hoechstens)
{
    if (!isset($_FILES[$feld]) || !is_array($_FILES[$feld])) {
        return array('fehler' => bm_t('EINST.FEHLER_DATEI_KEINE'));
    }
    $f = $_FILES[$feld];
    $code = isset($f['error']) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_NO_FILE) {
        return array('fehler' => bm_t('EINST.FEHLER_DATEI_KEINE'));
    }
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        return array('fehler' => sprintf(bm_t('EINST.FEHLER_DATEI_GROSS'), $hoechstens));
    }
    if ($code !== UPLOAD_ERR_OK) {
        return array('fehler' => sprintf(bm_t('EINST.FEHLER_DATEI_CODE'), $code));
    }
    if ((int) $f['size'] > $hoechstens) {
        return array('fehler' => sprintf(bm_t('EINST.FEHLER_DATEI_GROSS'), $hoechstens));
    }
    // Nur eine wirklich hochgeladene Datei lesen. Ohne diese Wache liesse
    // sich ueber einen praeparierten Aufruf ein beliebiger Pfad angeben. Die
    // Pruefung der Inhalte oben ist VORHER in beide Richtungen gemessen
    // worden; danach ist dieser Weg aus der Kommandozeile nicht mehr
    // nachstellbar, weil is_uploaded_file() dort immer falsch meldet.
    if (!is_uploaded_file((string) $f['tmp_name'])) {
        return array('fehler' => bm_t('EINST.FEHLER_DATEI_KEINE'));
    }
    $inhalt = @file_get_contents($f['tmp_name']);
    if ($inhalt === false || trim((string) $inhalt) === '') {
        return array('fehler' => bm_t('EINST.FEHLER_DATEI_LEER'));
    }
    return array('name' => (string) $f['name'], 'inhalt' => (string) $inhalt);
}

/* bm_saeubern() (Steuer- und Anfuehrungszeichen still entfernen) ist mit
 * dem B-Nachzug vom 01.10.2026 entfallen: Nr. 19, abweisen statt
 * zurechtbiegen - siehe $hol() im Handler "Einstellungen speichern". */

/* ---------------- Vorlage herunterladen ---------------- */
/* O7 (Durchgang 29.09.2026): eine Speichernummer ausserhalb 1-6 wird
 * abgewiesen, nicht auf 1 gebogen. Bis 0.9.29 lieferte "9" oder "x" still die
 * Vorlage fuer Speicher 1 bzw. eine Vorlage fuer einen Speicher, den es nie
 * geben kann. */
$bm_vorlage_nr = null;
if ($bm_post && isset($_POST['vorlage'])) {
    $bm_vg = isset($_POST['vorlage_geraet']) && is_string($_POST['vorlage_geraet'])
        ? trim($_POST['vorlage_geraet']) : '';
    if (preg_match('/^[1-6]$/', $bm_vg)) {
        $bm_vorlage_nr = (int) $bm_vg;
    } else {
        $bm_fehler[] = bm_t('LOX.FEHLER_VORLAGE_NR');
        $bm_tab = 'tab-loxone';
    }
}
/* Gruppe 31 (Entscheidung 3): die Vorlage der Befehle ueber das MQTT-Gateway V2 (Befehlsbruecke, bb_liste()). */
if ($bm_post && isset($_POST['vorlage']) && (string) $_POST['vorlage'] === 'mqtt' && $bm_vorlage_nr !== null) {
    list($bm_vmn, $bm_vmx) = bm_vorlage_ausgang_mqtt();
    if ($bm_vmn === '') {
        $bm_fehler[] = bm_e($bm_vmx);
        $bm_tab = 'tab-loxone';
    } else {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $bm_vmn . '"');
        echo $bm_vmx;
        exit;
    }
}
if ($bm_post && isset($_POST['vorlage']) && (string) $_POST['vorlage'] !== 'mqtt' && $bm_vorlage_nr !== null) {
    $bm_nr = $bm_vorlage_nr;
    if ((string) $_POST['vorlage'] === 'aus') {
        list($bm_name, $bm_inhalt) = bm_vorlage_ausgang($bm_nr);
    } else {
        list($bm_name, $bm_inhalt) = bm_vorlage_eingaenge($bm_nr);
    }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/xml; charset=utf-8');
    // Die Anfuehrungszeichen um den Dateinamen sind Pflicht - ohne sie bricht
    // jeder Name, der ein Leerzeichen enthaelt.
    header('Content-Disposition: attachment; filename="' . $bm_name . '"');
    echo $bm_inhalt;
    exit;
}

/* ---------------- Profil als JSON herunterladen ---------------- */
if ($bm_post && isset($_POST['profil_export'])) {
    $bm_pk = (string) $_POST['profil_export'];
    $bm_pr = bm_profil($bm_pk);
    if ($bm_pr === null) {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_PROFIL_WEG'), bm_e($bm_pk));
        $bm_tab = 'tab-settings';
    } else {
        unset($bm_pr['herkunft'], $bm_pr['datei']);
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9_]/', '', $bm_pk) . '.json"');
        echo json_encode($bm_pr, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

/* ---------------- Einstellungen sichern (B19) ----------------
 *
 * Die Datei traegt das Aktionstoken. Das ist Absicht: eine Sicherung ohne
 * Token waere nach dem Zurueckspielen wertlos, weil alle Adressen im
 * Miniserver ungueltig wuerden. Der Hinweis steht am Knopf.
 * 0.9.51: Kopf (_hinweis, _plugin, _fassung, _stand, bei Bedarf _warnung),
 * Einstellungen und den Teil "profile" mit den eigenen Profilen baut das
 * gemeinsame Sicherungsmodul (bm_sicherung_daten() -> sicherung_bauen()). Bis
 * 0.9.50 standen die eigenen Profile im Kopfschluessel _profile. X-3: bestuende
 * ein gespeicherter Wert das eigene Zurueckspielen nicht, sagt es _warnung -
 * nur Namen, nie Werte; geliefert wird trotzdem, vollstaendig. */
if ($bm_post && isset($_POST['konfig_export'])) {
    $bm_ex = bm_sicherung_daten();
    $bm_js = is_array($bm_ex) ? sicherung_json($bm_ex) : '';
    if ($bm_js === '') {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SICHERUNG_LESEN'), bm_e($bm_p['config']));
        $bm_tab = 'tab-settings';
    } else {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="batteriebms_'
             . date('Ymd_His') . '.json"');
        echo $bm_js;
        exit;
    }
}

/* ---------------- Einstellungen zurueckspielen (B19) ----------------
 *
 * 0.9.51: den Eingang prueft das gemeinsame Sicherungsmodul (sicherung_eingang(),
 * Entscheidung des Hausherrn 12.11.2026) - in jeder Linie gleich: zuerst der
 * Haken zurueck_ok (ohne ihn wird nichts gelesen und nichts geaendert), dann
 * is_uploaded_file() und die Groessengrenze des Moduls; erst danach wird die
 * Datei gelesen. Lesen, pruefen und zurueckspielen macht das Modul
 * (sicherung_zurueckspielen(), Beschreibung bm_sicherung_beschreibung()):
 * Unbekanntes wird verworfen und mit Namen genannt, ein leerer Wert laesst den
 * bisherigen stehen (auch das Aktionstoken, B05), eine Beanstandung aendert GAR
 * NICHTS, und ein Schluessel, den eine fruehere Fassung nicht kannte, behaelt
 * den geltenden Wert. Danach: zuerst die eigenen Profile in den Datenordner,
 * dann die Konfiguration samt Zweitschrift (O10: eine Konfiguration, deren
 * Profil fehlt, liesse ihre Zeile aus), dann MQTT und Befehlsbruecke wie beim
 * Speichern, und die Meldung sagt, was mit dem Dienst geschah. */
if ($bm_post && isset($_POST['konfig_import'])) {
    $bm_tab = 'tab-settings';
    list($bm_roh, $bm_ab) = sicherung_eingang(bm_sicherung_beschreibung(), $_POST, $_FILES, 'konfig_datei');
    if ($bm_ab !== null) {
        $bm_sm = sicherung_meldungen(bm_sicherung_beschreibung(), $bm_ab);
        foreach ($bm_sm['fehler'] as $bm_x) { $bm_fehler[] = $bm_x; }
    } else {
        $bm_b = bm_sicherung_beschreibung();
        $bm_b['speichern'] = function ($neu, $jetzt, $r) use (&$bm_fehler, $bm_p) {
            $prof = (isset($r['teile']['profile']) && is_array($r['teile']['profile'])) ? $r['teile']['profile'] : array();
            if ($prof) {
                $ordner = $bm_p['datadir'] . '/profile';
                if (!is_dir($ordner)) {
                    @mkdir($ordner, 0775, true);
                }
                foreach ($prof as $pk => $pr) {
                    $pjs = json_encode($pr, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (!is_string($pjs) || !bm_datei_schreiben($ordner . '/' . $pk . '.json', $pjs . "\n", 0644)) {
                        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_PROFIL_SCHREIBEN'), bm_e($ordner . '/' . $pk . '.json'));
                        return false;
                    }
                }
            }
            if (!bm_config_speichern($neu, false)) {     // 0.9.57: Werte einer Sicherung sind ausdruecklich (Regeln/05)
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), bm_e($bm_p['config']));
                return false;
            }
            return true;
        };
        $bm_b['zweitschrift'] = function () { $p = bm_paths(); return array($p['config'], $p['sicherung']); };
        $bm_b['nachziehen'] = function ($neu, $jetzt, $r) use (&$bm_fehler) {
            $h = array(sprintf(bm_e(bm_t('EINST.SICH_SPEICHER')), count((array) $neu['geraete'])));
            foreach (bm_mqtt_nachziehen(is_array($jetzt) ? $jetzt : bm_vorgaben(), $neu) as $x) { $h[] = $x; }
            bm_mqtt_voll_senden();
            if (!empty($neu['mqtt_ein'])) {
                bm_abo_datei((string) $neu['mqtt_topic'], true);
            }
            // Gruppe 31: die Befehlsbruecke dem zurueckgespielten Stand nachfuehren.
            list($bok, $bfe) = bm_bruecke_meldungen(bm_bruecke_schalten($neu));
            foreach ($bok as $x) { $h[] = $x; }
            foreach ($bfe as $x) { $bm_fehler[] = $x; }
            foreach (bm_sicherung_dienst_saetze($r) as $x) { $h[] = $x; }
            return $h;
        };
        $bm_b['log'] = function ($z) { bm_log($z); };
        $bm_r = sicherung_zurueckspielen($bm_b, $bm_roh);
        $bm_sm = sicherung_meldungen($bm_b, $bm_r);
        foreach ($bm_sm['fehler'] as $bm_x) { $bm_fehler[] = $bm_x; }
        foreach ($bm_sm['hinweise'] as $bm_x) { $bm_meldungen[] = $bm_x; }
    }
}

/* ---------------- Profil hochladen (B9) ----------------
 *
 * Die README verspricht seit jeher, weitere Speicher kaemen als JSON-Profil
 * dazu, ohne Aenderung am Quelltext - einen Weg auf das Geraet gab es bis
 * 0.9.7 aber nur ueber SSH. Angenommen wird nur, was vollstaendig ist:
 * gueltiges JSON, bekannter Uebertragungsweg, Herkunft und Stand benannt,
 * und ausschliesslich Messgroessen, die es gibt. */
if ($bm_post && isset($_POST['profil_import'])) {
    $bm_tab = 'tab-settings';
    $bm_d = bm_datei_annehmen('profil_datei', 262144);
    if (isset($bm_d['fehler'])) {
        $bm_fehler[] = $bm_d['fehler'];
    } else {
        $bm_schl = preg_replace('/[^a-z0-9_]/', '',
            strtolower(pathinfo($bm_d['name'], PATHINFO_FILENAME)));
        $bm_pr = json_decode($bm_d['inhalt'], true);
        $bm_bean = array();
        if ($bm_schl === '') {
            $bm_bean[] = bm_t('EINST.FEHLER_PROFIL_NAME');
        }
        /* Die Beurteilung steht seit 0.9.30 in bm_profil_pruefen() - dieselbe
         * Quelle fuer die eigenen Profile einer Sicherung (O10). */
        foreach (bm_profil_pruefen($bm_pr) as $bm_pb) {
            $bm_bean[] = $bm_pb;
        }
        if ($bm_bean) {
            foreach ($bm_bean as $bm_b) {
                $bm_fehler[] = $bm_b;
            }
        } else {
            $bm_ordner = $bm_p['datadir'] . '/profile';
            if (!is_dir($bm_ordner)) {
                @mkdir($bm_ordner, 0775, true);
            }
            $bm_ziel = $bm_ordner . '/' . $bm_schl . '.json';
            $bm_ersetzt = isset(bm_profile_eingebaut()[$bm_schl]);
            // Gruppe 31 (B4c): atomar ueber bm_datei_schreiben() wie das Zurueckspielen.
            if (!bm_datei_schreiben($bm_ziel, $bm_d['inhalt'], 0644)) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_PROFIL_SCHREIBEN'), bm_e($bm_ziel));
            } else {
                $bm_meldungen[] = sprintf(bm_t('EINST.PROFIL_ANGENOMMEN'), bm_e($bm_schl))
                    . ($bm_ersetzt ? ' ' . bm_t('EINST.PROFIL_ERSETZT') : '');
            }
        }
    }
}

/* ---------------- Mitschnitt des Datenverkehrs (B15) ---------------- */
if ($bm_post && isset($_POST['mitschnitt'])) {
    $bm_sek = ((string) $_POST['mitschnitt'] === 'aus') ? 0 : 120;
    if (bm_mitschnitt_schalten($bm_sek)) {
        $bm_meldungen[] = $bm_sek > 0
            ? sprintf(bm_t('MITSCHNITT.EIN'), $bm_sek) : bm_t('MITSCHNITT.AUS');
    } else {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
    }
    $bm_tab = 'tab-test';
}

/* ---------------- Trockenlauf (B7) ----------------
 *
 * Spricht mit keinem Geraet und braucht keinen laufenden Dienst - gerade dann
 * will man ja wissen, was ein Befehl taete. */
if ($bm_post && isset($_POST['trockenlauf'])) {
    /* O7 (Durchgang 29.09.2026): abweisen statt umbiegen. Bis 0.9.29 wurde
     * aus Geraet "x" still Speicher 1 und aus 100.4 W oder einem leeren Feld
     * still 0 W - und 0 W ist die Ruecknahme, ein ganz anderer Befehl. */
    $bm_tg = isset($_POST['test_geraet']) && is_string($_POST['test_geraet']) ? trim($_POST['test_geraet']) : '';
    $bm_tw = isset($_POST['test_watt']) && is_string($_POST['test_watt']) ? trim($_POST['test_watt']) : '';
    $bm_ta = is_string($_POST['trockenlauf']) ? $_POST['trockenlauf'] : '';
    if (!preg_match('/^[0-9]{1,2}$/', $bm_tg) || (int) $bm_tg < 1) {
        $bm_fehler[] = bm_t('TROCKEN.FEHLER_GERAET');
        $bm_mark[] = 'test_geraet';
    } elseif (!preg_match('/^[0-9]{1,5}$/', $bm_tw)) {
        $bm_fehler[] = bm_t('TROCKEN.FEHLER_WATT');
        $bm_mark[] = 'test_watt';
    } else {
        list($bm_tok, $bm_ttext) = bm_trockenlauf((int) $bm_tg, $bm_ta, (int) $bm_tw);
        $bm_testausgabe = $bm_ttext;
        if (!$bm_tok) {
            $bm_fehler[] = bm_t('TROCKEN.NICHT_MOEGLICH');
        }
    }
    if ($bm_mark) {
        $bm_eingaben = bm_eingaben_sammeln('trocken', $_POST, $bm_mark);   // X-2
    }
    $bm_tab = 'tab-test';
}

/* ---------------- Einstellungen speichern ---------------- */
if ($bm_post && isset($_POST['speichern'])) {
    $bm_cfg = bm_config();
    $bm_profile = bm_profile();

    /* Geraetetabelle: bis zu sechs Zeilen. Unvollstaendige Zeilen werden
     * GEMELDET, nicht verschluckt und nicht zurechtgebogen. */
    $bm_neu = array();
    for ($bm_i = 0; $bm_i < 6; $bm_i++) {
        /* Nr. 19 (B-Nachzug 01.10.2026): abweisen statt still
         * zurechtbiegen. Bis 0.9.32 entfernte bm_saeubern() hier Steuerzeichen
         * und Anfuehrungszeichen still (aus 192.168.1."5 wurde 192.168.1.5),
         * und ein Feld statt Text wurde zu "Array" - als Rechnername gueltig
         * und gespeichert. Jetzt liefert $hol() fuer beides "\x00", und die
         * Vorpruefung unten weist die Zeile ab. Nur Leerraum am Rand faellt
         * still weg. */
        $hol = function ($feld) use ($bm_i) {
            $a = isset($_POST[$feld]) ? (array) $_POST[$feld] : array();
            if (!isset($a[$bm_i])) {
                return '';
            }
            if (!is_string($a[$bm_i])) {
                return "\x00";
            }
            $w = trim($a[$bm_i]);
            return preg_match('/[\x00-\x1F\x7F"\']/', $w) ? "\x00" : $w;
        };
        $profil = $hol('g_profil');
        /* O7 (Durchgang 29.09.2026): Anfuehrungszeichen oder Steuerzeichen im
         * Namen werden gemeldet und abgewiesen, nicht still entfernt - der
         * Name steht in den Loxone-Vorlagen und im Protokoll (Klasse 4 geht
         * Regeln/05 vor). */
        $bm_nroh = isset($_POST['g_name']) && is_array($_POST['g_name']) && isset($_POST['g_name'][$bm_i])
            && is_string($_POST['g_name'][$bm_i]) ? trim($_POST['g_name'][$bm_i]) : '';
        if (!bm_geraetename_taugt($bm_nroh)) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_NAME'), $bm_i + 1, BM_NAME_HOECHSTENS);
            $bm_mark[] = 'g_name.' . $bm_i;
            continue;
        }
        $name = $bm_nroh;
        // Nr. 19, N1: jedes Feld der Zeile mit unzulaessigem Inhalt beanstanden.
        $bm_unzul = array();
        foreach (array('g_profil', 'g_ip', 'g_port', 'g_unit', 'g_dev', 'g_baud', 'g_nennkapaz',
                       'g_max_laden', 'g_max_entladen', 'g_vorzeichen', 'g_schreiben', 'g_tuerme') as $bm_zf) {
            if ($hol($bm_zf) === "\x00") {
                $bm_unzul[] = $bm_zf;
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZEICHEN_ZEILE'), $bm_i + 1,
                    bm_t('EINST.T_' . strtoupper(substr($bm_zf, 2))));
                $bm_mark[] = $bm_zf . '.' . $bm_i;
            }
        }
        if ($bm_unzul) {
            continue;
        }
        $ip = $hol('g_ip');
        $dev = $hol('g_dev');
        if ($profil === '' && $name === '' && $ip === '' && $dev === '') {
            /* Nr. 19, N2: die Zeile entfaellt nur, wenn auch sonst nichts in
             * ihr steht. Bis 0.9.32 wurde eine Zeile ohne Profil, Name, Adresse
             * und Geraetedatei samt Port, Leistungsgrenzen oder "Schreiben: Ja"
             * still verworfen - und "Gespeichert" gemeldet. */
            $bm_rest = array();
            foreach (array('g_port', 'g_unit', 'g_baud', 'g_nennkapaz', 'g_max_laden',
                           'g_max_entladen', 'g_tuerme') as $bm_zf) {
                if ($hol($bm_zf) !== '') {
                    $bm_rest[] = $bm_zf;
                }
            }
            if ($hol('g_schreiben') === '1') {
                $bm_rest[] = 'g_schreiben';
            }
            if ($hol('g_vorzeichen') === '-1') {
                $bm_rest[] = 'g_vorzeichen';
            }
            if ($bm_rest) {
                $bm_namen = array();
                foreach ($bm_rest as $bm_zf) {
                    $bm_namen[] = bm_t('EINST.T_' . strtoupper(substr($bm_zf, 2)));
                    $bm_mark[] = $bm_zf . '.' . $bm_i;
                }
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZEILE_REST'), $bm_i + 1, implode(', ', $bm_namen));
                $bm_mark[] = 'g_profil.' . $bm_i;
            }
            continue;   // leere Zeile
        }
        if (!isset($bm_profile[$profil])) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_PROFIL'), $bm_i + 1);
            $bm_mark[] = 'g_profil.' . $bm_i;
            continue;
        }
        $pr = $bm_profile[$profil];
        $seriell = ($pr['transport'] === 'pylontech_rs485');
        if ($seriell) {
            if ($dev === '') {
                $dev = isset($pr['geraetedatei']) ? $pr['geraetedatei'] : '/dev/ttyUSB0';
            }
            // Der Punkt ist im Muster erlaubt, weil Geraetedateien ihn tragen
            // koennen (/dev/serial/by-id/… enthaelt Punkte). Zwei Punkte
            // hintereinander sind dagegen ein Weg aus /dev heraus: mit
            // /dev/../etc/shadow wuerde der Dienst eine beliebige Datei zum
            // Schreiben oeffnen und stty darauf loslassen. Gefunden bei der
            // Pflichtpruefung vor dem Ausliefern.
            if (!preg_match('#^/dev/[A-Za-z0-9_/\-\.]{1,60}$#', $dev)
                || strpos($dev, '..') !== false) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_DEV'), $bm_i + 1);
                $bm_mark[] = 'g_dev.' . $bm_i;
                continue;
            }
        } else {
            if ($ip === '' && isset($pr['ip'])) {
                $ip = $pr['ip'];
            }
            if ($ip === '') {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_IP_FEHLT'), $bm_i + 1);
                $bm_mark[] = 'g_ip.' . $bm_i;
                continue;
            }
            // IPv4 oder Rechnername zulassen - beides ist gebraeuchlich.
            if (!preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $ip)
                && !preg_match('/^[A-Za-z0-9][A-Za-z0-9\.\-]{1,80}$/', $ip)) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_IP'), $bm_i + 1);
                $bm_mark[] = 'g_ip.' . $bm_i;
                continue;
            }
        }
        /* Nr. 19, N3: bis 0.9.32 wurde aus jedem anderen Wert still
         * "Schreiben: Nein" bzw. "Vorzeichen: normal". Leer heisst: das Feld
         * kam nicht mit (kein Formular dieses Plugins) - dann gilt wie bisher
         * die Vorgabe. */
        foreach (array('g_schreiben' => array('', '0', '1'), 'g_vorzeichen' => array('', '1', '-1'))
                 as $bm_zf => $bm_erl) {
            if (!in_array($hol($bm_zf), $bm_erl, true)) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_AUSWAHL_ZEILE'), $bm_i + 1,
                    bm_t('EINST.T_' . strtoupper(substr($bm_zf, 2))));
                $bm_mark[] = $bm_zf . '.' . $bm_i;
                continue 2;
            }
        }
        $zeile = array(
            'name'         => $name,
            'profil'       => $profil,
            'ip'           => $ip,
            'geraetedatei' => $dev,
            'schreiben'    => ($hol('g_schreiben') === '1') ? 1 : 0,
            'vorzeichen'   => ($hol('g_vorzeichen') === '-1') ? -1 : 1,
        );
        // Zahlenfelder: leer heisst 'Vorgabe des Profils nehmen'. Ein Wert,
        // der nicht ins Muster passt, wird abgewiesen - nicht gekappt.
        foreach (array('port' => array(1, 65535), 'unit' => array(0, 247),
                       'baud' => array(300, 921600),
                       'max_laden' => array(0, 30000), 'max_entladen' => array(0, 30000)) as $f => $gr) {
            $w = $hol('g_' . $f);
            if ($w === '') {
                continue;
            }
            if (!preg_match('/^[0-9]{1,6}$/', $w) || (int) $w < $gr[0] || (int) $w > $gr[1]) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZAHL_ZEILE'), $bm_i + 1,
                    bm_t('EINST.T_' . strtoupper($f)), $gr[0], $gr[1]);
                $bm_mark[] = 'g_' . $f . '.' . $bm_i;
                continue;
            }
            $zeile[$f] = (int) $w;
        }
        $w = $hol('g_nennkapaz');
        if ($w !== '') {
            if (!preg_match('/^[0-9]{1,4}([.,][0-9]{1,2})?$/', $w)) {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_KAPAZ'), $bm_i + 1);
                $bm_mark[] = 'g_nennkapaz.' . $bm_i;
            } else {
                $zeile['nennkapaz'] = (float) str_replace(',', '.', $w);
            }
        }
        /* 0.9.48 (Issue #1/#4): Anzahl Tuerme. Leer heisst Vorgabe 1 und wird nicht gespeichert - eine Zeile
         * ohne den Schluessel liest wie bis 0.9.47 nur Turm 1. 1 bis 8; ueber 1 nur bei einem Profil mit
         * Turmabfrage (BYD), sonst abgewiesen statt still uebergangen (bm_tuerme_grund()). */
        $w = $hol('g_tuerme');
        if ($w !== '') {
            $bm_tgr = bm_tuerme_grund($w, $pr);
            if ($bm_tgr === 'zahl') {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_TUERME'), $bm_i + 1, BM_TUERME_HOECHSTENS);
                $bm_mark[] = 'g_tuerme.' . $bm_i;
            } elseif ($bm_tgr === 'profil') {
                $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_TUERME_PROFIL'), $bm_i + 1);
                $bm_mark[] = 'g_tuerme.' . $bm_i;
            } else {
                $zeile['tuerme'] = (int) $w;
            }
        }
        $bm_neu[] = $zeile;
    }
    $bm_cfg['geraete'] = $bm_neu;

    foreach (array(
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
        'temp_min'            => array(-30, 30),     // Gruppe 31 (E3): auch unter 0 Grad
        // Gruppe 31: Spotpreis-Laden im Plugin und Ausgleichsladen (dieselben Grenzen wie bm_wert_grenzen()).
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
    ) as $bm_feld => $bm_grenzen) {
        $bm_wert = isset($_POST[$bm_feld]) ? trim((string) $_POST[$bm_feld]) : '';
        // Gruppe 31 (E3): ein Minus nur, wo die Untergrenze negativ ist.
        if (!preg_match($bm_grenzen[0] < 0 ? '/^-?[0-9]+$/' : '/^[0-9]+$/', $bm_wert)) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZAHL'), bm_t('EINST.L_' . strtoupper($bm_feld)));
            $bm_mark[] = $bm_feld;
            continue;
        }
        $bm_zahl = (int) $bm_wert;
        if ($bm_zahl < $bm_grenzen[0] || $bm_zahl > $bm_grenzen[1]) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_BEREICH'),
                bm_t('EINST.L_' . strtoupper($bm_feld)), $bm_grenzen[0], $bm_grenzen[1]);
            $bm_mark[] = $bm_feld;
            continue;
        }
        $bm_cfg[$bm_feld] = $bm_zahl;
    }
    if ((int) $bm_cfg['soc_min'] >= (int) $bm_cfg['soc_max']) {
        $bm_fehler[] = bm_t('EINST.FEHLER_SOC_FENSTER');
        $bm_mark[] = 'soc_min';
        $bm_mark[] = 'soc_max';
    }

    $bm_cfg['steuerung_ein'] = isset($_POST['steuerung_ein']) ? 1 : 0;
    $bm_cfg['evcc_ein'] = isset($_POST['evcc_ein']) ? 1 : 0;
    // Gruppe 31: die beiden Schreiber aus dem Plugin selbst - ab Werk aus, die Leistung ist Pflicht.
    $bm_cfg['spotladen_ein'] = isset($_POST['spotladen_ein']) ? 1 : 0;
    $bm_cfg['ausgleich_ein'] = isset($_POST['ausgleich_ein']) ? 1 : 0;
    $bm_cfg['ansicht_ein'] = isset($_POST['ansicht_ein']) ? 1 : 0;     // 0.9.60
    if (!empty($bm_cfg['spotladen_ein']) && (int) $bm_cfg['spotladen_watt'] <= 0) {
        $bm_fehler[] = bm_t('EINST.FEHLER_SPOT_WATT');
        $bm_mark[] = 'spotladen_watt';
    }
    if (!empty($bm_cfg['ausgleich_ein']) && (int) $bm_cfg['ausgleich_watt'] <= 0) {
        $bm_fehler[] = bm_t('EINST.FEHLER_AUSGLEICH_WATT');
        $bm_mark[] = 'ausgleich_watt';
    }
    if ((int) $bm_cfg['ausgleich_rueck_mv'] > (int) $bm_cfg['ausgleich_start_mv'] - 10) {
        $bm_fehler[] = bm_t('EINST.FEHLER_AUSGLEICH_RUECK');
        $bm_mark[] = 'ausgleich_rueck_mv';
    }

    foreach (array('evcc_geraet' => array(1, 99), 'evcc_ladewatt' => array(0, 30000))
             as $bm_ef => $bm_eg) {
        /* Nr. 19, N4: bis 0.9.32 behielt ein LEERES Feld still den alten Wert
         * ("if ($bm_ew === '') continue"). Beide Felder stehen immer im
         * Formular; leer ist jetzt eine Beanstandung wie ein falscher Wert.
         * Fehlt das Feld ganz (kein Formular dieses Plugins), bleibt der
         * Wert. Ein Feld statt Text wird beanstandet, ohne PHP-Warnung. */
        if (!isset($_POST[$bm_ef])) {
            continue;
        }
        $bm_ew = is_string($_POST[$bm_ef]) ? trim($_POST[$bm_ef]) : "\x00";
        if (!preg_match('/^[0-9]+$/', $bm_ew)) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZAHL'), bm_t('EINST.L_' . strtoupper($bm_ef)));
            $bm_mark[] = $bm_ef;
            continue;
        }
        if ((int) $bm_ew < $bm_eg[0] || (int) $bm_ew > $bm_eg[1]) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_BEREICH'),
                bm_t('EINST.L_' . strtoupper($bm_ef)), $bm_eg[0], $bm_eg[1]);
            $bm_mark[] = $bm_ef;
            continue;
        }
        $bm_cfg[$bm_ef] = (int) $bm_ew;
    }
    /* Ein eingeschaltetes EVCC, das auf einen nicht eingerichteten Speicher
     * zeigt, veroeffentlicht nichts - und niemand sieht, warum. Lieber jetzt
     * beanstanden. */
    if (!empty($bm_cfg['evcc_ein'])
        && !isset($bm_cfg['geraete'][(int) $bm_cfg['evcc_geraet'] - 1])) {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_EVCC_GERAET'), (int) $bm_cfg['evcc_geraet']);
        $bm_mark[] = 'evcc_geraet';
    }

    /* Energie-1 C1 (Entscheidung Nr. 25): die Schreiber-Wache. Dieselbe
     * Beurteilung wie das Zurueckspielen (bm_wert_pruefen(),
     * bm_wache_kreuzmangel()); beanstandet heisst nichts gespeichert (Nr. 16),
     * die Eingabe steht wieder im Formular (X-2). Nur Leerraum am Rand faellt
     * still weg (Nr. 19). Fehlt ein Textfeld ganz (kein Formular dieses
     * Plugins), bleibt sein Wert. */
    $bm_cfg['wache_ein'] = isset($_POST['wache_ein']) ? 1 : 0;
    $bm_cfg['wache_lb_melden'] = isset($_POST['wache_lb_melden']) ? 1 : 0;
    $bm_cfg['wache_sperren_ein'] = isset($_POST['wache_sperren_ein']) ? 1 : 0;
    $bm_wfehl = false;
    if (isset($_POST['wache_fenster_min'])) {
        $bm_ww = is_string($_POST['wache_fenster_min']) ? trim($_POST['wache_fenster_min']) : "\x00";
        if (!preg_match('/^[0-9]+$/', $bm_ww)) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZAHL'), bm_t('EINST.L_WACHE_FENSTER'));
            $bm_mark[] = 'wache_fenster_min';
        } elseif ((int) $bm_ww < 1 || (int) $bm_ww > 120) {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_BEREICH'), bm_t('EINST.L_WACHE_FENSTER'), 1, 120);
            $bm_mark[] = 'wache_fenster_min';
        } else {
            $bm_cfg['wache_fenster_min'] = (int) $bm_ww;
        }
    }
    foreach (array('wache_erlaubt', 'fuehrung') as $bm_wk) {
        if (!isset($_POST[$bm_wk])) {
            continue;
        }
        $bm_ww = is_string($_POST[$bm_wk]) ? trim($_POST[$bm_wk]) : array();
        $bm_wg = bm_wert_pruefen($bm_wk, $bm_ww);
        if ($bm_wg !== '') {
            $bm_fehler[] = bm_e($bm_wg);
            $bm_mark[] = $bm_wk;
            $bm_wfehl = true;
        } else {
            $bm_cfg[$bm_wk] = $bm_ww;
        }
    }
    if (!$bm_wfehl && bm_wache_kreuzmangel($bm_cfg)) {
        $bm_fehler[] = bm_t('EINST.FEHLER_WACHE_LEER');
        $bm_mark[] = 'wache_sperren_ein';
        $bm_mark[] = 'wache_erlaubt';
    }


    /* C4 (Durchgang 29.09.2026): solange ein Zwang offen ist, darf das
     * Speichern keinen Speicher von seiner Nummer verdraengen (Zeile
     * entfernt, Liste aufgerueckt, Adresse geaendert). Bis 0.9.29 verdichtete
     * dieser Handler die Zeilen still, und der Zwang blieb am Speicher
     * stehen, waehrend Totmann und Ruecknahme den Nachruecker trafen. */
    if (!$bm_fehler) {
        $bm_versch = bm_zwang_verschoben($bm_cfg['geraete'], $bm_profile);
        if ($bm_versch !== '') {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_ZWANG_OFFEN'), bm_e($bm_versch));
        }
    }
    if (!$bm_fehler) {
        $bm_vorher = bm_config();
        if (bm_config_speichern($bm_cfg)) {
            $bm_meldungen[] = bm_t('EINST.GESPEICHERT');
            // M3: weggefallene Speicher und abgeschaltetes EVCC abraeumen.
            foreach (bm_mqtt_nachziehen($bm_vorher, $bm_cfg) as $bm_mz) {
                $bm_meldungen[] = $bm_mz;
            }
            bm_mqtt_voll_senden();
        } else {
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
        }
    } else {
        /* Blockieren ist hier richtig - eine Geraetezeile ist eine ADRESSE,
         * und eine uebergangene Zeile laesst alle folgenden Speicher
         * aufruecken (B06). Was bis 0.9.15 fehlte, ist der Satz: der Bediener
         * sah die Beanstandung zur einen Zeile und nahm an, der Rest sei
         * gespeichert (B35). */
        $bm_fehler[] = bm_t('EINST.FEHLER_NICHTS_GESPEICHERT');
        // X-2: die eingetippten Werte reisen mit (auch ohne markiertes Feld,
        // etwa bei einem offenen Zwang, C4).
        $bm_eingaben = bm_eingaben_sammeln('speichern', $_POST, $bm_mark);
    }
    $bm_tab = 'tab-settings';

    /* mqtt_ein und mqtt_topic werden hier bewusst NICHT angefasst: sie wohnen im
     * Reiter MQTT und haben dort ein eigenes Formular. Die Konfiguration
     * kommt aus bm_config(), die Werte ueberleben also unveraendert. Stuende
     * hier weiter "isset($_POST['mqtt_ein']) ? 1 : 0", wuerde jedes Speichern
     * der Einstellungen MQTT stillschweigend abschalten. */
}

/* ---------------- MQTT (eigener Reiter, eigenes Formular) ----------------
 *
 * Eigenes Formular UND eigener Handler gehoeren zusammen. Loesten beide
 * Formulare denselben Handler aus, setzte dieser die Haken des jeweils
 * nicht abgeschickten Formulars per isset() auf 0 - der Benutzer verloere
 * Werte, die er nie gesehen hat. Der Handler laedt darum den Bestand und
 * ruehrt ausschliesslich die MQTT-Werte an. */
if ($bm_post && isset($_POST['save_mqtt'])) {
    $bm_mcfg = bm_config();
    $bm_mvorher = $bm_mcfg;
    $bm_mcfg['mqtt_ein'] = isset($_POST['mqtt_ein']) ? 1 : 0;
    $bm_mcfg['befehle_mqtt_ein'] = isset($_POST['befehle_mqtt_ein']) ? 1 : 0;   // Gruppe 31
    /* O7 (Durchgang 29.09.2026): abweisen statt umbiegen. Bis 0.9.29 wurden
     * Anfuehrungszeichen still entfernt und ein Schraegstrich am Rand still
     * abgeschnitten - gespeichert war dann ein anderes Praefix als das
     * eingegebene. Dieselbe Beurteilung wie beim Zurueckspielen. */
    $bm_mtopic = (isset($_POST['mqtt_topic']) && is_string($_POST['mqtt_topic']))
        ? trim($_POST['mqtt_topic'], " \t") : '';
    if ($bm_mtopic === '' || bm_wert_pruefen('mqtt_topic', $bm_mtopic) !== '') {
        $bm_fehler[] = bm_t('EINST.FEHLER_TOPIC');
        $bm_mark[] = 'mqtt_topic';
        // Entscheidung 16: gesagt wird es, gespeichert wurde es schon bisher nicht.
        $bm_fehler[] = bm_t('EINST.FEHLER_NICHTS_GESPEICHERT');
        $bm_eingaben = bm_eingaben_sammeln('mqtt', $_POST, $bm_mark);   // X-2
    } elseif (hb_bereich($bm_mtopic) !== '' && $bm_mtopic !== (string) bm_config()['mqtt_topic']) {   // nur NEUE Eingaben: ein schon gespeichertes Praefix sperrt das Speichern
        // des Reiters nicht (Regeln/07; Bauart Einspeisebremse 0.9.25)
        /* 0.9.57 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): kein Praefix auf einem
         * gemeinsamen Bereich unter haus/ - nur hier und beim Zurueckspielen, nicht in der Pruefung beim Lesen der
         * Konfiguration: ein schon gespeichertes bleibt in Betrieb, der Reiter Test meldet es. */
        $bm_fehler[] = sprintf(bm_t('HAUSBEREICH.FEHLER'), $bm_mtopic, hb_bereich($bm_mtopic));
        $bm_mark[] = 'mqtt_topic';
        $bm_fehler[] = bm_t('EINST.FEHLER_NICHTS_GESPEICHERT');
        $bm_eingaben = bm_eingaben_sammeln('mqtt', $_POST, $bm_mark);   // X-2
    } else {
        $bm_mcfg['mqtt_topic'] = $bm_mtopic;
    }
    if (!$bm_fehler) {
        // M3: ein verlassenes Praefix merken (fuer die Deinstallation).
        bm_mqtt_praefix_merken($bm_mvorher, $bm_mcfg);
        if (bm_config_speichern($bm_mcfg)) {
            $bm_meldungen[] = bm_t('EINST.GESPEICHERT');
            // M3: altes Praefix bzw. bei MQTT aus das eigene abraeumen.
            foreach (bm_mqtt_nachziehen($bm_mvorher, $bm_mcfg) as $bm_mz) {
                $bm_meldungen[] = $bm_mz;
            }
            bm_mqtt_voll_senden();
            // M4: die Abo-Datei des Gateways dem Praefix nachfuehren.
            if (!empty($bm_mcfg['mqtt_ein'])) {
                bm_abo_datei((string) $bm_mcfg['mqtt_topic'], true);
            }
            // Gruppe 31 (Entscheidung 3): die Befehlsbruecke sofort schalten (Bauart fer_bruecke_schalten()).
            list($bm_bok, $bm_bfe) = bm_bruecke_meldungen(bm_bruecke_schalten($bm_mcfg));
            $bm_meldungen = array_merge($bm_meldungen, $bm_bok);
            $bm_fehler = array_merge($bm_fehler, $bm_bfe);
        } else {
            // Bis 0.9.15 fehlte dieser Zweig: ein fehlgeschlagenes Speichern
            // blieb voellig stumm, und der Bediener glaubte, Haken und Thema
            // seien gesetzt (B21).
            $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
        }
    }
    $bm_tab = 'tab-mqtt';
}

/* ---------------- Dienst ---------------- */
if ($bm_post && isset($_POST['dienst'])) {
    $bm_befehl = (string) $_POST['dienst'];
    $bm_dr = bm_dienst($bm_befehl);
    list($bm_ok, $bm_ausgabe) = $bm_dr;
    /* Gruppe 31 (B13, nur die Meldung; E2): Rueckgabewert 3 "angehalten, aber ein Zwang ist nicht
     * zurueckgenommen" und 4 "nicht zuruecknehmbar" sind keine roten Fehlschlaege, sondern gelbe Lagen. */
    if (!$bm_ok && isset($bm_dr[2]) && in_array((int) $bm_dr[2], array(3, 4), true)) {
        $bm_warnungen[] = bm_t((int) $bm_dr[2] === 3 ? 'EINST.DIENST_STOP_ZWANG' : 'EINST.DIENST_STOP_UNAUFLOESBAR')
            . ' <span class="sm-mono">' . bm_e($bm_ausgabe) . '</span>';
    } elseif ($bm_ok) {
        $bm_meldungen[] = bm_t('EINST.DIENST_' . strtoupper($bm_befehl)) . ' ' . bm_e($bm_ausgabe);
    } else {
        $bm_fehler[] = bm_e($bm_ausgabe);
    }
    $bm_tab = 'tab-settings';
}

/* ---------------- Gruppe 31 (E-E13): HTTP-Lesezweig fuer Loxone annehmen (endpunkt_ein) ---------------- */
if ($bm_post && isset($_POST['endpunkt'])) {
    $bm_ecfg = bm_config();
    $bm_ecfg['endpunkt_ein'] = isset($_POST['endpunkt_ein']) ? 1 : 0;
    if (bm_config_speichern($bm_ecfg)) {
        $bm_meldungen[] = bm_t(!empty($bm_ecfg['endpunkt_ein']) ? 'LOX.ENDPUNKT_AN' : 'LOX.ENDPUNKT_AUS');
    } else {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
    }
    $bm_tab = 'tab-loxone';
}

/* ---------------- Gruppe 31 (E2): Zwang am Geraet geprueft - Sollwert verwerfen ----------------
 * Nur mit Bestaetigungshaken (Regeln/04). Das Plugin schreibt dabei NICHTS an den Speicher. */
/* 0.9.40: Sprachansagen, eigenes Formular. Die Testansage spricht immer. */
/* 0.9.57: Testmeldung an SignalBot (Knopf unter den Sprachansagen) - wie die Testansage darunter. */
if ($bm_post && isset($_POST['meld_test'])) {
    list($bm_at, $bm_ag) = bm_meld_test();
    if ($bm_at) { $bm_meldungen[] = bm_e(bm_t('SIGNALMELDUNG.T_OK')); } else { $bm_fehler[] = bm_e($bm_ag); }
    $bm_tab = 'tab-settings';
}
if ($bm_post && isset($_POST['ansage_test'])) {
    list($bm_at, $bm_ag) = bm_ansage_test();
    if ($bm_at) { $bm_meldungen[] = bm_e(bm_t('ANSAGEPLUGIN.M_TEST_OK')); } else { $bm_fehler[] = bm_e(bm_t('ANSAGEPLUGIN.M_TEST_FEHL') . ' ' . $bm_ag); }
    $bm_tab = 'tab-settings';
}
if ($bm_post && isset($_POST['ansage_speichern'])) {
    list($bm_ao, $bm_af, $bm_ah) = bm_ansage_post($_POST);
    if ($bm_af) { foreach ($bm_af as $bm_ax) { $bm_fehler[] = bm_e($bm_ax); } }
    elseif ($bm_ao) { $bm_meldungen[] = bm_e(trim(bm_t('ANSAGEPLUGIN.M_OK') . ' ' . implode(' ', $bm_ah))); }
    else { $bm_fehler[] = bm_e(bm_t('ANSAGEPLUGIN.M_FEHL')); }
    $bm_tab = 'tab-settings';
}
if ($bm_post && isset($_POST['soll_verwerfen'])) {
    $bm_vn = is_string($_POST['soll_verwerfen']) ? trim($_POST['soll_verwerfen']) : '';
    if (empty($_POST['soll_verwerfen_ok'])) {
        $bm_fehler[] = bm_t('EINST.FEHLER_VERWERFEN_HAKEN');
    } elseif (!preg_match('/^[0-9]{1,3}$/', $bm_vn)) {
        $bm_fehler[] = bm_t('EINST.FEHLER_VERWERFEN_NR');
    } else {
        list($bm_vok, $bm_vtext) = bm_soll_verwerfen((int) $bm_vn);
        if ($bm_vok) {
            $bm_meldungen[] = bm_e($bm_vtext);
        } else {
            $bm_fehler[] = bm_e($bm_vtext);
        }
    }
    $bm_tab = 'tab-settings';
}

/* ---------------- Neues Token ---------------- */
if ($bm_post && isset($_POST['token_neu'])) {
    $bm_cfg = bm_config();
    $bm_cfg['aktionstoken'] = bm_token_erzeugen();
    if (bm_config_speichern($bm_cfg)) {
        $bm_meldungen[] = bm_t('LOX.TOKEN_NEU');
    } else {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
    }
    $bm_tab = 'tab-loxone';
}

/* ---------------- 0.9.60: neues Ansichtstoken ---------------- */
if ($bm_post && isset($_POST['ansicht_token_neu'])) {
    $bm_cfg = bm_config();
    $bm_cfg['ansicht_token'] = bm_token_erzeugen();
    if (bm_config_speichern($bm_cfg)) {
        $bm_meldungen[] = bm_t('ANSICHTSEITE.TOKEN_NEU');
    } else {
        $bm_fehler[] = sprintf(bm_t('EINST.FEHLER_SPEICHERN'), $bm_p['config']);
    }
    $bm_tab = 'tab-loxone';
}

/* ---------------- Log leeren ---------------- */
if ($bm_post && isset($_POST['log_leeren'])) {
    /* O6 (Durchgang 29.09.2026): nur mit Bestaetigungshaken, und der
     * Rueckgabewert entscheidet ueber die Meldung. Bis 0.9.29 leerte ein
     * einziger Klick das Protokoll und meldete "geleert" auch dann, wenn das
     * Schreiben scheiterte. */
    if (empty($_POST['log_leeren_ok'])) {
        $bm_fehler[] = bm_t('LOG.FEHLER_HAKEN');
    } else {
        @mkdir(dirname($bm_p['log']), 0775, true);
        $bm_lz = '[' . date('Y-m-d H:i:s') . '] ' . bm_t('LOG.GELEERT') . "\n";
        if (@file_put_contents($bm_p['log'], $bm_lz) === strlen($bm_lz)) {
            $bm_meldungen[] = bm_t('LOG.GELEERT');
        } else {
            $bm_fehler[] = sprintf(bm_t('LOG.FEHLER_LEEREN'), bm_e($bm_p['log']));
        }
    }
    $bm_tab = 'tab-log';
}

/* ---------------- b1: Zwang jetzt ueberall aufheben ----------------
 * Nur mit Bestaetigungshaken (wie Log leeren, O6). Jede Zeile sagt je
 * Speicher, ob die Ruecknahme gelang - gruen nur, was der Dienst bestaetigt
 * hat. */
if ($bm_post && isset($_POST['zwang_aufheben'])) {
    if (empty($_POST['zwang_aufheben_ok'])) {
        $bm_fehler[] = bm_e(bm_t('TEST.FEHLER_ZWANG_HAKEN'));
    } else {
        foreach (bm_zwang_ueberall_aufheben() as $bm_zz) {
            if ((int) $bm_zz[0] === 1) {
                $bm_meldungen[] = bm_e($bm_zz[1]);
            } else {
                $bm_fehler[] = bm_e($bm_zz[1]);
            }
        }
    }
    $bm_tab = 'tab-test';
}

/* ---------------- Reiter Test ---------------- */
if ($bm_post && isset($_POST['test'])) {
    list($bm_stand, $bm_text) = bm_test_aktion((string) $_POST['test']);
    if ($bm_stand === 1) {
        $bm_meldungen[] = bm_e($bm_text);
    } else {
        $bm_fehler[] = bm_e($bm_text);
    }
    $bm_tab = 'tab-test';
}
if ($bm_post && isset($_POST['selbsttest'])) {
    $bm_testausgabe = bm_selbsttest_ausgabe();
    $bm_tab = 'tab-test';
}

$bm_bild = require __DIR__ . '/schaubild_linie.php';
$bm_bild_felder = bm_fmt() . '<input data-role="none" type="hidden" name="activetab" value="tab-schaubild">';
if (!$bm_post) { schaubild_abruf($bm_bild, $bm_bild_felder); }
if ($bm_post && isset($_POST['action']) && $_POST['action'] === 'schaubild') {
    list($bm_bild_ok, $bm_bild_satz) = schaubild_absenden($bm_bild, $_POST);
    if ($bm_bild_ok) { $bm_meldungen[] = bm_e($bm_bild_satz); } else { $bm_fehler[] = bm_e($bm_bild_satz); }
    $bm_tab = 'tab-schaubild';
}

/* ---------------- Post/Redirect/Get (O1, Durchgang 29.09.2026) ----------------
 *
 * Jeder POST endet hier mit 303 auf den Reiter, in dem er abgeschickt wurde;
 * Meldungen, Beanstandungen und die Testausgabe gehen als Einmalmeldung mit
 * (bm_einmal_schreiben(), 0600, hoechstens 120 s). Bis 0.9.29 zeichnete der
 * POST die Seite selbst - ein Neuladen schickte ihn erneut (gemessen: "Neues
 * Token" dreimal = drei Tokens, "Laden erzwingen" zweimal = zwei Befehle).
 * Die Herunterladeknoepfe enden vorher mit exit und kommen hier nicht an.
 * Laesst sich die Einmalmeldung nicht ablegen, wird wie bisher direkt
 * gezeichnet - lieber ein doppelter POST als eine verschluckte Meldung. */
/* 0.9.57: Lade-Beanstandungen - angezeigte Werte uebernehmen, nur mit Haken (Entscheidung des Hausherrn 24.11.2026,
 * "Haken im gelben Kasten"); ohne ihn bleibt die Datei byte-gleich. Geschrieben ohne "Dateiwert behalten". Der
 * Wachposten weiter oben hat $_POST bei fremdem Merkmal schon geleert. Meldungen vormaskiert (Ausgabe unmaskiert). */
if ($bm_post && sicherung_lade_eingang($_POST) !== '') {
    $bm_lb = bm_lade_b(false);
    if (sicherung_lade_eingang($_POST) !== 'ja') {
        $bm_fehler[] = bm_e(sicherung_t('K_LADE_HAKEN_FEHLT', $bm_lb));
    } else {
        $bm_ld = bm_lade_roh();
        $bm_lv = bm_lade_verwendet();
        $bm_un = array();
        if ($bm_ld !== null) {
            list($bm_lneu, $bm_un) = sicherung_lade_uebernehmen_stand($bm_ld, $bm_lv, sicherung_lade_beanstandungen($bm_lb, $bm_ld, $bm_lv));
            if ($bm_un && !bm_config_speichern($bm_lneu, false)) {
                $bm_fehler[] = bm_e(sicherung_t('K_SCHREIBFEHLER', $bm_lb));
                $bm_un = array();
            }
        }
        if ($bm_un) {
            bm_log('Lade-Beanstandungen: angezeigte Werte uebernommen: ' . implode(', ', array_map('sicherung_name', $bm_un)));
            $bm_meldungen[] = sprintf(bm_e(sicherung_t('K_LADE_UEBERNOMMEN', $bm_lb)), bm_e(implode(', ', $bm_un)));
        }
    }
}
if ($bm_post) {
    if (bm_einmal_schreiben(array('meldungen' => array_values($bm_meldungen),
                                  'fehler' => array_values($bm_fehler),
                                  'warnungen' => array_values($bm_warnungen),
                                  'test' => (string) $bm_testausgabe,
                                  'tab' => $bm_tab,
                                  'eingaben' => $bm_eingaben))) {
        $bm_ziel = preg_match('/^tab-([a-z]+)$/', $bm_tab, $bm_tm) ? $bm_tm[1] : 'settings';
        header('Location: index.php?form=' . $bm_ziel, true, 303);
        exit;
    }
} else {
    $bm_einmal = bm_einmal_lesen();
    if (is_array($bm_einmal)) {
        $bm_meldungen = array_merge($bm_meldungen, $bm_einmal['meldungen']);
        $bm_fehler = array_merge($bm_fehler, $bm_einmal['fehler']);
        $bm_warnungen = array_merge($bm_warnungen, $bm_einmal['warnungen']);
        if ($bm_einmal['test'] !== '') {
            $bm_testausgabe = $bm_einmal['test'];
        }
        if (preg_match($bm_muster, $bm_einmal['tab'])) {
            $bm_tab = $bm_einmal['tab'];
        }
        // X-2: nur nach einer Beanstandung liegt etwas bei.
        if ($bm_einmal['eingaben'] !== null && bm_eingaben($bm_einmal['eingaben']) !== null) {
            $bm_meldungen[] = bm_t('EINST.EINGABEN_ZURUECK');
        }
    }
}

if ($bm_post && $bm_eingaben !== null && bm_eingaben($bm_eingaben) !== null) {
    $bm_meldungen[] = bm_t('EINST.EINGABEN_ZURUECK');   // X-2, Rueckfallweg ohne Umleitung
}

/* ---------------- Laden ---------------- */
$bm_cfg = bm_config();
$bm_token = bm_token();
$bm_geraete = bm_geraete();
$bm_werte = array_map(function ($w) { return (is_array($w) ? $w : array()) + array_fill_keys(array('name', 'profil', 'SOC', 'SOH', 'PBAT', 'UZDIFF', 'ZYKLEN', 'sollwert_quelle', 'sollwert_alter'), null) + array('sollwert' => ''); }, bm_werte());
$bm_zustand = bm_zustand();
$bm_alter = bm_alter();
$bm_pid = bm_dienst_pid();
$bm_mqtt = bm_mqtt_zustand();
$bm_profile = bm_profile();
$bm_host = bm_hostname();
/* Gruppe 31 (B9): kennt der Rechnername keinen Port (gethostname()), traegt die Adresse den Webserver-Port
 * aus der general.json - auf einer Anlage mit anderem Port stimmte die Adresse fuer Loxone sonst nicht. */
if (strpos($bm_host, ':') === false && bm_webport() !== 80) {
    $bm_host .= ':' . bm_webport();
}
$bm_basis = 'http://' . $bm_host . '/plugins/' . $bm_p['plugin'] . '/index.php';
$bm_ansicht_token = bm_ansicht_token();     // 0.9.60
$bm_ansicht_basis = 'http://' . $bm_host . '/plugins/' . $bm_p['plugin'] . '/ansicht.php';
/* Gruppe 31 (B4d): die letzten 256 KiB rueckwaerts statt der ganzen Datei mit file(). */
$bm_logzeilen = array();
if (is_file($bm_p['log'])) {
    $bm_logzeilen = array_slice(array_reverse(bm_datei_ende($bm_p['log'], 262144)), 0, 400);
}

$bm_rahmen = class_exists('LBWeb', false);
if ($bm_rahmen) {
    // Gruppe 31 (N10): der Hilfelink zeigt auf die Wikiseite des Plugins, nicht auf die Wiki-Startseite.
    require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
    LBWeb::lbheader(plugin_kopftitel('Batterie-Heimspeicher (BMS)', __DIR__), 'https://wiki.loxberry.de/plugins/batteriebms/start', 'help.html');
}

?>
<style>
/* Hausstandard, wortgetreu aus VORLAGE_hausstandard.css.html uebernommen.
   Nicht neu erfinden: der Knopf-Fehler vom 30.07.2026 steckte in sieben
   Plugins gleichzeitig, weil jedes seine eigene Kopie hatte. */
.sm-wrap { max-width: 980px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap, .sm-wrap *, .sm-tabs, .sm-tabs * { text-shadow: none !important; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; }
.sm-tabs { display: flex; gap: 4px; margin: 14px 0 0; border-bottom: 2px solid #6dac20; flex-wrap: wrap; }
.sm-tab { background: #eee; border: 1px solid #ccc; border-bottom: 0; border-radius: 8px 8px 0 0;
          padding: 9px 18px; font-size: 0.95em; color: #444 !important; text-decoration: none; display: inline-block; }
.sm-tab.sm-active { background: #6dac20; color: #fff !important; border-color: #6dac20; font-weight: 600; }
.sm-feld { margin: 14px 0; }
.sm-feld > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-feld .ui-input-text, .sm-feld .ui-select, .sm-feld .ui-textinput { max-width: 520px; }
.sm-feld .ui-input-text input, .sm-feld .ui-input-text textarea { font-size: 0.95em; }
.sm-hilfe { font-size: 0.85em; color: #555; margin: 4px 0 0; max-width: 640px; }
.sm-step { border: 1px solid #ddd; border-left: 4px solid #6dac20; background: #fafafa;
    border-radius: 6px; padding: 12px 14px; margin: 12px 0; font-size: 0.92em; line-height: 1.5; }
.sm-tbl { border-collapse: collapse; width: 100%; margin: 8px 0; font-size: 0.9em; }
.sm-tbl th, .sm-tbl td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
.sm-tbl th { background: #eef3e6; font-weight: 600; }
/* Wortgetreu aus VORLAGE_hausstandard.css.html (B54, 17.09.2026). Fehlte bis
   0.9.21 - die Speichertabelle hatte deshalb keinen Rollbehaelter. */
.sm-breit { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; }
.sm-breit .sm-tbl { margin: 0; min-width: 760px; }
.sm-mono { font-family: Consolas, "Courier New", monospace; background: #f0f0f0;
    padding: 1px 4px; border-radius: 3px; font-size: 0.94em; word-break: break-all; }
.sm-pre { background: #f4f4f4; border: 1px solid #ccc; padding: 10px; font-size: 0.85em;
    overflow: auto; margin: 8px 0; white-space: pre-wrap; }
.sm-knopfreihe { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 4px; align-items: stretch; }
.sm-knopfreihe form { margin: 0; display: flex; flex-wrap: wrap; gap: 10px; max-width: 100%; }
.sm-knopfreihe form > label, .sm-knopfreihe form > input { align-self: center; }
@media (max-width: 640px) {
    .sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn { min-width: 0; max-width: 100%; box-sizing: border-box; white-space: normal; flex-shrink: 1; }
    .sm-wrap select[data-role], .sm-wrap textarea[data-role], .sm-wrap input[data-role] { max-width: 100%; box-sizing: border-box; }
    .sm-wrap label { white-space: normal; }
    .sm-wrap code, .sm-wrap .sm-mono { overflow-wrap: anywhere; }
}
.sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn {
    flex: 0 0 auto; min-width: 250px; text-align: center; display: inline-flex;
    align-items: center; justify-content: center; line-height: 1.25;
    padding: 10px 14px !important; border-radius: 6px !important;
    color: #fff !important; text-decoration: none !important; font-size: 0.92em;
    border: 0 !important; cursor: pointer; font-weight: 600 !important;
    text-shadow: none !important; box-shadow: none !important;
    opacity: 1 !important; margin: 0 !important; width: auto !important; }
.sm-kacheln { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0; }
.sm-kachel { border: 1px solid #ddd; border-radius: 10px; padding: 10px 14px; min-width: 130px; }
.sm-kachel b { display: block; font-size: 1.35em; color: #33691e; }
.sm-legende { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 2px; font-size: 0.86em; color: #555; }
.sm-legende span { display: inline-flex; align-items: center; gap: 6px; }
.sm-punkt { width: 13px; height: 13px; border-radius: 3px; display: inline-block; }
.sm-wrap .sm-btn.sm-b-lesen   { background: #6dac20 !important; }
.sm-wrap .sm-btn.sm-b-technik { background: #546e7a !important; }
.sm-wrap .sm-btn.sm-b-aktion  { background: #e0620d !important; }
.sm-wrap .sm-btn.sm-b-lesen:hover,   .sm-wrap .sm-btn.sm-b-lesen:focus   { background: #5c9219 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-technik:hover, .sm-wrap .sm-btn.sm-b-technik:focus { background: #435962 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-aktion:hover,  .sm-wrap .sm-btn.sm-b-aktion:focus  { background: #b84f0a !important; color: #fff !important; }
.sm-punkt.sm-b-lesen   { background: #6dac20; }
.sm-punkt.sm-b-technik { background: #546e7a; }
.sm-punkt.sm-b-aktion  { background: #e0620d; }
/* Eigene Zutat (b1, Verbesserungsbau 30.09.2026), NICHT aus
   VORLAGE_hausstandard.css.html: Rot fuer die Notbremse "Zwang jetzt
   ueberall aufheben" - sie soll sich von den orangen Schaltknoepfen abheben. */
.sm-wrap .sm-btn.sm-b-gefahr { background: #c62828 !important; }
.sm-wrap .sm-btn.sm-b-gefahr:hover, .sm-wrap .sm-btn.sm-b-gefahr:focus { background: #a31f1f !important; color: #fff !important; }
.sm-punkt.sm-b-gefahr { background: #c62828; }
/* X-2 (Regeln/04): das beanstandete Feld. Eigene Zutat, nicht aus
   VORLAGE_hausstandard.css.html; Farbe wie in den Schwesterlinien. */
.sm-wrap .sm-beanstandet { border: 2px solid #c62828 !important; background: #fff5f5 !important; }
.sm-wrap input[type=checkbox].sm-beanstandet { outline: 2px solid #c62828; outline-offset: 2px; }
.sm-seite { display: none; padding-top: 4px; }
.sm-seite.sm-active { display: block; }
.sm-hinweis { border: 1px solid #cfe3b0; background: #f2f8ea; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-fehler { border: 1px solid #ef9a9a; background: #ffebee; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-an  { color: #1a7f1a; font-weight: 700; }
.sm-aus { color: #b00000; font-weight: 700; }
.sm-log { background: #1e1e1e; color: #d4d4d4; font-family: Consolas, "Courier New", monospace;
    font-size: 0.82em; padding: 12px; border-radius: 8px; max-height: 480px; overflow: auto;
    white-space: pre-wrap; }
/* Ein Auswahlfeld muss man als Auswahlfeld erkennen. Nachgezogen am
   05.09.2026 nach Regeln/04; Wortlaut aus VORLAGE_hausstandard.css.html.

   Am Geraet gemessen (LoxBerry 4.0.0.15, components.css): die Rahmen-CSS
   zeichnet seit der neuen Oberflaeche selbst einen Pfeil - Regel
   ".lb-content select". Darauf kann sich eine Plugin-Oberflaeche nicht
   verlassen: die Regel gibt es erst seit dieser Fassung, und die eigene
   Feldregel loescht sie, sobald sie die Kurzform "background:" benutzt.
   Dann steht ein Auswahlfeld da, das aussieht wie ein Textfeld.

   Die Raute im SVG wird als %23 geschrieben: eine rohe Raute beendet in
   einer CSS-Adresse den Wert. */
.sm-wrap select {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9' viewBox='0 0 14 9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='%234f7d17' stroke-width='2'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
    padding-right: 32px; cursor: pointer; }
.sm-tbl select { padding-right: 28px; background-position: right 7px center; }
/* Ergaenzung (Welle Bild, Entscheidung 45): Bild der Bausteine aus dem gemeinsamen Musterprojekt. */
.sm-bild { margin: 12px 0; }
.sm-bild img { max-width: 100%; height: auto; border: 1px solid #ccc; border-radius: 4px; background: #fff; }
.sm-bild figcaption { font-size: .9em; color: #555; margin-top: 4px; }
/* Gruppe 31 (0.9.38, Bauart Anker 0.9.32): Kopierknopf der Namenstabelle und der zugeklappte Abschnitt
   "Bestehende Anlagen: HTTP-Endpunkt". */
.sm-wrap .sm-btn.sm-kopie { min-width: 0 !important; padding: 2px 8px !important; font-size: 0.8em; margin-left: 6px !important; }
.sm-alt { border: 1px solid #ddd; border-radius: 6px; padding: 8px 12px; margin: 14px 0; background: #fbfbfb; }
.sm-alt summary { cursor: pointer; }

</style>
<div class="sm-wrap">

<?php foreach ($bm_meldungen as $bm_m) { ?>
<div class="sm-hinweis"><?= $bm_m ?></div>
<?php } ?>
<?php foreach ($bm_warnungen as $bm_m) { ?>
<div class="sm-warnung"><?= $bm_m ?></div>
<?php } ?>
<?php if ($bm_fehler) { ?>
<div class="sm-fehler"><b><?= bm_e(bm_t('ALLG.BEANSTANDUNG')) ?></b>
<ul style="margin:6px 0 0 18px;padding:0;">
<?php foreach ($bm_fehler as $bm_f) { ?><li><?= $bm_f ?></li><?php } ?>
</ul></div>
<?php } ?>
<?php /* 0.9.57: Lade-Beanstandungen (Regeln/05) - gelber Kasten; einmal je Aenderung ins Protokoll. */
$bm_lade = bm_lade_beanstandungen($bm_cfg);
bm_lade_melden($bm_lade); ?>

<?= sicherung_lade_kasten(bm_lade_b(true), isset($bm_lade) ? $bm_lade : bm_lade_beanstandungen($bm_cfg),
        bm_fmt() . '<input data-role="none" type="hidden" name="activetab" value="' . bm_e($bm_tab) . '">') ?>
<!-- ================= Statuskacheln ================= -->
<div class="sm-kacheln">
  <div class="sm-kachel"><?= bm_e(bm_t('ALLG.DIENST')) ?>
    <b class="<?= $bm_pid ? 'sm-an' : 'sm-aus' ?>"><?= $bm_pid ? bm_e(bm_t('ALLG.LAEUFT')) : bm_e(bm_t('ALLG.GESTOPPT')) ?></b>
    <span class="sm-hilfe"><?= $bm_pid ? 'PID ' . (int) $bm_pid : bm_e(bm_t('ALLG.KEINE_PID')) ?></span>
  </div>
  <div class="sm-kachel"><?= bm_e(bm_t('ALLG.LETZTER_ABRUF')) ?>
    <b><?= $bm_alter < 0 ? '&ndash;' : (int) $bm_alter . ' s' ?></b>
    <span class="sm-hilfe"><?= $bm_alter < 0 ? bm_e(bm_t('ALLG.NIE')) : bm_e(date('d.m.Y H:i:s', time() - $bm_alter)) ?></span>
  </div>
  <div class="sm-kachel"><?= bm_e(bm_t('ALLG.SPEICHER')) ?>
    <b><?= count($bm_geraete) ?></b>
    <span class="sm-hilfe"><?php
      $bm_ok = 0;
      foreach ($bm_werte as $bm_w) { if (!empty($bm_w['ok'])) { $bm_ok++; } }
      echo (int) $bm_ok . ' ' . bm_e(bm_t('ALLG.ERREICHBAR'));
    ?></span>
  </div>
  <div class="sm-kachel"><?= bm_e(bm_t('ALLG.STEUERUNG')) ?>
    <b class="<?= !empty($bm_cfg['steuerung_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($bm_cfg['steuerung_ein']) ? bm_e(bm_t('ALLG.FREI')) : bm_e(bm_t('ALLG.GESPERRT')) ?></b>
    <span class="sm-hilfe"><?= sprintf(bm_e(bm_t('ALLG.TOTMANN_KURZ')), (int) $bm_cfg['totmann']) ?></span>
  </div>
  <!-- Der grosse Wert ist der Zustand DIESES Plugins, wie in den Kacheln davor
       und in der Pruefzeile im Reiter Test (B46). Bis 0.9.21 stand hier der
       Autostart des Gateways - neben der Pruefzeile "Veroeffentlichung dieses
       Plugins: Nein" las sich "MQTT ein" wie ein Widerspruch (am Geraet in
       Chrome gesehen 17.09.2026). Vorbild ZendureSolarFlow 0.9.21. Ohne
       MQTT-Abschnitt in general.json heisst der Autostart "nicht feststellbar"
       statt "aus". -->
  <div class="sm-kachel">MQTT
    <b class="<?= !empty($bm_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($bm_cfg['mqtt_ein']) ? bm_e(bm_t('ALLG.EIN')) : bm_e(bm_t('ALLG.AUS')) ?></b>
    <span class="sm-hilfe"><?= bm_e(sprintf(bm_t('ALLG.KACHEL_MQTT_HILFE'),
        !$bm_mqtt['gefunden'] ? bm_t('ALLG.NICHT_FESTSTELLBAR')
        : ($bm_mqtt['autostart'] ? bm_t('ALLG.EIN') : bm_t('ALLG.AUS')))) ?></span>
  </div>
</div>

<?php if (!empty($bm_zustand['fehler'])) { ?>
<div class="sm-warnung"><b><?= bm_e(bm_t('ALLG.LETZTE_STOERUNG')) ?></b> <?= bm_e($bm_zustand['fehler']) ?></div>
<?php } ?>

<?php foreach ($bm_werte as $bm_nr => $bm_w) { ?>
<div class="sm-hinweis">
<b><?= bm_e($bm_w['name']) ?></b> (<?= bm_e(bm_t('ALLG.SPEICHER_EINZ')) ?> <?= bm_e($bm_nr) ?>,
<span class="sm-mono"><?= bm_e($bm_w['profil']) ?></span>)
&middot; <?= bm_e(bm_t('ALLG.SOC')) ?> <b><?= $bm_w['SOC'] === null ? '&ndash;' : bm_e($bm_w['SOC']) . ' %' ?></b>
&middot; <?= bm_e(bm_t('ALLG.SOH')) ?> <b><?= $bm_w['SOH'] === null ? '&ndash;' : bm_e($bm_w['SOH']) . ' %' ?></b>
&middot; <?= bm_e(bm_t('ALLG.LEISTUNG')) ?> <?= $bm_w['PBAT'] === null ? '&ndash;' : bm_e($bm_w['PBAT']) . ' W' ?>&#32;
&middot; <?= bm_e(bm_t('ALLG.DRIFT')) ?> <?= $bm_w['UZDIFF'] === null ? '&ndash;' : bm_e($bm_w['UZDIFF']) . ' mV' ?>&#32;
&middot; <?= bm_e(bm_t('ALLG.ZYKLEN')) ?> <?= $bm_w['ZYKLEN'] === null ? '&ndash;' : bm_e($bm_w['ZYKLEN']) ?>
<?php if ($bm_w['sollwert'] !== '') { ?>
&middot; <span class="sm-an"><?= bm_e(bm_t('ALLG.ZWANG')) ?> <?= bm_e($bm_w['sollwert']) ?>&#32;
(<?= (int) $bm_w['sollwert_alter'] ?> s)</span>
<?php } ?>
<?php
/* Tagesauswahl (B12). Bis 0.9.7 zeigte das Bild ausschliesslich den heutigen
 * Tag, obwohl die Dateien fuer bis zu 365 Tage vorgehalten werden. */
$bm_tage = bm_verlauf_tage((int) $bm_nr);
$bm_vtag = (isset($_GET['vtag']) && preg_match('/^[0-9]{8}\z/', (string) $_GET['vtag']))
    ? (string) $_GET['vtag'] : date('Ymd');
?>
<div style="margin-top:8px;"><?= bm_soc_svg(bm_verlauf_lesen((int) $bm_nr, $bm_vtag), $bm_vtag) ?></div>
<div class="sm-hilfe"><?= bm_e(bm_t('ALLG.VERLAUF_HINWEIS')) ?>
<?php if (count($bm_tage) > 1) { ?>
<br><?= bm_e(bm_t('ALLG.VERLAUF_TAG')) ?>
<?php foreach (array_slice($bm_tage, 0, 14) as $bm_t1) { ?>
<a href="index.php?form=settings&amp;vtag=<?= bm_e($bm_t1) ?>"<?= $bm_t1 === $bm_vtag ? ' style="font-weight:700;"' : '' ?>><?= bm_e(substr($bm_t1, 6, 2) . '.' . substr($bm_t1, 4, 2) . '.') ?></a>
<?php } ?>
<?php } ?>
</div>
<div class="sm-hilfe"><a href="index.php?form=test#bm-ansicht-<?= (int) $bm_nr ?>"><?= bm_e(bm_t('ANSICHT.LINK')) ?></a></div>
<?php if ($bm_w['sollwert'] !== '' && !empty($bm_w['sollwert_quelle'])) { ?>
<div class="sm-hilfe"><?= sprintf(bm_e(bm_t('ALLG.SOLLQUELLE')), bm_e($bm_w['sollwert_quelle'])) ?></div>
<?php } ?>
</div>
<?php } ?>

<!-- Reiterleiste: echte Links, JavaScript faengt den Klick ab. So bleibt jeder
     Reiter verlinkbar, Eingaben in anderen Reitern gehen nicht verloren, und
     faellt das Skript aus, ist die Seite weiterhin bedienbar. -->
<div class="sm-tabs">
	<a class="sm-tab<?= $bm_tab === 'tab-settings' ? ' sm-active' : '' ?>" data-ziel="tab-settings" href="index.php?form=settings"><?= bm_e(bm_t('REITER.EINSTELLUNGEN')) ?></a>
	<a class="sm-tab<?= $bm_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" data-ziel="tab-schaubild" href="index.php?form=schaubild"><?= bm_e(bm_t('SCHAUBILD.REITER')) ?></a>
	<a class="sm-tab<?= $bm_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" data-ziel="tab-mqtt"     href="index.php?form=mqtt"><?= bm_e(bm_t('REITER.MQTT')) ?></a>
	<a class="sm-tab<?= $bm_tab === 'tab-loxone' ? ' sm-active' : '' ?>" data-ziel="tab-loxone"   href="index.php?form=loxone"><?= bm_e(bm_t('REITER.LOXONE')) ?></a>
	<a class="sm-tab<?= $bm_tab === 'tab-test' ? ' sm-active' : '' ?>" data-ziel="tab-test"     href="index.php?form=test"><?= bm_e(bm_t('REITER.TEST')) ?></a>
	<a class="sm-tab<?= $bm_tab === 'tab-log' ? ' sm-active' : '' ?>" data-ziel="tab-log"      href="index.php?form=log"><?= bm_e(bm_t('REITER.LOG')) ?></a>
</div>

<!-- ================= Reiter: Einstellungen ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-settings' ? ' sm-active' : '' ?>" id="tab-settings">
<div class="sm-hinweis"><?= bm_t('EINST.WAS_IST_DAS') ?></div>

<?php /* O14 (Durchgang 29.09.2026): EINE Legende oben je Reiter - bis 0.9.29 standen bis zu drei verstreut im Reiter. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= bm_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= bm_t('LEGENDE.TECHNIK') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= bm_t('LEGENDE.AKTION') ?></span>
</div>

<h2><?= bm_e(bm_t('EINST.H_DIENST')) ?></h2>
<p class="sm-hilfe"><?= bm_t('EINST.DIENST_ERKLAERUNG') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="dienst" value="start"><?= bm_e(bm_t('EINST.K_START')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="restart"><?= bm_e(bm_t('EINST.K_NEUSTART')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="stop"><?= bm_e(bm_t('EINST.K_STOPP')) ?></button>
  </form>
</div>

<form action="index.php" method="post" autocomplete="off">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="speichern" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-settings">

<h2><?= bm_e(bm_t('EINST.H_GERAETE')) ?></h2>
<div class="sm-hinweis"><?= bm_t('EINST.GERAETE_ERKLAERUNG') ?></div>
<?php /* Rollbehaelter (B54, 17.09.2026, Regeln/04): 13 Spalten mit
   Eingabefeldern. Das Auswahlfeld Profil streckt sich auf den laengsten
   Profilnamen (472 px), und lb-content schneidet seitlich ab. Im Browser
   gemessen bei 2560 px Fensterbreite: Vorzeichen 0 von 133 px sichtbar,
   Schreiben 0 von 88 px - beide Felder waren nicht erreichbar. */ ?>
<div class="sm-breit">
<table class="sm-tbl">
<tr><th style="width:24px;">#</th><th><?= bm_e(bm_t('EINST.T_NAME')) ?></th>
    <th><?= bm_e(bm_t('EINST.T_PROFIL')) ?></th>
    <th><?= bm_e(bm_t('EINST.T_IP')) ?></th>
    <th style="width:66px;"><?= bm_e(bm_t('EINST.T_PORT')) ?></th>
    <th style="width:56px;"><?= bm_e(bm_t('EINST.T_UNIT')) ?></th>
    <th><?= bm_e(bm_t('EINST.T_DEV')) ?></th>
    <th style="width:72px;"><?= bm_e(bm_t('EINST.T_BAUD')) ?></th>
    <th style="width:78px;"><?= bm_e(bm_t('EINST.T_NENNKAPAZ')) ?></th>
    <th style="width:56px;"><?= bm_e(bm_t('EINST.T_TUERME')) ?></th>
    <th style="width:78px;"><?= bm_e(bm_t('EINST.T_MAX_LADEN')) ?></th>
    <th style="width:78px;"><?= bm_e(bm_t('EINST.T_MAX_ENTLADEN')) ?></th>
    <th style="width:92px;"><?= bm_e(bm_t('EINST.T_VORZEICHEN')) ?></th>
    <th style="width:64px;"><?= bm_e(bm_t('EINST.T_SCHREIBEN')) ?></th></tr>
<?php
$bm_roh = isset($bm_cfg['geraete']) && is_array($bm_cfg['geraete']) ? $bm_cfg['geraete'] : array();
for ($bm_i = 0; $bm_i < 6; $bm_i++) {
    $bm_z = isset($bm_roh[$bm_i]) && is_array($bm_roh[$bm_i]) ? $bm_roh[$bm_i] : array();
    // O2/C10: nur Text und Zahl zeigen - eine Liste oder ein Wahrheitswert
    // aus einer von Hand bearbeiteten Datei ergab bis 0.9.29 "Array" bzw. "1".
    $bm_v = function ($k) use ($bm_z, $bm_i) {
        $bm_gesp = (isset($bm_z[$k]) && (is_string($bm_z[$k]) || is_int($bm_z[$k]) || is_float($bm_z[$k])))
            ? (string) $bm_z[$k] : '';
        // X-2: nach einer Beanstandung steht hier das Eingetippte dieser Zeile.
        return bm_eingabe('speichern', $k === 'geraetedatei' ? 'g_dev' : 'g_' . $k, $bm_gesp, $bm_i);
    };
?>
<tr>
<td><?= $bm_i + 1 ?></td>
<td><input data-role="none" type="text" name="g_name[]" value="<?= bm_e($bm_v('name')) ?>"<?= bm_markierung('speichern', 'g_name', $bm_i) ?> size="10"></td>
<td><select data-role="none" name="g_profil[]"<?= bm_markierung('speichern', 'g_profil', $bm_i) ?>>
    <option value=""><?= bm_e(bm_t('EINST.PROFIL_KEIN')) ?></option>
<?php foreach ($bm_profile as $bm_pk => $bm_pr) { ?>
    <option value="<?= bm_e($bm_pk) ?>"<?= $bm_v('profil') === $bm_pk ? ' selected' : '' ?>><?= bm_e($bm_pr['name']) ?><?= $bm_pr['stand'] !== 'dokumentiert' ? ' (!)' : '' ?></option>
<?php } ?>
</select></td>
<td><input data-role="none" type="text" name="g_ip[]" value="<?= bm_e($bm_v('ip')) ?>"<?= bm_markierung('speichern', 'g_ip', $bm_i) ?> size="13"></td>
<td><input data-role="none" type="text" name="g_port[]" value="<?= bm_e($bm_v('port')) ?>"<?= bm_markierung('speichern', 'g_port', $bm_i) ?> size="4"></td>
<td><input data-role="none" type="text" name="g_unit[]" value="<?= bm_e($bm_v('unit')) ?>"<?= bm_markierung('speichern', 'g_unit', $bm_i) ?> size="3"></td>
<td><input data-role="none" type="text" name="g_dev[]" value="<?= bm_e($bm_v('geraetedatei')) ?>"<?= bm_markierung('speichern', 'g_dev', $bm_i) ?> size="11" list="bm_serielle"></td>
<td><input data-role="none" type="text" name="g_baud[]" value="<?= bm_e($bm_v('baud')) ?>"<?= bm_markierung('speichern', 'g_baud', $bm_i) ?> size="5"></td>
<td><input data-role="none" type="text" name="g_nennkapaz[]" value="<?= bm_e($bm_v('nennkapaz')) ?>"<?= bm_markierung('speichern', 'g_nennkapaz', $bm_i) ?> size="4"></td>
<td><input data-role="none" type="text" name="g_tuerme[]" value="<?= bm_e($bm_v('tuerme')) ?>"<?= bm_markierung('speichern', 'g_tuerme', $bm_i) ?> size="2" placeholder="1"></td>
<td><input data-role="none" type="text" name="g_max_laden[]" value="<?= bm_e($bm_v('max_laden')) ?>"<?= bm_markierung('speichern', 'g_max_laden', $bm_i) ?> size="4"></td>
<td><input data-role="none" type="text" name="g_max_entladen[]" value="<?= bm_e($bm_v('max_entladen')) ?>"<?= bm_markierung('speichern', 'g_max_entladen', $bm_i) ?> size="4"></td>
<td><select data-role="none" name="g_vorzeichen[]"<?= bm_markierung('speichern', 'g_vorzeichen', $bm_i) ?>>
    <option value="1"<?= bm_vorzeichen_wert(bm_eingabe('speichern', 'g_vorzeichen', isset($bm_z['vorzeichen']) ? $bm_z['vorzeichen'] : 1, $bm_i)) !== -1 ? ' selected' : '' ?>><?= bm_e(bm_t('EINST.VZ_NORMAL')) ?></option>
    <option value="-1"<?= bm_vorzeichen_wert(bm_eingabe('speichern', 'g_vorzeichen', isset($bm_z['vorzeichen']) ? $bm_z['vorzeichen'] : 1, $bm_i)) === -1 ? ' selected' : '' ?>><?= bm_e(bm_t('EINST.VZ_UMGEKEHRT')) ?></option>
</select></td>
<td><select data-role="none" name="g_schreiben[]"<?= bm_markierung('speichern', 'g_schreiben', $bm_i) ?>>
    <option value="0"<?= bm_schreiben_an(bm_eingabe('speichern', 'g_schreiben', isset($bm_z['schreiben']) ? $bm_z['schreiben'] : 0, $bm_i)) !== 1 ? ' selected' : '' ?>><?= bm_e(bm_t('ALLG.NEIN')) ?></option>
    <option value="1"<?= bm_schreiben_an(bm_eingabe('speichern', 'g_schreiben', isset($bm_z['schreiben']) ? $bm_z['schreiben'] : 0, $bm_i)) === 1 ? ' selected' : '' ?>><?= bm_e(bm_t('ALLG.JA')) ?></option>
</select></td>
</tr>
<?php } ?>
</table>
</div>
<?php
/* Die tatsaechlich vorhandenen seriellen Schnittstellen zur Auswahl anbieten.
 *
 * /dev/ttyUSB0 ist keine Eigenschaft des Adapters, sondern eine
 * Reihenfolge - sie richtet sich danach, welches Geraet beim Hochfahren
 * zuerst erkannt wurde. Steckt neben dem RS485-Adapter noch ein EnOcean-
 * oder Zigbee-Stick, kann der Speicher nach jedem Neustart woanders liegen,
 * und das Plugin meldet 'keine Antwort', obwohl nichts kaputt ist.
 *
 * Die Namen unter /dev/serial/by-id/ haengen am Geraet selbst und bleiben
 * gleich. Sie stehen deshalb oben in der Liste. Umgestellt wird nichts von
 * selbst: was hier eingetragen ist, bleibt stehen, bis jemand es aendert. */
$bm_ser = function_exists('bm_serielle_geraete') ? bm_serielle_geraete() : array();
?>
<?php if ($bm_ser) { ?>
<datalist id="bm_serielle">
<?php foreach ($bm_ser as $bm_sp => $bm_si) { ?>
    <option value="<?= bm_e($bm_sp) ?>"><?= bm_e($bm_si['stabil'] ? bm_t('EINST.SER_STABIL') : bm_t('EINST.SER_WECHSELND')) ?><?= $bm_si['zeigt'] !== '' ? ' → ' . bm_e($bm_si['zeigt']) : '' ?></option>
<?php } ?>
</datalist>
<div class="sm-hilfe"><b><?= bm_e(bm_t('EINST.SER_H_TITEL')) ?></b> <?= bm_t('EINST.SER_H_TEXT') ?>
<?php
$bm_hinweise = array();
foreach ($bm_geraete as $bm_gn => $bm_gg) {
    if ($bm_gg['transport'] !== 'pylontech_rs485') {
        continue;
    }
    $bm_besser = function_exists('bm_serielle_empfehlung')
        ? bm_serielle_empfehlung($bm_gg['geraetedatei']) : '';
    if ($bm_besser !== '') {
        $bm_hinweise[] = sprintf(bm_t('EINST.SER_H_EMPFEHLUNG'), (int) $bm_gn,
            bm_e($bm_gg['geraetedatei']), bm_e($bm_besser));
    }
}
foreach ($bm_hinweise as $bm_h) {
    echo '<br>' . $bm_h;
}
?>
</div>
<?php } ?>
<div class="sm-hilfe"><?= bm_t('EINST.GERAETE_HILFE') ?></div>

<h2><?= bm_e(bm_t('EINST.H_TAKT')) ?></h2>
<div class="sm-feld">
  <label for="intervall"><?= bm_e(bm_t('EINST.L_INTERVALL')) ?></label>
  <input data-role="none" type="number" id="intervall" name="intervall" value="<?= bm_e(bm_eingabe('speichern', 'intervall', (string) (int) $bm_cfg['intervall'])) ?>"<?= bm_markierung('speichern', 'intervall') ?> min="5" max="3600">
  <div class="sm-hilfe"><?= bm_t('EINST.H_INTERVALL') ?></div>
</div>
<div class="sm-feld">
  <label for="zelltakt"><?= bm_e(bm_t('EINST.L_ZELLTAKT')) ?></label>
  <input data-role="none" type="number" id="zelltakt" name="zelltakt" value="<?= bm_e(bm_eingabe('speichern', 'zelltakt', (string) (int) $bm_cfg['zelltakt'])) ?>"<?= bm_markierung('speichern', 'zelltakt') ?> min="30" max="86400">
  <div class="sm-hilfe"><?= bm_t('EINST.H_ZELLTAKT') ?></div>
</div>
<div class="sm-feld">
  <label for="zeitueberschreitung"><?= bm_e(bm_t('EINST.L_ZEITUEBERSCHREITUNG')) ?></label>
  <input data-role="none" type="number" id="zeitueberschreitung" name="zeitueberschreitung" value="<?= bm_e(bm_eingabe('speichern', 'zeitueberschreitung', (string) (int) $bm_cfg['zeitueberschreitung'])) ?>"<?= bm_markierung('speichern', 'zeitueberschreitung') ?> min="1" max="30">
</div>
<div class="sm-feld">
  <label for="drift_warnung"><?= bm_e(bm_t('EINST.L_DRIFT_WARNUNG')) ?></label>
  <input data-role="none" type="number" id="drift_warnung" name="drift_warnung" value="<?= bm_e(bm_eingabe('speichern', 'drift_warnung', (string) (int) $bm_cfg['drift_warnung'])) ?>"<?= bm_markierung('speichern', 'drift_warnung') ?> min="1" max="2000">
  <div class="sm-hilfe"><?= bm_t('EINST.H_DRIFT_WARNUNG') ?></div>
</div>
<div class="sm-feld">
  <label for="verlauf_tage"><?= bm_e(bm_t('EINST.L_VERLAUF_TAGE')) ?></label>
  <input data-role="none" type="number" id="verlauf_tage" name="verlauf_tage" value="<?= bm_e(bm_eingabe('speichern', 'verlauf_tage', (string) (int) $bm_cfg['verlauf_tage'])) ?>"<?= bm_markierung('speichern', 'verlauf_tage') ?> min="1" max="365">
</div>

<div class="sm-feld">
  <label for="temp_max"><?= bm_e(bm_t('EINST.L_TEMP_MAX')) ?></label>
  <input data-role="none" type="number" id="temp_max" name="temp_max" value="<?= bm_e(bm_eingabe('speichern', 'temp_max', (string) (int) $bm_cfg['temp_max'])) ?>"<?= bm_markierung('speichern', 'temp_max') ?> min="0" max="100">
  <div class="sm-hilfe"><?= bm_t('EINST.H_TEMP_MAX') ?></div>
</div>
<div class="sm-feld">
  <label for="temp_min"><?= bm_e(bm_t('EINST.L_TEMP_MIN')) ?></label>
  <input data-role="none" type="number" id="temp_min" name="temp_min" value="<?= bm_e(bm_eingabe('speichern', 'temp_min', (string) (int) $bm_cfg['temp_min'])) ?>"<?= bm_markierung('speichern', 'temp_min') ?> min="-30" max="30">
  <div class="sm-hilfe"><?= bm_t('EINST.H_TEMP_MIN') ?></div>
</div>

<h2><?= bm_e(bm_t('EINST.H_STEUERUNG')) ?></h2>
<div class="sm-warnung"><?= bm_t('EINST.STEUERUNG_ERKLAERUNG') ?></div>
<?php /* 0.9.43 (BM-1) */ if (bm_geraete_steuern_gesperrt()) { ?>
<div class="sm-warnung"><?= bm_e(sprintf(bm_t('EINST.STEUERUNG_GESPERRT'), implode(', ', bm_geraete_steuern_gesperrt()))) ?></div>
<?php } ?>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="steuerung_ein" value="1" <?= bm_eingabe('speichern', 'steuerung_ein', !empty($bm_cfg['steuerung_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'steuerung_ein') ?>>
    <?= bm_e(bm_t('EINST.L_STEUERUNG_EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('EINST.H_STEUERUNG_EIN') ?></div>
</div>
<div class="sm-feld">
  <label for="totmann"><?= bm_e(bm_t('EINST.L_TOTMANN')) ?></label>
  <input data-role="none" type="number" id="totmann" name="totmann" value="<?= bm_e(bm_eingabe('speichern', 'totmann', (string) (int) $bm_cfg['totmann'])) ?>"<?= bm_markierung('speichern', 'totmann') ?> min="0" max="3600">
  <div class="sm-hilfe"><?= bm_t('EINST.H_TOTMANN') ?></div>
</div>
<div class="sm-feld">
  <label for="soc_min"><?= bm_e(bm_t('EINST.L_SOC_MIN')) ?></label>
  <input data-role="none" type="number" id="soc_min" name="soc_min" value="<?= bm_e(bm_eingabe('speichern', 'soc_min', (string) (int) $bm_cfg['soc_min'])) ?>"<?= bm_markierung('speichern', 'soc_min') ?> min="0" max="100">
  <div class="sm-hilfe"><?= bm_t('EINST.H_SOC_MIN') ?></div>
</div>
<div class="sm-feld">
  <label for="soc_max"><?= bm_e(bm_t('EINST.L_SOC_MAX')) ?></label>
  <input data-role="none" type="number" id="soc_max" name="soc_max" value="<?= bm_e(bm_eingabe('speichern', 'soc_max', (string) (int) $bm_cfg['soc_max'])) ?>"<?= bm_markierung('speichern', 'soc_max') ?> min="0" max="100">
  <div class="sm-hilfe"><?= bm_t('EINST.H_SOC_MAX') ?></div>
</div>
<div class="sm-feld">
  <label for="schreibbremse"><?= bm_e(bm_t('EINST.L_SCHREIBBREMSE')) ?></label>
  <input data-role="none" type="number" id="schreibbremse" name="schreibbremse" value="<?= bm_e(bm_eingabe('speichern', 'schreibbremse', (string) (int) $bm_cfg['schreibbremse'])) ?>"<?= bm_markierung('speichern', 'schreibbremse') ?> min="0" max="600">
  <div class="sm-hilfe"><?= bm_t('EINST.H_SCHREIBBREMSE') ?></div>
</div>
<div class="sm-feld">
  <label for="wartezeit"><?= bm_e(bm_t('EINST.L_WARTEZEIT')) ?></label>
  <input data-role="none" type="number" id="wartezeit" name="wartezeit" value="<?= bm_e(bm_eingabe('speichern', 'wartezeit', (string) (int) $bm_cfg['wartezeit'])) ?>"<?= bm_markierung('speichern', 'wartezeit') ?> min="0" max="30">
  <div class="sm-hilfe"><?= bm_t('EINST.H_WARTEZEIT') ?></div>
</div>

<?php /* MQTT stand hier bis zu dieser Fassung. Es wohnt jetzt
         vollstaendig im Reiter MQTT - eine Sache, eine Stelle. */ ?>

<h2>EVCC</h2>
<div class="sm-step"><?= bm_t('EINST.EVCC_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="evcc_ein" value="1" <?= bm_eingabe('speichern', 'evcc_ein', !empty($bm_cfg['evcc_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'evcc_ein') ?>>
    <?= bm_e(bm_t('EINST.L_EVCC_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="evcc_geraet"><?= bm_e(bm_t('EINST.L_EVCC_GERAET')) ?></label>
  <input data-role="none" type="number" id="evcc_geraet" name="evcc_geraet" value="<?= bm_e(bm_eingabe('speichern', 'evcc_geraet', (string) (int) $bm_cfg['evcc_geraet'])) ?>"<?= bm_markierung('speichern', 'evcc_geraet') ?> min="1" max="99">
  <span class="sm-hilfe"><?= bm_t('EINST.H_EVCC_GERAET') ?></span>
</div>
<div class="sm-feld">
  <label for="evcc_ladewatt"><?= bm_e(bm_t('EINST.L_EVCC_LADEWATT')) ?></label>
  <input data-role="none" type="number" id="evcc_ladewatt" name="evcc_ladewatt" value="<?= bm_e(bm_eingabe('speichern', 'evcc_ladewatt', (string) (int) $bm_cfg['evcc_ladewatt'])) ?>"<?= bm_markierung('speichern', 'evcc_ladewatt') ?> min="0" max="30000" step="100">
  <span class="sm-hilfe"><?= bm_t('EINST.H_EVCC_LADEWATT') ?></span>
</div>
<div class="sm-warnung"><?= bm_t('EINST.EVCC_VORZEICHEN') ?></div>

<?php /* Energie-1 C1 (Entscheidung Nr. 25): Schreiber-Wache und Fuehrung. Die
       * gespeicherten Werte ueber bm_wache_einstellungen() - eine von Hand
       * verdorbene Datei erzeugt hier keine PHP-Warnung. */
$bm_wd = bm_wache_einstellungen($bm_cfg); ?>
<h2><?= bm_e(bm_t('EINST.H_WACHE')) ?></h2>
<div class="sm-step"><?= bm_t('EINST.WACHE_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="wache_ein" value="1" <?= bm_eingabe('speichern', 'wache_ein', $bm_wd['wache_ein'] === 1 ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'wache_ein') ?>>
    <?= bm_e(bm_t('EINST.L_WACHE_EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('EINST.H_WACHE_EIN') ?></div>
</div>
<div class="sm-feld">
  <label for="wache_fenster_min"><?= bm_e(bm_t('EINST.L_WACHE_FENSTER')) ?></label>
  <input data-role="none" type="number" id="wache_fenster_min" name="wache_fenster_min" value="<?= bm_e(bm_eingabe('speichern', 'wache_fenster_min', (string) $bm_wd['wache_fenster_min'])) ?>"<?= bm_markierung('speichern', 'wache_fenster_min') ?> min="1" max="120">
  <div class="sm-hilfe"><?= bm_t('EINST.H_WACHE_FENSTER') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="wache_lb_melden" value="1" <?= bm_eingabe('speichern', 'wache_lb_melden', $bm_wd['wache_lb_melden'] === 1 ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'wache_lb_melden') ?>>
    <?= bm_e(bm_t('EINST.L_WACHE_LB')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('EINST.H_WACHE_LB') ?></div>
</div>
<div class="sm-feld">
  <label for="fuehrung"><?= bm_e(bm_t('EINST.L_FUEHRUNG')) ?></label>
  <select data-role="none" id="fuehrung" name="fuehrung"<?= bm_markierung('speichern', 'fuehrung') ?>>
<?php $bm_fu = bm_eingabe('speichern', 'fuehrung', $bm_wd['fuehrung']);
foreach (array('beide', 'loxone', 'evcc') as $bm_fo) { ?>
    <option value="<?= $bm_fo ?>"<?= $bm_fu === $bm_fo ? ' selected' : '' ?>><?= bm_e(bm_t('EINST.FUEHRUNG_' . strtoupper($bm_fo))) ?></option>
<?php } ?>
  </select>
  <div class="sm-hilfe"><?= bm_t('EINST.H_FUEHRUNG') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="wache_sperren_ein" value="1" <?= bm_eingabe('speichern', 'wache_sperren_ein', $bm_wd['wache_sperren_ein'] === 1 ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'wache_sperren_ein') ?>>
    <?= bm_e(bm_t('EINST.L_WACHE_SPERREN')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('EINST.H_WACHE_SPERREN') ?></div>
</div>
<div class="sm-feld">
  <label for="wache_erlaubt"><?= bm_e(bm_t('EINST.L_WACHE_ERLAUBT')) ?></label>
  <input data-role="none" type="text" id="wache_erlaubt" name="wache_erlaubt" value="<?= bm_e(bm_eingabe('speichern', 'wache_erlaubt', $bm_wd['wache_erlaubt'])) ?>"<?= bm_markierung('speichern', 'wache_erlaubt') ?> maxlength="512" placeholder="loxone, 192.168.178.10">
  <div class="sm-hilfe"><?= bm_t('EINST.H_WACHE_ERLAUBT') ?></div>
</div>


<?php /* Gruppe 31 (0.9.38, Entwurf 2.6.3, E-E8): Spotpreis-Laden im Plugin - Abnehmer haus/strompreis, Grenze in
       * ENDPREIS. Ab Werk aus. */ ?>
<h2><?= bm_e(bm_t('EINST.H_SPOTLADEN')) ?></h2>
<div class="sm-warnung"><?= bm_t('EINST.SPOTLADEN_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="spotladen_ein" value="1" <?= bm_eingabe('speichern', 'spotladen_ein', !empty($bm_cfg['spotladen_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'spotladen_ein') ?>>
    <?= bm_e(bm_t('EINST.L_SPOTLADEN_EIN')) ?>
  </label>
</div>
<?php foreach (array('spotladen_geraet' => array(1, 99, 1), 'spotladen_grenze_ct' => array(-20, 100, 1),
                     'spotladen_rang' => array(0, 48, 1), 'spotladen_ziel' => array(20, 100, 5),
                     'spotladen_watt' => array(0, 30000, 100)) as $bm_sf => $bm_sg) { ?>
<div class="sm-feld">
  <label for="<?= $bm_sf ?>"><?= bm_e(bm_t('EINST.L_' . strtoupper($bm_sf))) ?></label>
  <input data-role="none" type="number" id="<?= $bm_sf ?>" name="<?= $bm_sf ?>" value="<?= bm_e(bm_eingabe('speichern', $bm_sf, (string) (int) $bm_cfg[$bm_sf])) ?>"<?= bm_markierung('speichern', $bm_sf) ?> min="<?= (int) $bm_sg[0] ?>" max="<?= (int) $bm_sg[1] ?>" step="<?= (int) $bm_sg[2] ?>">
  <div class="sm-hilfe"><?= bm_t('EINST.H_' . strtoupper($bm_sf)) ?></div>
</div>
<?php } ?>

<?php /* Gruppe 31 (Entscheidung 4, E-E19/E-E20): Ausgleichsladen auf 100 % bei hoher Zelldrift. Ab Werk aus. */ ?>
<h2><?= bm_e(bm_t('EINST.H_AUSGLEICH')) ?></h2>
<div class="sm-warnung"><?= bm_t('EINST.AUSGLEICH_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="ausgleich_ein" value="1" <?= bm_eingabe('speichern', 'ausgleich_ein', !empty($bm_cfg['ausgleich_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'ausgleich_ein') ?>>
    <?= bm_e(bm_t('EINST.L_AUSGLEICH_EIN')) ?>
  </label>
</div>
<?php foreach (array('ausgleich_start_mv' => array(20, 500, 5), 'ausgleich_rueck_mv' => array(5, 490, 5),
                     'ausgleich_watt' => array(0, 30000, 100), 'ausgleich_max_min' => array(30, 720, 10),
                     'ausgleich_abstand_tage' => array(1, 60, 1)) as $bm_sf => $bm_sg) { ?>
<div class="sm-feld">
  <label for="<?= $bm_sf ?>"><?= bm_e(bm_t('EINST.L_' . strtoupper($bm_sf))) ?></label>
  <input data-role="none" type="number" id="<?= $bm_sf ?>" name="<?= $bm_sf ?>" value="<?= bm_e(bm_eingabe('speichern', $bm_sf, (string) (int) $bm_cfg[$bm_sf])) ?>"<?= bm_markierung('speichern', $bm_sf) ?> min="<?= (int) $bm_sg[0] ?>" max="<?= (int) $bm_sg[1] ?>" step="<?= (int) $bm_sg[2] ?>">
</div>
<?php } ?>
<div class="sm-hilfe"><?= bm_t('EINST.H_AUSGLEICH_WERTE') ?></div>

<h2><?= bm_e(bm_t('ANSICHTSEITE.H_EINST')) ?></h2>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="ansicht_ein" value="1" <?= bm_eingabe('speichern', 'ansicht_ein', bm_ansicht_an($bm_cfg) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('speichern', 'ansicht_ein') ?>>
    <?= bm_e(bm_t('ANSICHTSEITE.L_EIN')) ?>
  </label>
</div>
<div class="sm-hilfe"><?= bm_t('ANSICHTSEITE.H_EIN') ?></div>

<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= bm_e(bm_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>

<?php /* Gruppe 31 (E2, Entscheidung 1): offene Zwaenge - erkennbar, ob das Plugin sie zuruecknehmen kann, und nach
       * einer Pruefung am Geraet verwerfbar (orange, nur mit Bestaetigungshaken, Regeln/04). Das Plugin schreibt
       * dabei NICHTS an den Speicher. */
list($bm_zauf, $bm_zun) = bm_zwang_aufteilen();
if ($bm_zauf || $bm_zun) { ?>
<h2><?= bm_e(bm_t('EINST.H_VERWERFEN')) ?></h2>
<div class="sm-warnung"><?= bm_t('EINST.VERWERFEN_ERKLAERUNG') ?></div>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.SPEICHER_EINZ')) ?></th><th><?= bm_e(bm_t('ALLG.ZWANG')) ?></th><th><?= bm_e(bm_t('EINST.T_VERWERFEN_LAGE')) ?></th><th>&nbsp;</th></tr>
<?php foreach (array($bm_zauf, $bm_zun) as $bm_zi => $bm_zl) {
    foreach ($bm_zl as $bm_zn => $bm_zs) { ?>
<tr><td><?= bm_e(bm_zwang_namen(array($bm_zn => $bm_zs))) ?></td>
    <td><span class="sm-mono"><?= bm_e((isset($bm_zs['aktion']) ? $bm_zs['aktion'] : '?') . ':' . (int) (isset($bm_zs['watt']) ? $bm_zs['watt'] : 0)) ?></span>
      <?= isset($bm_zs['quelle']) && $bm_zs['quelle'] !== '' ? '(' . bm_e($bm_zs['quelle']) . ')' : '' ?></td>
    <td class="<?= $bm_zi === 0 ? 'sm-an' : 'sm-aus' ?>"><?= bm_e(bm_t($bm_zi === 0 ? 'EINST.VERWERFEN_AUFLOESBAR' : 'EINST.VERWERFEN_UNAUFLOESBAR')) ?></td>
    <td><form action="index.php" method="post">
      <?php echo bm_fmt(); ?>
      <input data-role="none" type="hidden" name="activetab" value="tab-settings">
      <input data-role="none" type="hidden" name="soll_verwerfen" value="<?= (int) $bm_zn ?>">
      <label style="display:inline-flex;align-items:center;gap:6px;margin-right:10px;font-size:0.9em;">
        <input data-role="none" type="checkbox" name="soll_verwerfen_ok" value="1"> <?= bm_e(bm_t('EINST.L_VERWERFEN_OK')) ?>
      </label>
      <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= bm_e(bm_t('EINST.K_VERWERFEN')) ?></button>
    </form></td></tr>
<?php }
} ?>
</table>
<?php } ?>

<?= bm_ansage_form_html(bm_fmt() . '<input data-role="none" type="hidden" name="activetab" value="tab-settings">') ?>
<h2><?= bm_e(bm_t('EINST.H_SICHERUNG')) ?></h2>
<p class="sm-hilfe"><?= bm_t('EINST.SICHERUNG_ERKLAERUNG') ?></p>
<?php /* X-3: dieselbe Pruefung wie das Zurueckspielen; nur Namen, nie Werte. */
$bm_x3 = bm_rueckspiel_altwerte();
if ($bm_x3) { ?>
<div class="sm-warnung"><?= sprintf(bm_e(bm_t('EINST.SICHERUNG_WARNUNG')), bm_e(implode(', ', $bm_x3))) ?></div>
<?php } ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="konfig_export" value="1"><?= bm_e(bm_t('EINST.K_KONFIG_EXPORT')) ?></button>
  </form>
</div>
<form action="index.php" method="post" enctype="multipart/form-data">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-settings">
<div class="sm-feld">
  <label for="konfig_datei"><?= bm_e(bm_t('EINST.L_KONFIG_DATEI')) ?></label>
  <input data-role="none" type="file" id="konfig_datei" name="konfig_datei" accept=".json,application/json">
</div>
<?= sicherung_haken_zeile(bm_sicherung_beschreibung()) ?>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="konfig_import" value="1"><?= bm_e(bm_t('EINST.K_KONFIG_IMPORT')) ?></button>
</div>
</form>

<h2><?= bm_e(bm_t('EINST.H_PROFILE')) ?></h2>
<p class="sm-hilfe"><?= bm_t('EINST.PROFILE_ERKLAERUNG') ?>
<br><span class="sm-mono"><?= bm_e($bm_p['datadir']) ?>/profile/</span></p>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('EINST.T_PROFIL')) ?></th><th><?= bm_e(bm_t('EINST.T_TRANSPORT')) ?></th>
    <th><?= bm_e(bm_t('EINST.T_STAND')) ?></th><th><?= bm_e(bm_t('EINST.T_QUELLE')) ?></th>
    <th style="width:150px;">&nbsp;</th></tr>
<?php foreach ($bm_profile as $bm_pk => $bm_pr) { ?>
<tr>
<td><span class="sm-mono"><?= bm_e($bm_pk) ?></span><br><?= bm_e($bm_pr['name']) ?>
    <?php if (isset($bm_pr['hinweis'])) { ?><div class="sm-hilfe"><?= bm_t($bm_pr['hinweis']) ?></div><?php } ?></td>
<td><span class="sm-mono"><?= bm_e($bm_pr['transport']) ?></span></td>
<td class="<?= $bm_pr['stand'] === 'dokumentiert' ? 'sm-an' : 'sm-aus' ?>">
    <?= bm_e(bm_t('EINST.STAND_' . strtoupper($bm_pr['stand']))) ?><br>
    <span class="sm-hilfe"><?= bm_e($bm_pr['herkunft']) ?></span>
    <?php if (bm_felder_unbestaetigt($bm_pr)) { ?><div class="sm-hilfe"><?= bm_e(sprintf(bm_t('EINST.FELDER_UNBESTAETIGT'), implode(', ', bm_felder_unbestaetigt($bm_pr)))) ?></div><?php } ?>
    <?php if (bm_felder_an_anlage_gemessen($bm_pr)) { /* 0.9.50 */ ?><div class="sm-hilfe"><?= bm_e(sprintf(bm_t('EINST.FELDER_GEMESSEN'), implode(', ', bm_felder_an_anlage_gemessen($bm_pr)))) ?></div><?php } ?></td>
<td class="sm-hilfe"><?= bm_e($bm_pr['quelle']) ?></td>
<td><form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-technik" style="min-width:140px;" type="submit" name="profil_export" value="<?= bm_e($bm_pk) ?>"><?= bm_e(bm_t('EINST.K_PROFIL_EXPORT')) ?></button>
</form></td>
</tr>
<?php } ?>
</table>

<h3><?= bm_e(bm_t('EINST.H_PROFIL_IMPORT')) ?></h3>
<div class="sm-hinweis"><?= bm_t('EINST.PROFIL_IMPORT_ERKLAERUNG') ?></div>
<form action="index.php" method="post" enctype="multipart/form-data">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-settings">
<div class="sm-feld">
  <label for="profil_datei"><?= bm_e(bm_t('EINST.L_PROFIL_DATEI')) ?></label>
  <input data-role="none" type="file" id="profil_datei" name="profil_datei" accept=".json,application/json">
  <div class="sm-hilfe"><?= bm_t('EINST.H_PROFIL_DATEI') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="profil_import" value="1"><?= bm_e(bm_t('EINST.K_PROFIL_IMPORT')) ?></button>
</div>
</form>

</div>

<!-- ================= Reiter: Schaubild ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" id="tab-schaubild">
<h2><?= bm_e(bm_t('SCHAUBILD.REITER')) ?></h2>
<?= schaubild_reiter_html($bm_bild, $bm_bild_felder) ?>
</div>

<!-- ================= Reiter: MQTT ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" id="tab-mqtt">
<?php /* O14 (Durchgang 29.09.2026): EINE Legende oben je Reiter - bis 0.9.29 standen bis zu drei verstreut im Reiter. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?= bm_t('LEGENDE.AKTION') ?></span>
</div>

<h2>MQTT</h2>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="save_mqtt" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="mqtt_ein" value="1" <?= bm_eingabe('mqtt', 'mqtt_ein', !empty($bm_cfg['mqtt_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('mqtt', 'mqtt_ein') ?>>
    <?= bm_e(bm_t('EINST.L_MQTT_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="mqtt_topic"><?= bm_e(bm_t('EINST.L_MQTT_TOPIC')) ?></label>
  <input data-role="none" type="text" id="mqtt_topic" name="mqtt_topic" value="<?= bm_e(bm_eingabe('mqtt', 'mqtt_topic', (string) $bm_cfg['mqtt_topic'])) ?>"<?= bm_markierung('mqtt', 'mqtt_topic') ?> placeholder="batteriebms">
</div>
<?php /* Gruppe 31 (Entscheidung 3, E-E11): Befehle aus Loxone ueber das MQTT-Gateway V2 und die Befehlsbruecke
       * 1.0.1 - im selben Formular (orange). */ ?>
<h3><?= bm_e(bm_t('BEFEHL.H_BEFEHLE')) ?></h3>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="befehle_mqtt_ein" value="1" <?= bm_eingabe('mqtt', 'befehle_mqtt_ein', !empty($bm_cfg['befehle_mqtt_ein']) ? '1' : '0') === '1' ? 'checked' : '' ?><?= bm_markierung('mqtt', 'befehle_mqtt_ein') ?>>
    <?= bm_e(bm_t('BEFEHL.L_ANNEHMEN')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('BEFEHL.H_ANNEHMEN') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= bm_e(bm_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<h2><?= bm_e(bm_t('MQTT.H_ZUSTAND')) ?></h2>
<p class="sm-hilfe"><?= bm_t('MQTT.GATEWAY_ERKLAERUNG') ?></p>
<?php if (!$bm_mqtt['gefunden']) { ?>
<div class="sm-fehler"><?= bm_t('MQTT.NICHT_GEFUNDEN') ?></div>
<?php } elseif (!$bm_mqtt['autostart']) { ?>
<div class="sm-fehler"><?= bm_t('MQTT.AUTOSTART_AUS') ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= bm_t('MQTT.AUTOSTART_EIN') ?></div>
<?php } ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bm_e(bm_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_AUTOSTART')) ?></td><td class="<?= $bm_mqtt['autostart'] ? 'sm-an' : 'sm-aus' ?>"><?= $bm_mqtt['autostart'] ? bm_e(bm_t('ALLG.EIN')) : bm_e(bm_t('ALLG.AUS')) ?></td></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_BROKER')) ?></td><td><span class="sm-mono"><?= bm_e($bm_mqtt['broker']) ?>:<?= bm_e($bm_mqtt['brokerport']) ?></span></td></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_UDP')) ?></td><td><span class="sm-mono"><?= (int) $bm_mqtt['udpport'] ?></span></td></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_LOKAL')) ?></td><td><?= $bm_mqtt['lokal'] ? bm_e(bm_t('ALLG.JA')) : bm_e(bm_t('ALLG.NEIN')) ?></td></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_PLUGIN')) ?></td><td class="<?= !empty($bm_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($bm_cfg['mqtt_ein']) ? bm_e(bm_t('ALLG.EIN')) : bm_e(bm_t('ALLG.AUS')) ?></td></tr>
<tr><td><?= bm_e(bm_t('MQTT.T_SOCKETS')) ?></td><td class="<?= extension_loaded('sockets') ? 'sm-an' : 'sm-aus' ?>"><?= extension_loaded('sockets') ? bm_e(bm_t('ALLG.JA')) : bm_e(bm_t('ALLG.NEIN')) ?></td></tr>
</table>

<h2><?= bm_e(bm_t('MQTT.H_ABO')) ?></h2>
<div class="sm-warnung"><?= bm_abo_text() ?></div>
<div class="sm-step"><?= bm_t('MQTT.ABO_SCHRITTE') ?>
<p><span class="sm-mono"><?= bm_e($bm_cfg['mqtt_topic']) ?>/#</span></p>
</div>

<?php /* Gruppe 31 (Entscheidung 3, E-E2): die V2-Hakenliste - welche Datenpunkte im MQTT-Gateway V2 anzuhaken sind
       * (16 fuer das Musterprojekt, Speicher 1), status/ok und geraet1/ok "Noncached". Kein Knopf. */ ?>
<h2><?= bm_e(bm_t('MQTT.H_V2_HAKEN')) ?></h2>
<p class="sm-hilfe"><?= bm_t('MQTT.V2_ERKLAERUNG') ?></p>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('MQTT.T_NAME')) ?></th><th><?= bm_e(bm_t('MQTT.T_THEMA')) ?></th><th><?= bm_e(bm_t('MQTT.T_NONCACHED')) ?></th></tr>
<?php foreach (bm_mqtt_namenstabelle($bm_cfg) as $bm_ne) {
    if (!$bm_ne['haken']) { continue; } ?>
<tr><td><span class="sm-mono"><?= bm_e($bm_ne['name']) ?></span></td>
    <td><span class="sm-mono"><?= bm_e($bm_ne['voll']) ?></span></td>
    <td><?= $bm_ne['noncached'] ? '<b>' . bm_e(bm_t('ALLG.JA')) . '</b>' : '&ndash;' ?></td></tr>
<?php } ?>
</table>

<h2><?= bm_e(bm_t('MQTT.H_THEMEN')) ?></h2>
<p class="sm-hilfe"><?= bm_t('MQTT.THEMEN_ERKLAERUNG') ?></p>
<div class="sm-hinweis"><?= bm_t('MQTT.TS_HINWEIS') ?></div>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('MQTT.T_THEMA')) ?></th><th><?= bm_e(bm_t('MQTT.T_BEDEUTUNG')) ?></th>
    <th><?= bm_e(bm_t('MQTT.T_RETAINED')) ?></th></tr>
<?php
/* Die Spalte kommt aus derselben Funktion wie der Sendeweg (B45) - sonst
 * stehen hier Zusagen, die der Dienst nicht haelt. Der Hausstandard verlangt
 * ausdruecklich, dass je Thema dabeisteht, ob es retained ist. */
$bm_ret = 0;
foreach (bm_mqtt_themen() as $bm_thema => $bm_schluessel) {
    $bm_r = bm_mqtt_retained($bm_thema);
    if ($bm_r) { $bm_ret++; }
?>
<tr><td><span class="sm-mono"><?= bm_e($bm_cfg['mqtt_topic'] . '/' . $bm_thema) ?></span></td>
    <td><?= bm_t($bm_schluessel) ?></td>
    <td><?= bm_e(bm_t($bm_r ? 'MQTT.RETAINED_JA' : 'MQTT.RETAINED_NEIN')) ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= bm_e(sprintf(bm_t('MQTT.RETAINED_ZAHL'),
    $bm_ret, count(bm_mqtt_themen()))) ?></p>
<p class="sm-hilfe"><?= bm_t('MQTT.PLATZHALTER') ?></p>
</div>

<!-- ================= Reiter: Einbindung in Loxone ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-loxone' ? ' sm-active' : '' ?>" id="tab-loxone">
<?php /* O14 (Durchgang 29.09.2026): EINE Legende oben je Reiter - bis 0.9.29 standen bis zu drei verstreut im Reiter. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= bm_t('LEGENDE.KOPIEREN') ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= bm_t('LEGENDE.TECHNIK') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= bm_t('LEGENDE.AKTION_TOKEN') ?></span>
</div>
<h2><?= bm_e(bm_t('LOX.H_TITEL')) ?></h2>
<p><?= bm_t('LOX.EINLEITUNG') ?></p>
<?php /* O16 (Durchgang 29.09.2026): der erste Schritt ist der Haken im Reiter
       * MQTT - ab Werk aus ('mqtt_ein' => 0). Bis 0.9.29 stand er auf dieser
       * Seite nirgends; am Geraet gemessen sendete ein frisch eingerichtetes
       * Plugin deshalb nichts (06.09.2026). */ ?>
<div class="<?= !empty($bm_cfg['mqtt_ein']) ? 'sm-hinweis' : 'sm-warnung' ?>"><?= bm_t(!empty($bm_cfg['mqtt_ein']) ? 'LOX.MQTT_ERSTER_SCHRITT_EIN' : 'LOX.MQTT_ERSTER_SCHRITT_AUS') ?></div>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S1_TITEL')) ?></b><br><?= bm_t('LOX.S1_TEXT') ?></div>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S2_TITEL')) ?></b><br>
<?= bm_t('LOX.S2_TEXT') ?>
<p><span class="sm-mono"><?= bm_e($bm_cfg['mqtt_topic']) ?>/#</span></p>
<div class="sm-warnung"><?= bm_abo_text() ?></div>
</div>


<?php /* Gruppe 31 (0.9.38, Entscheidung 3, E-E2): Werte ueber das MQTT-Gateway V2 - die Namenstabelle (eine Quelle
       * mit Sendeliste, Hakenliste und Bausteinliste: bm_mqtt_namenstabelle()). */
$bm_nt = bm_mqtt_namenstabelle($bm_cfg); ?>
<div class="sm-step"><b><?= bm_e(bm_t('LOX.W_TITEL')) ?></b><br>
<?= bm_t('LOX.W_TEXT') ?>
<div class="sm-warnung"><?= bm_abo_text() ?></div>
<ul class="sm-hilfe">
<li><?= bm_t('LOX.W_RECHTE') ?></li>
<li><?= bm_t('LOX.W_RECONNECT') ?></li>
<li><?= bm_t('LOX.W_PBAT') ?></li>
</ul>
<div class="sm-breit">
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('MQTT.T_NAME')) ?></th><th><?= bm_e(bm_t('MQTT.T_BAUFORM')) ?></th><th><?= bm_e(bm_t('MQTT.T_BEDEUTUNG')) ?></th>
    <th><?= bm_e(bm_t('MQTT.T_WERTE')) ?></th><th><?= bm_e(bm_t('MQTT.T_OHNE')) ?></th><th><?= bm_e(bm_t('MQTT.T_RETAINED')) ?></th>
    <th><?= bm_e(bm_t('MQTT.T_HAKEN')) ?></th><th><?= bm_e(bm_t('MQTT.T_MP')) ?></th></tr>
<?php foreach ($bm_nt as $bm_ne) { ?>
<tr><td><span class="sm-mono"><?= bm_e($bm_ne['name']) ?></span>
<?php if (!$bm_ne['muster']) { ?>
      <button data-role="none" type="button" class="sm-btn sm-b-lesen sm-kopie" data-kopie="<?= bm_e($bm_ne['name']) ?>"><?= bm_e(bm_t('LOX.K_KOPIEREN')) ?></button>
<?php } ?>
      <?= $bm_ne['alt'] ? '<br><i>' . bm_e(bm_t('MQTT.ALT')) . '</i>' : '' ?><?= $bm_ne['muster'] ? '<br><i>' . bm_e(bm_t('MQTT.MUSTER')) . '</i>' : '' ?></td>
    <td><?= bm_e(bm_t($bm_ne['text'] ? 'MQTT.B_TEXTEINGANG' : 'MQTT.B_EINGANG')) ?></td>
    <td><?= bm_t($bm_ne['bez']) ?></td>
    <td><?= bm_e($bm_ne['bereich']) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_ne['fehlwert']) ?></span></td>
    <td><?= $bm_ne['retain'] ? bm_e(bm_t('ALLG.JA')) : bm_e(bm_t('ALLG.NEIN')) ?></td>
    <td><?= $bm_ne['haken'] ? bm_e(bm_t('ALLG.JA')) . ($bm_ne['noncached'] ? ', Noncached' : '') : '&ndash;' ?></td>
    <td><?= $bm_ne['mp'] !== '' ? bm_e($bm_ne['mp']) : '&ndash;' ?></td></tr>
<?php } ?>
</table>
</div>
</div>

<?php /* Gruppe 31 (Entscheidung 3, E-E11): Befehle ueber die Befehlsbruecke 1.0.1 - die Liste aus bb_liste(). */ ?>
<div class="sm-step"><b><?= bm_e(bm_t('LOX.B_TITEL')) ?></b><br>
<?= bm_t('LOX.B_TEXT') ?>
<?php list($bm_bl, $bm_blf) = bm_bruecke_liste(); ?>
<?php if (!is_array($bm_bl)) { ?>
<div class="sm-fehler"><?= bm_e($bm_blf) ?></div>
<?php } else { ?>
<p class="sm-hilfe"><?= sprintf(bm_t('LOX.B_AUSGANG'), bm_e(preg_replace('/:[0-9]+\z/', '', $bm_host)), (int) ($bm_mqtt['udpport'] ? $bm_mqtt['udpport'] : 11884)) ?></p>
<div class="sm-breit">
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('LOX.T_B_NAME')) ?></th><th><?= bm_e(bm_t('LOX.T_B_WERTE')) ?></th><th><?= bm_e(bm_t('LOX.T_B_LOXONE')) ?></th><th><?= bm_e(bm_t('LOX.T_B_SPERRE')) ?></th></tr>
<?php foreach ($bm_bl['befehle'] as $bm_bb) {
    $bm_lx = $bm_bb['loxone'];
    $bm_bz = isset($bm_lx['je_wert']) ? array_values($bm_lx['je_wert'])
        : array_values(array_filter(array($bm_lx['ein'], $bm_lx['aus']), 'strlen'));
    $bm_bw = $bm_bb['art'] === 'auswahl' ? implode(', ', $bm_bb['werte'])
        : (isset($bm_bb['min']) ? $bm_bb['min'] . ' … ' . $bm_bb['max'] : ($bm_bb['art'] === 'schalter' ? '1 / 0' : '1')); ?>
<tr><td><span class="sm-mono"><?= bm_e($bm_bb['thema']) ?></span><br><?= bm_e(bm_t($bm_bb['kachel'])) ?></td>
    <td><?= bm_e($bm_bw) ?></td>
    <td><span class="sm-mono"><?= implode('<br>', array_map('bm_e', $bm_bz)) ?></span></td>
    <td><?= (int) $bm_bb['sperre_s'] ?> s</td></tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= sprintf(bm_t('LOX.B_QUITTUNG'), bm_e($bm_bl['lebenszeichen'])) ?></p>
<?php } ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <input data-role="none" type="hidden" name="vorlage" value="mqtt">
    <input data-role="none" type="hidden" name="vorlage_geraet" value="1">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit"><?= bm_e(bm_t('LOX.K_VORLAGE_MQTT')) ?></button>
  </form>
</div>
<p class="sm-hilfe"><?= bm_t('LOX.B_VORLAGE') ?></p>
</div>

<?php /* Gruppe 31 (Entscheidung 3, E-E13): Bestehende Anlagen - der HTTP-Lesezweig (endpunkt_ein). Zugeklappt,
       * offen bei endpunkt_ein 1; darin die alten Schritte 3 und 4 (Vorlagen des HTTP-Endpunkts, grau). */ ?>
<details class="sm-alt"<?= !empty($bm_cfg['endpunkt_ein']) ? ' open' : '' ?>>
<summary><b><?= bm_e(bm_t('LOX.H_ENDPUNKT')) ?></b></summary>
<div class="sm-hinweis"><?= bm_t('LOX.ENDPUNKT_NEU_HINWEIS') ?></div>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-loxone">
<input data-role="none" type="hidden" name="endpunkt" value="1">
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="endpunkt_ein" value="1" <?= !empty($bm_cfg['endpunkt_ein']) ? 'checked' : '' ?>>
    <?= bm_e(bm_t('LOX.L_ENDPUNKT_EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= bm_t('LOX.H_ENDPUNKT_EIN') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= bm_e(bm_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<div class="sm-step"><b><?= bm_e(bm_t('LOX.S3_TITEL')) ?></b><br>
<?= bm_t('LOX.S3_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bm_e(bm_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= bm_e(bm_t('LOX.T_ADRESSE')) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=status&amp;geraet=1</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_ZYKLUS')) ?></td><td>60 <?= bm_e(bm_t('ALLG.SEKUNDEN')) ?></td></tr>
<?php /* B19 (04.09.2026): diese drei Adressen beantwortet der Endpunkt
       * seit jeher, sie standen aber in der ganzen Oberflaeche nirgends
       * zum Abschreiben - gezaehlt ueber alle Dateien des Plugins: null
       * Fundstellen. 'summe' ist ausgerechnet die Adresse, die bei
       * mehreren Speichern gebraucht wird. */ ?>
<tr><td><?= bm_e(bm_t('LOX.T_ADR_SUMME')) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=summe</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_ADR_EVCC')) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=evcc&amp;geraet=1</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_ADR_SELFTEST')) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;selftest=1</span></td></tr>
</table>
<div class="sm-warnung"><?= bm_t('LOX.ADRESSE_VORSCHLAG') ?></div>
<?= bm_t('LOX.S3_BEFEHLE') ?>
<?php
/* Nur die Messgroessen zeigen, die DIESER Speicher wirklich liefert.
 *
 * Bis 0.9.6 lief die Schleife ueber bm_status_felder() und zeigte damit alle
 * 21 - auch WARNUNG, LADENMAX und ENTLMAX, die kein eingebautes Profil und
 * kein Codepfad je fuellt. Die Importdatei legte sie als virtuelle Eingaenge
 * an, Loxone traegt dort DefVal 0 ein, und eine 0 sieht aus wie ein Messwert.
 *
 * Tabelle und Importdatei holen die Auswahl jetzt aus derselben Funktion -
 * sonst laufen sie auseinander. */
if (!bm_felder_gemessen(1)) { ?>
<div class="sm-warnung"><?= bm_t('LOX.VORLAGE_UNGEMESSEN') ?></div>
<?php } ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('LOX.T_TITEL')) ?></th><th><?= bm_e(bm_t('LOX.T_BEFEHL')) ?></th>
    <th><?= bm_e(bm_t('LOX.T_EINHEIT')) ?></th><th><?= bm_e(bm_t('LOX.T_GRENZEN')) ?></th>
    <th><?= bm_e(bm_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php
$bm_lg = bm_geraet(1);
$bm_lpr = ($bm_lg !== null) ? bm_profil($bm_lg['profil']) : null;
foreach (bm_felder_geliefert(1) as $bm_feld => $bm_info) { ?>
<tr><td><span class="sm-mono">BMS_1_<?= bm_e($bm_feld) ?></span></td>
    <td><span class="sm-mono"><?= bm_e(bm_check($bm_feld)) ?></span></td>
    <td><?= bm_e($bm_info[0]) ?></td>
    <td><span class="sm-mono"><?= (int) $bm_info[2] ?> &hellip; <?= (int) $bm_info[3] ?></span></td>
    <td><?= bm_t($bm_info[1]) ?><?php if ($bm_lpr !== null && isset($bm_lpr['felder'][$bm_feld]) && bm_feld_stand($bm_lpr, $bm_feld) === 'unbestaetigt') { ?> <span class="sm-aus">(<?= bm_e(bm_t('EINST.STAND_UNBESTAETIGT')) ?>)</span><?php } elseif ($bm_lpr !== null && isset($bm_lpr['felder'][$bm_feld]) && bm_feld_stand($bm_lpr, $bm_feld) === 'gemessen') { /* 0.9.50 */ ?> <span class="sm-hilfe">(<?= bm_e(bm_t('EINST.STAND_GEMESSEN') . (bm_feld_beleg($bm_lpr, $bm_feld) !== '' ? ': ' . bm_feld_beleg($bm_lpr, $bm_feld) : '')) ?>)</span><?php } ?></td></tr>
<?php } ?>
<tr><td><span class="sm-mono">BMS_1_SOLLART</span></td>
    <td><span class="sm-mono"><?= bm_e(bm_check('SOLLART')) ?></span></td>
    <td>&mdash;</td><td><span class="sm-mono">0 &hellip; 4</span></td>
    <td><?= bm_t('BM_FELD.SOLLART') ?></td></tr>
<tr><td><span class="sm-mono">BMS_1_SOLLALTER</span></td>
    <td><span class="sm-mono"><?= bm_e(bm_check('SOLLALTER')) ?></span></td>
    <td>s</td><td><span class="sm-mono">-1 &hellip; 86400</span></td>
    <td><?= bm_t('BM_FELD.SOLLALTER') ?></td></tr>
<?php /* 0.9.48: je Turm vier Felder, nur bei zwei und mehr Tuermen (Einstellung "Anzahl Tuerme"). */
foreach (bm_turm_felder_geraet(1) as $bm_feld => $bm_info) { ?>
<tr><td><span class="sm-mono">BMS_1_<?= bm_e($bm_feld) ?></span></td>
    <td><span class="sm-mono"><?= bm_e(bm_check($bm_feld)) ?></span></td>
    <td><?= bm_e($bm_info[0]) ?></td>
    <td><span class="sm-mono"><?= (int) $bm_info[2] ?> &hellip; <?= (int) $bm_info[3] ?></span></td>
    <td><?= bm_e(sprintf(bm_t($bm_info[1]), (int) $bm_info[4])) ?><?php if (bm_turm_feld_stand($bm_lpr, $bm_info[5]) === 'unbestaetigt') { /* 0.9.50 */ ?> <span class="sm-aus">(<?= bm_e(bm_t('EINST.STAND_UNBESTAETIGT')) ?>)</span><?php } ?></td></tr>
<?php } ?>
</table>
<div class="sm-warnung"><?= bm_t('LOX.S3_STRICH') ?></div>
<?php if (count($bm_werte) > 1) { ?>
<p><b><?= bm_e(bm_t('LOX.MEHRERE')) ?></b></p>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.SPEICHER_EINZ')) ?></th><th><?= bm_e(bm_t('EINST.T_NAME')) ?></th><th><?= bm_e(bm_t('LOX.T_ADRESSE')) ?></th></tr>
<?php foreach ($bm_werte as $bm_nr => $bm_w) { ?>
<tr><td><?= bm_e($bm_nr) ?></td><td><?= bm_e($bm_w['name']) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=status&amp;geraet=<?= bm_e($bm_nr) ?></span></td></tr>
<?php } ?>
</table>
<?php } ?>
<div class="sm-warnung"><?= bm_t('LOX.IMPORT_WARNUNG') ?></div>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-loxone">
<div class="sm-feld">
  <label for="vorlage_geraet"><?= bm_e(bm_t('LOX.L_VORLAGE_GERAET')) ?></label>
  <input data-role="none" type="number" id="vorlage_geraet" name="vorlage_geraet" value="1" min="1" max="6">
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="vorlage" value="ein"><?= bm_e(bm_t('LOX.K_VORLAGE_EIN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="vorlage" value="aus"><?= bm_e(bm_t('LOX.K_VORLAGE_AUS')) ?></button>
</div>
</form>
</div>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S4_TITEL')) ?></b><br>
<?= bm_t('LOX.S4_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bm_e(bm_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_ADRESSE')) ?></td><td><span class="sm-mono">http://<?= bm_e($bm_host) ?></span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_LADEN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=laden&amp;geraet=1&amp;watt=&lt;v.0&gt;&amp;von=loxone</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_ENTLADEN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=entladen&amp;geraet=1&amp;watt=&lt;v.0&gt;&amp;von=loxone</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_AUTOMATIK')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=automatik&amp;geraet=1&amp;von=loxone</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_LEBEN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=lebenszeichen&amp;geraet=1&amp;von=loxone</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_SPERREN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=sperren&amp;geraet=1&amp;von=loxone</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_ABRUF')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=abruf</span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_VA_MODUS')) ?></td>
    <td><span class="sm-mono">/plugins/<?= bm_e($bm_p['plugin']) ?>/index.php?token=<?= bm_e($bm_token) ?>&amp;aktion=batteriemodus&amp;modus=&lt;v.0&gt;&amp;geraet=1&amp;von=evcc</span></td></tr>
</table>
<div class="sm-warnung"><?= bm_t('LOX.S4_WARNUNG') ?></div>
<?php /* Energie-1 C1: woran die Schreiber-Wache den Miniserver erkennt. */ ?>
<div class="sm-hinweis"><?= bm_t('LOX.VON_HINWEIS') ?></div>
</div>
</details>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S5_TITEL')) ?></b><br>
<?= bm_t('LOX.S5_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bm_e(bm_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= bm_e(bm_t('LOX.T_TOKEN')) ?></td><td><span class="sm-mono"><?= bm_e($bm_token) ?></span></td></tr>
<tr><td><?= bm_e(bm_t('LOX.T_TOTMANN')) ?></td><td><?= (int) $bm_cfg['totmann'] ?> <?= bm_e(bm_t('ALLG.SEKUNDEN')) ?></td></tr>
</table>
<?= bm_t('LOX.S5_TEXT2') ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="token_neu" value="1"><?= bm_e(bm_t('LOX.K_TOKEN_NEU')) ?></button>
  </form>
</div>
</div>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S6_TITEL')) ?></b><br><?= bm_t('LOX.S6_TEXT') ?></div>

<?php
/**
 * Die Baustein-Listen. Pflicht im Hausstandard.
 *
 * Welle Bild 9 VOLL (0.9.36, Hausherr 11.10.2026: "Vollausstattung ... ein absoluter Laie"):
 * zwei Seiten aus dem LoxBerry-Plugins Musterprojekt, dort in Loxone Config gebaut und mit
 * leitungen_setzen.py verbunden (Musterprojekt/baustein_listen.txt, Abschnitte "BatterieBMS"
 * und "BatterieBMS Spotpreis-Laden"). Eine Zeile = ein Baustein; keine Leitung ueber die
 * Seitengrenze - was beide Seiten brauchen, steht auf beiden (BMS_1_OK, BMS_1_SOC).
 *
 * Speicher 1 wie die Vorlagen-Knoepfe ab Werk. Namen der Vorlagen-Bausteine und Vorlagentitel
 * aus DERSELBEN Quelle wie die Importdateien (bm_vorlage_eingang_titel(), bm_vorlage_titel(),
 * VORLAGE.VQ_*_T); die Logiknamen stehen fest hier, in beiden Sprachen gleich wie im
 * Musterprojekt. Jede Zelle ist fertiges HTML. Zeile: array(Nr, Typ, Name, array('text' =>
 * Parameter), Eingaenge) - bm_test.php liest Spalte 4 auf Suchtexte ohne Trennzeichen.
 *
 * Bis 0.9.35 stand hier EINE Liste (38 Zeilen bis #36, Ueberwachung und Spotpreis-Laden mit Merker,
 * Analogspeicher und Flanke) samt bm_baustein_befehl() und der Erlaeuterung zu Schritt 7 (Sprachdatei).
 */
function bm_bl_zeile($nr, $typ, $name, $param, $ein)
{
    return array($nr, $typ, $name, array('text' => $param), $ein);
}

/** Gruppe 31 (0.9.38, Entwurf Abschnitt 9): je Tabellenzeile EIN Sprachschluessel BAUSTEIN.Z<seite>_<nn> =
 *  "Typ | Name | Parameter | Eingaenge" - wortgleich mit Musterprojekt/baustein_listen.txt (Bauart Anker SOLIX
 *  0.9.32). Virtuelle Eingaenge mit Gateway-Namen (MQTT-Gateway V2, batteriebms_geraet1_soc ...), die drei Befehle
 *  am Ausgang "LoxBerry MQTT-Gateway" (Befehlsbruecke 1.0.1), die Lebenszeichen-Validierung (#40-#43) und die
 *  Absicherung gegen -1/-999 (#44-#47). Bis 0.9.37 standen hier Vorlagen-Eingaenge des HTTP-Endpunkts (BMS_1_OK
 *  ...) und der Ausgang mit Aktionstoken. Jede Zelle wird maskiert ausgegeben; ein anderes Praefix als
 *  "batteriebms" aendert die Gateway-Namen mit (bm_bs_name()). */
function bm_bs_zeilen($seite, $anzahl)
{
    $praefix = bm_mqtt_thema_saeubern((string) bm_config()['mqtt_topic']);
    $aus = array();
    for ($i = 1; $i <= $anzahl; $i++) {
        $t = explode(' | ', bm_t(sprintf('BAUSTEIN.Z%d_%02d', $seite, $i)));
        while (count($t) < 4) {
            $t[] = '';
        }
        $name = bm_bs_name($t[1], $praefix);
        $aus[] = bm_bl_zeile($i, bm_e($t[0]), $name, bm_e($t[2]), bm_e($t[3]));
    }
    return $aus;
}

/** Namenszelle: ein Gateway-Name der Linie in Festbreite, beim eigenen Praefix umgeschrieben. */
function bm_bs_name($name, $praefix)
{
    if (strpos($name, 'batteriebms_') === 0) {
        if ($praefix !== '' && $praefix !== 'batteriebms') {
            $name = bm_gateway_name($praefix, substr($name, 12));
        }
        return '<span class="sm-mono">' . bm_e($name) . '</span>';
    }
    if (strpos($name, 'spot_awattar_') === 0) {
        return '<span class="sm-mono">' . bm_e($name) . '</span>';
    }
    return bm_e($name);
}

/** Abschnitt "Werte und Meldungen" = Musterprojekt-Seite "BatterieBMS" (47 Zeilen). */
function bm_bausteine()
{
    return bm_bs_zeilen(1, 47);
}

/** Abschnitt "Laden nach Spotpreis" = Musterprojekt-Seite "BatterieBMS Spotpreis-Laden" (19 Zeilen). */
function bm_bausteine_spot()
{
    return bm_bs_zeilen(2, 19);
}

/** Kasten "So uebernehmen Sie diese Seite" und Hinweise je Abschnitt - fertiges HTML je Punkt. */
function bm_bl_texte($art)
{
    $annehmen = bm_t('BEFEHL.L_ANNEHMEN');
    $haken = bm_t('EINST.L_STEUERUNG_EIN');
    $spalte = bm_t('EINST.T_SCHREIBEN');
    switch ($art) {
        case 'schritte_werte':
            $t = array(
                bm_t('LOX.BL_W1'),
                bm_t('LOX.BL_W2'),
                bm_t('LOX.BL_W3'),
                bm_t('LOX.BL_W4'),
                bm_t('LOX.BL_W5'),
                sprintf(bm_t('LOX.BL_W6'), $annehmen, $haken, $spalte),
            );
            break;
        case 'hinweise_werte':
            $t = array(
                bm_t('LOX.BL_HW1'),
                bm_t('LOX.BL_HW2'),
                bm_t('LOX.BL_HW3'),
                bm_t('LOX.BL_HW4'),
                bm_t('LOX.BL_HW5'),
                bm_t('LOX.BL_HW6'),
                bm_t('LOX.BL_HW7'),
                bm_t('LOX.BL_HW8'),
                bm_t('LOX.BL_HW9'),
            );
            break;
        case 'schritte_spot':
            $t = array(
                bm_t('LOX.BL_S1'),
                bm_t('LOX.BL_S2'),
                bm_t('LOX.BL_S3'),
                bm_t('LOX.BL_S4'),
                bm_t('LOX.BL_S5'),
                bm_t('LOX.BL_S6'),
                sprintf(bm_t('LOX.BL_S7'), $annehmen, $haken, $spalte),
            );
            break;
        default:
            $t = array(
                bm_t('LOX.BL_HS1'),
                bm_t('LOX.BL_HS2'),
                bm_t('LOX.BL_HS3'),
                bm_t('LOX.BL_HS4'),
                bm_t('LOX.BL_HS5'),
                bm_t('LOX.BL_HS6'),
                bm_t('LOX.BL_HS7'),
                bm_t('LOX.BL_HS8'),
            );
    }
    return array_map('bm_e', $t);
}

$bm_bl_abschnitte = array(
    array('h' => 'LOX.BL_WERTE', 'seite' => 'BatterieBMS', 'bild' => 'einbindung_loxone_werte.png',
          'zeilen' => bm_bausteine(), 'schritte' => bm_bl_texte('schritte_werte'),
          'hinweise' => bm_bl_texte('hinweise_werte')),
    array('h' => 'LOX.BL_SPOT', 'seite' => 'BatterieBMS Spotpreis-Laden', 'bild' => 'einbindung_loxone_steuerung.png',
          'zeilen' => bm_bausteine_spot(), 'schritte' => bm_bl_texte('schritte_spot'),
          'hinweise' => bm_bl_texte('hinweise_spot')),
);
?>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S7_TITEL')) ?></b><br>
<?= bm_t('LOX.S7_TEXT') ?>
<?php foreach ($bm_bl_abschnitte as $bm_a) { ?>
<h3><?= bm_e(bm_t($bm_a['h'])) ?></h3>
<div class="sm-hinweis"><b><?= bm_e(bm_t('LOX.BL_SO_TITEL')) ?></b>
<ol>
<?php foreach ($bm_a['schritte'] as $bm_x) { ?><li><?= $bm_x ?></li>
<?php } ?>
</ol></div>
<div class="sm-breit">
<table class="sm-tbl">
<tr><th>#</th><th><?= bm_e(bm_t('LOX.T_BAUSTEIN')) ?></th><th><?= bm_e(bm_t('LOX.T_NAMENSVORSCHLAG')) ?></th>
    <th><?= bm_e(bm_t('LOX.T_PARAMETER')) ?></th><th><?= bm_e(bm_t('LOX.T_EINGAENGE')) ?></th></tr>
<?php foreach ($bm_a['zeilen'] as $bm_b) { ?>
<tr><td><?= bm_e((string) $bm_b[0]) ?></td><td><?= $bm_b[1] ?></td><td><?= $bm_b[2] ?></td>
    <td><?= $bm_b[3]['text'] ?></td><td><?= $bm_b[4] ?></td></tr>
<?php } ?>
</table>
</div>
<div class="sm-hinweis"><b><?= bm_e(bm_t('LOX.BL_HINWEISE')) ?></b>
<ul>
<?php foreach ($bm_a['hinweise'] as $bm_x) { ?><li><?= $bm_x ?></li>
<?php } ?>
</ul></div>
<figure class="sm-bild">
<img src="<?= bm_e($bm_a['bild']) ?>" alt="<?= bm_e(sprintf(bm_t('LOX.BILD_ALT'), $bm_a['seite'])) ?>" loading="lazy">
<figcaption><?= bm_e(sprintf(bm_t('LOX.BILD_UNTERSCHRIFT'), $bm_a['seite'])) ?></figcaption>
</figure>
<p class="sm-hilfe"><?= bm_t('LOX.MUSTERPROJEKT') ?></p>
<?php } ?>
</div>

<div class="sm-step"><b><?= bm_e(bm_t('LOX.S8_TITEL')) ?></b><br>
<?= bm_t('LOX.S8_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('LOX.T_PRUEFUNG')) ?></th><th><?= bm_e(bm_t('LOX.T_ERWARTUNG')) ?></th></tr>
<tr><td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=status</span></td>
    <td><span class="sm-mono">BMS;SOC=...;SOH=...;OK=1</span></td></tr>
<tr><td><span class="sm-mono"><?= bm_e($bm_basis) ?>?aktion=status</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=TOKEN</span> (HTTP 403)</td></tr>
<tr><td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=quatsch</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=UNBEKANNTE_AKTION</span> (HTTP 400)</td></tr>
<tr><td><span class="sm-mono"><?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=laden&amp;watt=abc</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=PARAMETER</span> (HTTP 400)</td></tr>
</table>
</div>

<div class="sm-step" id="bm-ansichtseite"><b><?= bm_e(bm_t('ANSICHTSEITE.S_TITEL')) ?></b><br>
<?php if (!bm_ansicht_an($bm_cfg)) { ?>
<div class="sm-warnung"><?= bm_t('ANSICHTSEITE.S_AUS') ?></div>
<?php } ?>
<?php if (!bm_token_gueltig($bm_ansicht_token)) { ?>
<div class="sm-warnung"><?= bm_t('ANSICHTSEITE.S_KEIN_TOKEN') ?></div>
<?php } ?>
<?= bm_t('ANSICHTSEITE.S_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bm_e(bm_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= bm_e(bm_t('ANSICHTSEITE.T_ADRESSE')) ?></td><td><span class="sm-mono"><?= bm_e($bm_ansicht_basis) ?>?token=<?= bm_e($bm_ansicht_token) ?></span></td></tr>
<tr><td><?= bm_e(bm_t('ANSICHTSEITE.T_BEISPIEL')) ?></td><td><span class="sm-mono"><?= bm_e($bm_ansicht_basis) ?>?token=<?= bm_e($bm_ansicht_token) ?>&amp;nr=1&amp;zeitraum=24h</span></td></tr>
<tr><td><?= bm_e(bm_t('ANSICHTSEITE.T_OHNE_AKT')) ?></td><td><span class="sm-mono"><?= bm_e($bm_ansicht_basis) ?>?token=<?= bm_e($bm_ansicht_token) ?>&amp;aktualisieren=0</span></td></tr>
<tr><td><?= bm_e(bm_t('ANSICHTSEITE.T_TOKEN')) ?></td><td><span class="sm-mono"><?= bm_e($bm_ansicht_token) ?></span></td></tr>
</table>
<?= bm_t('ANSICHTSEITE.S_PARAMETER') ?>
<?= bm_t('ANSICHTSEITE.S_BAUSTEIN') ?>
<?= bm_t('ANSICHTSEITE.S_TOKEN_NEU') ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansicht_token_neu" value="1"><?= bm_e(bm_t('ANSICHTSEITE.K_TOKEN_NEU')) ?></button>
  </form>
</div>
</div>
</div>

<!-- ================= Reiter: Test ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-test' ? ' sm-active' : '' ?>" id="tab-test">
<?php /* O14 (Durchgang 29.09.2026): EINE Legende oben je Reiter - bis 0.9.29 standen bis zu drei verstreut im Reiter. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= bm_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= bm_t('LEGENDE.TECHNIK') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= bm_t('LEGENDE.AKTION') ?></span>
<span><i class="sm-punkt sm-b-gefahr"></i> <?= bm_t('LEGENDE.GEFAHR') ?></span>
</div>
<h2><?= bm_e(bm_t('TEST.H_SELBSTPRUEFUNG')) ?></h2>
<p class="sm-hilfe"><?= bm_t('TEST.EINLEITUNG') ?></p>
<table class="sm-tbl">
<tr><th style="width:36px;">&nbsp;</th><th><?= bm_e(bm_t('TEST.T_FRAGE')) ?></th><th><?= bm_e(bm_t('TEST.T_BEFUND')) ?></th></tr>
<?php foreach (bm_pruefungen() as $bm_z) { ?>
<tr><td style="text-align:center;"><?php
    if ($bm_z['stand'] === 1) { echo '<span class="sm-an">&#10004;</span>'; }
    elseif ($bm_z['stand'] === 0) { echo '<span class="sm-aus">&#10008;</span>'; }
    else { echo '<span style="color:#888;">&#9679;</span>'; }
?></td><td><?= $bm_z['frage'] ?></td><td><?= $bm_z['antwort'] ?></td></tr>
<?php } ?>
</table>

<?php /* Energie-1 C1 (Entscheidung Nr. 25): die Schreiber der letzten 24 Stunden
       * (bm_wache_uebersicht() in bm_test.php; Einstellungen frisch aus der Datei). */
$bm_wue = bm_wache_uebersicht(); ?>
<h3><?= bm_e(bm_t('TEST.H_WACHE_TABELLE')) ?></h3>
<p class="sm-hilfe"><?= bm_t('TEST.WACHE_TABELLE_HINWEIS') ?></p>
<?php if (!$bm_wue) { ?>
<p class="sm-hilfe"><?= bm_e(bm_t('TEST.WACHE_TABELLE_LEER')) ?></p>
<?php } else { ?>
<div class="sm-breit"><table class="sm-tbl">
<tr><th><?= bm_e(bm_t('ALLG.SPEICHER_EINZ')) ?></th><th><?= bm_e(bm_t('TEST.T_W_KENNUNG')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_W_ABSENDER')) ?></th><th><?= bm_e(bm_t('TEST.T_W_ROLLE')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_W_ART')) ?></th><th><?= bm_e(bm_t('TEST.T_W_ZUERST')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_W_ZULETZT')) ?></th><th><?= bm_e(bm_t('TEST.T_W_ANZAHL')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_W_ABGEWIESEN')) ?></th><th><?= bm_e(bm_t('TEST.T_W_FENSTER')) ?></th></tr>
<?php foreach ($bm_wue as $bm_wr) { ?>
<tr><td><?= (int) $bm_wr['nr'] ?> <?= bm_e($bm_wr['name']) ?></td>
    <td><span class="sm-mono"><?= $bm_wr['von'] !== '' ? bm_e($bm_wr['von']) : bm_e(bm_t('TEST.W_OHNE_KENNUNG')) ?></span></td>
    <td><span class="sm-mono"><?= bm_e($bm_wr['ip'] !== '' ? $bm_wr['ip'] : '?') ?></span></td>
    <td><?= bm_e(bm_wache_rolle_t($bm_wr['rolle'])) ?></td>
    <td><span class="sm-mono"><?= bm_e($bm_wr['art']) ?></span></td>
    <td><?= bm_e(date('d.m. H:i:s', $bm_wr['erst'])) ?></td>
    <td><?= bm_e(date('d.m. H:i:s', $bm_wr['zuletzt'])) ?></td>
    <td><?= (int) $bm_wr['n'] ?></td><td><?= (int) $bm_wr['abgewiesen'] ?></td>
    <td><?= bm_e(bm_t($bm_wr['fenster'] ? 'ALLG.JA' : 'ALLG.NEIN')) ?></td></tr>
<?php } ?>
</table></div>
<?php } ?>

<?php /* 0.9.59 (Issue #6): Speicheransicht, bm_ansicht.php. */
list($bm_az, $bm_az_hinweis) = bm_ansicht_zeitraum(isset($_GET['zeitraum']) ? $_GET['zeitraum'] : null,
    (int) $bm_cfg['verlauf_tage']); ?>
<h2 id="bm-ansicht"><?= bm_e(bm_t('ANSICHT.H_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bm_e(bm_t('ANSICHT.EINLEITUNG')) ?></p>
<?php if ($bm_az_hinweis !== '') { ?>
<div class="sm-warnung"><?= bm_e($bm_az_hinweis) ?></div>
<?php } ?>
<?php if (!$bm_werte) { ?>
<p class="sm-hilfe"><?= bm_e(bm_t('ANSICHT.KEIN_ABBILD')) ?></p>
<?php } ?>
<?php foreach ($bm_werte as $bm_nr => $bm_w) {
    echo bm_ansicht_html((int) $bm_nr, is_array($bm_w) ? $bm_w : array(), $bm_cfg, $bm_az);
} ?>

<?php foreach ($bm_werte as $bm_nr => $bm_w) {
    if (empty($bm_w['module'])) { continue; } ?>
<h3><?= bm_e(bm_t('TEST.H_ZELLEN')) ?>: <?= bm_e($bm_w['name']) ?></h3>
<?php /* 0.9.48 (Issue #1/#4): je Turm Module von-bis, Ladezustand, Gesundheitszustand und Zelldrift. */
if (!empty($bm_w['tuerme']) && is_array($bm_w['tuerme'])) { ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('TEST.T_TURM')) ?></th><th><?= bm_e(bm_t('TEST.T_TURM_MODULE')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_TURM_SOC')) ?></th><th><?= bm_e(bm_t('TEST.T_TURM_SOH')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_UZDIFF')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_TURM_EGELADEN')) ?></th><th><?= bm_e(bm_t('TEST.T_TURM_EENTLADEN')) ?></th></tr>
<?php foreach ($bm_w['tuerme'] as $bm_tn => $bm_td) { ?>
<tr><td><?= (int) $bm_tn ?></td>
    <td><?= isset($bm_td['von'], $bm_td['bis']) && (int) $bm_td['bis'] >= (int) $bm_td['von'] ? (int) $bm_td['von'] . '&ndash;' . (int) $bm_td['bis'] : '&ndash;' ?></td>
    <td><?= isset($bm_td['soc']) && $bm_td['soc'] !== null ? bm_e($bm_td['soc']) . ' %' : '&ndash;' ?></td>
    <td><?= isset($bm_td['soh']) && $bm_td['soh'] !== null ? bm_e($bm_td['soh']) . ' %' : '&ndash;' ?></td>
    <td><?= isset($bm_td['uzdiff']) && $bm_td['uzdiff'] !== null ? bm_e($bm_td['uzdiff']) . ' mV' : '&ndash;' ?></td>
    <td><?= isset($bm_td['egeladen']) && $bm_td['egeladen'] !== null ? bm_e($bm_td['egeladen']) . ' kWh' : '&ndash;' ?></td>
    <td><?= isset($bm_td['eentladen']) && $bm_td['eentladen'] !== null ? bm_e($bm_td['eentladen']) . ' kWh' : '&ndash;' ?></td></tr>
<?php } ?>
</table>
<?php } ?>
<table class="sm-tbl">
<tr><th><?= bm_e(bm_t('TEST.T_MODUL')) ?></th><th><?= bm_e(bm_t('TEST.T_UZMAX')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_UZMIN')) ?></th><th><?= bm_e(bm_t('TEST.T_UZDIFF')) ?></th>
    <th><?= bm_e(bm_t('TEST.T_TMAX')) ?></th><th><?= bm_e(bm_t('TEST.T_ZELLZAHL')) ?></th></tr>
<?php foreach ($bm_w['module'] as $bm_m => $bm_md) { ?>
<tr><td><?= (int) $bm_m ?></td>
    <td><?= isset($bm_md['uzmax']) ? bm_e($bm_md['uzmax']) . ' mV' : '&ndash;' ?></td>
    <td><?= isset($bm_md['uzmin']) ? bm_e($bm_md['uzmin']) . ' mV' : '&ndash;' ?></td>
    <td><?= isset($bm_md['uzdiff']) ? bm_e($bm_md['uzdiff']) . ' mV' : '&ndash;' ?></td>
    <td><?= isset($bm_md['tmax']) && $bm_md['tmax'] !== null ? bm_e($bm_md['tmax']) . ' &deg;C' : '&ndash;' ?></td>
    <td><?= isset($bm_md['zellen']) ? count($bm_md['zellen']) : 0 ?></td></tr>
<?php } ?>
</table>
<?php foreach ($bm_w['module'] as $bm_m => $bm_md) {
    if (empty($bm_md['zellen'])) { continue; } ?>
<div class="sm-hilfe"><?= sprintf(bm_e(bm_t('TEST.MODUL_BILD')), (int) $bm_m) ?></div>
<?= bm_zellen_svg($bm_md['zellen']) ?>
<?php } ?>
<div class="sm-hilfe"><?= bm_t('TEST.ZELLEN_HILFE') ?></div>
<?php } ?>


<h3><?= bm_e(bm_t('TEST.H_LESEN')) ?></h3>
<?php /* Gruppe 31 (E-E13): die Lesezweig-Knoepfe nur, wenn der Lesezweig angenommen wird. */ ?>
<?php if (empty($bm_cfg['endpunkt_ein'])) { ?>
<p class="sm-hilfe"><?= bm_t('TEST.LESEZWEIG_AUS') ?></p>
<?php } else { ?>
<div class="sm-knopfreihe">
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=status&amp;geraet=1" target="_blank"><?= bm_e(bm_t('TEST.K_STATUS')) ?></a>
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=zellen&amp;geraet=1" target="_blank"><?= bm_e(bm_t('TEST.K_ZELLEN')) ?></a>
  <a data-role="none" class="sm-btn sm-b-lesen" href="<?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=liste" target="_blank"><?= bm_e(bm_t('TEST.K_LISTE')) ?></a>
</div>
<?php } ?>

<h3><?= bm_e(bm_t('TEST.H_TECHNIK')) ?></h3>
<p class="sm-hilfe"><?= bm_t('TEST.TECHNIK_ERKLAERUNG') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="selbsttest" value="1"><?= bm_e(bm_t('TEST.K_SELBSTTEST')) ?></button>
  </form>
<?php if (!empty($bm_cfg['endpunkt_ein'])) { ?>
  <a data-role="none" class="sm-btn sm-b-technik" href="<?= bm_e($bm_basis) ?>?token=<?= bm_e($bm_token) ?>&amp;aktion=roh" target="_blank"><?= bm_e(bm_t('TEST.K_ROH_ABBILD')) ?></a>
<?php } ?>
</div>

<h3><?= bm_e(bm_t('TEST.H_REGISTER')) ?></h3>
<div class="sm-hinweis"><?= bm_t('TEST.REGISTER_ERKLAERUNG') ?></div>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-test">
<div class="sm-feld">
  <label for="roh_geraet"><?= bm_e(bm_t('TEST.L_GERAET')) ?></label>
  <input data-role="none" type="number" id="roh_geraet" name="test_geraet" value="1" min="1" max="6">
</div>
<div class="sm-feld">
  <label for="roh_start"><?= bm_e(bm_t('TEST.L_START')) ?></label>
  <input data-role="none" type="text" id="roh_start" name="roh_start" value="0x0500" size="8">
  <div class="sm-hilfe"><?= bm_t('TEST.H_START') ?></div>
</div>
<div class="sm-feld">
  <label for="roh_anzahl"><?= bm_e(bm_t('TEST.L_ANZAHL')) ?></label>
  <input data-role="none" type="number" id="roh_anzahl" name="roh_anzahl" value="16" min="1" max="64">
</div>
<div class="sm-feld">
  <label for="roh_fc"><?= bm_e(bm_t('TEST.L_FC')) ?></label>
  <select data-role="none" id="roh_fc" name="roh_fc">
    <option value="3">3 &ndash; <?= bm_e(bm_t('TEST.FC3')) ?></option>
    <option value="4">4 &ndash; <?= bm_e(bm_t('TEST.FC4')) ?></option>
  </select>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="test" value="roh"><?= bm_e(bm_t('TEST.K_REGISTER')) ?></button>
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="test" value="abruf"><?= bm_e(bm_t('TEST.K_ABRUF')) ?></button>
</div>
</form>
<?php if ($bm_testausgabe !== '') { ?>
<div class="sm-pre"><?= bm_e($bm_testausgabe) ?></div>
<?php } ?>

<h3><?= bm_e(bm_t('TEST.H_TROCKEN')) ?></h3>
<div class="sm-hinweis"><?= bm_t('TEST.TROCKEN_ERKLAERUNG') ?></div>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-test">
<div class="sm-feld">
  <label for="tl_geraet"><?= bm_e(bm_t('TEST.L_GERAET')) ?></label>
  <input data-role="none" type="number" id="tl_geraet" name="test_geraet" value="<?= bm_e(bm_eingabe('trocken', 'test_geraet', '1')) ?>"<?= bm_markierung('trocken', 'test_geraet') ?> min="1" max="6">
</div>
<div class="sm-feld">
  <label for="tl_watt"><?= bm_e(bm_t('TEST.L_WATT')) ?></label>
  <input data-role="none" type="number" id="tl_watt" name="test_watt" value="<?= bm_e(bm_eingabe('trocken', 'test_watt', '500')) ?>"<?= bm_markierung('trocken', 'test_watt') ?> min="0" max="30000">
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="trockenlauf" value="laden"><?= bm_e(bm_t('TEST.K_TROCKEN_LADEN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="trockenlauf" value="entladen"><?= bm_e(bm_t('TEST.K_TROCKEN_ENTLADEN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="trockenlauf" value="sperren"><?= bm_e(bm_t('TEST.K_TROCKEN_SPERREN')) ?></button>
</div>
</form>

<h3><?= bm_e(bm_t('TEST.H_MITSCHNITT')) ?></h3>
<div class="sm-hinweis"><?= bm_t('TEST.MITSCHNITT_ERKLAERUNG') ?></div>
<?php $bm_mrest = bm_mitschnitt_laeuft($bm_cfg); ?>
<?php if ($bm_mrest > 0) { ?>
<div class="sm-warnung"><?= sprintf(bm_e(bm_t('TEST.MITSCHNITT_LAEUFT')), (int) $bm_mrest) ?></div>
<?php } ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="ein"><?= bm_e(bm_t('TEST.K_MITSCHNITT_EIN')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="aus"><?= bm_e(bm_t('TEST.K_MITSCHNITT_AUS')) ?></button>
  </form>
</div>
<?php
$bm_mdatei = bm_mitschnitt_datei();
if (is_file($bm_mdatei)) {
    // Gruppe 31 (B4d): die letzten 64 KiB, nicht die ganze Datei.
    $bm_mz = array_slice(array_reverse(bm_datei_ende($bm_mdatei, 65536)), 0, 60);
    if ($bm_mz) { ?>
<div class="sm-log"><?= bm_e(implode("\n", $bm_mz)) ?></div>
<?php }
} ?>

<h3><?= bm_e(bm_t('TEST.H_SCHALTEN')) ?></h3>
<div class="sm-warnung"><?= bm_t('TEST.SCHALTEN_WARNUNG') ?></div>
<?php if (empty($bm_cfg['steuerung_ein'])) { ?>
<div class="sm-hinweis"><?= bm_t('TEST.SCHALTEN_GESPERRT') ?></div>
<?php } ?>
<?php /* 0.9.43 (BM-1) */ if (bm_geraete_steuern_gesperrt()) { ?>
<div class="sm-warnung"><?= bm_e(sprintf(bm_t('EINST.STEUERUNG_GESPERRT'), implode(', ', bm_geraete_steuern_gesperrt()))) ?></div>
<?php } ?>
<form action="index.php" method="post">
  <?php echo bm_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-test">
<div class="sm-feld">
  <label for="test_geraet"><?= bm_e(bm_t('TEST.L_GERAET')) ?></label>
  <input data-role="none" type="number" id="test_geraet" name="test_geraet" value="1" min="1" max="6">
</div>
<div class="sm-feld">
  <label for="test_watt"><?= bm_e(bm_t('TEST.L_WATT')) ?></label>
  <input data-role="none" type="number" id="test_watt" name="test_watt" value="200" min="0" max="30000">
  <div class="sm-hilfe"><?= bm_t('TEST.H_WATT') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="laden"><?= bm_e(bm_t('TEST.K_LADEN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="entladen"><?= bm_e(bm_t('TEST.K_ENTLADEN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="automatik"><?= bm_e(bm_t('TEST.K_AUTOMATIK')) ?></button>
</div>
</form>

<h3><?= bm_e(bm_t('TEST.H_ZWANG_AUFHEBEN')) ?></h3>
<div class="sm-warnung"><?= bm_t('TEST.ZWANG_ERKLAERUNG') ?></div>
<?php $bm_zoffen = bm_zwang_offen(); ?>
<p class="sm-hilfe"><?= $bm_zoffen ? sprintf(bm_e(bm_t('TEST.ZWANG_OFFEN_JETZT')), bm_e(bm_zwang_namen($bm_zoffen)))
    : bm_e(bm_t('TEST.ZWANG_KEINER')) ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:10px;font-size:0.9em;">
      <input data-role="none" type="checkbox" name="zwang_aufheben_ok" value="1"> <?= bm_e(bm_t('TEST.L_ZWANG_HAKEN')) ?>
    </label>
    <button data-role="none" class="sm-btn sm-b-gefahr" type="submit" name="zwang_aufheben" value="1"><?= bm_e(bm_t('TEST.K_ZWANG_AUFHEBEN')) ?></button>
  </form>
</div>

<div class="sm-warnung"><b><?= bm_e(bm_t('TEST.H_UNGEPRUEFT')) ?></b><br><?= bm_t('TEST.UNGEPRUEFT') ?></div>
</div>

<!-- ================= Reiter: Logdateien ================= -->
<div class="sm-seite<?= $bm_tab === 'tab-log' ? ' sm-active' : '' ?>" id="tab-log">
<?php /* O14 (Durchgang 29.09.2026): EINE Legende oben je Reiter - bis 0.9.29 standen bis zu drei verstreut im Reiter. */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?= bm_t('LEGENDE.AKTION_LOG') ?></span>
</div>
<h2><?= bm_e(bm_t('LOG.H_TITEL')) ?></h2>
<?php
if (class_exists('LBWeb', false) && method_exists('LBWeb', 'loglist_html')) {
    echo LBWeb::loglist_html();
}
?>
<p class="sm-hilfe"><?= bm_t('LOG.ERKLAERUNG') ?><br>
<span class="sm-mono"><?= bm_e($bm_p['log']) ?></span></p>
<?php if ($bm_logzeilen) { ?>
<div class="sm-log"><?= bm_e(implode("\n", $bm_logzeilen)) ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= bm_t('LOG.LEER') ?></div>
<?php } ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo bm_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-log">
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:10px;font-size:0.9em;">
      <input data-role="none" type="checkbox" name="log_leeren_ok" value="1"> <?= bm_e(bm_t('LOG.L_HAKEN')) ?>
    </label>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="log_leeren" value="1"><?= bm_e(bm_t('LOG.K_LEEREN')) ?></button>
  </form>
</div>
</div>

</div><!-- /sm-wrap -->

<script>
/* Gruppe 31: Kopierknopf der Namenstabelle (liest nur, Bauart Anker 0.9.32). */
document.addEventListener('DOMContentLoaded', function () {
	document.querySelectorAll('.sm-kopie').forEach(function (k) {
		k.addEventListener('click', function () {
			var t = k.getAttribute('data-kopie') || '';
			if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t); }
			else { var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select();
			       try { document.execCommand('copy'); } catch (x) {} document.body.removeChild(a); }
		});
	});
});
(function () {
	var reiter = document.querySelectorAll('.sm-tab');
	function zeige(id) {
		reiter.forEach(function (r) { r.classList.toggle('sm-active', r.dataset.ziel === id); });
		document.querySelectorAll('.sm-seite').forEach(function (s) { s.classList.toggle('sm-active', s.id === id); });
		document.querySelectorAll('input[name="activetab"]').forEach(function (f) { f.value = id; });
		if (history.replaceState) { history.replaceState(null, '', 'index.php?form=' + id.replace('tab-', '')); }
	}
	reiter.forEach(function (r) {
		r.addEventListener('click', function (e) { e.preventDefault(); zeige(r.dataset.ziel); });
	});
	zeige(<?= json_encode($bm_tab) ?>);
})();
</script>
<script src="beschriftung.js?v=<?= (int) @filemtime(__DIR__ . '/beschriftung.js') ?>" defer></script>
<?php
if ($bm_rahmen) {
    LBWeb::lbfooter();
}
