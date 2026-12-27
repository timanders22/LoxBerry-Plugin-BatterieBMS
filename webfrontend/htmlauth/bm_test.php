<?php
/**
 * Batterie-Heimspeicher (BMS) - die Aktionen des Reiters Test
 *
 * Die Selbstpruefung beantwortet OHNE Loxone, ob die Einrichtung traegt. Was
 * sich nur mit Speicher pruefen liesse, wird als solches benannt statt
 * geraten.
 */

function bm_pruefzeile($stand, $frage, $antwort)
{
    return array('stand' => $stand, 'frage' => $frage, 'antwort' => $antwort);
}

function bm_pruefungen()
{
    $p = bm_paths();
    $cfg = bm_config();
    $geraete = bm_geraete();
    $werte = bm_werte();
    $profile = bm_profile();
    $zeilen = array();

    $pid = bm_dienst_pid();
    /* O4 (Durchgang 29.09.2026): "bewusst angehalten" ist kein Befund -
     * grau, wie im Hausstandard (Klasse 8). Rot nur, wenn er laufen soll. */
    $steht = bm_dienst_soll() || bm_start_gescheitert();
    $zeilen[] = bm_pruefzeile($pid > 0 ? 1 : ($steht ? 0 : -1), bm_t('TEST.F_DIENST'),
        $pid > 0 ? bm_t('TEST.A_DIENST_LAEUFT') . ' ' . $pid
                 : ($steht ? bm_t('TEST.A_DIENST_SOLL_TOT') : bm_t('TEST.A_DIENST_GESTOPPT')));

    /* Laeuft der Dauerlaeufer nur EINMAL?
     *
     * Zwei Dienste sind hier kein Schoenheitsfehler: manche Speicher lassen
     * nur EINE Verbindung zu (belegt fuer die BYD-BCU), und beide schreiben
     * dieselbe loxone.json. Der zweite entsteht in der Upgrade-Luecke -
     * purge_installation loescht die PID-Datei, der Minutentakt findet den
     * laufenden Dienst nicht und startet einen neuen (Regeln/06). Bis 0.9.23
     * hat das niemand gesehen: bm_dienst_pid() las allein die PID-Datei.
     * Gesucht wird jetzt argumentweise ueber /proc.
     *
     * Der graue Punkt ist der dritte Ausgang: "keiner laeuft" ist keine
     * Beanstandung dieser Zeile - ob das gewollt ist, sagt die Zeile darueber. */
    $bm_alle = bm_dienste_suchen();
    if (count($bm_alle) > 1) {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_DIENST_ZAHL'),
            sprintf(bm_t('TEST.A_DIENST_DOPPELT'), count($bm_alle), implode(', ', $bm_alle)));
    } elseif (count($bm_alle) === 1) {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_DIENST_ZAHL'), bm_t('TEST.A_DIENST_EINER'));
    } else {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_DIENST_ZAHL'), bm_t('TEST.A_DIENST_KEINER'));
    }

    /* Laeuft gerade eine Aktualisierung? Solange die Marke gilt, startet kein
     * Weg den Dienst - weder der Minutentakt noch die Knoepfe im Reiter
     * Einstellungen. Ohne diese Zeile gaebe es die Regel, aber nichts, was sie
     * sichtbar macht (Hausregeln 6). Drei Ausgaenge, drei Saetze; eine
     * liegengebliebene Marke ist ein Kreuz, die laufende Aktualisierung nur
     * ein Hinweis. */
    list($bm_mk_liegt, $bm_mk_gilt, $bm_mk_alter) = bm_upgrade_marke();
    if (!$bm_mk_liegt) {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_UPGRADE_MARKE'), bm_t('TEST.A_UPGRADE_KEINE'));
    } elseif ($bm_mk_gilt) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_UPGRADE_MARKE'),
            sprintf(bm_t('TEST.A_UPGRADE_LAEUFT'), (int) $bm_mk_alter));
    } else {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_UPGRADE_MARKE'),
            sprintf(bm_t('TEST.A_UPGRADE_ALT'), bm_e($p['plugin'] . '.upgrade_laeuft')));
    }

    $zeilen[] = bm_pruefzeile(count($geraete) > 0 ? 1 : 0, bm_t('TEST.F_GERAETE'),
        count($geraete) > 0 ? sprintf(bm_t('TEST.A_GERAETE'), count($geraete))
                            : bm_t('TEST.A_KEINE_GERAETE'));

    /* Ist die Konfiguration heil? (B02, Pflichtzeile des Hausstandards)
     *
     * Gefragt wird nach dem ZUERST festgestellten Zustand, nicht nach dem
     * jetzigen: die Selbstheilung beseitigt den Schaden im selben
     * Seitenaufruf, und eine Zeile, die danach fragt, saehe eine heile
     * Datei. Der Bediener erfuehre nie, dass etwas war - nur das Protokoll
     * wuesste es. Ein geheilter Schaden ist kein Nicht-Schaden: die
     * Zweitschrift kann aelter sein als das, was verlorenging, und die
     * Ursache (volle Platte, Stromausfall beim Schreiben) besteht fort. */
    $lage = bm_konfig_lage();
    $lagen = array(
        'ok'                       => array(1, 'TEST.A_KONFIG_OK'),
        'fehlt'                    => array(-1, 'TEST.A_KONFIG_FEHLT'),
        'leer'                     => array(-1, 'TEST.A_KONFIG_LEER'),
        'aus der Zweitschrift'     => array(0, 'TEST.A_KONFIG_ZWEITSCHRIFT'),
        'kaputt'                   => array(0, 'TEST.A_KONFIG_KAPUTT'),
        'kaputt ohne Zweitschrift' => array(0, 'TEST.A_KONFIG_KAPUTT_LEER'),
    );
    $l = isset($lagen[$lage]) ? $lagen[$lage] : array(0, 'TEST.A_KONFIG_KAPUTT');
    $zeilen[] = bm_pruefzeile($l[0], bm_t('TEST.F_KONFIG'),
        bm_t($l[1]) . (is_file($p['config'] . '.kaputt')
            ? ' <span class="sm-mono">' . bm_e(basename($p['config'])) . '.kaputt</span>' : ''));

    // Rechte der Konfiguration: dort steht das Aktionstoken.
    $rechte = is_file($p['config']) ? (fileperms($p['config']) & 0777) : -1;
    if ($rechte < 0) {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_RECHTE'), bm_t('TEST.A_RECHTE_FEHLT'));
    } elseif (($rechte & 0077) === 0) {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_RECHTE'),
            sprintf(bm_t('TEST.A_RECHTE_OK'), '0' . decoct($rechte)));
    } else {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_RECHTE'),
            sprintf(bm_t('TEST.A_RECHTE_OFFEN'), '0' . decoct($rechte)));
    }

    // Je Speicher: antwortet er, und ist sein Profil geprueft?
    /* O4: ein Abbild ueber der Waechtergrenze ist veraltet - grau mit
     * "veraltet", nie ein Haken auf einen Stand von vor Stunden (gemessen:
     * Haken auf ein 7200 s altes Abbild). */
    $bm_abb_alter = bm_alter();
    $bm_abb_grenze = bm_waechter_grenze($cfg);
    foreach ($werte as $nr => $w) {
        if ($bm_abb_alter > $bm_abb_grenze) {
            $zeilen[] = bm_pruefzeile(-1,
                bm_e($w['name']) . ' <span class="sm-mono">' . bm_e($w['transport']) . '</span>',
                sprintf(bm_t('TEST.A_GERAET_VERALTET'), (int) $bm_abb_alter, (int) $bm_abb_grenze));
            continue;
        }
        $zeilen[] = bm_pruefzeile($w['ok'] ? 1 : 0,
            bm_e($w['name']) . ' <span class="sm-mono">' . bm_e($w['transport']) . '</span>',
            $w['ok'] ? sprintf(bm_t('TEST.A_GERAET_OK'),
                          $w['SOC'] === null ? '&ndash;' : bm_e($w['SOC']),
                          $w['SOH'] === null ? '&ndash;' : bm_e($w['SOH']))
                     : bm_e($w['fehlertext'] !== '' ? $w['fehlertext'] : bm_t('TEST.A_GERAET_NIE')));
    }
    foreach ($geraete as $nr => $g) {
        $pr = isset($profile[$g['profil']]) ? $profile[$g['profil']] : null;
        if ($pr === null) {
            continue;
        }
        if ($pr['stand'] !== 'dokumentiert') {
            $zeilen[] = bm_pruefzeile(0,
                sprintf(bm_t('TEST.F_PROFILSTAND'), bm_e($g['name'])),
                sprintf(bm_t('TEST.A_PROFIL_UNBESTAETIGT'), bm_e($g['profil'])));
        } else {
            $zeilen[] = bm_pruefzeile(1,
                sprintf(bm_t('TEST.F_PROFILSTAND'), bm_e($g['name'])),
                bm_e($pr['quelle']));
        }
        if ($g['transport'] === 'pylontech_rs485') {
            $dev = $g['geraetedatei'];
            if (!file_exists($dev)) {
                $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_SERIELL'),
                    sprintf(bm_t('TEST.A_SERIELL_FEHLT'), bm_e($dev)));
            } elseif (!is_readable($dev) || !is_writable($dev)) {
                $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_SERIELL'),
                    sprintf(bm_t('TEST.A_SERIELL_RECHTE'), bm_e($dev)));
            } else {
                $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_SERIELL'),
                    sprintf(bm_t('TEST.A_SERIELL_OK'), bm_e($dev), (int) $g['baud']));
            }
        }
        /* 0.9.48 (Issue #3): Felder mit eigenem Stand "unbestaetigt" in einem dokumentierten Profil - grau,
         * es ist eine Auskunft, kein Mangel der Einrichtung. */
        if ($pr['stand'] === 'dokumentiert' && bm_felder_unbestaetigt($pr)) {
            $zeilen[] = bm_pruefzeile(-1, sprintf(bm_t('TEST.F_FELDSTAND'), bm_e($g['name'])),
                sprintf(bm_t('TEST.A_FELDSTAND'), bm_e(implode(', ', bm_felder_unbestaetigt($pr)))));
        }
        /* 0.9.48 (Issue #1/#4): ab zwei Tuermen - kamen alle Tuerme an, und liefert jeder eigene Daten?
         * Gemessen am Abbild des Dienstes (Wirkung), nicht an der Einstellung. Ohne Zelldaten grau. */
        if (bm_profil_kennt_tuerme($pr) && (int) $g['tuerme'] >= 2) {
            $bm_tw = isset($werte[$nr]['tuerme']) && is_array($werte[$nr]['tuerme']) ? $werte[$nr]['tuerme'] : array();
            $bm_tm = isset($werte[$nr]['module']) && is_array($werte[$nr]['module']) ? $werte[$nr]['module'] : array();
            $bm_tf = sprintf(bm_t('TEST.F_TUERME'), bm_e($g['name']), (int) $g['tuerme']);
            if (!$bm_tw) {
                $zeilen[] = bm_pruefzeile(-1, $bm_tf, bm_t('TEST.A_TUERME_NOCH_NICHT'));
            } else {
                $bm_tl = array();
                $bm_tleer = array();
                $bm_tgleich = array();
                $bm_tz1 = null;
                foreach ($bm_tw as $bm_tn => $bm_td) {
                    $bm_tz = array();
                    for ($bm_m = (int) $bm_td['von']; $bm_m <= (int) $bm_td['bis']; $bm_m++) {
                        $bm_tz[] = isset($bm_tm[$bm_m]['zellen']) ? $bm_tm[$bm_m]['zellen'] : array();
                    }
                    if ((int) $bm_td['module'] < 1) {
                        $bm_tleer[] = (int) $bm_tn;
                    } elseif ((int) $bm_tn === 1) {
                        $bm_tz1 = $bm_tz;
                    } elseif ($bm_tz === $bm_tz1) {
                        $bm_tgleich[] = (int) $bm_tn;
                    }
                    $bm_tl[] = sprintf(bm_t('TEST.A_TURM_KURZ'), (int) $bm_tn, (int) $bm_td['module'],
                        (int) $bm_td['von'], (int) $bm_td['bis'],
                        $bm_td['soc'] === null ? '&ndash;' : bm_e($bm_td['soc']),
                        $bm_td['soh'] === null ? '&ndash;' : bm_e($bm_td['soh']));
                }
                $bm_tgut = (count($bm_tw) === (int) $g['tuerme']) && !$bm_tleer && !$bm_tgleich;
                $zeilen[] = bm_pruefzeile($bm_tgut ? 1 : 0, $bm_tf, implode('; ', $bm_tl)
                    . (count($bm_tw) !== (int) $g['tuerme'] ? ' ' . sprintf(bm_t('TEST.A_TUERME_ZAHL'), count($bm_tw)) : '')
                    . ($bm_tleer ? ' ' . sprintf(bm_t('TEST.A_TUERME_LEER'), implode(', ', $bm_tleer)) : '')
                    . ($bm_tgleich ? ' ' . sprintf(bm_t('TEST.A_TUERME_GLEICH'), implode(', ', $bm_tgleich)) : ''));
            }
            /* 0.9.50 (Issue #5): Energie je Turm - grau, eine Auskunft: die Summe der Tuerme neben EGELADEN und
             * EENTLADEN des Speichers. Die Turmwerte stehen im Quelltext zweier Projekte und sind an keiner Anlage
             * gemessen; ob die Summe den Speicherwert treffen muss, ist nicht belegt - deshalb kein Haken, kein Kreuz. */
            $bm_ef = sprintf(bm_t('TEST.F_TURM_ENERGIE'), bm_e($g['name']));
            $bm_eg = 0.0;
            $bm_ee = 0.0;
            $bm_en = 0;
            foreach ($bm_tw as $bm_td) {
                if (is_array($bm_td) && isset($bm_td['egeladen'], $bm_td['eentladen'])
                    && is_numeric($bm_td['egeladen']) && is_numeric($bm_td['eentladen'])) {
                    $bm_eg += (float) $bm_td['egeladen'];
                    $bm_ee += (float) $bm_td['eentladen'];
                    $bm_en++;
                }
            }
            $bm_ew = function ($v) {
                return ($v === null || !is_numeric($v)) ? '&ndash;' : bm_e((string) (0 + $v));
            };
            if (!$bm_tw || $bm_en === 0) {
                $zeilen[] = bm_pruefzeile(-1, $bm_ef, bm_t('TEST.A_TURM_ENERGIE_NOCH_NICHT'));
            } elseif ($bm_en < count($bm_tw)) {
                $zeilen[] = bm_pruefzeile(-1, $bm_ef, sprintf(bm_t('TEST.A_TURM_ENERGIE_TEIL'), $bm_en, count($bm_tw)));
            } else {
                $zeilen[] = bm_pruefzeile(-1, $bm_ef, sprintf(bm_t('TEST.A_TURM_ENERGIE'),
                    $bm_ew(round($bm_eg, 3)), $bm_ew(round($bm_ee, 3)),
                    $bm_ew(isset($werte[$nr]['EGELADEN']) ? $werte[$nr]['EGELADEN'] : null),
                    $bm_ew(isset($werte[$nr]['EENTLADEN']) ? $werte[$nr]['EENTLADEN'] : null)));
            }
        }
        // Zellspannungsdrift: das ist der Wert, wegen dessen man ein BMS
        // ueberhaupt ausliest.
        /* 0.9.49: ab zwei Tuermen urteilt die Zeile ueber die groesste Drift INNERHALB eines Turms
         * (bm_drift_lage()) und nennt UZDIFF ueber alle Tuerme nur noch; bei einem Turm wie bis 0.9.48. */
        $bm_dl = bm_drift_lage(isset($werte[$nr]) && is_array($werte[$nr]) ? $werte[$nr] : array());
        $d = isset($werte[$nr]['UZDIFF']) ? $werte[$nr]['UZDIFF'] : null;
        if ($bm_dl['tuerme'] && $bm_dl['mv'] !== null) {
            $grenze = max(1, (int) $cfg['drift_warnung']);
            $zeilen[] = bm_pruefzeile($bm_dl['mv'] <= $grenze ? 1 : 0,
                sprintf(bm_t('TEST.F_DRIFT'), bm_e($g['name'])),
                sprintf(bm_t('TEST.A_DRIFT_TURM'), bm_e($bm_dl['mv']), (int) $bm_dl['turm'], $grenze,
                    $d === null ? '-' : bm_e($d)));
        } elseif (!$bm_dl['tuerme'] && $d !== null) {
            $grenze = max(1, (int) $cfg['drift_warnung']);
            $zeilen[] = bm_pruefzeile($d <= $grenze ? 1 : 0,
                sprintf(bm_t('TEST.F_DRIFT'), bm_e($g['name'])),
                sprintf(bm_t('TEST.A_DRIFT'), bm_e($d), $grenze));
        }
    }

    $zu = bm_zustand();
    if (!empty($zu['fehler'])) {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_LETZTER_FEHLER'), bm_e($zu['fehler']));
    }

    /* Veroeffentlicht DIESES Plugin ueberhaupt? (B46)
     *
     * Bis 0.9.17 sagte der Reiter nur etwas ueber das GATEWAY - dessen
     * Autostart aus der general.json - und ueber den Zeitstempel im Abbild.
     * Beides wurde gruen, auch wenn dieses Plugin gar nichts sendet.
     *
     * Am 06.09.2026 am Geraet gemessen: Dienst lief, Gateway lief, 35 s auf
     * batteriebms/# mitgehoert bei 30 s Takt - keine einzige Nachricht, und
     * --retained-only ebenfalls nichts. Die Vorgabe ist 'mqtt_ein' => 0.
     * Der Reiter konnte die beiden Faelle nicht unterscheiden und zeigte in
     * beiden dieselben zwei gruenen Haken.
     *
     * Grau statt rot: Ausgeschaltet ist kein Fehler, sondern eine
     * Entscheidung. Dasselbe Muster steht ein paar Zeilen weiter unten bei
     * der Erweiterung sockets. */
    $mqttEin = !empty($cfg['mqtt_ein']);
    // 0.9.57: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $bm_hb = bm_pruef_praefix_haus($cfg);
    $zeilen[] = bm_pruefzeile($bm_hb[0], bm_t('HAUSBEREICH.F_TEST'), $bm_hb[1]);
    $zeilen[] = bm_pruefzeile($mqttEin ? 1 : -1, bm_t('TEST.F_MQTT_EIN'),
        bm_t($mqttEin ? 'TEST.A_MQTT_EIN_JA' : 'TEST.A_MQTT_EIN_NEIN'));

    $m = bm_mqtt_zustand();
    if (!$m['gefunden']) {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_MQTT'), bm_t('TEST.A_MQTT_NICHT_GEFUNDEN'));
    } elseif ($m['autostart']) {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_MQTT'),
            bm_e($m['broker']) . ':' . bm_e($m['brokerport']) . ' (UDP ' . (int) $m['udpport'] . ')');
    } else {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_MQTT'), bm_t('TEST.A_MQTT_AUS'));
    }
    $zeilen[] = bm_pruefzeile(extension_loaded('sockets') ? 1 : (!empty($cfg['mqtt_ein']) ? 0 : -1),
        bm_t('TEST.F_SOCKETS'),
        extension_loaded('sockets') ? bm_t('TEST.A_SOCKETS_DA') : bm_t('TEST.A_SOCKETS_FEHLT'));

    $zeilen[] = bm_pruefzeile(!empty($cfg['steuerung_ein']) ? 1 : -1, bm_t('TEST.F_STEUERUNG'),
        !empty($cfg['steuerung_ein']) ? bm_t('TEST.A_STEUERUNG_EIN') : bm_t('TEST.A_STEUERUNG_AUS'));

    $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_TOTMANN'),
        sprintf(bm_t('TEST.A_TOTMANN'), (int) $cfg['totmann'],
                (int) $cfg['soc_min'], (int) $cfg['soc_max']));

    // Die Loxone-Vorlage gegen den Parser halten - wohlgeformt oder nicht.
    // Das gehoert hierher und nicht erst in die Pflichtpruefung: der Anwender
    // merkt eine kaputte Vorlage sonst erst in Loxone Config, und dort sucht
    // er den Fehler bei sich.
    list($vname, $vinhalt) = bm_vorlage_eingaenge(1);
    $vorher = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($vinhalt);
    libxml_clear_errors();
    libxml_use_internal_errors($vorher);
    $zeilen[] = bm_pruefzeile($xml !== false ? 1 : 0, bm_t('TEST.F_XML'),
        $xml !== false ? sprintf(bm_t('TEST.A_XML_OK'), bm_e($vname), count($xml->children()))
                       : bm_t('TEST.A_XML_KAPUTT'));

    /* ---------------------------------------------------------------
     * Vier Pruefungen zu den Korrekturen der Fassung 0.9.7.
     *
     * Alle vier sind in beide Richtungen geeicht: mit der Korrektur gruen,
     * mit zurueckgebauter Korrektur rot. Eine Pruefung, die auch ohne die
     * Korrektur bestanden haette, prueft nichts.
     * --------------------------------------------------------------- */

    /* Arbeitet der Dienst noch, oder lebt nur sein Prozess?
     *
     * Dieselbe Frage stellt der Waechter in bin/dienst.sh, und beide holen
     * die Schwelle aus DERSELBEN Funktion - der Waechter ueber 'php -r'.
     * Hier stand sie bis 0.9.8 ein zweites Mal ausgeschrieben; zwei Kopien
     * derselben Formel laufen auseinander, sobald jemand eine davon
     * anpasst, und die Pruefzeile misst danach gegen etwas anderes als der
     * Waechter.
     *
     * Was diese Zeile NICHT beantwortet: ob der Waechter die Funktion von
     * der Shell aus auch erreicht. Dafuer gibt es die Zeile darunter. */
    $abbildalter = bm_alter();
    $grenze = bm_waechter_grenze($cfg);
    /* O4: die Frage "arbeitet der Dienst noch?" stellt sich nur bei einem
     * laufenden Dienst. Bis 0.9.29 stand hier bei bewusst angehaltenem Dienst
     * ein Kreuz mit dem Satz, der Waechter starte ihn neu - er startet nur,
     * wenn der Dienst laufen soll (dienst.sh, soll_laufen). */
    if ($pid <= 0) {
        // keine Zeile
    } elseif ($abbildalter < 0) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_ABBILD'), bm_t('TEST.A_ABBILD_NIE'));
    } else {
        $zeilen[] = bm_pruefzeile($abbildalter <= $grenze ? 1 : 0, bm_t('TEST.F_ABBILD'),
            sprintf(bm_t('TEST.A_ABBILD'), (int) $abbildalter, (int) $grenze));
    }

    /* Tragen alle Suchmuster das Trennzeichen?
     *
     * Gemessen wird an dem, was der Anwender vor sich hat: an der ERZEUGTEN
     * Importdatei und an den FERTIGEN Texten der Baustein-Liste - nicht am
     * Quelltext. Genau dort lag die Luecke, die ein Bestandslauf am
     * 22.08.2026 gefunden hat und kein Werkzeug dieses Plugins: die
     * Importdatei kam aus einer Funktion, die Baustein-Liste aus sechzehn
     * Abschriften in den Sprachdateien.
     *
     * Ohne Trennzeichen trifft ein Suchtext das erste Feld, auf dessen Namen
     * er endet - \iALTER=\i\v faende in dieser Zeile auch SOLLALTER=. */
    $ohneTrenn = array();
    $mitTrenn = 0;
    if (function_exists('bm_bausteine')) {
        foreach (bm_bausteine() as $b) {
            $txt = is_array($b[3]) ? $b[3]['text'] : ($b[3] !== '' ? bm_t($b[3]) : '');
            if (preg_match_all('/\\\\i(;?)([A-Z_]{2,})=/', $txt, $tr, PREG_SET_ORDER)) {
                foreach ($tr as $x) {
                    if ($x[1] === ';') {
                        $mitTrenn++;
                    } else {
                        $ohneTrenn[] = bm_t('TEST.A_TRENN_LISTE') . ' ' . bm_e($x[2]);
                    }
                }
            }
        }
    }
    list($vn3, $vi3) = bm_vorlage_eingaenge(1);
    if (preg_match_all('/Check="([^"]*)"/', $vi3, $tr2)) {
        foreach ($tr2[1] as $chk) {
            $klar = html_entity_decode($chk, ENT_QUOTES, 'UTF-8');
            if (preg_match('/\\\\i(;?)([A-Z_]{2,})=/', $klar, $x)) {
                if ($x[1] === ';') {
                    $mitTrenn++;
                } else {
                    $ohneTrenn[] = bm_t('TEST.A_TRENN_VORLAGE') . ' ' . bm_e($x[2]);
                }
            }
        }
    }
    $zeilen[] = bm_pruefzeile($ohneTrenn ? 0 : ($mitTrenn > 0 ? 1 : -1),
        bm_t('TEST.F_TRENN'),
        $ohneTrenn ? sprintf(bm_t('TEST.A_TRENN_FEHLT'), implode(', ', $ohneTrenn))
                   : ($mitTrenn > 0 ? sprintf(bm_t('TEST.A_TRENN_OK'), $mitTrenn)
                                    : bm_t('TEST.A_TRENN_NICHTS')));

    /* Findet der Waechter die Bibliothek, aus der er seine Schwelle liest?
     *
     * bin/dienst.sh baut den Pfad aus dem eigenen Ablageort zusammen:
     * <home>/webfrontend/html/plugins/<ordner>/bm_lib.php. Stimmt er nicht,
     * bekommt der Waechter keine Zahl - und seit 0.9.10 bewertet er das
     * Alter dann gar nicht mehr. Er steht also still, und ein Dienst, der
     * sich aufhaengt, bliebe unbemerkt.
     *
     * Bis 0.9.9 war es schlimmer: der Waechter nahm dann 180 s an. Bei
     * einem Takt ueber drei Minuten galt damit jeder gesunde Durchlauf als
     * Stillstand, und der Dienst wurde dauerhaft im Kreis neu gestartet.
     *
     * Geprueft wird derselbe Pfad, den die Shell baut - nicht der, aus dem
     * diese Datei gerade gelesen wird. */
    $waechterlib = ($p['home'] !== '')
        ? $p['home'] . '/webfrontend/html/plugins/' . $p['plugin'] . '/bm_lib.php' : '';
    $wlok = ($waechterlib !== '') && is_file($waechterlib) && is_readable($waechterlib);
    $zeilen[] = bm_pruefzeile($wlok ? 1 : 0, bm_t('TEST.F_WAECHTERLIB'),
        $wlok ? sprintf(bm_t('TEST.A_WAECHTERLIB_OK'), bm_e($waechterlib), (int) $grenze)
              : sprintf(bm_t('TEST.A_WAECHTERLIB_FEHLT'),
                        bm_e($waechterlib !== '' ? $waechterlib : bm_t('TEST.KEIN_LBHOMEDIR'))));

    /* Meldet der Waechter, dass er stillsteht? */
    $stummdatei = $p['datadir'] . '/waechter_stumm';
    if (is_file($stummdatei) && (time() - filemtime($stummdatei)) < 7200) {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_WAECHTER_STUMM'),
            sprintf(bm_t('TEST.A_WAECHTER_STUMM'),
                    (int) ((time() - filemtime($stummdatei)) / 60)));
    }

    /* Traegt die MQTT-Veroeffentlichung einen Zeitstempel?
     *
     * Ohne ihn ist ein toter Dienst von einem gesunden nicht zu unterscheiden:
     * es wird nichts mehr gesendet, die letzten Werte stehen weiter im Broker.
     * Gerechnet wird ohne zu senden - eine Pruefung darf nichts ausloesen. */
    $paare = bm_mqtt_paare(bm_loxone(), false);
    $ts = isset($paare['ts']) ? (int) $paare['ts'] : 0;
    if (!$mqttEin) {
        /* B46: Ein gruener Haken auf einen Wert, der nirgends hingeht, ist
         * eine Zusage ohne Deckung. Grau ist hier die Wahrheit. */
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_MQTT_TS'), bm_t('TEST.A_MQTT_TS_AUS'));
    } elseif ($abbildalter < 0) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_MQTT_TS'), bm_t('TEST.A_MQTT_TS_NIE'));
    } else {
        $zeilen[] = bm_pruefzeile($ts > 0 ? 1 : 0, bm_t('TEST.F_MQTT_TS'),
            $ts > 0 ? sprintf(bm_t('TEST.A_MQTT_TS_OK'), date('d.m.Y H:i:s', $ts))
                    : bm_t('TEST.A_MQTT_TS_FEHLT'));
    }

    /* Bekommt jeder virtuelle Eingang der Importdatei auch einen Wert?
     *
     * Gelesen wird aus der ERZEUGTEN Datei, nicht aus der Feldliste - sonst
     * prueft sich die Auswahl selbst. ALTER, OK, SOLLART und SOLLALTER bildet
     * der Endpunkt, die stehen nie im Abbild. */
    $leer = array();
    $gemessene = 0;
    foreach ($geraete as $nr => $g) {
        if (!bm_felder_gemessen($nr)) {
            continue;   // ohne eine einzige Messung laesst sich das nicht sagen
        }
        $gemessene++;
        list($vn, $vi) = bm_vorlage_eingaenge($nr);
        $tr = array();
        preg_match_all('/Title="BMS_[0-9]+_([A-Z]+)"/', $vi, $tr);
        foreach ((array) (isset($tr[1]) ? $tr[1] : array()) as $feld) {
            if (in_array($feld, array('ALTER', 'OK', 'SOLLART', 'SOLLALTER'), true)) {
                continue;
            }
            if (!isset($werte[$nr][$feld]) || $werte[$nr][$feld] === null) {
                $leer[] = bm_e($g['name']) . ': ' . bm_e($feld);
            }
        }
    }
    if ($gemessene === 0) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_VORLAGE_LEER'),
            bm_t('TEST.A_VORLAGE_LEER_NIE'));
    } else {
        $zeilen[] = bm_pruefzeile($leer ? 0 : 1, bm_t('TEST.F_VORLAGE_LEER'),
            $leer ? sprintf(bm_t('TEST.A_VORLAGE_LEER'), implode(', ', $leer))
                  : sprintf(bm_t('TEST.A_VORLAGE_LEER_OK'), $gemessene));
    }

    /* Antwortet der eigene Endpunkt wirklich? (B8)
     *
     * Alle uebrigen Zeilen sehen sich Dateien an. Diese eine spricht die
     * Stelle an, die spaeter der Miniserver anspricht - und nur sie findet
     * die Klasse, bei der html/ und htmlauth/ installiert in getrennten
     * Baeumen liegen. Drei Ausgaenge: geantwortet und plausibel, geantwortet
     * und falsch, NICHT FESTSTELLBAR. Der dritte ist Pflicht - 'ich kann es
     * nicht messen' darf nicht wie 'in Ordnung' aussehen. */
    list($ep_stand, $ep_code, $ep_text, $ep_url) = bm_selbsttest_endpunkt('status');
    $zeilen[] = bm_pruefzeile($ep_stand, bm_t('TEST.F_ENDPUNKT'),
        $ep_stand === 1 ? sprintf(bm_t('TEST.A_EP_OK'), (int) $ep_code, bm_e($ep_text))
        : ($ep_stand === 0 ? sprintf(bm_t('TEST.A_EP_FALSCH'), (int) $ep_code, bm_e($ep_text))
                           : bm_e($ep_text)));

    /* 0.9.60: Speicheransicht ohne Anmeldung - mit Token 200, ohne 403, kein Token im Rumpf. */
    $bm_at = isset($cfg['ansicht_token']) && is_string($cfg['ansicht_token']) ? $cfg['ansicht_token'] : '';
    if (!bm_ansicht_an($cfg)) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('ANSICHTSEITE.T_FRAGE'), bm_t('ANSICHTSEITE.T_ENTFAELLT'));
    } elseif (!bm_token_gueltig($bm_at)) {
        $zeilen[] = bm_pruefzeile(0, bm_t('ANSICHTSEITE.T_FRAGE'), bm_t('ANSICHTSEITE.T_KEIN_TOKEN'));
    } else {
        list($bm_as, $bm_atext) = bm_selbsttest_ansicht($bm_at);
        $zeilen[] = bm_pruefzeile($bm_as, bm_t('ANSICHTSEITE.T_FRAGE'), bm_e($bm_atext));
    }
    if ($bm_at !== '' && isset($cfg['aktionstoken']) && $bm_at === $cfg['aktionstoken']) {
        $zeilen[] = bm_pruefzeile(0, bm_t('ANSICHTSEITE.T_FRAGE_GLEICH'), bm_t('ANSICHTSEITE.T_GLEICH'));
    }

    /* Liegt an einem Speicher etwas an? (B20) */
    $alarme = array();
    foreach ($werte as $nr => $w) {
        $gr = bm_alarm($w, $cfg);
        if ($gr) {
            $alarme[] = bm_e($w['name']) . ': ' . bm_e(implode(', ', $gr));
        }
    }
    if (!$werte) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_ALARM'), bm_t('TEST.A_ALARM_NIE'));
    } else {
        $zeilen[] = bm_pruefzeile($alarme ? 0 : 1, bm_t('TEST.F_ALARM'),
            $alarme ? implode(' &middot; ', $alarme)
                    : sprintf(bm_t('TEST.A_ALARM_KEINER'), count($werte)));
    }

    /* Laeuft gerade ein Mitschnitt? Er soll nicht aus Versehen stehenbleiben. */
    $mrest = bm_mitschnitt_laeuft($cfg);
    $zeilen[] = bm_pruefzeile($mrest > 0 ? 0 : -1, bm_t('TEST.F_MITSCHNITT'),
        $mrest > 0 ? sprintf(bm_t('TEST.A_MITSCHNITT_AN'), (int) $mrest)
                   : bm_t('TEST.A_MITSCHNITT_AUS'));

    /* Steht der Zwangszustand in der Importdatei?
     *
     * Der Endpunkt sendet ihn seit jeher; in die Vorlage kam er bis 0.9.6
     * nicht. Wer die Vorlage benutzte, hatte ihn also gerade nicht. */
    list($vn2, $vi2) = bm_vorlage_eingaenge(1);
    $hatSoll = (strpos($vi2, 'SOLLART=') !== false) && (strpos($vi2, 'SOLLALTER=') !== false);
    $zeilen[] = bm_pruefzeile($hatSoll ? 1 : 0, bm_t('TEST.F_VORLAGE_SOLL'),
        $hatSoll ? bm_t('TEST.A_VORLAGE_SOLL_OK') : bm_t('TEST.A_VORLAGE_SOLL_FEHLT'));

    /* ---------------------------------------------------------------
     * O5 (Durchgang 29.09.2026): die Pflichtzeilen des Hausstandards, die
     * bis 0.9.29 fehlten (Regeln/04, "Pflichtzeilen jedes Plugins mit
     * Dienst und Endpunkt"). Jede zaehlt in der eigenen Datei bzw. gegen
     * den Sendecode; die Zaehlung steht je in einer eigenen Funktion, damit
     * sie sich in beide Richtungen eichen laesst
     * (bms_bau_skripte/proben/o5_eichung.php).
     * --------------------------------------------------------------- */
    list($cr_stand, $cr_text) = bm_cron_eintrag($p['home'], $p['plugin']);
    $zeilen[] = bm_pruefzeile($cr_stand, bm_t('TEST.F_CRON'), $cr_text);

    $quelle = (string) @file_get_contents(__DIR__ . '/index.php');
    list($fm_alle, $fm_ohne) = bm_formulare_zaehlen($quelle);
    $zeilen[] = bm_pruefzeile($fm_alle > 0 && !$fm_ohne ? 1 : 0, bm_t('TEST.F_FORMULARE'),
        !$fm_ohne ? sprintf(bm_t('TEST.A_FORMULARE_OK'), $fm_alle)
                  : sprintf(bm_t('TEST.A_FORMULARE_FEHLT'), count($fm_ohne), $fm_alle,
                            bm_e(implode(', ', $fm_ohne))));

    list($sb_ok, $sb_text) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    $zeilen[] = bm_pruefzeile($sb_ok ? 1 : 0, bm_t('SCHAUBILD.PRUEFUNG'), bm_e($sb_text));

    list($rt_ok, $rt_text) = bm_reiter_abgleich($quelle);
    $zeilen[] = bm_pruefzeile($rt_ok ? 1 : 0, bm_t('TEST.F_REITER'), bm_e($rt_text));

    list($sa_ok, $sa_text) = bm_sm_active_zaehlen($quelle);
    $zeilen[] = bm_pruefzeile($sa_ok ? 1 : 0, bm_t('TEST.F_SM_ACTIVE'), bm_e($sa_text));

    list($th_fehlt, $th_zuviel, $th_zahl) = bm_themen_abgleich(array_keys(bm_mqtt_themen()),
        bm_themen_gesendet($cfg));
    $zeilen[] = bm_pruefzeile(!$th_fehlt && !$th_zuviel ? 1 : 0, bm_t('TEST.F_THEMEN'),
        (!$th_fehlt && !$th_zuviel) ? sprintf(bm_t('TEST.A_THEMEN_OK'), $th_zahl, $th_zahl)
        : sprintf(bm_t('TEST.A_THEMEN_ABWEICHUNG'),
                  bm_e($th_fehlt ? implode(', ', $th_fehlt) : '-'),
                  bm_e($th_zuviel ? implode(', ', $th_zuviel) : '-')));

    /* Energie-1 C1 (Entscheidung Nr. 25): die Schreiber-Wache. Ueber eine leere
     * Menge wird nicht geurteilt (grau); ein Schreiber im Fenster ist ein Haken,
     * mehrere ein Hinweis; ein Merker, der sich nicht lesen laesst, und ein
     * Sollwert gegen die eingestellte Fuehrung sind ein Kreuz. Die Einstellungen
     * kommen frisch aus der Datei ($cfg), nicht aus einer X-2-Rueckfuellung. */
    $bm_ww = bm_wache_einstellungen($cfg);
    $bm_wfs = 60 * $bm_ww['wache_fenster_min'];
    $bm_wnamen = function (array $l) {
        $t = array();
        foreach ($l as $x) {
            $t[] = ($x['von'] !== '' ? $x['von'] : bm_t('TEST.W_OHNE_KENNUNG')) . '@' . ($x['ip'] !== '' ? $x['ip'] : '?')
                 . ' (' . bm_wache_rolle_t($x['rolle']) . ', ' . (int) $x['n'] . 'x)';
        }
        return implode(', ', $t);
    };
    if ($bm_ww['wache_ein'] !== 1) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_WACHE'), bm_t('TEST.A_WACHE_AUS'));
    } elseif (!$geraete) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_WACHE'), bm_t('TEST.A_WACHE_KEIN_SPEICHER'));
    } else {
        foreach ($geraete as $bm_wn => $bm_wg) {
            $bm_wf = sprintf(bm_t('TEST.F_WACHE_GERAET'), (int) $bm_wn, bm_e($bm_wg['name']));
            list($bm_wz, $bm_wl) = bm_wache_lesen($bm_wn);
            if ($bm_wz === 'merker') {
                $zeilen[] = bm_pruefzeile(0, $bm_wf, sprintf(bm_t('TEST.A_WACHE_MERKER'),
                    bm_e(bm_wache_datei($bm_wn))));
                continue;
            }
            if ($bm_wz === 'leer') {
                $zeilen[] = bm_pruefzeile(-1, $bm_wf, bm_t('TEST.A_WACHE_LEER'));
                continue;
            }
            $bm_wim = array();
            $bm_wgegen = array();
            foreach ($bm_wl as $bm_wx) {
                if (abs(time() - $bm_wx['zuletzt']) < $bm_wfs) {
                    $bm_wim[] = $bm_wx;
                }
                if ($bm_wx['art'] !== 'ruecknahme' && !bm_wache_fuehrt($bm_ww['fuehrung'], $bm_wx['rolle'])) {
                    $bm_wgegen[] = $bm_wx;
                }
            }
            if (count($bm_wim) > 1) {
                $zeilen[] = bm_pruefzeile(-1, $bm_wf, sprintf(bm_t('TEST.A_WACHE_MEHRERE'), count($bm_wim),
                    $bm_ww['wache_fenster_min'], bm_e($bm_wnamen($bm_wim))));
            } elseif (count($bm_wim) === 1) {
                $zeilen[] = bm_pruefzeile(1, $bm_wf, sprintf(bm_t('TEST.A_WACHE_EINER'),
                    $bm_ww['wache_fenster_min'], bm_e($bm_wnamen($bm_wim))));
            } else {
                $zeilen[] = bm_pruefzeile(count($bm_wl) > 1 ? -1 : 1, $bm_wf, sprintf(bm_t('TEST.A_WACHE_RUHE'),
                    $bm_ww['wache_fenster_min'], count($bm_wl)));
            }
            if ($bm_wgegen) {
                $zeilen[] = bm_pruefzeile(0, $bm_wf, sprintf(bm_t('TEST.A_WACHE_GEGEN_FUEHRUNG'),
                    bm_e(bm_wache_rolle_t($bm_ww['fuehrung'])), bm_e($bm_wnamen($bm_wgegen))));
            }
        }
    }
    $bm_wu = bm_wache_sperre_urteil($bm_ww, '', '', 'loxone');
    if ($bm_ww['wache_sperren_ein'] !== 1) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_WACHE_SPERREN'), bm_t('TEST.A_WACHE_SPERREN_AUS'));
    } elseif ($bm_wu[2] !== '') {
        $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_WACHE_SPERREN'), bm_t('TEST.A_WACHE_SPERREN_WIRKUNGSLOS'));
    } else {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_WACHE_SPERREN'), sprintf(bm_t('TEST.A_WACHE_SPERREN_AN'),
            bm_e(bm_wache_rolle_t($bm_ww['fuehrung'])),
            bm_e($bm_ww['wache_erlaubt'] !== '' ? $bm_ww['wache_erlaubt'] : '-')));
    }
    $zeilen[] = bm_pruefzeile($bm_ww['fuehrung'] === 'beide' ? -1 : 1, bm_t('TEST.F_FUEHRUNG'),
        bm_t('TEST.A_FUEHRUNG_' . strtoupper($bm_ww['fuehrung'])));

    // Gruppe 31 (0.9.38): Temperaturschutz, Strompreis, Spotpreis-Laden, Ausgleichsladen, Bruecke, Lesezweig.
    $zeilen = array_merge($zeilen, bm_pruefungen_g31($cfg, $werte));
    /* 0.9.57: Lade-Beanstandungen (Regeln/05, Sicherungsmodul 1.3.0) - rot, solange ein gespeicherter Wert beim Laden
     * nicht so gilt, wie er gespeichert ist. Die Saetze kommen fertig maskiert, die Texte des Moduls maskiert bm_e(). */
    $bm_lb = bm_lade_b(true);
    $bm_la = bm_lade_beanstandungen($cfg, true);
    $zeilen[] = bm_pruefzeile($bm_la ? 0 : 1, bm_e(sicherung_t('K_LADE_FRAGE', $bm_lb)),
        $bm_la ? implode(' ', sicherung_lade_saetze($bm_lb, $bm_la)) : bm_e(sicherung_t('K_LADE_KEINE', $bm_lb)));

    return $zeilen;
}

/** Gruppe 31: die Zeilen des Reiters Test zu den Neuerungen der 0.9.38 - Temperaturschutz je Speicher,
 *  Spotpreis-Laden mit dem Strompreis aus dem Haus, Ausgleichsladen, Befehlsbruecke, Lesezweig des Endpunkts.
 *  Nur im offenen Reiter Test (Regeln/04 :397); nichts wird gesendet oder geschrieben. */
function bm_pruefungen_g31(array $cfg, array $werte)
{
    $zeilen = array();
    foreach ($werte as $nr => $e) {
        $name = isset($e['name']) ? (string) $e['name'] : (string) $nr;
        list($code, $text) = bm_temp_schutz('laden', $e, $cfg, bm_temp_frisch($e, $cfg));
        if ($code === 'TEMP_MIN' || $code === 'TEMP_MAX') {
            $zeilen[] = bm_pruefzeile(0, sprintf(bm_t('TEST.F_TEMP'), bm_e($name)), bm_e($text));
        } elseif ($text === 'TEMP_UNGEPRUEFT') {
            $zeilen[] = bm_pruefzeile(-1, sprintf(bm_t('TEST.F_TEMP'), bm_e($name)), bm_t('TEST.A_TEMP_ALT'));
        } elseif ($text === 'TEMP_UNBEKANNT') {
            $zeilen[] = bm_pruefzeile(-1, sprintf(bm_t('TEST.F_TEMP'), bm_e($name)), bm_t('TEST.A_TEMP_UNBEKANNT'));
        } else {
            $zeilen[] = bm_pruefzeile(1, sprintf(bm_t('TEST.F_TEMP'), bm_e($name)),
                sprintf(bm_t('TEST.A_TEMP_FREI'), (int) $cfg['temp_min'], (int) $cfg['temp_max']));
        }
    }
    if (empty($cfg['spotladen_ein'])) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_PREIS'), bm_t('TEST.A_PREIS_AUS'));
    } else {
        $hp = bm_haus_preis_lesen();
        $sp = bm_spotladen_lesen();
        if (isset($hp['lage']) && $hp['lage'] === 'haus') {
            $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_PREIS'), sprintf(bm_t('TEST.A_PREIS_HAUS'),
                bm_e(str_replace('.', ',', (string) $hp['preis_jetzt'])), (int) $hp['rang'], (int) $hp['stunden'],
                max(0, time() - (int) $hp['zaehler_ts'])));
        } else {
            $zeilen[] = bm_pruefzeile(0, bm_t('TEST.F_PREIS'), sprintf(bm_t('TEST.A_PREIS_SCHWEIGT'),
                bm_e(isset($hp['lage']) ? (string) $hp['lage'] : '-'),
                isset($hp['seit']) ? max(0, (int) round((time() - (int) $hp['seit']) / 60)) : 0));
        }
        $zeilen[] = bm_pruefzeile(isset($sp['wert']) && (int) $sp['wert'] === 2 ? 0 : -1, bm_t('TEST.F_SPOT'),
            bm_e(isset($sp['grund']) ? (string) $sp['grund'] : '-'));
    }
    $ag = bm_ausgleich_lesen();
    if (empty($cfg['ausgleich_ein'])) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_AUSGLEICH'), bm_t('TEST.A_AUSGLEICH_AUS'));
    } elseif (!empty($ag['laeuft'])) {
        $zeilen[] = bm_pruefzeile(1, bm_t('TEST.F_AUSGLEICH'), sprintf(bm_t('TEST.A_AUSGLEICH_LAEUFT'),
            (int) round((time() - (int) $ag['start']) / 60)));
    } else {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_AUSGLEICH'), bm_e(isset($ag['grund']) ? (string) $ag['grund'] : '-'));
    }
    if (empty($cfg['befehle_mqtt_ein'])) {
        $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_BRUECKE'), bm_t('BEFEHL.T_AUS'));
    } else {
        list($bl, $bt) = bm_bruecke_lage();
        $zeilen[] = bm_pruefzeile($bl === true ? 1 : ($bl === null ? -1 : 0), bm_t('TEST.F_BRUECKE'), $bt);
    }
    $zeilen[] = bm_pruefzeile(-1, bm_t('TEST.F_LESEZWEIG'),
        bm_t(!empty($cfg['endpunkt_ein']) ? 'TEST.A_LESEZWEIG_AN' : 'TEST.A_LESEZWEIG_AUS'));
    return $zeilen;
}

/** Energie-1 C1: eine Rolle oder Fuehrung in der Sprache der Oberflaeche. */
function bm_wache_rolle_t($r)
{
    return in_array($r, array('beide', 'loxone', 'evcc'), true)
        ? bm_t('EINST.FUEHRUNG_' . strtoupper($r)) : bm_t('TEST.W_ROLLE_ANDERE');
}

/** Energie-1 C1: die Schreiber aller eingerichteten Speicher fuer die Tabelle
 *  im Reiter Test, je Speicher neueste zuerst. 'fenster': im eingestellten
 *  Zeitfenster gesehen. */
function bm_wache_uebersicht()
{
    $w = bm_wache_einstellungen(bm_config());
    $fs = 60 * (int) $w['wache_fenster_min'];
    $aus = array();
    foreach (bm_geraete() as $nr => $g) {
        list(, $liste) = bm_wache_lesen($nr);
        foreach ($liste as $x) {
            $x['nr'] = (int) $nr;
            $x['name'] = (string) $g['name'];
            $x['fenster'] = abs(time() - $x['zuletzt']) < $fs;
            $aus[] = $x;
        }
    }
    return $aus;
}

/**
 * O5: Steht der Minutentakt des Waechters? LoxBerry legt cron/cron.01min
 * beim Installieren unter system/cron/cron.<takt>/<name> ab. Gesucht wird
 * ueber ALLE Takt-Ordner (glob), damit ein spaeter geaenderter Takt nicht als
 * fehlend gilt. Rueckgabe: array(stand, text).
 */
function bm_cron_eintrag($home, $plugin)
{
    if ((string) $home === '') {
        return array(-1, bm_t('TEST.A_CRON_KEINE_WURZEL'));
    }
    $funde = array();
    foreach ((array) glob($home . '/system/cron/cron.*/' . $plugin) as $f) {
        if (is_file($f)) {
            $funde[] = basename(dirname($f)) . '/' . basename($f);
        }
    }
    if (!$funde) {
        return array(0, sprintf(bm_t('TEST.A_CRON_FEHLT'), bm_e($home . '/system/cron/cron.*/' . $plugin)));
    }
    return array(1, sprintf(bm_t('TEST.A_CRON_OK'), bm_e(implode(', ', $funde))));
}

/**
 * O5: Traegt jedes POST-Formular das Merkmal (bm_fmt()) vor seinem Ende?
 * Rueckgabe: array(Zahl der POST-Formulare, Liste der Zeilennummern ohne).
 */
function bm_formulare_zaehlen($quelle)
{
    $alle = 0;
    $ohne = array();
    if (!preg_match_all('/<form\b[^>]*>/i', $quelle, $m, PREG_OFFSET_CAPTURE)) {
        return array(0, array());
    }
    foreach ($m[0] as $f) {
        if (stripos($f[0], 'method="post"') === false) {
            continue;
        }
        $alle++;
        $ende = stripos($quelle, '</form>', $f[1]);
        $stueck = ($ende === false) ? '' : substr($quelle, $f[1], $ende - $f[1]);
        if (strpos($stueck, 'bm_fmt()') === false) {
            $ohne[] = bm_t('TEST.A_ZEILE') . ' ' . (substr_count(substr($quelle, 0, $f[1]), "\n") + 1);
        }
    }
    return array($alle, $ohne);
}

/**
 * O5: Passen Reiterleiste (data-ziel), Bereiche (id="tab-...") und
 * Positivliste ($bm_muster) zusammen? Rueckgabe: array(ok, text).
 */
function bm_reiter_abgleich($quelle)
{
    preg_match_all('/data-ziel="(tab-[a-z]+)"/', $quelle, $l);
    preg_match_all('/class="sm-seite[^"]*"[^>]*id="(tab-[a-z]+)"/', $quelle, $s);
    $pos = array();
    if (preg_match('/\$bm_muster = \'\/\^tab-\(([a-z|]+)\)(?:\$|\\\\z)\/\';/', $quelle, $pm)) {
        foreach (explode('|', $pm[1]) as $x) {
            $pos[] = 'tab-' . $x;
        }
    }
    $leiste = array_values(array_unique($l[1]));
    $seiten = array_values(array_unique($s[1]));
    sort($leiste);
    sort($seiten);
    sort($pos);
    $ok = $leiste && $leiste === $seiten && $seiten === $pos;
    return array($ok, sprintf(bm_t($ok ? 'TEST.A_REITER_OK' : 'TEST.A_REITER_ABWEICHUNG'),
        implode(' ', $leiste), implode(' ', $seiten), implode(' ', $pos)));
}

/**
 * O5: Setzt der Server sm-active - an jedem Reiter der Leiste UND an jedem
 * Bereich, abhaengig von $bm_tab? Ohne das ist die Seite ohne JavaScript
 * leer. Rueckgabe: array(ok, text).
 */
function bm_sm_active_zaehlen($quelle)
{
    preg_match_all('/data-ziel="(tab-[a-z]+)"/', $quelle, $l);
    $fehlt = array();
    foreach (array_unique($l[1]) as $t) {
        $n = substr_count($quelle, "\$bm_tab === '" . $t . "' ? ' sm-active'");
        if ($n < 2) {
            $fehlt[] = $t . ' (' . $n . '/2)';
        }
    }
    $ok = $l[1] && !$fehlt && strpos($quelle, '.sm-seite.sm-active') !== false;
    return array($ok, $ok ? sprintf(bm_t('TEST.A_SM_ACTIVE_OK'), count(array_unique($l[1])))
                          : sprintf(bm_t('TEST.A_SM_ACTIVE_FEHLT'), implode(', ', $fehlt)));
}

/**
 * O5: Welche Themen (in der Schreibweise der Themenliste) bildet der
 * Sendecode? Gerechnet aus bm_mqtt_paare() mit einem vollstaendig belegten
 * Abbild und eingeschaltetem EVCC - es wird nichts gesendet.
 */
function bm_themen_gesendet(array $cfg)
{
    $e = array('ok' => 1, 'ok_ts' => 1, 'alarmtext' => 'x', 'sollwert_quelle' => 'x',
               'fehlertext' => 'x', 'sollwert' => 'laden:1', 'sollwert_alter' => 1,
               'module' => array(1 => array('uzmax' => 1, 'uzmin' => 1, 'uzdiff' => 1, 'tmax' => 1,
                                            'zellen' => array(1 => 3300))),
               // 0.9.48: ein Turm, damit die Turmthemen mitgezaehlt werden
               'tuerme' => array(1 => array('soc' => 1, 'soh' => 1, 'module' => 1, 'uzdiff' => 1,
                                            'egeladen' => 1, 'eentladen' => 1)));   // 0.9.50
    foreach (array('SOC', 'SOH', 'UBAT', 'IBAT', 'PBAT', 'TMAX', 'TMIN', 'UZMAX', 'UZMIN',
                   'UZDIFF', 'ZYKLEN', 'KAPAZ', 'MODULE', 'ZELLEN', 'FEHLER', 'WARNUNG', 'MODUS',
                   'UZMINMOD', 'UZMINZELLE', 'RESTKWH', 'RESTZEIT', 'ALARM', 'TBAT',
                   'EGELADEN', 'EENTLADEN') as $f) {
        $e[$f] = 1;
    }
    $cfg['evcc_ein'] = 1;
    $cfg['evcc_geraet'] = 1;
    $aus = array();
    $paare = bm_mqtt_paare(array('ok' => 1, 'ts' => 1, 'geraete' => array(1 => $e)), false, $cfg);
    $paare += array('status/zaehler' => 0, 'status/ok' => 0, 'status/alter' => 0, 'status/ts' => 0,
                    'geraet1/alter' => 0);
    foreach (array_keys($paare) as $k) {
        $k = preg_replace('#^geraet[0-9]+/#', 'geraetN/', (string) $k);
        $k = preg_replace('#/modul/[0-9]+/#', '/modul/M/', $k);
        $k = preg_replace('#/turm/[0-9]+/#', '/turm/T/', $k);
        $k = preg_replace('#/zelle/[0-9]+$#', '/zelle/Z', $k);
        $aus[$k] = true;
    }
    return array_keys($aus);
}

/** O5: Abgleich Themenliste gegen Sendecode. array(fehlt, zuviel, Zahl). */
function bm_themen_abgleich(array $liste, array $gesendet)
{
    $fehlt = array_values(array_diff($gesendet, $liste));    // gesendet, aber nicht gelistet
    $zuviel = array_values(array_diff($liste, $gesendet));   // gelistet, aber nie gesendet
    return array($fehlt, $zuviel, count(array_unique($liste)));
}

/** Ausgabe von bms_dienst.php --selbsttest. */
function bm_selbsttest_ausgabe()
{
    $p = bm_paths();
    $skript = $p['bindir'] . '/bms_dienst.php';
    if (!is_file($skript)) {
        // O15: ueber die Sprachdatei (bis 0.9.29 fest Deutsch).
        return sprintf(bm_t('TEST.SELBSTTEST_FEHLT'), $skript);
    }
    $ausgabe = array();
    @exec('php ' . escapeshellarg($skript) . ' --selbsttest 2>&1', $ausgabe);
    return implode("\n", $ausgabe);
}

/**
 * Fuehrt eine Aktion des Reiters Test aus.
 * Rueckgabe: array(stand, Meldung) - stand wie bei bm_befehl_absetzen.
 */
function bm_test_aktion($aktion)
{
    $nr = isset($_POST['test_geraet']) ? (string) $_POST['test_geraet'] : '1';
    if (!preg_match('/^[0-9]{1,2}$/', $nr)) {
        return array(0, bm_t('TEST.M_GERAET_UNGUELTIG'));
    }
    switch ($aktion) {
        case 'abruf':
            return bm_befehl_absetzen(array('aktion' => 'abruf'), 12);

        case 'automatik':
            return bm_befehl_absetzen(array('aktion' => 'automatik', 'geraet' => (int) $nr));

        case 'roh':
            $start = isset($_POST['roh_start']) ? trim((string) $_POST['roh_start']) : '';
            $anzahl = isset($_POST['roh_anzahl']) ? trim((string) $_POST['roh_anzahl']) : '8';
            // Hexadezimal ist bei Registerlisten ueblich - deshalb wird es
            // angenommen, aber ausdruecklich als solches erkannt und nicht
            // durch Zeichenentfernen zurechtgebogen.
            if (preg_match('/^0[xX][0-9A-Fa-f]{1,4}$/', $start)) {
                $start = hexdec(substr($start, 2));
            } elseif (preg_match('/^[0-9]{1,5}$/', $start)) {
                $start = (int) $start;
            } else {
                return array(0, bm_t('TEST.M_START_UNGUELTIG'));
            }
            if (!preg_match('/^[0-9]{1,2}$/', $anzahl) || (int) $anzahl < 1) {
                return array(0, bm_t('TEST.M_ANZAHL_UNGUELTIG'));
            }
            $fc = (isset($_POST['roh_fc']) && (string) $_POST['roh_fc'] === '4') ? 4 : 3;
            return bm_befehl_absetzen(array('aktion' => 'roh', 'geraet' => (int) $nr,
                'start' => (int) $start, 'anzahl' => (int) $anzahl, 'fc' => $fc), 12);

        case 'laden':
        case 'entladen':
            $watt = isset($_POST['test_watt']) ? (string) $_POST['test_watt'] : '';
            if (!preg_match('/^[0-9]{1,5}$/', $watt)) {
                return array(0, bm_t('TEST.M_WATT_UNGUELTIG'));
            }
            return bm_befehl_absetzen(array('aktion' => $aktion, 'geraet' => (int) $nr,
                'watt' => (int) $watt));

        default:
            return array(0, bm_t('TEST.M_UNBEKANNT'));
    }
}

/** Mini-SVG: Ladezustand ueber den heutigen Tag (0 bis 24 h, 0 bis 100 %). */
function bm_soc_svg($punkte, $tag = '')
{
    $w = 720; $h = 120; $x0 = 34; $y0 = 8; $pw = $w - $x0 - 8; $ph = $h - $y0 - 20;
    // Der Tagesanfang richtet sich nach dem GEZEIGTEN Tag, nicht nach heute -
    // sonst faellt bei der Tagesauswahl jeder Punkt aus dem Bild.
    $tag0 = (preg_match('/^[0-9]{8}$/', (string) $tag))
        ? (int) strtotime(substr($tag, 0, 4) . '-' . substr($tag, 4, 2) . '-' . substr($tag, 6, 2))
        : strtotime('today 00:00');
    $tagLen = max(1, (int) strtotime('+1 day', $tag0) - (int) $tag0);
    $datum = date('Y-m-d', $tag0);
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;max-width:' . $w
         . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;border-radius:8px;"'
         . ' xmlns="http://www.w3.org/2000/svg">';
    foreach (array(0, 25, 50, 75, 100) as $pct) {
        $y = $y0 + $ph - $ph * $pct / 100;
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . ($x0 + $pw) . '" y2="' . $y
              . '" stroke="#e5e5e5" stroke-width="1"/>';
        $svg .= '<text x="' . ($x0 - 5) . '" y="' . ($y + 3)
              . '" font-size="9" fill="#999" text-anchor="end">' . $pct . '</text>';
    }
    foreach (array(0, 6, 12, 18, 24) as $hh) {
        $ts = ($hh === 24) ? $tag0 + $tagLen : (int) strtotime(sprintf('%s %02d:00', $datum, $hh));
        $x = round($x0 + $pw * ($ts - $tag0) / $tagLen, 1);
        $svg .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . ($y0 + $ph)
              . '" stroke="#eeeeee" stroke-width="1"/>';
        $svg .= '<text x="' . $x . '" y="' . ($h - 6)
              . '" font-size="9" fill="#999" text-anchor="middle">' . $hh . ':00</text>';
    }
    $poly = array();
    foreach ($punkte as $pt) {
        $anteil = ($pt[0] - $tag0) / $tagLen;
        if ($anteil < 0 || $anteil > 1) {
            continue;
        }
        $poly[] = round($x0 + $pw * $anteil, 1) . ','
                . round($y0 + $ph - $ph * max(0, min(100, $pt[1])) / 100, 1);
    }
    if (count($poly) >= 2) {
        $erst = explode(',', $poly[0]);
        $letzt = explode(',', $poly[count($poly) - 1]);
        $svg .= '<polygon points="' . $erst[0] . ',' . ($y0 + $ph) . ' ' . implode(' ', $poly) . ' '
              . $letzt[0] . ',' . ($y0 + $ph) . '" fill="#6dac20" opacity="0.15"/>';
        $svg .= '<polyline points="' . implode(' ', $poly) . '" fill="none" stroke="#6dac20" stroke-width="2"/>';
        $svg .= '<circle cx="' . $letzt[0] . '" cy="' . $letzt[1] . '" r="3" fill="#6dac20"/>';
    } else {
        $svg .= '<text x="' . ($x0 + $pw / 2) . '" y="' . ($y0 + $ph / 2)
              . '" font-size="11" fill="#aaa" text-anchor="middle">'
              . bm_e(bm_t('TEST.KEINE_MESSPUNKTE')) . '</text>';
    }
    return $svg . '</svg>';
}

/**
 * Balkenbild der Zellspannungen eines Moduls.
 *
 * Die Skala setzt bei der kleinsten Zelle an, nicht bei 0 - sonst sind alle
 * Balken gleich hoch und man sieht die Drift nicht, um die es geht.
 */
function bm_zellen_svg(array $zellen, $breite = 720)
{
    if (!$zellen) {
        return '';
    }
    $n = count($zellen);
    $min = min($zellen);
    $max = max($zellen);
    $spanne = max(10, $max - $min);          // mindestens 10 mV, sonst Rauschen
    $unten = $min - $spanne * 0.3;
    $oben = $max + $spanne * 0.3;
    $h = 110; $y0 = 6; $ph = $h - $y0 - 18;
    $bw = max(4, ($breite - 8) / $n - 3);
    $svg = '<svg viewBox="0 0 ' . $breite . ' ' . $h . '" style="width:100%;max-width:'
         . $breite . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;'
         . 'border-radius:8px;" xmlns="http://www.w3.org/2000/svg">';
    $i = 0;
    foreach ($zellen as $nr => $mv) {
        $anteil = ($mv - $unten) / max(1, $oben - $unten);
        $bh = max(2, $ph * $anteil);
        $x = 4 + $i * (($breite - 8) / $n);
        $y = $y0 + $ph - $bh;
        // Die niedrigste und die hoechste Zelle abheben - das sind die
        // beiden, die man sucht.
        $farbe = ($mv === $min) ? '#e0620d' : (($mv === $max) ? '#546e7a' : '#6dac20');
        $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bw, 1)
              . '" height="' . round($bh, 1) . '" fill="' . $farbe . '" rx="2"/>';
        if ($n <= 20) {
            $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($h - 5)
                  . '" font-size="8" fill="#999" text-anchor="middle">' . (int) $nr . '</text>';
        }
        $i++;
    }
    $svg .= '<text x="' . ($breite - 6) . '" y="' . ($y0 + 10)
          . '" font-size="9" fill="#777" text-anchor="end">' . (int) $min . ' &#8211; '
          . (int) $max . ' mV</text>';
    return $svg . '</svg>';
}
