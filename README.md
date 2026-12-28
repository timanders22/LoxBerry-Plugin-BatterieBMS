# LoxBerry-Plugin: Batterie-Heimspeicher (BMS)

Liest das **Batterie-Management-System** eines Hausspeichers unmittelbar aus –
Zellspannungen, Zelltemperaturen, Zyklenzahl, Gesundheitszustand – und kann den
Speicher auf Wunsch zum Laden oder Entladen zwingen, etwa in Verbindung mit
einem Spotpreistarif.

Wechselrichter lassen sich meist per Modbus auslesen. Der Speicher dahinter aber
nur so weit, wie der Wechselrichter ihn durchreicht: Ladezustand und Leistung
ja, die einzelne Zelle so gut wie nie. Wer wissen will, ob eine Zelle abfällt,
muss das BMS selbst fragen.

## Neu in 0.9.65

- **Berichtigt – Speicher antwortet einmal nicht:** Scheitert ein einzelner Abruf, bleibt eine schon gemeldete Störung (Drift, Temperatur, Warnung oder Fehler des BMS) gemerkt. Bisher galt sie danach als behoben und wurde beim nächsten Abruf noch einmal gemeldet. Dasselbe gilt, wenn in einer Antwort nur der betreffende Messwert fehlt.
- **Berichtigt – „antwortet nicht“ erst, wenn es feststeht:** Die Meldung kommt erst, wenn der letzte gelungene Abruf mehr als drei Abfragetakte zurückliegt und der Dienst so lange auch gelaufen ist. In den ersten zehn Minuten nach einem Start des LoxBerry kommt sie nicht. Bisher genügte ein einziger gescheiterter Abruf, auch gleich nach dem Start. Der Healthcheck urteilt nach derselben Regel.
- **Berichtigt – schon gemeldete Störung noch einmal:** War die Merkerdatei der Meldungen leer oder beschädigt, wurde eine anhaltende Störung wiederholt. Und ein offener Zwang, der sich nicht zurücknehmen lässt, wurde bei jedem Durchlauf neu gemeldet, solange der Datenordner nicht beschreibbar war; ebenso das Ende des Ausgleichsladens. Jede dieser Meldungen kommt jetzt nur einmal.
- **Berichtigt – mehrere Speicher beim ersten Lauf:** Was ein Speicher schon beim allerersten Abruf meldet, wird nur gemerkt und nicht angesagt. Bisher galt das nur für den ersten Speicher der Liste, jetzt für jeden. Angesagt wird, was danach neu eintritt. Ein später hinzugefügter Speicher meldet eine Störung, die er schon mitbringt, einmal.
- **Berichtigt – Grund für das Ende des Ausgleichsladens:** Endet das Ausgleichsladen, weil der Dienst neu gestartet wurde, der Ladezustand erreicht ist, der Temperaturschutz greift, der Dienst länger als die Totmannzeit stand oder der Speicher aus der Liste genommen wurde, nennt die Meldung genau das. Bisher stand dort in all diesen Fällen, ein Befehl von außen habe Vorrang gehabt.
- **Mehrere Schreiber:** Die wählbare LoxBerry-Meldung der Schreiber-Wache kommt nur noch, wenn ein weiterer Schreiber dazukommt. Bisher kam sie bei jeder Unterbrechung derselben Runde erneut. Vergessen werden die Schreiber erst, wenn einen Tag lang nur einer davon Befehle geschickt hat. Schalten Sie die Meldung ein, während schon mehrere Schreiber Befehle schicken, kommt sie jetzt auch; bisher blieb sie aus.
- **Ansagen und SignalBot:** Steht dieselbe Meldung mehrfach in der Warteliste, geht sie nur einmal hinaus. Was während einer laufenden Ansage dazukommt, geht gleich danach hinaus und bleibt nicht liegen. Tritt dieselbe Störung kurz nach ihrem Ende wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Ist der MQTT-Broker gerade nicht erreichbar, geht die Meldung an SignalBot hinaus, sobald er wieder da ist; bisher ging sie verloren.
- **Speicher mit neuer Nummer:** Bekommt ein Speicher eine andere Nummer, weil darüber ein Eintrag entfernt oder eingefügt wurde, geht seine Meldung mit: Sie kommt nicht noch einmal, und eine noch wartende geht nicht verloren. Steht unter einer Nummer ein anderer Speicher, gilt die Störung des früheren nicht mehr als seine. Das gilt auch für die Schreiber-Wache.
- **Benachrichtigung im LoxBerry geht nicht verloren:** Lässt sich eine Meldung über den Temperaturschutz oder das Ausgleichsladen gerade nicht im Benachrichtigungszentrum ablegen, versucht das Plugin es bis zu zwölf Stunden lang erneut. Bisher entfiel sie. Ein offener Zwang, der sich nicht zurücknehmen lässt, wird umgekehrt nicht mehr doppelt gemeldet, wenn das Ablegen lange dauert.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **LoxBerry-Benachrichtigung geht nicht mehr verloren:** Nimmt der Webserver des LoxBerry sie gerade nicht an, etwa kurz nach einem Stromausfall, versucht es das Plugin später erneut.

## Neu in 0.9.64

- **Healthcheck in allen Plugins gleich:** Der Healthcheck läuft jetzt über ein gemeinsames Modul. Die Meldungen gibt es in Deutsch und Englisch, ein Fehler nennt den Namen des Plugins, und bricht die Selbstprüfung ab, steht das da statt eines Fragezeichens. Fehlende Haken im MQTT-Gateway V2 stehen jetzt als Hinweis dabei (bisher nur „Noncached“ bei zwei Themen), ein eingetragener Speicher ohne gültiges Profil oder ohne Anschluss als Warnung. Antwortet kein Speicher mehr, ist das ein Fehler, bei einem von mehreren eine Warnung.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- **Healthcheck:** Lässt sich der Dienst gar nicht erst starten, zum Beispiel weil sein Programm fehlt, steht das dort jetzt als Fehler; bisher stand davon nichts da.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 0.9.63

- **Berichtigt:** Im Reiter *Test* war die Zeile zum Abgleich von Reiterleiste, Bereichen und Positivliste seit der letzten Fassung rot, obwohl nichts fehlte. Die Zeile suchte noch die frühere Schreibweise im eigenen Quelltext.

## Neu in 0.9.62

- **Neuer Reiter „Schaubild“:** Er zeigt Ladestand und Zelldrift, jede Zelle mit ihrem Abstand zum Mittel und der benannten schwächsten Zelle sowie Drift, Zellspannungen und Ladestand der letzten 24 Stunden. Warnschwelle, Lade- und Entladegrenze lassen sich als Linie ziehen; Speicher mit Schreibfreigabe lassen sich laden, entladen, sperren und in die Automatik zurückgeben. Das Schalten ist ab Werk aus, ein Probelauf nennt vorher, was geschähe und was es aufhielte, und die Seite führt die letzten 20 Befehle auf.
- **Berichtigt – Aufträge aus der Warteschlange:** Lässt sich eine Auftragsdatei nicht aus der Warteschlange nehmen (etwa wegen falscher Dateirechte), wird der Auftrag nicht mehr ausgeführt, sondern im Protokoll gemeldet. Bisher wäre er bei jedem Durchgang erneut ausgeführt worden.
- Der gelbe Kasten über den Reitern zeigt bei ungültigen Angaben zur Sprachausgabe jetzt den Stand, der wirklich gilt (die Ansage ist aus).
- Der gelbe Kasten und *Einstellungen zurückspielen* nennen jetzt den Grund, aus dem eine Angabe zur Sprachausgabe nicht gilt.
- Das Entfernungsskript und das Dienstskript erkennen das LoxBerry-Verzeichnis nur noch an, wenn darin `config/system/general.json` liegt.
- **Berichtigt:** Der Reiter *Einstellungen* zeigte PHP-Warnungen, wenn der Dienst in der Ausfallpause Einträge ohne Sollwert geschrieben hatte.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 0.9.61

- **Behoben – Reihenfolge der Befehle:** Warteten mehrere Befehle gleichzeitig, arbeitete der Dienst sie in zufälliger Reihenfolge ab; aus „aus“ und dann „ein“ konnte „aus“ als letzter Befehl werden. Jetzt gilt die Reihenfolge, in der sie kamen.

## Neu in 0.9.60

- **Speicheransicht ohne Anmeldung (Auftrag des Hausherrn 13.12.2026), ab Werk aus:** Im Reiter *Einstellungen* schaltet „Speicheransicht ohne Anmeldung anbieten“ die neue Seite `ansicht.php` im unangemeldeten Bereich ein. Sie zeigt dieselbe Speicheransicht wie der Reiter *Test* (derselbe Code, `bm_ansicht.php` liegt dafür jetzt neben `bm_lib.php`) und ist für den Webseitenbaustein der Loxone App gedacht: `http://<loxberry>/plugins/<ordner>/ansicht.php?token=<Ansichtstoken>`, wahlweise mit `&nr=<Speicher>`, `&zeitraum=6h|24h|3t|7t`, `&aktualisieren=0` oder `30` bis `3600` Sekunden (ab Werk 60) und `&lang=de|en`. Die vollständige Adresse samt Token steht im Reiter *Einbindung in Loxone* im neuen Schritt „Speicheransicht in der Loxone App“.
- **Eigenes Ansichtstoken:** Die Seite verlangt ein eigenes Token, nicht das Aktionstoken; es entsteht einmal beim ersten Schreiben der Konfiguration ohne diesen Schlüssel und lässt sich im Reiter *Einbindung in Loxone* neu würfeln. Es steht in der Sicherung und wird beim Zurückspielen übernommen; in Meldungen erscheint es nie mit seinem Wert. Ist die Seite aus, fehlt das Token oder stimmt es nicht, antwortet sie mit HTTP 403 und einem kurzen Satz auf Deutsch und Englisch, ohne Daten; verglichen wird in gleichbleibender Zeit.
- **Was die Seite zeigt und was nicht:** Kopfzahlen, Zellbild, Spannungsfenster, Verlauf und Tabelle aller Module. Sie nennt weder die Adresse des Speichers noch ein Token noch Pfade; scheitert ein Abruf, sagt sie nur das, den Grund nennt der Reiter *Test*. Die Zeitraumwahl steht ohne Verweise da, gewählt wird über die Adresse. Die Seite liest nur, legt nichts an und schreibt nichts; nur ein abgewiesener Aufruf bei eingeschalteter Seite kommt gebremst ins Protokoll. Sie lädt nichts aus dem Netz nach, wird nicht zwischengespeichert und verbietet das Einbetten nicht.
- **Selbstprüfung:** Die neue Zeile „Antwortet die Speicheransicht ohne Anmeldung richtig?“ im Reiter *Test* ruft die Seite am LoxBerry selbst über HTTP ab: mit Token muss HTTP 200 mit der Kennung der Seite kommen, ohne Token HTTP 403, und keine der beiden Antworten darf ein Token enthalten. Bei ausgeschalteter Seite steht dort „entfällt“. Eine weitere Zeile wird rot, wenn Ansichtstoken und Aktionstoken gleich sind.

## Neu in 0.9.59

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.
- **Speicheransicht (Anregung von Hofmanju, GitHub-Issue #6):** Im Reiter *Test* steht vor den Zellspannungen der neue Abschnitt „Speicheransicht“, je Speicher: Kopfzahlen (Zelldrift des Speichers und ab zwei Türmen je Turm gegen die Warnschwelle, höchste und niedrigste Zelle mit Turm, Modul und Zelle, auffälligstes Modul nach größter Spanne, Ladezustand, Leistung, Temperatur, Alter der Daten), ein Zellbild aller Zellen je Turm und Modul (Farbe = Abweichung vom Mittel aller Zellen auf einer symmetrischen Skala in mV, niedrigste und höchste Zelle je Modul umrandet, rechts Spanne, Mittel und Temperatur des Moduls), das Spannungsfenster je Modul (Balken von der niedrigsten bis zur höchsten Zelle, Strich = Modulmittel, Linie = Mittel aller Zellen), der Verlauf mit Zeitraumwahl 6 h, 24 h, 3 Tage, 7 Tage (nur, soweit „Verlauf aufbewahren“ reicht): Drift des Speichers und je Turm mit Warnschwelle und, wenn das Ausgleichsladen eingeschaltet ist, seiner Startschwelle; niedrigste, mittlere und höchste Zelle; Ladezustand – und eine Tabelle aller Module. Die Grafiken entstehen als SVG auf dem LoxBerry, ohne fremde Bibliotheken und ohne Abruf ins Netz. Ein Gerät ohne Zellabfrage und ein Speicher, dessen Zellen noch nicht gelesen sind, zeigen einen Hinweis statt leerer Flächen. Unter jedem Speicher oben auf der Seite führt ein Verweis dorthin. Die Ansicht liest nur und fragt den Speicher nicht selbst. Ohne Anmeldung wird sie nicht angeboten: die Lesezugriffe dieses Plugins verlangen das Token (Entscheidung des Hausherrn vom 17.09.2026).
- **Verlauf um Zellwerte erweitert:** Die Tagesdateien unter `data/plugins/<ordner>/verlauf/` tragen hinter den bisherigen sieben Spalten jetzt die niedrigste, mittlere und höchste Zelle in mV (ohne Zellabfrage die niedrigste und höchste aus den Registern des Geräts) und ab zwei Türmen die Drift je Turm. Die bisherigen Spalten behalten Stelle und Bedeutung; ältere Dateien werden weiter gelesen, ihre Punkte tragen dann keine Zellwerte, und die Ansicht sagt, wie viele das sind. Takt (höchstens ein Punkt alle vier Minuten), Aufbewahrung („Verlauf aufbewahren“, ab Werk 14 Tage) und die Sicherung über das Update bleiben, wie sie waren. Gemessen auf dem Arbeitsrechner mit 365 Tagesdateien zu je 360 Punkten: ein Turm 6,5 MiB im Jahr (bisher etwa 4,5 MiB), zwei Türme 7,3 MiB, acht Türme 9,5 MiB je Speicher. Am Speicher nicht gemessen.
- In der Oberfläche fehlte an einzelnen Stellen das Leerzeichen zwischen zwei Angaben, weil PHP den Zeilenumbruch hinter `?>` verschluckt (etwa „Zustandaus“ statt „Zustand aus“); berichtigt.

## Neu in 0.9.57

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Gespeicherte Einstellungen, die beim Laden nicht gelten (Entscheidung des Hausherrn 23./24.11.2026, Regeln/05 „Lade-Beanstandungen“):** Trägt die Konfigurationsdatei einen ungültigen Wert, arbeitet das Plugin weiter mit einem Wert in seinen Grenzen, sagt es aber jetzt. Ein gelber Kasten über den Reitern nennt jetzt jedes Feld mit gespeichertem und verwendetem Wert, die Selbstprüfung im Reiter *Test* zeigt die Zeile „Gelten die gespeicherten Einstellungen beim Laden so, wie sie gespeichert sind?“ rot, und das Protokoll nennt die Namen einmal je Änderung. Bis 0.9.56 geschah das still – EVCC-Gerät, Ladeleistung und die Grenzen des Spotladens und Ausgleichs wurden geklemmt –, und ein Aktionstoken falscher Form wurde beim Öffnen der Oberfläche durch ein neues ersetzt und die geklemmte Konfiguration in die Datei geschrieben. Ein vorhandenes Aktionstoken bleibt jetzt, wie es ist (gemeldet, wenn seine Form nicht stimmt). Das Vervollständigen ruhte bisher bei einem Token falscher Form; jetzt genügt ein vorhandenes. Das Vervollständigen trägt nur noch fehlende Einstellungen nach und lässt die gespeicherten Werte stehen. Speichern behält bei einem genannten Feld, das Sie nicht ändern, den gespeicherten Wert, und die angezeigten Werte übernimmt nur der Knopf „Angezeigte Werte übernehmen“ mit gesetztem Haken. Token und Zugangsdaten erscheinen in keiner Meldung mit ihrem Wert, das Protokoll nennt keinen Wert. Gemeinsames Sicherungsmodul 1.3.0.
- **Token in falscher Form (Entscheidung des Hausherrn 24.11.2026):** Ein gespeichertes Aktionstoken, das nicht die übliche Form hat, gilt jetzt auch am unangemeldeten Endpunkt weiter und wird im gelben Kasten, im Reiter *Test* und im Protokoll genannt, ohne seinen Wert zu zeigen. Bis 0.9.56 antwortete der Endpunkt darauf mit „kein Token eingerichtet“. Ein Programmzweig, der ein solches Token ersetzen sollte und nie mehr erreicht wurde, ist entfernt.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.

## Neu in 0.9.56

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).

## Neu in 0.9.55

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 0.9.54

- **Behoben – Takt lief während des Updates:** Während einer Aktualisierung ruht jetzt der Minutentakt, bevor irgendetwas angelegt wird. Bis 0.9.53 lief er in der Lücke zwischen dem Löschen der alten Fassung und `postinstall.sh` und legte im Datenordner `befehle/` neu an. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 0.9.53

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 0.9.52

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 0.9.51 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 0.9.51 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 0.9.51

- **Einstellungen sichern und zurückspielen über das gemeinsame Sicherungsmodul** (wie AnkerSolix, EVCC, MarstekVenus und die übrigen Linien der Welle 1). Die Knöpfe bleiben, wo sie waren; geändert hat sich, was beim Zurückspielen geschieht:
  - Die Sicherung trägt im Kopf das Kennzeichen `_plugin` = `LoxBerry-Plugin-BatterieBMS` und die Fassung `_fassung`. Eine Datei mit dem Kennzeichen eines anderen Plugins oder ganz ohne Kennzeichen wird als Ganzes abgewiesen; bis 0.9.50 wurde sie gelesen wie eine eigene.
  - Sicherungen aus 0.9.30 bis 0.9.50 werden als ältere eigene Sicherung erkannt (am Kopftext und am Kopfschlüssel `_profile`) und angenommen; die Meldung sagt es. **Sicherungen aus 0.9.13 bis 0.9.29 trugen keinen Kopf und werden jetzt abgewiesen**; sie sind von einer fremden Datei nicht sicher zu unterscheiden.
  - **Die eigenen Profile stehen jetzt im Teil `profile`**, nicht mehr im Kopfschlüssel `_profile`. Ältere Sicherungen mit `_profile` werden beim Zurückspielen übersetzt; ihre Profile kommen wie bisher in den Datenordner. Eine mit 0.9.51 erstellte Sicherung lässt sich in 0.9.50 und älter nicht zurückspielen (unbekannte Schlüssel).
  - Ein unbekannter Schlüssel oben, in den Sprachansagen oder in einer Gerätezeile wird verworfen und mit Namen genannt; die übrige Datei wird zurückgespielt. Bis 0.9.50 wies ein unbekannter Schlüssel oben oder in den Sprachansagen die ganze Datei ab, und ein unbekanntes Feld einer Gerätezeile ging still in die Konfiguration.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige bleibt und wird genannt. Bis 0.9.50 galt das nur für das Aktionstoken, ein leeres Themenpräfix wies die Datei ab. In den Gerätezeilen gilt die Regel nicht, dort steht ein leeres Feld wie bisher für die Vorgabe des Profils.
  - **Fehlende Schlüssel (Verhaltensänderung, Entscheidung des Hausherrn 14.11.2026):** Was eine frühere Fassung noch nicht kannte – Schreiber-Wache, die Schalter und Werte aus 0.9.38, die Sprachansagen und `mqtt_praefix_alt` –, behält beim Zurückspielen den geltenden Wert, und die Meldung nennt die Namen. Bis 0.9.50 fielen die Schreiber-Wache und `mqtt_praefix_alt` still auf die Werkseinstellung. Fehlt ein Schlüssel, den jede Fassung mit Kopf geschrieben hat (darunter das Aktionstoken und die Speicherliste), wird die Datei mit seinem Namen abgewiesen; bis 0.9.50 trat still die Werkseinstellung ein, beim Aktionstoken blieb das bisherige. Ein leeres Aktionstoken lässt wie bisher das bisherige stehen.
  - Zurückgespielt wird nur mit gesetztem Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“ unmittelbar vor dem Knopf; ohne ihn bleibt alles, wie es ist.
  - Nach dem Zurückspielen sagt die Meldung, was mit dem Dienst ist: läuft er, liest er die Einstellungen bei jedem Umlauf neu, sie gelten ohne Neustart; eigene Profile aus der Sicherung kennt er erst nach einem Neustart. Läuft er nicht, gelten sie, sobald er startet. Bis 0.9.50 hieß es pauschal „Den Dienst danach neu starten“. Der Dienst wird wie bisher nicht von selbst neu gestartet.
  - Wie bisher: jeder Wert wird wie im Formular geprüft, jede Gerätezeile ebenso; eine Datei mit Sprechtoken wird abgewiesen; eine halb gültige Datei ändert gar nichts; ein Speicher mit offenem Zwang wird nicht von seiner Nummer verdrängt.
- Gemessen mit dem gemeinsamen Prüfstand (`Werkzeuge/sicherung_pruefstand.py`) unter PHP 7.4 und 8.4 auf dem Arbeitsrechner, der über einen Webserver die echten Knöpfe drückt, und mit einer eigenen Probe für die Übersetzung von `_profile`. **Am Gerät nicht gemessen.**

## Neu in 0.9.50

- **Energie geladen und entladen je Turm (Issue #5):** Ab zwei Türmen (Spalte *Türme*) neue Werte `TURM1EGELADEN`, `TURM1EENTLADEN`, `TURM2EGELADEN` … in kWh wie `EGELADEN`/`EENTLADEN`, **ganz hinten** in der Statuszeile nach `TURMnUZDIFF` des letzten Turms; die Zeile bis dorthin ist dieselbe wie in 0.9.49. Unter MQTT `geraetN/turm/T/egeladen` und `geraetN/turm/T/eentladen`, Messwerte, nicht retained. Die Importvorlage (Virtueller HTTP-Eingang) und die Liste im Reiter *Einbindung in Loxone* führen die Felder je Turm, die MQTT-Namenstabelle die beiden Themen; der Reiter *Test* zeigt sie in der Turmtabelle und stellt in einer grauen Zeile die Summe der Türme neben `EGELADEN` und `EENTLADEN`. Bei einem Turm entsteht kein neues Feld und kein neues Thema. Die neuen Werte lösen nichts aus.
- Gelesen wird nichts zusätzlich: die Werte stehen im ersten Zelldatenblock jedes Turms, den der Dienst ohnehin liest – Wort 14/15 (geladen) und 16/17 (entladen) nach dem Verwerfen der Längenworte, unteres Wort zuerst, 1 Wh je Einheit. Quellen: redpomodoro/byd_battery_box (`bydboxclient.py`, `update_bms_status_data`) und ioBroker.bydhvs (`docs/byd-hexstructure.md`, „Tower basic information“, und `main.js`). Beide sind Rückbau aus mitgeschnittener Kommunikation, kein Herstellerdokument. **Am Gerät nicht gemessen**; Stand im Profil: aus Quelltext zweier Projekte, an einer Anlage nicht gemessen (im Reiter *Einbindung in Loxone* und im Kommentar der Importvorlage als *ungeprüft*).
- **Stand von `EGELADEN` und `EENTLADEN` (Issue #3):** An einer BYD HVM stimmten beide Werte mit den Rohregistern überein; Wortfolge und Faktor sind damit an einer Anlage gemessen. Beide Felder stehen im Profil jetzt als *an einer Anlage gemessen (BYD HVM, 12.11.2026)*, `EENTLADEN` bisher als *ungeprüft*. Gegen Fronius Solar.web liegt die geladene Energie bei 98,9 % der dort gespeicherten, die entladene bei 93,6 % der dort bezogenen; woher der Unterschied beim Entladen kommt, ist nicht geklärt. Im Kommentar von `BMS_n_EENTLADEN` in der Importvorlage entfällt damit der Vermerk *(ungeprüft)*; wer die Vorlage schon importiert hat, muss nichts ändern.
- Ein eigenes Profil kann für ein Feld jetzt auch `"stand": "gemessen"` und dazu `"beleg"` (1 bis 80 Zeichen) tragen; beschrieben in `data/profile/BEISPIEL_eigenes_profil.txt`. Ein Profil als Ganzes kennt weiter nur *dokumentiert* und *unbestaetigt*.
- **Hilfe:** BE Connect Plus 2.0.14 zeigt nach dem Umschalten auf ein anderes BMS zunächst noch die Daten des vorher gelesenen – erst vergleichen, wenn die Seriennummer im Kopf gewechselt hat; meist genügt die Zeile *Kommen alle Türme an?* im Reiter *Test* (Issue #1). Zum Gesundheitszustand je Turm steht die Beobachtung eines Anwenders in der Hilfe, als seine Deutung gekennzeichnet (Issue #5).
- **Reiter *Einbindung in Loxone*:** Der Text sagte, das MQTT-Gateway erzeuge die Namen der virtuellen Eingänge selbst. Er sagt jetzt: den Virtuellen Eingang in Loxone Config mit genau dem Titel anlegen, den das Gateway vergibt.
- Gemessen an einer nachgebauten BCU mit vorgegebenen Energieworten je Turm unter PHP 7.4 und 8.4 auf dem Arbeitsrechner und gegen 0.9.49 gehalten, die Wortfolge in beide Richtungen; der Selbsttest des Dienstes hat einen Rechenfall dazu.

## Neu in 0.9.49

- **Verhalten geändert, nur bei Anlagen mit mehreren Türmen:** Warnschwelle *Zelldrift* und Ausgleichsladen richten sich nach der Drift innerhalb jedes Turms (`TURMnUZDIFF`), nicht mehr nach `UZDIFF` über alle Türme. Es reicht ein Turm über der Schwelle, und die Meldung nennt ihn: Sammelmerker `ALARM` mit `alarmtext`, Gerätealarm `bmsalarm` mit `bmsalarmtext`, Ansage, Reiter *Test* und die Meldungen zu Beginn und Ende des Ausgleichsladens. Das Ausgleichsladen endet erst, wenn jeder Turm unter der Rückkehrschwelle liegt. `UZDIFF` bleibt, was es war – der Abstand über alle gelesenen Module –, steht weiter in Statuszeile, MQTT und Oberfläche und löst nichts mehr aus. Beispiel: zwei Türme mit je 30 mV Drift, die über alle Türme 70 mV auseinanderliegen, lösten in 0.9.48 bei einer Warnschwelle von 50 mV Warnung und Ausgleichsladen aus, in 0.9.49 nicht. Entscheidung des Hausherrn vom 12.11.2026; die Begründung ist ein Schluss, nicht gemessen: jeder Turm gleicht seine Zellen mit der eigenen BMU aus, die Drift über alle Türme mischt Zellen, die nichts miteinander zu tun haben.
- Bei einem Turm (Vorgabe, Spalte *Türme* leer oder 1) ändert sich nichts: Warnung, Ansage, Ausgleichsladen, Texte, Statuszeile und MQTT sind dieselben wie in 0.9.48.
- Neue Felder in Statuszeile, MQTT und Importvorlage gibt es nicht; neu sind nur Texte (`ALARM.DRIFT_TURM`, `DIENST.AUSGLEICH_START_TURM`, `DIENST.AUSGLEICH_ENDE_TURM`, `TEST.A_DRIFT_TURM`, `ANSAGEPLUGIN.SATZ_DRIFT_TURM`). Liegt nach dem Umstellen auf mehrere Türme noch kein Turmwert vor, urteilt bis zum nächsten Zellabruf nichts über die Drift.
- Das Ausgleichsladen urteilt über die Drift des Speichers, den es lädt. Das eingebaute BYD-Profil nimmt keine Befehle an; mehrere Türme und Ausgleichsladen treffen sich deshalb nur bei einem eigenen Profil mit BYD-Zellabfrage und Steuerung.
- **Am Gerät nicht gemessen.** Gemessen an einer nachgebauten BCU mit vorgegebenen Zellspannungen je Turm unter PHP 7.4 und 8.4 auf dem Arbeitsrechner und gegen 0.9.48 gehalten; der Selbsttest des Dienstes hat einen Rechenfall dazu.

## Neu in 0.9.48

- **BYD mit mehreren Türmen (Issue #1, #4):** Beim Speicher gibt es die Spalte *Türme*. Leer oder 1 bleibt wie bisher: gelesen wird nur Turm 1 (BMS-Index 1), Statuszeile, Zellantwort und MQTT-Themen sind dieselben wie in 0.9.47, nur um die beiden Energiezähler ergänzt. Ab 2 fragt der Dienst die BCU für jeden Turm mit dem BMS-Index 1 bis n nacheinander über dieselbe Verbindung ab und nummeriert die Module fortlaufend (Turm 1: Module 1–7, Turm 2: 8–14, Turm 3: 15–21 bei 7 Modulen je Turm). Je Turm kommen Ladezustand, Gesundheitszustand, Zahl der gelesenen Module und Zelldrift dazu: hinten in der Statuszeile als `TURM1SOC`, `TURM1SOH`, `TURM1MODULE`, `TURM1UZDIFF` … (nach `SOLLART`), unter MQTT als `geraetN/turm/T/soc`, `soh`, `module`, `uzdiff`, in der Importvorlage und im Reiter *Test*. Ladezustand und Gesundheitszustand stehen im ersten Zelldatenblock, der ohnehin gelesen wird; eine zusätzliche Anfrage gibt es nicht. Bestehende Namen behalten ihre Bedeutung: `MODULE` nennt bei BYD weiter das Register 0x0010, `ZELLEN` und `UZDIFF` zählen über alle gelesenen Module. Stehen die Türme bei verschiedenem Ladezustand, kann `UZDIFF` damit einen Abstand zeigen, der keine Zelldrift ist; Warnschwelle und Ausgleichsladen richten sich weiter nach `UZDIFF`, die Drift je Turm steht in `TURMnUZDIFF`. Erlaubt sind 1 bis 8 Türme, mehr als einer nur bei einem Profil mit BYD-Zellabfrage; anderes weisen Formular und Zurückspielen ab. Scheitert ein Turm, gilt der ganze Zellabruf als gescheitert, die vorigen Zelldaten bleiben, und das Protokoll nennt den Turm. Liefert ein Turm dieselben Zellspannungen wie Turm 1, steht das im Protokoll und als Kreuz im Reiter *Test*.
- **Energie geladen und entladen gesamt (Issue #3):** Neue Felder `EGELADEN` und `EENTLADEN` in kWh (Statuszeile hinter `TBAT`, MQTT `geraetN/egeladen` und `geraetN/eentladen`). Bei BYD aus 0x0511/0x0512 und 0x0513/0x0514, unteres Wort zuerst, Faktor 0,1 kWh. Die Deutung ist an einer Ablesung an einer HVM hergeleitet: 0x0511 = 53095 und 0x0512 = 3 ergeben 24 970,3 kWh, Fronius Solar.web nennt seit Inbetriebnahme 25,25 MWh gespeicherte Energie (98,9 %); oberes Wort zuerst ergäbe 348 GWh, Faktor 1 oder 0,01 das Zehnfache oder ein Zehntel. Für die entladene Energie gibt es keinen Vergleichswert; das Feld steht deshalb im Profil als *ungeprüft* (Reiter *Einstellungen*, *Test* und der Kommentar in der Importvorlage sagen es). `ZYKLEN` bleibt bei BYD leer.
- Ein eigenes Profil kann für ein einzelnes Feld einen eigenen Stand (`"stand": "unbestaetigt"`) tragen; die Beschreibung steht in `data/profile/BEISPIEL_eigenes_profil.txt`.
- Gemessen an einer nachgebauten BCU mit den Werten aus den Issues unter PHP 8.3 (WSL auf dem Arbeitsrechner), der Selbsttest des Dienstes mit den neuen Rechenfällen zusätzlich unter PHP 7.4, 8.4 und 8.5; an einem Gerät ist diese Fassung noch nicht gelaufen.

## Neu in 0.9.47

- **Konfiguration wird beim Dienststart vervollständigt:** Fehlen in `batteriebms.json` Einstellungen, die eine neuere Fassung mitbringt, trägt der Dienst sie beim Start einmal in die Datei ein, samt Zweitschrift; das Protokoll nennt die ergänzten Namen in einer Zeile, nie Werte. Bisher ergänzte das Plugin fehlende Einstellungen nur beim Lesen; in die Datei kamen sie erst beim nächsten Speichern im Formular.
- Eingetragen wird, womit das Plugin bisher schon gearbeitet hat: die Vorgabe, bei `endpunkt_ein` und `mqtt_ein` die Lese-Regel für bestehende Anlagen (HTTP-Lesezweig bleibt an, MQTT bleibt aus). Alle übrigen Werte bleiben so in der Datei, wie sie dort stehen, auch Werte außerhalb der Grenzen und Schlüssel, die das Plugin nicht kennt. Leere Objekte (`{}`) bleiben dabei leere Objekte, oben wie verschachtelt, und werden nicht zu einer leeren Liste (`[]`). Eine fehlende oder beschädigte Datei und eine Datei ohne gültiges Aktionstoken werden nicht angefasst; das bleibt Sache der Selbstheilung. Gemessen in einem nachgebauten LoxBerry-Baum unter PHP 7.4 und 8.4; am Gerät noch nicht gemessen.

## Neu in 0.9.46

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 0.9.45

- BYD: Lehnt die BCU einen späteren Zelldatenblock ab (gemeldet an einer HVM mit 7 Modulen je Turm, Block 5), werden die schon gelesenen Blöcke jetzt ausgewertet. Bis 0.9.44 kamen dann gar keine Zelldaten an. Der Abbruch steht weiter im Protokoll, als Hinweis statt als Fehler. Scheitert schon der erste Block, bleibt es ein Fehler (Issue #2).
- BYD: `ZYKLEN` wird nicht mehr geliefert. Das Register `0x0511` ist laut einer Messreihe an einer HVM ein Energiezähler, der nur beim Laden steigt, keine Zyklenzahl. Bei kleinen Anlagen ging der Zählerstand bisher als Zyklenzahl durch. Das Feld bleibt bei BYD leer (Issue #3).
- Selbsttest: Die absichtliche Probe mit ungültigem Text schreibt keine Fehlerzeile mehr ins Protokoll. Bisher stand nach jedem Selbsttest „selbsttest.json ließ sich nicht als JSON schreiben“ darin, obwohl die Prüfung bestanden war.

## Neu in 0.9.44

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 0.9.43

- **Huawei: Steuern gesperrt, bis es am Gerät gemessen ist.** Die bisherigen Register setzten nur die höchste Lade- und Entladeleistung (47075, 47077) und den Arbeitsmodus (47086), das erzwingt nichts, und „Automatik“ stellte die Leistungen nicht zurück: nach einer Sperre konnte der Speicher nicht mehr entladen, obwohl das Plugin „Automatik“ meldete. Gelesen wird weiter; Laden, Entladen und Sperren werden abgewiesen, die Reiter *Einstellungen* und *Test* sagen es. **Wer mit einer früheren Fassung gesteuert hat, prüft in der Hersteller-App die höchste Lade- und Entladeleistung und den Arbeitsmodus.** Gemessen ist das nicht: gegengelesen an der Bibliothek huawei-solar-lib. Andere Hersteller sind nicht betroffen.
- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Formular:** Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.

## Neu in 0.9.42

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 0.9.41

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 0.9.40

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt *Sprachansagen*, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Speicher zu warm und Fehlerbits (dringend, also auch nachts), Zelldrift, Warnbits, zu kalt, Speicher antwortet nicht, Ausgleichsladen beendet oder abgebrochen; je Speicher und Grund nur beim Eintritt.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Abschnitt *Sprachansagen* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage spricht immer. Ausgabeart, Ziele und Regeln reisen in der Sicherung mit, das Sprechtoken nie.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.
* **Berichtigt:** Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist.


## Neu in 0.9.39

Pflegefassung der Nachtwelle (29.10.2026), ohne neue Funktion und ohne Änderung am Verhalten:

* **Befehlsbrücke 1.0.2** (gemeinsame Stammfassung): Die Vorlage „Befehle (MQTT)“ (`VQ_BMS_MQTT.xml`) kommt jetzt
  mit Windows-Zeilenenden (CRLF) wie die Ausfuhren der Loxone Config. Titel, Adresse und Befehle sind unverändert,
  ein Neuimport ist nicht nötig. Der Selbsttest der Brücke prüft die Zeilenenden mit.

## Neu in 0.9.38

* **Temperaturschutz beim Zwang (Vorrang):** ein Ladezwang wird abgewiesen, solange die niedrigste Zelltemperatur unter
  der Ladegrenze liegt, Laden und Entladen, solange die höchste über der Grenze liegt – und ein laufender Zwang wird
  in diesem Fall in die Automatik zurückgenommen (LoxBerry-Meldung). Nur ein frischer, plausibler Messwert sperrt;
  fehlt TMIN/TMAX, gilt die Pack-Temperatur. Die Ladegrenze ist jetzt auch unter 0 °C einstellbar (-30 bis 30 °C).
* **MQTT-Gateway V2:** Namenstabelle mit den Namen, die das Gateway vergibt, V2-Hakenliste (16 Datenpunkte fürs
  Musterprojekt, `status/ok` und `geraet1/ok` „Noncached“), Lebenszeichen `status/zaehler|ok|alter|ts` im festen
  60-s-Takt, `geraetN/alter`, `geraetN/tbat`. **-1-Regel:** ein Feld ohne Wert geht als -1 (Temperaturen -999) hinaus;
  ein einzelner Aussetzer lässt die Werte stehen, ein Ausfall (länger als drei Abruftakte) setzt sie einmal auf -1/-999.
  Die Abo-Datei `<praefix>/#` ist nur noch der Rückfall für Gateway V1. Neu: `temp_schutz`, `ausgleich`, `spotladen`
  und die Zellansicht kompakt je Modul (`geraetN/modul/M/zellen`, fürs Dashboard).
* **Befehlsbrücke 1.0.1:** laden, entladen, sperren, automatik, lebenszeichen, batteriemodus und abruf aus Loxone über
  das MQTT-Gateway V2 – ohne Token in der Projektdatei (Haken „Befehle über MQTT annehmen“, ab Werk aus). Dieselbe
  Annahme wie der HTTP-Endpunkt; der Dienst bleibt der einzige Modbus-Schreiber. Seine Warteschlange liegt jetzt in
  `auftraege/` (der Ordner `befehle/` gehört der Brücke).
* **HTTP-Lesezweig:** `status`, `zellen`, `liste`, `summe` und `roh` antworten nur mit „HTTP-Lesezweig für Loxone
  annehmen“ – bestehende Anlagen behalten ihn beim Update, eine Neuinstallation hat ihn aus. `evcc`, `?selftest=1` und
  die Befehle mit Token bleiben offen.
* **Spotpreis-Laden im Plugin** (ab Werk aus): Abnehmer von `haus/strompreis` über eine Dauerverbindung des Dienstes;
  lädt, solange der Endpreis unter der Grenze liegt (wahlweise nur in den k günstigsten Stunden). Befehle von außen
  haben Vorrang.
* **Ausgleichsladen** auf 100 % bei hoher Zelldrift (ab Werk aus, 80/30 mV, höchstens 240 min, alle 7 Tage).
* **Neue Profile (ungeprüft am Gerät):** Sungrow SBR über den SH-Hybridwechselrichter und Victron GX (z. B. Pylontech
  über CAN). Profilschlüssel `leer` (Leerwerte des Geräts) und Leseblock `optional`; Werte außerhalb des Bereichs
  einer Messgröße bleiben leer.
* `bin/healthcheck`, Fehler des Minutenwächters nach `cron.err`, „Sollwert verwerfen“ für einen Zwang, den das Plugin
  nicht zurücknehmen kann, und etliche Korrekturen (Upgrade-Abbruch ohne Wurzel/Marke, BYD-Frosttemperaturen,
  Verlaufsbild an Umstelltagen, Mitschnitt endet binnen 2 s).

## Neu in 0.9.37

Textnachzug zum Musterprojekt, Reiter **Einbindung in Loxone**, Seite „BatterieBMS Spotpreis-Laden“: Spotpreis aWATTar liefert die
Werte jetzt über MQTT. Nr. 3 ist deshalb ein Virtueller Eingang `spot_awattar_cur_boerse` (bisher Virtueller HTTP-Eingang-Befehl
`SPOT_CURB` aus der Vorlage „Spotpreis aWATTar“): Virtuellen Eingang mit dem Namen aus der Namenstabelle im Reiter ‚Einbindung in Loxone‘ des Plugins Spotpreis aWATTar (ab 1.2.38) anlegen.
Kasten, Hinweise und Bild der Seite sind nachgezogen. Das Plugin selbst und seine Vorlagen sind unverändert.

## Neu in 0.9.36

Reiter „Einbindung in Loxone“: Vollausstattung aus dem
[LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt) – zwei Baustein-Listen
(„Werte und Meldungen“, „Laden nach Spotpreis“) mit zwei Bildern und
Schritt-für-Schritt-Anleitung.

## Neu in 0.9.35

Baustein-Liste in der Schreibweise des Leitungswerkzeugs.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Spalte „Eingänge verbinden mit“ nennt die
  Quellen in fester Form: `Ausgang von #7` statt „I ← #7“, `I1 = #9, I2 = #10` statt „I1 ← #9, I2 ← #10“,
  am Statusbaustein `V1 = #1, V2 = #2`. Gleiche Bausteine, gleiche Verbindungen.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.34

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen, vor der Legende.
* Die Statuskacheln über den Reitern (Dienst, letzter Abruf, Speicher, Steuerung, MQTT) stehen schon und
  bleiben unverändert.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.33

Energie-1 Teil C1 (Verbesserungsliste `Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidung 25).
Gemessen an einer Speicher-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Speicher.

* **Schreiber-Wache:** Befehle dürfen eine Kennung tragen (`&von=<kennung>`,
  1–32 Zeichen; ungültig ergibt 400 `ERR=VON`). Kommen innerhalb von 15 Minuten
  (einstellbar) Sollwerte von mehr als einem Schreiber, meldet das Plugin es im
  Protokoll, im Reiter Test („Schreiber der letzten 24 Stunden“) und in der
  Antwort (`;SCHREIBER=n`); abgewiesen wird dabei nichts. Eine LoxBerry-Meldung
  ist zuschaltbar (ab Werk aus).
* **Führung** (ab Werk „beide“, wie bisher): Wer den Speicher führt – Loxone oder
  EVCC. Sollwerte gegen die Führung werden gemeldet; mit **„Fremde Schreiber
  abweisen“** (ab Werk aus) bekommen sie 409 `GRUND=FREMDSCHREIBER`. Rücknahmen
  (automatik, watt=0, batteriemodus=1), Totmann und Notbremse sind nie betroffen.
* Die Loxone-Vorlage setzt `&von=loxone`; in einer bestehenden Einbindung genügt
  es, `&von=loxone` an die Befehle anzuhängen. Steuert EVCC den Speicher, kommt
  dort `&von=evcc` an die Adresse.
* Ist der Merker der Wache unbrauchbar, geht der Sollwert trotzdem
  (`;WACHE=MERKER`). Kein neues MQTT-Thema.
* Hinweis: Eine mit dieser Fassung erstellte Sicherung lässt sich in 0.9.32 und
  älter nicht zurückspielen (unbekannte Felder).

## Neu in 0.9.32

Verbesserungen aus dem Durchgang (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidungen 16 und 19).
Gemessen an einer Speicher-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Speicher.

* **Befehlsbremse:** Derselbe Sollwert (laden/entladen mit Watt, sperren,
  batteriemodus 2/3) geht innerhalb von 60 s nach dem letzten Schreiben nicht
  erneut an den Speicher; die Antwort trägt `;UNVERAENDERT=1`, ein 429 gibt es
  nicht. Der Sollwert wird dabei weiter aufgefrischt (Totmannschaltung), ein in
  der Schreibbremse wartender anderer Wert entfällt. Rücknahmen (automatik,
  Watt 0, batteriemodus 1) und der Reiter Test werden nie unterdrückt; die
  Schreibbremse bleibt.
* **Nach einer Beanstandung wird nichts gespeichert:** Steuer- und
  Anführungszeichen in Adresse und Port, ungültige Auswahlwerte (Vorzeichen,
  Schreiben), halbe Speicherzeilen und leere EVCC-Felder werden beanstandet statt
  still bereinigt; die Eingaben kommen markiert zurück. Eine Zeile entfällt nur,
  wenn sie ganz leer ist.

## Neu in 0.9.31

Verbesserungen aus dem Durchgang vom 30.09.2026 (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`). Gemessen an einer
Modbus-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Gerät.

* **Benachrichtigung, wenn ein Zwang hängen bleibt:** Scheitert nach Ablauf der
  Totmannzeit die Rücknahme, legt das Plugin eine LoxBerry-Benachrichtigung ab –
  einmal je Zwang. Bei Totmannzeit 0 kommt keine.
* **Rücknahmen gehen auch vor dem ersten Lesen:** `automatik`, `batteriemodus=1`
  (auch `normal`) und `laden`/`entladen` mit `watt=0` werden nach einem Neustart
  sofort angenommen und eingereiht – etwa wenn EVCC einen Zwang aufheben will.
  Alle anderen schaltenden Befehle antworten bis zum ersten Lesen weiter mit 503.
* **Notbremse im Reiter Test:** roter Knopf „Zwang jetzt überall aufheben“ mit
  Bestätigungshaken; je Speicher eine Ergebniszeile.
* Nach einer Beanstandung stehen die eingetippten Werte wieder im Formular, das
  Feld ist rot umrandet; gespeichert wird nichts. „Einstellungen sichern“ warnt
  gelb, wenn ein gespeicherter Wert das Zurückspielen nicht bestünde.
* Berichtigt: Das Token besteht aus 1–64 Zeichen (Buchstaben, Ziffern, Punkt,
  Bindestrich, Unterstrich).

## Neu in 0.9.30

Durchgang vom 30.09.2026 mit vier Prüfern (Code, Oberfläche, Installer,
MQTT). Gemessen an einer Modbus-Attrappe, nicht an einem echten Speicher.
Befunde mit Datei:Zeile:
`Pruefung-Durchgang-2026-09-29/BatterieBMS_BEFUNDE_UND_VERBESSERUNGEN.md`.

**Modbus-Speicher lieferten nie Messwerte.** Seit mindestens 0.9.14 wurde
jedes Profilfeld übersprungen (`isset` auf einen mit `null` vorbelegten
Eintrag). Trotzdem stand `OK=1`. Deshalb griff auch das Ladezustandsfenster
(`soc_min`/`soc_max`) nie: `entladen 800` bei 5 % Ladezustand wurde
geschrieben. Jetzt kommen die Werte, und der Befehl wird abgewiesen.
Pylontech war nicht betroffen.

**Zwangsbetrieb hält, was er verspricht**

* Das Ladezustandsfenster gilt auch **während** eines laufenden Zwangs.
  Verlässt der Ladezustand es, nimmt der Dienst den Zwang zurück und
  protokolliert das.
* Die Rücknahme auf Automatik ist **immer** erlaubt, auch wenn die Steuerung
  oder das Schreiben abgeschaltet ist. Bisher sperrte gerade die naheliegende
  Notbremse die Rücknahme mit.
* Der Dienst merkt sich einen offenen Zwang mit der Adresse des Speichers.
  Wird der Speicher aus der Liste genommen oder ist die Konfiguration kaputt,
  nimmt er ihn trotzdem zurück. Das Formular verdichtet die Liste nicht, solange
  ein Zwang offen ist.
* `dienst.sh stop` wartet je Speicher lange genug. Bleibt ein Zwang stehen,
  sagt es das mit dem Namen des Speichers und Rückgabewert 3, und der Dienst
  bleibt als „soll laufen“ vermerkt.
* Ein Update behält die Spur eines offenen Zwangs und meldet ihn.
* **Grenze:** Ob Huawei oder BYD einen Zwang nach einer Frist selbst aufheben,
  ist am echten Gerät nicht gemessen. Der Endpunkt beantwortet `automatik` erst,
  wenn der Dienst den Speicher einmal gelesen hat.

**Freigaben und Sicherung**

* Beim Zurückspielen und beim Lesen gilt `schreiben` nur als `0` oder `1`.
  Bis 0.9.29 gab eine Sicherung mit `"schreiben": "nein"` das Schreiben frei,
  während die Seite „Nein“ zeigte.
* Das Aktionstoken wird geprüft (1 bis 64 Zeichen aus Buchstaben, Ziffern,
  Punkt, Bindestrich, Unterstrich). Eine Liste als Token öffnete den Endpunkt
  nicht mehr.
* Die Sicherung trägt einen lesbaren Kopf und die eigenen Profile. Fehlt auf
  der Zielanlage ein Profil, nennt die Abweisung seinen Namen.

**Endpunkt und MQTT**

* `OK=0` ab dem Dreifachen des Takts für alle Zeilen. Ohne Daten antworten auch
  `liste`, `roh` und `evcc` mit 503. `SOLLART=4` („unvollständig“) liegt jetzt
  im Bereich der Vorlage.
* Nur Änderungen gehen hinaus; der volle Satz geht höchstens alle 10 Minuten,
  das Lebenszeichen höchstens alle 30 s. Gemessen bei 5 s Takt: vorher 403,
  nachher 35 Datagramme je Minute.
* Entfernter Speicher, EVCC aus, Präfixwechsel, MQTT aus: Die betroffenen
  Themen werden abgeräumt. Die Abodatei `mqtt_subscriptions.cfg` führt das
  Plugin selbst.
* Scheitert die Rückfrage beim Broker, gehen nicht mehr in jedem Takt leere
  Werte hinaus; das Protokoll nennt den Grund im Klartext.

**Oberfläche und Installation**

* Jedes Absenden endet mit einer Umleitung. F5 würfelt kein neues Token und
  setzt keinen zweiten Ladezwang.
* Falsche Eingaben werden abgewiesen und benannt, statt still verbogen zu
  werden. Der Reiter Test zeigt „nicht feststellbar“ grau, nie als Kreuz,
  und hat die Pflichtzeilen (Cron-Eintrag, Formularmerkmal, Reiter).
* Eine Neuinstallation spielt keine alten Einstellungen mehr ein
  (`preinstall.sh`, `.alt`). Eine kaputte Konfiguration überschreibt beim
  Update nicht mehr die heile Zweitschrift.

## Neu in 0.9.29

Die Rückfrage beim Broker, ob ein früher zurückbehaltener Wert (`ok`,
`fehlertext`, `alarm`, `alarmtext`) noch dasteht, liest jetzt die Antwort auf das
Abonnement (SUBACK). Lehnt der Broker das Lesen ab (Rückgabe 0x80, etwa durch eine
Zugriffsregel) oder antwortet er nicht zu jedem Thema, gilt er als „nicht zu
fragen“: kein Merker „vom Broker bestätigt“, der Altwert wird weiter unmittelbar
vor dem gültigen Wert gelöscht, das Protokoll sagt es, und die Deinstallation meldet
nicht mehr „der Broker bestaetigt“, sondern dass sie nicht nachlesen konnte. Bis
0.9.28 galt eine Ablehnung als „nichts belegt“ (gemessen in WSL,
`Pruefung-BatterieBMS-0.9.29`, Fälle S3, S4, S7, S9, S11).

## Neu in 0.9.28

**Ein Schreibbefehl, der zu lange gewartet hat, geht auch im laufenden Betrieb nicht mehr an den
Speicher.** Seit 0.9.25 verwarf der Dienst beim Start jeden Befehl, der älter als 60 Sekunden
war. Im Lauf galt die Grenze nicht, weil der Dienst jeden Eintrag „nach höchstens einem
Durchlauf" abholt — nur ist ein Durchlauf keine Zeitgrenze: ein Speicher, der nicht antwortet,
hält ihn bis zur Zeitüberschreitung auf, zweimal je Speicher. In WSL gegen eine Modbus-Attrappe
gemessen (`Pruefung-BatterieBMS-0.9.28/`, Fall H1): zwei stumme Speicher bei 25 s
Zeitüberschreitung, ein frisch eingereihtes „Laden 500 W" lag 95 s in der Warteschlange und ging
danach als zwei Schreibbefehle hinaus. Ebenso ein Nachholauftrag der Schreibbremse (Fall H3).

Jetzt wird jeder Befehl **unmittelbar vor seiner Ausführung** auf sein Alter geprüft, auch ein
Nachholauftrag. Über 60 Sekunden wird er verworfen und protokolliert, etwa
`Warteschlange im Lauf: Befehl laden (Speicher 2, 500 W, Quelle Loxone) ist 89 s alt, aelter als
60 s - VERWORFEN, nicht an den Speicher geschickt.` Ein Nachholauftrag zählt ab dem Ablauf der
Schreibbremse, nicht ab dem Einreihen: er wartet dort absichtlich, und bei einer Bremse über
60 Sekunden fiele sonst jeder abgefangene Befehl weg (Fall H5: Bremse 120 s, der zweite Befehl
geht nach Ablauf der Bremse hinaus).

**MQTT: was der Dienst über seinen eigenen Abruf sagt, geht nicht mehr zurückbehalten hinaus.**
`geraetN/fehlertext` (der Text der eigenen Abrufstörung, mit „noch N s"), `geraetN/alarm` und
`geraetN/alarmtext` gingen seit 0.9.17 retained hinaus. Der Sammelmerker `alarm` trug bei einem
gestörten Abruf den eigenen Fehler („antwortet nicht") — stirbt der Dienst, bliebe das stehen.
Alle drei gehen jetzt flüchtig hinaus; ihre Bedeutung bleibt, wer sie in Loxone benutzt, muss
nichts ändern. Nach einem Neustart von Broker oder Gateway fehlen sie bis zum nächsten Durchlauf.
**Neu daneben, zurückbehalten:** `geraetN/bmsalarm` und `geraetN/bmsalarmtext` — nur das, was
das BMS selbst meldet oder seine Messwerte zeigen (Fehler- und Warnbits, Zelldrift,
Temperatur), ohne den eigenen Abruffehler. Ist ein Abruf gestört, gehen `fehler`, `warnung`,
`modus` und der Gerätealarm gar nicht hinaus; im Broker bleibt der zuletzt gemessene Stand, statt
von einem `-` überschrieben zu werden.

Alte zurückbehaltene Werte werden abgeräumt: vor dem Senden fragt das Plugin den Broker
(Anmeldung mit Brokeruser/Brokerpass aus der `general.json`, das Kennwort steht nur im
Anmeldepaket), ob unter `ok`, `geraetN/ok`, `fehlertext`, `alarm` oder `alarmtext` noch ein
Altwert steht; wenn ja, geht die leere Nutzlast unmittelbar vor dem gültigen Wert hinaus, und
gefragt wird wieder, bis der Broker „leer" meldet. Erst dann steht der Merker
`data/plugins/<ordner>/.mqtt_altlast_geraeumt`. Bis 0.9.27 wurde nur `ok` abgeräumt, einmal,
und der Merker stand schon nach dem Senden — der UDP-Eingang des Gateways verwirft unter Last
aber Datagramme. **Die Deinstallation leert jetzt alle zurückbehaltenen Themen der Linie**
(höchstens drei Runden, jede vom Broker nachgelesen). Lässt sich der Broker nicht befragen, sagt
das Protokoll „nicht nachgelesen"; was dann stehen bleibt, löscht
`mosquitto_pub -r -n -t <thema>`.

**Ein ausgepacktes Archiv fasst die Anlage nicht mehr an.** Die LoxBerry-Wurzel wird nur noch
anerkannt, wenn darunter `config/system/general.json` liegt; einen festen Standardort dahinter
gibt es nicht mehr. Die Pfade der Anlage gelten nur, wenn die Bibliothek dort installiert liegt
oder `LBHOMEDIR` **und** `LBPPLUGINDIR` ausdrücklich gesetzt sind. Aus einem Archiv heraus
starten, stoppen und bewachen weder `bin/dienst.sh` noch die Knöpfe der Oberfläche einen
Dienst; der Dienst selbst steigt ohne Wurzel aus, bevor er etwas schreibt. Gemessen vorher: der
Knopf „Dienst anhalten" eines ausgepackten Archivs hielt mit bloßem `LBHOMEDIR` (wie es am Gerät
in `/etc/environment` steht) den Dienst der Anlage an. Sprachdateien, Bibliothek und
Hakenskripte greifen ohne Wurzel nicht mehr auf Pfade ab `/` zurück; `postinstall.sh`,
`preupgrade.sh`, `postupgrade.sh` und `uninstall` suchen die Wurzel nach derselben Regel und
tun ohne sie nichts.

**Kleineres.** Die Upgrade-Marke gilt auch bis 300 Sekunden „aus der Zukunft" (die Uhr kann nach
dem Setzen zurückspringen); vorher genügte eine Sekunde, und der Dienst startete mitten in der
Aktualisierung. `postinstall.sh` spielt die Zweitschrift nur zurück, wenn sie Inhalt trägt
(lesbares JSON mit Aktionstoken) — `{}` oder ein abgebrochenes JSON wurden bisher kopiert und
als „wiederhergestellt" gemeldet. `preupgrade.sh` vergleicht die Sicherung nach Inhalt statt
nach Größe.

Alles in WSL nachgestellt (`Pruefung-BatterieBMS-0.9.28/`: 60 + 27 Fälle, vorher 42 bzw. 6 rot,
nachher grün, jede Behebung einzeln zurückgebaut). **Nicht am Gerät gemessen**; es ist nach wie
vor kein Speicher angeschlossen, und über das UDP-Gateway lässt sich ein Abräumen nur über die
Rückfrage beim Broker belegen, nicht am Datagramm selbst.

## Neu in 0.9.27

**Das Schlusswort der Installation richtet sich nach dem Inhalt der Konfiguration.**
Bis 0.9.26 hieß es nach jedem Update „Einstellungen … wurden übernommen, es ist nichts weiter
zu tun", sobald irgendetwas zurückgespielt worden war — auch wenn nie ein Speicher eingetragen
war. Jetzt erscheint diese Zeile nur, wenn die Liste der Speicher nach dem Zurückspielen nicht
leer ist; sonst steht dort die Anleitung zur Einrichtung. In WSL nachgestellt
(`Pruefung-BatterieBMS-0.9.27/`), nicht am Gerät.

## Neu in 0.9.25

**Ohne laufenden Dienst wird kein Befehl mehr eingereiht, und was beim Dienststart älter als
60 Sekunden ist, geht nicht mehr an den Speicher.**

Bis 0.9.24 legte der Reiter Test „Laden“, „Entladen“, „Automatik“, „Rohregister lesen“ und
„Abruf“ auch dann in die Warteschlange, wenn kein Dienst lief. Der nächste Dienststart führte den
Befehl aus — ungefragt und möglicherweise Stunden nach dem Knopfdruck. In WSL gegen eine
Modbus-Attrappe gemessen (`Pruefung-BatterieBMS-0.9.24/`, Fall U3; `Pruefung-BatterieBMS-0.9.25/`,
Fall W2): ein „Laden 500 W“ ohne Dienst wurde beim nächsten Start als **zwei Schreibbefehle** an
den Speicher geschickt. Der Endpunkt für den Miniserver wies schon vorher mit 503 ab.

Jetzt gilt beides:

* **Der Reiter Test weist ab**, wenn kein Dienst läuft: „Dienst läuft nicht — nichts
  eingereiht.“ Die Sperre sitzt in `bm_befehl_absetzen()`, über die Reiter Test und Endpunkt
  gleichermaßen einreihen; erkannt wird der Dienst mit `bm_dienst_pid()`, derselben
  argumentweisen Suche wie überall im Plugin.
* **Der Dienst verwirft beim Start** jeden Eintrag der Warteschlange, der älter als 60 Sekunden
  ist oder einen Zeitpunkt mehr als 5 Sekunden in der Zukunft trägt, und ebenso einen
  liegengebliebenen Nachholauftrag der Schreibbremse. Jeder verworfene Befehl steht mit Aktion,
  Speicher, Leistung, Herkunft und Alter im Protokoll, etwa: `Warteschlange beim Start: Befehl
  laden (Speicher 2, 500 W, Quelle Loxone) ist 120 s alt, aelter als 60 s - VERWORFEN, nicht an
  den Speicher geschickt.`

Warum 60 Sekunden: gemessen lagen zwischen Einreihen und Abholen im Normalbetrieb höchstens
0,4 s, mit einem Speicher, der nicht antwortet, höchstens 8,2 s, und bei einem Neustart unmittelbar
nach dem Einreihen höchstens 1,2 s. Wer einreiht, wartet höchstens die eingestellte Wartezeit auf
die Antwort, und die ist auf 30 s begrenzt. Ein älterer Eintrag hat niemanden mehr, der auf ihn
wartet. Im laufenden Betrieb gilt die Grenze nicht — dort holt der Dienst jeden Eintrag nach
höchstens einem Durchlauf ab. (Überholt in 0.9.28: ein Durchlauf ist keine Zeitgrenze, die
Grenze gilt jetzt auch im Lauf — siehe oben.)

## Neu in 0.9.24

**Während einer Aktualisierung startet kein Weg den Dienst mehr — und `bin/dienst.sh` liest die
LoxBerry-Wurzel, statt sie zu raten.**

### Die Upgrade-Marke

Zwischen `preupgrade.sh` und `postinstall.sh` liegt auf dem Gerät fast eine Minute. Die neuen
Dateien sind dann schon da, der Datenordner ist leer — der Installer hat ihn samt Sollmerker,
eigenen Profilen und Verlauf abgeräumt; `postinstall.sh` spielt die Sicherung erst danach zurück.
Bis 0.9.23 startete der Knopf „Dienst starten“ oder „Dienst neu starten“ in dieser Lücke einen
Dienst. Der las die eigenen Profile, **bevor** sie zurückgespielt waren, und behielt diesen Stand:
ein Speicher mit einem eigenen Profil wurde nach dem Update **nicht mehr ausgelesen**, bis jemand
den Dienst neu startete. `postinstall.sh` fand den Dienst laufend vor und ließ ihn stehen. In WSL
gemessen (`Pruefung-BatterieBMS-0.9.24/`, Fälle U1 und U2): Speicher 2 nach dem Update gelesen —
„nein“.

Jetzt legt `preupgrade.sh` als Erstes die Marke `data/plugins/<ordner>.upgrade_laeuft` mit der
Unixzeit an, **neben** dem Datenordner. Solange sie jünger als eine Stunde ist, startet
`bin/dienst.sh` nicht (`start`, `restart` und der Minutentakt), und die Oberfläche sagt es, statt
„Dienst gestartet.“ zu melden. Eine ältere Marke, eine aus der Zukunft oder eine ohne Zeitpunkt
gilt nicht — eine abgebrochene Installation legt den Dienst nicht für immer still. Lässt sich die
Uhr nicht lesen, gilt sie (der Schutz fällt geschlossen aus). `postinstall.sh` startet den Dienst
wieder, wenn er vorher lief, und entfernt die Marke erst **danach**, über einen `trap` — auch dann,
wenn es vorzeitig aussteigt; `postupgrade.sh` trägt denselben `trap`, und `uninstall` räumt sie
weg. **Neu im Reiter Test:** „Läuft gerade eine Aktualisierung dieses Plugins?“

Die Oberfläche wird bei liegender Marke **nicht** gesperrt: gemessen ging dort nichts verloren
(die Einstellungen heilen aus der Zweitschrift, und ein Speichern mit einem Speicher, dessen Profil
in der Lücke fehlt, wird abgewiesen, ohne etwas zu ändern).

### Wurzel und Ordnername werden gelesen

Bis 0.9.23 rechnete `bin/dienst.sh` die LoxBerry-Wurzel drei Ebenen über dem eigenen Ablageort
aus, nahm den Ordnernamen aus dem Verzeichnisnamen und legte Daten- und Protokollordner bei
**jedem** Aufruf an, auch bei `status`. Aus einem Prüfarchiv unter `<Wurzel>/pruefung/…` legte
schon ein `status` in der laufenden Anlage `data/plugins/bin` und `log/plugins/bin` an. Jetzt
kommt die Wurzel aus `$LBHOMEDIR`, sonst aus einer Suche nach einem Verzeichnis mit
`config/plugins`, `data/plugins` und `config/system/general.json`; der Ordnername aus
`$LBPPLUGINDIR`, sonst aus dem Ablageort. Ist das Plugin unter der gefundenen Wurzel nicht
eingerichtet, bricht das Skript ab, ohne etwas anzulegen. Angelegt wird nur noch beim Start.

### Offen, nicht in dieser Fassung behoben

Der Reiter Test reiht „Laden“/„Entladen“ auch dann ein, wenn kein Dienst läuft, und der nächste
Dienststart führt den Befehl aus — ohne Altersprüfung der Warteschlange. Der Endpunkt für den
Miniserver prüft das vorher (503); der Reiter Test nicht. In WSL gemessen: zwei Schreibbefehle an
den Speicher, abgesetzt erst beim Wiederanlauf nach dem Update. Das ist unabhängig von der
Aktualisierung und steht zur Entscheidung aus.

## Neu in 0.9.23

**Das Plugin erkennt seinen eigenen Dienst jetzt argumentweise — und beendet
alle seine Dienste, nicht nur den aus der PID-Datei.**

Bis 0.9.22 fragte `bin/dienst.sh`, ob in der Befehlszeile des Prozesses
irgendwo die Zeichenkette `bms_dienst.php` vorkommt
(`grep -qa "bms_dienst.php" /proc/<nummer>/cmdline`). Zwei Folgen, beide am
18.09.2026 in WSL gemessen (`Pruefung-BatterieBMS-0.9.23/`):

- **Ein fremder Prozess wurde beendet.** Stand in der PID-Datei eine Nummer,
  die inzwischen einem anderen Vorgang gehörte, und kam der Dateiname in dessen
  Befehlszeile vor — ein Editor mit der Datei offen, ein Sicherungslauf über den
  Ordner —, dann meldete `dienst.sh status` „läuft" und `dienst.sh stop` beendete
  ihn. Gemessen mit einem `tail -f` auf die Dienstdatei: `laeuft 507313`,
  `angehalten`, der fremde Prozess war tot.
- **Bei zwei eigenen Diensten blieb einer stehen.** `stop` schickte das Signal
  nur an die Nummer aus der PID-Datei und meldete danach „angehalten". Ein
  zweiter Dienst ohne PID-Datei — so startet ihn der minütliche Wächter in der
  Lücke eines Upgrades, weil der Installer `data/plugins/<ordner>/` abräumt —
  lief weiter. Er hielt die Modbus-Verbindung, und manche Speicher lassen nur
  **eine** zu.

Jetzt gilt ein Prozess nur dann als der Dienst, wenn `argv[0]` ein PHP ist,
`argv[1]` **genau** der eigene Dienstpfad und ein drittes Argument fehlt. Die
Einmalläufe (`--einmal`, `--selbsttest`) sind damit ausgenommen und überleben ein
`stop`. Gesucht wird zusätzlich über `/proc`, gefiltert nach dem Benutzer, damit
ein Dienst **ohne** PID-Datei mitgeht. Vor **jedem** Signal — auch vor `kill -9`
— wird neu gesucht; `stop` meldet „angehalten" erst nach einer Nachkontrolle und
sonst `FEHLER: Dienst laeuft weiter`.

Dieselbe Erkennung tragen jetzt auch `preupgrade.sh` (der Rückfallweg ohne
`dienst.sh` prüfte vor dem ersten Signal gar nicht) und die Oberfläche
(`bm_dienst_pid()` in `webfrontend/html/bm_lib.php`, bis dahin `strpos()` über
die ganze Befehlszeile). **Neu im Reiter Test:** „Läuft der Abrufdienst nur
einmal?" — zwei gleichzeitige Dienste waren bisher nirgends zu sehen.

Gemessen: 46 Fälle, vorher 24 Fehlschläge, nachher 0. Die Eichung baut jede
Korrektur einzeln zurück; ohne sie wird jeweils die vorhergesagte Zeile rot.

## Neu in 0.9.22

- **Die Kachel „MQTT" zeigt jetzt, ob dieses Plugin veröffentlicht.** Bis 0.9.21
  stand dort als großer Wert der Autostart des MQTT-Gateways von LoxBerry — neben
  der Prüfzeile „Veröffentlichung dieses Plugins: Nein" las sich „MQTT ein" wie
  ein Widerspruch. Der Autostart des Gateways steht jetzt klein darunter.
- **`ok` geht nicht mehr retained hinaus** — weder `<thema>/ok` noch
  `<thema>/geraetN/ok`. `ok` sagt, ob der letzte Abruf gelang, und gehört damit
  zum Lebenszeichen: zurückbehalten zeigte es nach dem Tod des Dienstes für immer
  den letzten Stand. Seit 0.9.17 war es retained; der alte Wert wird beim ersten
  Senden einmal aus dem Broker gelöscht. Retained bleiben die Zustände
  (`fehler`, `alarm`, `modus`, `sollart` …) und `geraete`.

## Neu in 0.9.21

Am Gerät durchgemessen (17.09.2026, LoxBerry 4.0.0.15, PHP 7.4.33) und gegen
die seit dem 06.09.2026 erweiterten Hausregeln geprüft.

- **PHP-Fehler des laufenden Dienstes gingen verloren.** Der Dienst schrieb
  Warnungen und Absturzgründe auf seine Fehlerausgabe, und die zeigte auf eine
  Startdatei, die die Protokollwartung von LoxBerry längst gelöscht hatte — am
  Gerät gemessen: der seit 47 Stunden laufende Dienst hielt beide Ausgaben auf
  einer gelöschten Datei. Jetzt gehen sie in das Protokoll des Plugins, das
  je Meldung neu geöffnet und bei Bedarf neu angelegt wird.
- **Zurückbehaltene MQTT-Zustände, die leer werden, wurden nie geleert.** Hatte
  sich ein Speicher erholt, stand sein alter `fehlertext` weiter im Broker;
  ebenso ein abgeklungener `alarmtext` und eine `sollquelle`, die noch
  „loxone" nannte, während `sollwert` schon „automatik" sagte. Ein leerer
  Zustand geht jetzt als Strich `-` hinaus. Eine leere Nutzlast wäre keine
  Lösung — sie löscht das Thema. Leere **Messwerte** gehen weiterhin gar nicht
  hinaus.
- **Zwischen den MQTT-Meldungen liegen jetzt 5 ms.** Der UDP-Eingang des
  Gateways verwirft Meldungen, die im Stoß ankommen, ohne dass der Absender es
  merkt; ein Speicher mit Zelldaten schickt weit über hundert je Durchlauf.
- **Ohne Daten antwortet der Endpunkt mit HTTP 503 statt 200.** Betrifft
  `status` und `zellen` für eine Nummer, zu der es keine Daten gibt, und
  `summe` ohne jeden Speicher. Loxone schaltet dann den Onlinestatus des
  Eingangs ab, statt `OK=0` wie einen gewöhnlichen Wert zu übernehmen. Die
  Antwortzeile ist wortgleich geblieben. Ein **eingerichteter** Speicher, der
  gerade nicht antwortet, liefert unverändert HTTP 200 mit `OK=0`.
- Ein Kommentar in der Cron-Datei las sich am Gerät als Pfad, weil der
  Installer den darin zitierten Platzhalter mit ersetzte.

## Neu in 0.9.20

**Das Installationsprotokoll behauptete, einen Dienst angehalten zu haben, der
gar nicht lief.** Die Meldung „Laufender Dienst angehalten." hing allein an der
Existenz der PID-Datei — und zwar in der Rückfallebene, die greift, wenn
`dienst.sh` fehlt. Eine liegengebliebene PID-Datei ist kein laufender
Dienst. Sie steht jetzt **innerhalb** der Lebendprüfung, die es
darüber ohnehin schon gab; lag die Datei nur herum, heißt es „Der Dienst lief
nicht — es war nichts anzuhalten."

**Am Verhalten ändert sich nichts** — es wird nichts anders beendet, nur anders
gemeldet.

Geeicht am Gerät (LoxBerry 4.0.0.15), in beide Richtungen, gegen einen
Wegwerfbaum mit einer nachweislich toten Prozessnummer: 0.9.19 meldete dort
„Laufender Dienst angehalten.", 0.9.20 meldet „Der Dienst lief nicht". Ohne
PID-Datei kommt in beiden Fassungen keine Zeile.

### Zeilenenden

`plugin.cfg`, `release.cfg`, `prerelease.cfg` und beide `language_*.ini`
liegen jetzt als LF statt CRLF — Hausbrauch seit 13.09.2026, umgestellt je
Linie bei ihrer nächsten Veröffentlichung. Diese Linie führt **keine**
`.gitattributes`, der Wagenrücklauf lag also bis 0.9.19 wirklich im
Tag-Archiv. Der **Inhalt** dieser Dateien ist unverändert: rechnet man die
Wagenrückläufe heraus, sind alt und neu byteweise gleich (nachgemessen). Für
bestehende Installationen ändert das nichts — `plugininstall.pl` streift die
Wagenrückläufe ohnehin ab, und `Config::Simple` liest beide Stile.

## Neu in 0.9.19

- **Nur Schreibweise.** Die Sprachdateien führten für sichtbare Zeichen
  noch HTML-Entitäten (`&mdash;`, `&auml;`, `&bdquo;`); jetzt stehen dort die
  Zeichen selbst — in dieser Fassung **4** Stück. Das ist der Hausbeschluss
  vom 14.08.2026: mit direkten Zeichen darf `htmlspecialchars` folgenlos
  zweimal laufen, und die Doppelmaskierung fällt als Fehlerklasse weg.
  `&nbsp;` und `&shy;` bleiben Entität (unsichtbares Zeichen im Quelltext ist
  eine Wartungsfalle), ebenso die bedeutungstragenden `&amp;`, `&lt;`, `&gt;`,
  `&quot;` und `&apos;`. **Am Verhalten ändert sich nichts.**

## Neu in 0.9.18

### Die Ausgabe des Dienstes ging in das Protokoll — und hielt es fest

`bin/dienst.sh` hängte die Ausgabe des Dauerläufers mit
`nohup php … >> "$LOGDATEI"` an dieselbe Datei, in die das Plugin sein
Protokoll schreibt. Damit hält die Shell einen zweiten, anhängenden Deskriptor
darauf, und zwar so lange der Dienst läuft. Verschwindet die Datei darunter —
`log/plugins` liegt auf einer Ramdisk, und LoxBerrys `log_maint` räumt
zusätzlich auf —, schreibt sie in einen gelöschten Inode: keine Fehlermeldung,
keine Datei, kein Hinweis.

Am Gerät gemessen (06.09.2026): der laufende Dienst hielt `batteriebms.log` auf den
Deskriptoren 1 und 2 offen, beide auf der gelöschten Datei. Sieben Dienste
dieser Anlage taten das im selben Moment.

Die Ausgabe geht jetzt in `batteriebms_start.log`, das bei jedem Start geleert
wird. Das Protokoll gehört allein dem Plugin — es öffnet die Datei je Zeile
und schließt sie wieder, hält also nichts fest. **Am Programm selbst ist
nichts geändert.** Das Muster ist von AnkerSolix übernommen, das es seit
0.9.6 so macht.

Im Sandkasten am Gerät geprüft, in beide Richtungen: mit dem alten Skript
steht die Dienstausgabe im Protokoll und es gibt keine Startdatei, mit dem
neuen ist es umgekehrt — Start, Startdatei, unberührtes Protokoll und Stopp,
alle vier bestanden.

## Neu in 0.9.17

- **Das Auswahlfeld zeichnet seinen Pfeil selbst.** Bis 0.9.16 kam er von der
  Oberfläche des LoxBerry. Am 05.09.2026 am Gerät gemessen (LoxBerry 4.0.0.15,
  `system/css/components.css`): deren Regel `.lb-content select`
  gibt es erst seit der neuen Oberfläche, und jede eigene Feldregel mit der
  Kurzform `background:` löscht sie wieder. Darauf soll sich eine
  Plugin-Oberfläche nicht verlassen (`Regeln/04`).

- **Zustände gehen jetzt zurückbehalten (retained) hinaus.** Bis 0.9.16
  sendete das Plugin ausnahmslos `publish`, also nichts retained. Am
  06.09.2026 am Gerät gemessen (`sbin/mqttgateway.pl` des LoxBerry, Zeile
  293): der UDP-Eingang des Gateways kennt genau vier Befehle, darunter
  `retain <thema> <wert>` — Geschwisterplugins benutzen ihn längst
  (Midea2Lox 133-mal, Intercom 12-mal). Nachgemessen am echten Datagramm:
  von 42 Themen gehen jetzt **13** retained hinaus, 29 weiter ohne.

  Retained sind die **Zustände** — je Speicher `ok`, `fehler`, `fehlertext`,
  `warnung`, `alarm`, `alarmtext`, `modus`, `sollwert`, `sollart`,
  `sollquelle`, dazu `ok` und `geraete` insgesamt sowie `evcc/mode`. Nicht
  retained bleiben alle **Messwerte** (`soc`, `ubat`, `ibat`, `pbat`,
  Temperaturen, `restkwh`, `restzeit`, die Modul- und Zellthemen) und das
  **Lebenszeichen** (`ts`, `sollwert_alter`) — ein alter Messwert, der als
  aktueller erscheint, ist schlimmer als gar keiner.

  **Was das für Sie ändert:** Nach einem Neustart des Miniservers oder des
  Gateways stand in Loxone bisher kein `ok`, kein `alarm` und kein `sollart`,
  bis der nächste Durchlauf sendete — bei der Vorgabe 30 Sekunden, und wenn
  der Dienst nicht lief, gar nicht mehr. Ein stehender Sammelalarm war in
  dieser Zeit unsichtbar. Die Namenstabelle im Reiter **MQTT** führt jetzt je
  Thema eine Spalte, ob es zurückbehalten wird.

## Was es kann

| | |
|---|---|
| **Messwerte** | Ladezustand, Gesundheitszustand, Batteriespannung und -strom, Leistung, höchste und niedrigste Zelltemperatur, höchste und niedrigste Zellspannung, **Zelldrift**, Zyklen, Kapazität, Fehler- und Warnbits |
| **Je Modul** | Spannung jeder einzelnen Zelle, Spannungsspanne, Temperaturen — dazu **welche** Zelle die schwächste ist |
| **Abgeleitet** | Restenergie in kWh und geschätzte Restzeit bis voll oder leer; ein **Sammelmerker** mit Klartext, wenn Drift, Temperatur oder Fehlerbits auffällig sind |
| **Steuerung** | Laden und Entladen erzwingen, mit Leistungsgrenze, Ladefenster, Schreibbremse und **Totmannschaltung**. Jeder Schreibbefehl wird gegen die Antwort des Geräts gehalten; ein **Trockenlauf** zeigt vorher, welche Register beschrieben würden |
| **Ausgabe** | MQTT über das LoxBerry-Gateway (mit Zeitstempel `ts`) und ein tokengeschützter HTTP-Endpunkt für den Miniserver (mit `ALTER` in Sekunden – über MQTT wäre das Alter beim Senden immer null) |
| **Loxone** | Fertige Importdateien für virtuelle Eingänge und Ausgänge — nur mit den Größen, die der jeweilige Speicher wirklich liefert —, dazu zwei Baustein-Listen aus dem LoxBerry-Plugins Musterprojekt (Werte und Meldungen, Laden nach Spotpreis) mit Bild und Schritt-für-Schritt-Anleitung |
| **Fehlersuche** | Rohregister lesen, Mitschnitt des Datenverkehrs, Selbstprüfung, die den eigenen Endpunkt wirklich aufruft |

## Unterstützte Speicher

| Profil | Weg | Stand |
|---|---|---|
| **BYD Battery-Box Premium** HVS, HVM, LVS, LVL | Modbus RTU im TCP-Strom, `192.168.16.254:8080` | dokumentiert |
| **Huawei LUNA2000** (Grunddaten über SUN2000) | Modbus TCP, Port 502 | dokumentiert; **Steuern gesperrt** bis zur Messung am Gerät |
| **Huawei LUNA2000** (Batteriepakete) | Modbus TCP, Port 502 | **ungeprüft** |
| **Pylontech** US2000, US3000, US5000, Force | RS485-Konsole, 115200 Baud | dokumentiert |
| **Sungrow SBR** (über SH-Hybridwechselrichter) | Modbus TCP, Port 502 | **ungeprüft am Gerät** |
| **Victron GX** – Batterie (z. B. Pylontech über CAN) | Modbus TCP, Port 502, Unit-ID 225 | **ungeprüft am Gerät** |
| **Frei einstellbar** | Modbus TCP oder RTU | Vorlage |

Weitere Speicher kommen als **JSON-Profildatei** dazu, ohne Änderung am
Quelltext. Der Reiter Einstellungen lädt jedes vorhandene Profil als Vorlage
herunter und nimmt eine geänderte Datei dort auch wieder entgegen — geprüft
wird sie beim Annehmen, und was nicht vollständig ist, wird abgewiesen und
begründet.

Jedes Profil trägt zwei Angaben, die die Oberfläche ungeschönt anzeigt:

* **quelle** – wo die Registeradressen herkommen
* **stand** – `dokumentiert` (die Quelle ist benannt und nachlesbar) oder
  `unbestaetigt` (im Umlauf, aber hier nicht gemessen). **Genau so
  geschrieben, ohne Umlaut** – der Prüfer der Oberfläche vergleicht mit
  dieser Zeichenkette und weist `unbestätigt` ab.

Eine Zahl, die niemand gemessen hat, darf nicht aussehen wie eine, die jemand
gemessen hat.

## Voraussetzungen

* LoxBerry ab 3.0.0 (das MQTT-Gateway ist seit LoxBerry 3 Systembestandteil,
  kein Plugin)
* PHP – bringt LoxBerry mit. Kein Python, keine virtuelle Umgebung, damit auch
  kein Umweg um PEP 668.
* Für die MQTT-Veröffentlichung die PHP-Erweiterung `sockets`. Fehlt sie, läuft
  Modbus trotzdem; nur veröffentlicht wird nichts.
* Für Pylontech: ein USB-RS485-Adapter, `stty`, und der Benutzer `loxberry` in
  der Gruppe `dialout`. Die Installation trägt ihn ein, die Gruppe wirkt nach
  einem Neustart.

### BYD: statische Route

Die BCU hört fest auf `192.168.16.254` und liegt damit außerhalb des
Heimnetzes. Im Router eine statische Route auf `192.168.16.0/24` über die
DHCP-Adresse der Box eintragen.

**Es kommt immer nur eine Anwendung gleichzeitig an die Box.** Solange
BE Connect Plus oder ein Node-RED-Ablauf läuft, bleibt dieses Plugin draußen –
und umgekehrt.

## Einrichtung

0. **MQTT veröffentlichen** – wer über MQTT anbindet, setzt als Erstes im Reiter
   MQTT den Haken „Werte über das MQTT-Gateway veröffentlichen“. Er ist ab Werk
   **aus**; ohne ihn sendet das Plugin nichts, auch wenn Dienst und Gateway laufen.
1. **Einstellungen** – Speicher eintragen, Profil wählen, speichern, dann
   *Dienst starten*. Leere Felder einer Zeile nehmen die Vorgabe des Profils. Eine
   Zeile entfällt nur, wenn sie ganz leer ist (Schreiben „Nein“, Vorzeichen normal);
   steht ohne Profil, Name und Adresse noch etwas darin, wird beanstandet und nichts
   gespeichert. Steuer- oder Anführungszeichen in einem Feld werden abgewiesen, nicht
   still entfernt. Ein leeres Feld *Welcher Speicher ist der Hausspeicher* oder
   *Leistung für „aus dem Netz laden“* wird beanstandet, statt still den alten Wert
   zu behalten.
2. **Test** – die Selbstprüfung sagt Zeile für Zeile, ob die Einrichtung trägt.
   Jedes Kreuz nennt die Abhilfe mit.
3. **Test, Rohregister lesen** – bevor Sie einem Profil glauben: Register lesen
   und den Wert gegen die Anzeige des Herstellers halten.
4. **MQTT** – das Abo `batteriebms/#` (bzw. das eigene Präfix) trägt das Plugin
   selbst in `config/plugins/batteriebms/mqtt_subscriptions.cfg` ein, beim
   Speichern und beim Dienststart. *Unter Gateway V1 kommt ohne dieses Abo am
   Miniserver nichts an.* Ob Gateway V2 die Themengruppe auch ohne die Datei
   erkennt, ist nicht gemessen.
5. **Einbindung in Loxone** – Schritt für Schritt, mit Importdatei und zwei
   Baustein-Listen samt Bild. Die ganze Projektdatei mit allen Plugin-Seiten und
   Vorlagen: [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt).

## Steuerung

Schreibende Befehle brauchen **zwei** Freigaben: den Haken im Reiter
Einstellungen und die Spalte *Schreiben* beim einzelnen Speicher. Zusätzlich
gelten:

* eine **Leistungsgrenze** je Speicher – ein höherer Wert wird abgewiesen,
  nicht gekappt;
* ein **Ladefenster** – auf oder oberhalb des eingestellten Ladezustands wird ein
  Ladezwang abgewiesen, unterhalb ein Entladezwang;
* eine **Schreibbremse** – Mindestabstand zwischen zwei Befehlen an dasselbe
  Gerät;
* eine **Gleichwert-Unterdrückung** – derselbe Sollwert vom Endpunkt (`laden` oder
  `entladen` mit `watt` über 0, `sperren`, `batteriemodus` 2 und 3) geht innerhalb von
  60 Sekunden nach dem letzten Schreiben nicht erneut an den Speicher. Die Antwort ist
  `SET;OK=1;…` mit `;UNVERAENDERT=1` am Ende; der Sollwert wird trotzdem aufgefrischt
  (Totmannschaltung), und ein in der Schreibbremse wartender anderer Wert entfällt.
  Verglichen wird mit dem Zwang, der wirklich steht (`soll_geraetN.json`): hat
  dazwischen die Totmannschaltung, das Ladefenster, der Reiter Test oder eine
  Rücknahme etwas geändert, geht der Befehl hinaus. Ein anderer Wert geht wie bisher
  (Schreibbremse). Rücknahmen (`automatik`, `watt=0`, `batteriemodus=1`) und Befehle aus
  dem Reiter Test werden nie unterdrückt. Der Dienst merkt sich den Wert nur im
  Speicher; nach einem Dienststart geht die erste Wiederholung hinaus;
* eine **Totmannschaltung** – bleibt länger als die eingestellte Zeit ein
  Lebenszeichen aus, geht der Speicher von selbst in die Automatik zurück.
  Auch beim Anhalten des Dienstes wird jeder laufende Zwang zurückgenommen.
* das **Ladefenster auch während eines Zwangs** – erreicht der Speicher während
  eines Entladezwangs die untere oder während eines Ladezwangs die obere Grenze,
  nimmt der Dienst den Zwang zurück und schreibt eine Zeile ins Protokoll.
* **die Rücknahme ist nie gesperrt** – `automatik`, `watt=0`, die
  Totmannschaltung und das Anhalten geben den Speicher auch dann zurück, wenn
  eine der beiden Freigaben aus ist. Die Freigaben sperren nur das *Setzen*;
  auch ein Lebenszeichen wird dann abgewiesen, und die Totmannschaltung beendet
  den Zwang.
* **die Adresse gehört zum Zwang** – der Dienst merkt sich zu jedem Zwang die
  Adresse des Speichers (`soll_geraetN.json`). Solange ein Zwang läuft, weist das
  Speichern eine Änderung ab, die den Speicher von seiner Nummer verdrängen
  würde. Fällt er trotzdem aus der Liste, nimmt der Dienst den Zwang über die
  gespeicherte Adresse zurück oder meldet laut, dass es nicht ging.
* **Anhalten, Update und Deinstallation** – `dienst.sh stop` wartet je Speicher
  die doppelte Zeitüberschreitung plus 2 s (mindestens 10 s). Bleibt ein Zwang
  offen, meldet es „angehalten, aber Zwang an … nicht zurückgenommen“ mit
  Rückgabewert 3, und `soll_laufen` bleibt stehen. Ein Update sichert offene
  Sollwerte und spielt sie zurück; Update und Deinstallation melden einen
  offenen Zwang als `<WARNING>` mit dem Speichernamen und geben dann kein `<OK>`
  aus. Nach der Deinstallation nimmt niemand mehr einen Zwang zurück.
* `SOLLART=4` heißt **unvollständig**: eine Schrittfolge brach ab, und auch die
  Rücknahme scheiterte – am Gerät prüfen.
* **keine Befehle auf Vorrat** – ohne laufenden Dienst wird nichts eingereiht, und beim
  Dienststart verwirft der Dienst jeden Befehl, der älter als 60 Sekunden ist.
* **Benachrichtigung bei offenem Zwang** – scheitert nach Ablauf der Totmannzeit die
  Rücknahme, legt der Dienst zusätzlich zur Protokollzeile eine
  LoxBerry-Benachrichtigung ab (`bin/bm_notify.php`, `notify_ext()`), höchstens eine je
  Zwang – vom Setzen bis zur gelungenen Rücknahme (Merker
  `zwang_gemeldet_geraetN.json` neben der Sollwertdatei). Ebenso für einen Zwang, dessen
  Speicher nicht mehr in der Liste steht. Totmannzeit 0: keine Frist, keine Meldung.
* **Notbremse** – Reiter Test, „Zwang jetzt überall aufheben“ (rot, nur mit Haken): jeder
  eingerichtete Speicher geht über den Dienst in die Automatik, derselbe Weg wie
  `aktion=automatik`; die Antwort sagt je Speicher, ob es gelang.

`watt=0` ist etwas anderes als „laden mit 0 Watt": es beendet den Zwang.

## Schreiber-Wache und Führung

Den Speicher soll nur **ein** Regler führen; im Haus ist das Loxone. Am Endpunkt können aber auch
EVCC (`batteriemodus`) und jede andere Linie schreiben – der letzte Schreiber gewinnt, und die
Gleichwert-Unterdrückung greift nicht, weil sich die Werte unterscheiden. Die Schreiber-Wache
macht das sichtbar (Energie-1, Teil C1):

* Schaltende Befehle tragen wahlweise `&von=<kennung>` (1 bis 32 Zeichen `A–Z a–z 0–9 _ -`). Die
  Loxone-Vorlage setzt `von=loxone`, die Betriebsart-Adresse für EVCC im Reiter *Einbindung in
  Loxone* `von=evcc`. Eine ungültige Kennung bekommt HTTP 400 `ERR=VON`; ohne `von` geht jede
  Adresse weiter.
* Ein Schreiber ist das Paar Kennung@Absenderadresse. Kommen innerhalb des Zeitfensters (ab Werk
  15 min, 1–120) Befehle von mehr als einem Schreiber, steht das im Protokoll (gebremst: einmal je
  neuer Runde, sonst höchstens einmal je Fenster), im Reiter Test (Tabelle *Schreiber der letzten
  24 Stunden*) und hinten in der Antwort (`;SCHREIBER=n`). Wahlweise zusätzlich als
  LoxBerry-Meldung (ab Werk aus). **Melden ist ab Werk an, abgewiesen wird ab Werk nichts.**
* **Führung** (Reiter Einstellungen): *Loxone und EVCC* (ab Werk, wie bisher), *Loxone* oder
  *EVCC*. Die Rolle eines Befehls ist `von=loxone` bzw. `von=evcc`; ohne Kennung gilt
  `batteriemodus` als EVCC und alles andere als Loxone; jede andere Kennung ist „andere“. Steht die
  Führung auf einer Seite, wird ein Sollwert der anderen gemeldet – auch wenn er der einzige ist.
* **Fremde Schreiber abweisen** (ab Werk aus): Ein Sollwert, dessen Rolle nicht führt oder dessen
  Schreiber nicht in der Liste *Erlaubte Schreiber* steht (Kennung, Adresse oder Kennung@Adresse;
  leer = nur die Führung entscheidet), bekommt HTTP 409 `SET;OK=0;GRUND=FREMDSCHREIBER;…` und wird
  nicht eingereiht. **Rücknahmen** (`automatik`, `watt=0`, `batteriemodus=1`) werden nie
  abgewiesen; Totmannschaltung und Notbremse laufen nicht über den Endpunkt und sind nicht
  betroffen. Abweisen ohne Führung und ohne Liste beanstanden Formular und Zurückspielen; steht es
  von Hand so in der Datei, wirkt die Sperre nicht, und das Protokoll sagt es.
* Erst einschalten, wenn der Reiter Test eine Woche lang nur die erwarteten Schreiber zeigt. Eine
  Loxone-Vorlage ohne `von=loxone` erscheint als „ohne Kennung“; sie gilt als Loxone, trifft aber
  eine Liste mit nur `loxone` nicht. Bei bestehenden Befehlen in Loxone Config genügt es,
  `&von=loxone` anzuhängen.
* Der Merker (`schreiber_geraetN.json` im Datenordner, unter `flock`) fällt offen aus: Lässt er
  sich nicht schreiben, geht der Befehl trotzdem in die Warteschlange, und die Antwort trägt
  hinten `;WACHE=MERKER`. Die Sperre hängt nicht am Merker. Nach einem Update beginnt er leer.
* Kein neues MQTT-Thema.

## Endpunkt für den Miniserver

```
/plugins/batteriebms/index.php?token=<TOKEN>&aktion=<Befehl>
```

| Aktion | Art | Wirkung |
|---|---|---|
| `status` | lesend | alle Messgrößen eines Speichers, eine Zeile |
| `zellen` | lesend | Spannungsspanne und Temperaturen je Modul |
| `liste` | lesend | alle eingerichteten Speicher |
| `summe` | lesend | alle Speicher zusammengefasst, Ladezustand nach Kapazität gewichtet |
| `roh` | lesend | vollständiges Abbild als JSON |
| `laden` `&watt=` | schaltend | Laden erzwingen; 0 gibt die Regie zurück |
| `entladen` `&watt=` | schaltend | Entladen erzwingen |
| `automatik` | schaltend | Zwang sofort beenden |
| `lebenszeichen` | schaltend | Sollwert am Leben halten |
| `abruf` | schaltend | sofort abrufen statt auf den Takt zu warten |
| `sperren` | schaltend | nicht entladen (erzwungenes Entladen mit 0 W) |
| `evcc` | lesend | `soc`, `power`, `capacity` als JSON, Vorzeichen wie EVCC es erwartet |
| `batteriemodus` `&modus=` | schaltend | Betriebsart für EVCC: 1 normal, 2 halten, 3 aus dem Netz laden |
| `&von=<kennung>` | Zusatz | Herkunft für die Schreiber-Wache (1 bis 32 Zeichen `A–Z a–z 0–9 _ -`); die Vorlage setzt `von=loxone`, die EVCC-Adresse `von=evcc`; ungültig: HTTP 400 `ERR=VON`. Siehe *Schreiber-Wache und Führung* |
| `?selftest=1` | – | Selbsttest: `SELFTEST;OK=1;TOKEN=OK`, bei falschem Token 403 `ERR=TOKEN`, ohne eingerichtetes Token 403 `ERR=KEIN_TOKEN_EINGERICHTET`. Löst nichts aus |

Das Token wird beim ersten Öffnen der Oberfläche erzeugt und mit `hash_equals`
verglichen, also in gleichbleibender Zeit. Unbekannte Aktionen und Werte mit
unerlaubten Zeichen werden abgewiesen, nicht zurechtgebogen.

Derselbe Sollwert innerhalb von 60 Sekunden geht nicht erneut an den Speicher; die
Antwortzeile trägt dann hinten `;UNVERAENDERT=1` (HTTP 200, `OK=1`). Ein zusätzliches
429 gibt es nicht. Einzelheiten unter *Steuerung*.

Der Endpunkt spricht **nie** selbst mit einem Speicher: lesende Aufrufe
beantwortet er aus dem Zwischenspeicher, schaltende legt er in einer
Warteschlange ab, die der Dienst abarbeitet. Sonst entstünde eine zweite
Verbindung zum Gerät – und mehrere Speicher lassen nur eine zu.

Ein **Strich** statt einer Zahl bedeutet: der Speicher hat dieses Feld nicht
geliefert. Es wird bewusst keine 0 gesendet.

`OK` ist in jeder Zeile (`status`, `liste`, `zellen`, `evcc`, `summe`) 0, sobald
`ALTER` größer ist als das Dreifache des Abruftakts; `ALTER` wird auf 86400
gekappt (die Grenze der Vorlage). Ohne Daten antworten `status`, `zellen`,
`liste`, `summe`, `roh` und `evcc` mit HTTP 503 und einem Grund. Die drei
Rücknahmen – `automatik`, `laden`/`entladen` mit `watt=0` und `batteriemodus=1` –
werden auch vor dem ersten Abruf angenommen und eingereiht, sobald der Speicher in
den Einstellungen steht; alle anderen schaltenden Befehle antworten dann weiter mit
503. Ein Token, das nicht aus 1 bis 64 Zeichen (Buchstaben, Ziffern, Punkt,
Bindestrich, Unterstrich) besteht, gilt als keines (403). *(Berichtigt: bis hier
stand „16 bis 64 Buchstaben und Ziffern“ – das Muster gilt so seit 0.9.30.)*

## MQTT: was gesendet und was geleert wird

Gesendet wird nur, was sich geändert hat; der volle Satz höchstens alle
10 Minuten (und nach jedem Dienststart oder Speichern), das Lebenszeichen `ts`
höchstens alle 30 s. Zurückbehaltene Themen werden **einmal geleert** (leere
Nutzlast über den UDP-Eingang, danach beim Broker nachgelesen, wo er sich
fragen lässt):

| Anlass | geleert wird |
|---|---|
| Speicher aus der Liste entfernt | `<präfix>/geraetN/…` der weggefallenen Nummern |
| EVCC abgeschaltet | `<präfix>/evcc/…` |
| Präfix gewechselt | alle Themen unter dem **alten** Präfix; es wird als `mqtt_praefix_alt` vermerkt |
| MQTT abgeschaltet | alle Themen unter dem eigenen Präfix |
| Deinstallation | alle Themen unter dem eigenen Präfix und, falls vermerkt, unter dem zuletzt verlassenen |

Geleert werden die Themen, die je zurückbehalten hinausgingen (Zustände wie
`sollwert`, `sollart`, `modus`, `bmsalarm` und die Altlasten `ok`, `fehlertext`,
`alarm`, `alarmtext` der Vorfassungen). Fällt nur das BMS aus, bleiben die
Zustände stehen, und `ok` wird 0. Lässt sich der Broker nicht befragen, wird ein
Altwert höchstens einmal je Stunde geleert, und das Protokoll nennt den Grund
(CONNACK- oder SUBACK-Klartext).

## Was diese Fassung nicht belegen kann

Sie ist an **keinem** Speicher gemessen worden.

**Belegt:**

* der Modbus-CRC16 gegen den Prüffall der Modbus-Spezifikation
  (`02 07` → `4112`);
* das Längenfeld und die Prüfsumme eines Pylontech-Rahmens **gegen sich
  selbst** – der Rahmen ist in sich stimmig und hat die vorgeschriebene Form
  (20 Zeichen, `~` am Anfang, CR am Ende). **Gegen die Originalbibliothek und
  gegen ein echtes Modul ist er NICHT gemessen**; die Ausgabe des Selbsttests
  sagt das ausdrücklich;
* die Registerumrechnung für s16, u32, f32 und Maskenfelder gegen feste
  Prüfwerte, dazu die Bitentnahme für FC 1 gegen das Beispiel der
  Spezifikation (`CD 6B 05`);
* die Spiegelung einer Schreibantwort in vier Fällen;
* dass kein Profil zwei Messgrößen aus demselben Register liest.

Diese Prüfungen stecken als `--selbsttest` im Plugin und sind im Reiter Test
als Knopf erreichbar; es sind **18 Fälle**. Die erzeugte Loxone-Importdatei
wird gesondert geprüft, im Reiter Test, und zwar auf Wohlgeformtheit – CRLF,
Tabulatoren und Attributreihenfolge prüft dort **keine** Zeile.

> Bis 0.9.15 stand an dieser Stelle mehr, als das Plugin hält: ein Vergleich
> „byteweise gegen die Originalbibliothek über 448 Kombinationen", ein
> „unabhängiges Tabellenverfahren" für den CRC und vier Prüfungen der
> Importdatei. Keines davon steckt im Selbsttest. Die Zahl 448 kommt im
> ganzen Plugin nicht vor.

**Nicht belegt:**

* ob die Registeradressen zu Ihrer Gerätefirmware passen;
* ob Ihr Gerät den gewählten Übertragungsweg spricht (Modbus TCP mit MBAP-Kopf
  gegen Modbus RTU im TCP-Strom);
* in welcher Richtung Ihr Gerät Strom und Leistung als positiv meldet – dafür
  gibt es einen Schalter statt einer Annahme;
* ob die Schreibbefehle am Gerät wirken und was sie dort tatsächlich tun.

Vor dem ersten Zwangsbefehl: Rohregister lesen, Werte gegen die
Herstelleranzeige halten, mit kleiner Leistung anfangen und am Gerät nachsehen.

## Fassung 0.9.16 — die Durchsicht vom 04./05.09.2026

Diese Fassung behebt 43 Befunde aus einer vollständigen Durchsicht. Keiner
davon ist an einem Speicher gemessen worden — es ist keiner angeschlossen.
Gemessen ist alles an den Dateien, an nachgebauten Prüfständen und an zwei
fremden Quellen.

### Was Sie prüfen sollten, wenn Sie aktualisieren

* **Wer das Profil *Huawei LUNA2000 — Batteriepaket 1* benutzt, bekommt
  andere Zahlen.** Sieben der acht Registeradressen waren falsch. Die
  Messgrößen `SOH`, `UZMAX` und `UZMIN` entfallen ersatzlos — es gibt sie in
  diesem Adressraum nicht; die zugehörigen virtuellen Eingänge in Loxone
  bekommen keinen Wert mehr. Sie haben allerdings auch bisher keinen
  richtigen bekommen. Die Importvorlage im Reiter *Einbindung in Loxone* bitte
  neu erzeugen.
* **Neue Messgröße `TBAT`** (Temperatur des Speichers als Ganzes, neben
  `TMAX`/`TMIN` für die Zellen). Sie hängt hinten an, alle bestehenden Felder
  behalten ihre Stelle und ihren Suchtext.
* **Die Gruppe `dialout` wird nicht mehr bei der Installation gesetzt.** Wer
  Pylontech über RS485 fährt, holt das einmal nach:
  `sudo usermod -a -G dialout loxberry && sudo reboot`. Der Reiter *Test* sagt,
  ob es nötig ist.
* **Neu: `uninstall/uninstall`.** Beim Deinstallieren wird jetzt auch die
  Zweitschrift der Konfiguration entfernt. Bisher überlebte sie das Entfernen
  des Plugins, und eine Neuinstallation holte die alten Einstellungen wortlos
  zurück. Wer seine Einstellungen behalten will, sichert sie vorher über den
  Knopf *Einstellungen sichern*.

### Konfiguration und Sicherung

* **Eine beschädigte Konfiguration vernichtet nicht mehr die Zweitschrift.**
  Bisher entschied die Selbstheilung nach der Form („leer oder `{}`"). Eine
  halb geschriebene Datei — der Fall nach einem Stromausfall oder auf einer
  vollen Platte — galt damit als heil, das Aktionstoken war fort, die
  Oberfläche würfelte ein neues, und dieses wurde über die Zweitschrift
  kopiert. Gemessen: nach **einem** Öffnen der Oberfläche waren Konfiguration
  und Zweitschrift auf Werkseinstellung, ohne eine Zeile im Protokoll; jede
  Adresse im Miniserver war stumm ungültig. Jetzt entscheidet der Inhalt, die
  beschädigte Datei bleibt als `.kaputt` liegen, es gibt genau eine
  Protokollzeile, und die Zweitschrift wird nur mitgezogen, wenn der
  geschriebene Stand ein Token trägt.
* **Das Zurückspielen prüft jeden Wert**, nicht nur die Schlüsselnamen — mit
  derselben Tabelle, die auch das Formular benutzt. Bisher ging eine Datei mit
  `soc_max = 9999` durch, und damit war die Ladeschranke des Dienstes
  stillgelegt. Eine halb gültige Datei ändert **gar nichts**.
* **Eine Sicherung ohne Aktionstoken löscht das bestehende nicht mehr.** Sie
  heißt „kein Token gesichert", nicht „Token löschen".
* Ein fehlgeschlagenes Speichern im Reiter *MQTT* wird gemeldet. Bisher blieb
  es stumm.
* Wird das Speichern der Einstellungen wegen einer beanstandeten Gerätezeile
  abgelehnt, steht jetzt dabei, dass auch die **übrigen** Felder nicht
  gespeichert wurden.

### Endpunkt für den Miniserver

* **Der unangemeldete Endpunkt legt nichts mehr an.** Bisher rief er die
  Konfiguration vor der Tokenprüfung; die Selbstheilung darin legte den
  Konfigurationsordner an und spielte die Zweitschrift zurück. Gemessen: ein
  Aufruf ohne jedes Token antwortete mit 403 — und erzeugte die
  Konfigurationsdatei samt altem Token.
* **`?selftest=1` gibt es jetzt**, mit den drei festgelegten Antworten.
* **Die Prüfung der Anfrage steht vor der Prüfung des Dienstes.** Bisher
  bekamen `laden` ohne `watt` und ein unbekannter `modus` die Antwort
  „Dienst läuft nicht" — und der Bediener startete den Dienst, statt seinen
  Aufruf zu berichtigen.
* **Abgewiesene Aufrufe hinterlassen eine Zeile im Protokoll** (gebremst, mit
  der Adresse des Anrufers, nie mit der Zugangsmarke). Bisher gab es auf
  keinem Weg einen Eintrag: „der Miniserver ruft nicht an" ließ sich nicht von
  „er ruft an und wird abgewiesen" unterscheiden.
* Fünf Adressen, die der Endpunkt seit jeher beantwortet, stehen jetzt auch im
  Reiter *Einbindung in Loxone* zum Abschreiben: `summe`, `evcc`, `sperren`,
  `abruf` und `batteriemodus`.

### Steuerung und Dienst

* **Ein Zwang wird nicht mehr vergessen, wenn seine Rücknahme scheitert.**
  Totmannschaltung und Dienstende löschten die Sollwertdatei bisher
  bedingungslos — auch dann, wenn der Speicher gerade nicht erreichbar war.
  Damit blieb das Gerät im Zwang, und die Totmannschaltung konnte es nie
  wieder versuchen. Beim Anhalten läuft dieser Weg bei **jedem** Update.
* **Die Schreibbremse meldet keinen Erfolg mehr für einen Befehl, der nicht
  abgesetzt wurde.** Er wird vorgemerkt und nachgeholt, sobald die Bremse
  abgelaufen ist; verfällt er vorher, steht das im Protokoll.
* **Bricht eine Schrittfolge nach dem ersten Schritt ab**, wird die Automatik
  versucht; gelingt auch die nicht, bleibt ein Merker stehen, damit
  Totmannschaltung und Dienstende es erneut versuchen. Bisher stand das Gerät
  im Zwangsbetrieb, während das Plugin „kein Zwang" meldete.
* **Modbus TCP prüft jetzt den MBAP-Kopf** (Vorgangsnummer, Geräteadresse,
  Funktionscode). Eine verspätete Antwort auf eine frühere Frage wurde bisher
  als Messwert des aktuellen Blocks übernommen.
* **Ein Sollwert über 65535 wird abgewiesen statt gekappt.**
* Die Wortreihenfolge (`wort`) gilt jetzt auch beim **Schreiben**.
* Das Leerräumen der seriellen Schnittstelle hat eine Zeitschranke: ein
  Dauerpegel auf der RS485-Leitung hängt den Dienst nicht mehr fest.

### Registerumrechnung und Profile

* **Maske und Schieben wirken nicht auf 32-Bit-Typen** — das ist unverändert,
  aber jetzt beschrieben: ein Profil mit `maske` auf `u32`/`s32`/`f32` bekam
  kommentarlos den ungemaskten Wert.
* **BYD: `TMAX` und `TMIN` werden vorzeichenbehaftet gelesen.** Bisher `u16` —
  bei Frost meldete `TMIN` 65531 statt −5, und der Übertemperaturalarm feuerte
  genau verkehrt herum. Belegt durch das HVS-Datenblatt (Betrieb bis −10 °C)
  und `ioBroker.bydhvs`.
* **BYD: neu `TBAT`** aus `0x0508`.
* **Huawei-Paketprofil auf die dokumentierten Adressen** (siehe oben).
* **Neue Prüfzeile im Selbsttest:** kein Profil darf zwei Messgrößen aus
  demselben Register lesen. Im Paketprofil lasen `IBAT` und `SOC` beide 38229.

### Installation und Aktualisierung

* **Eigene Profile und der Verlauf überleben jetzt eine Aktualisierung.** Beide
  liegen unter `data/plugins/<ordner>/`, und der Installer räumt dieses
  Verzeichnis bei jedem Upgrade ab; auf der Sicherungsliste stand bisher nur
  die Konfigurations-JSON. Besonders unangenehm daran: die mitgelieferte
  Beispieldatei wird neu ausgeliefert, der Ordner sah hinterher heil aus.
* **Der Dienst läuft nach einem Upgrade wieder an**, wenn er vorher lief.
  Bisher fiel dabei der Sollmerker, kein Hakenskript startete den Dienst, und
  der Wächter tut ohne den Merker nichts — der Speicher wurde nach jedem
  Update nicht mehr ausgelesen, bis jemand die Oberfläche öffnete.
* **`preupgrade.sh` prüft, ob die Sicherung wirklich geschrieben wurde**, und
  bricht sonst ab. Bisher meldete es `<OK>`, ohne den Rückgabewert von `cp`
  anzusehen.
* `preupgrade.sh` meldet nur noch dann „Dienst angehalten", wenn das auch
  stimmt.
* `postupgrade.sh` ruft `postinstall.sh` über `bash` auf, statt am
  Ausführungsrecht zu scheitern und dabei „nicht gefunden" zu melden.
* **Der minütliche Wächter meldet seine Fehler** über `logger`, statt sie nach
  `/dev/null` zu schreiben.
* Der Wächter-Neustart hat jetzt in **beiden** Zweigen eine Bremse.

### Texte

Die README versprach vier Prüfungen, die es nicht gibt — darunter einen
Vergleich des Pylontech-Rahmenbaus „byteweise gegen die Originalbibliothek
über 448 Kombinationen". Der Selbsttest sagt selbst, dass der Rahmen nur gegen
sich selbst geprüft ist. Diese Stellen sind berichtigt; dazu das Ladefenster
(„auf oder über" statt „über"), die Schreibweise `unbestaetigt`, die Warnung
vor der Steuerung („wirkt sofort am Speicher, **sofern die Registeradressen
Ihres Geräts stimmen**") und zwei anwendersichtbare Zeichenketten, die fest auf
Deutsch standen.

### Offen geblieben

* **`ZYKLEN` bei BYD (`0x0511`) ist umstritten.** `sarnau` nennt das Register
  „Charge Cycles", `ioBroker.bydhvs` liest `0x0511/0x0512` als **ein** u32
  geteilt durch 10 und nennt es „Total charge" in kWh — und die dortige
  Protokollmitschrift sagt für dasselbe Byte dasselbe. Trifft das zu, liest
  das Feld das hohe Wort eines Energiezählers: es bliebe jahrelang 0 und
  stiege dann je 6553,6 kWh Durchsatz um 1 — was einem Zyklenzähler zum
  Verwechseln ähnlich sieht. Entschieden wird das an einer einzigen Ablesung:
  ist `0x0512` ungleich 0, ist `ZYKLEN` Unsinn. Bis dahin bleibt das Feld
  unverändert; der Vorbehalt steht im Profil.
  **Entschieden in 0.9.45:** Eine Messreihe an einer HVM (Issue #3) zeigt
  `0x0511` zwischen 52412 und 52491, steigend nur beim Laden. Das ist ein
  Energiezähler; `ZYKLEN` wird bei BYD nicht mehr geliefert.
  **Seit 0.9.48** steht der Zähler als eigenes Feld `EGELADEN` (u32, unteres
  Wort zuerst, 0,1 kWh), daneben `EENTLADEN` aus `0x0513/0x0514`, bis 0.9.49
  mit Stand *ungeprüft*; seit 0.9.50 sind beide an einer Anlage gemessen
  (siehe „Neu in 0.9.50").
* Es ist weiterhin **kein Speicher angeschlossen**. Kein Profil, kein
  Übertragungsweg, keine Vorzeichenrichtung und kein Schreibbefehl ist an
  einem Gerät gemessen.

## Änderungen

Die Freigabenotiz zu jeder Fassung steht bei den Releases:
<https://github.com/timanders22/LoxBerry-Plugin-BatterieBMS/releases>

Dieser Abschnitt stand bis 0.9.7 als „Neu in 0.9.1" hier und war damit zwei
Fassungen alt — eine Fassungsnummer in einer Überschrift wird mit jedem Release
falscher. Der Inhalt bleibt, weil er beschreibt, *warum* die Prüfungen im Reiter
Test so aussehen, wie sie aussehen.

### Behoben in 0.9.1

Eine Durchsicht der Fassung 0.9.0 hat sechs Stellen zutage gefördert, an denen
das Plugin im Störungsfall stillschweigend das Falsche tat. Alle sechs sind
korrigiert; keine davon ändert das Verhalten bei heilen Daten.

- **Der Pylontech-Parser liest nicht mehr über das Ende hinaus.** Die Zahl der
  Temperaturfühler kommt als einzelnes Byte aus dem Datenstrom. Fing die
  RS485-Leitung ein Störbyte `0xFF` ein, waren das 255 Fühler, und die Schleife
  las 510 Bytes weit hinter das Ende der Antwort. Anders als man vermuten
  könnte stürzte PHP dabei **nicht** ab — ein Lesezugriff hinter dem Ende ist
  seit PHP 8 eine Warnung, kein Abbruch. Der Dienst lief weiter, mit 255
  erfundenen Temperaturen, einem um 510 Bytes verschobenen Lesezeiger und
  daraus abgeleiteten Werten für Strom, Spannung, Kapazität und Zyklen, die er
  als gültig an Loxone und MQTT weiterreichte. Nachgemessen: von 20.000
  gestörten Rahmen meldete 0.9.0 in 2.405 Fällen Erfolg, obwohl über das Ende
  gelesen wurde. 0.9.1 weist sie ab. Bei heilen Rahmen liefern beide Fassungen
  in allen 10.108 Vergleichsfällen exakt dasselbe.
- **SIGTERM wirkt sofort.** `pcntl_async_signals(true)` statt einer Abfrage
  einmal je Schleifendurchlauf. Ein Durchlauf kann lange dauern — allein das
  Warten auf die BYD-BCU sind bis zu vier Sekunden. Dazu hielt `preupgrade.sh`
  nach dem SIGTERM nur zwei Sekunden inne und schoss dann mit `kill -9` nach;
  der Dienst wurde also bei fast jedem Update hart abgeschossen, mitten im
  Schreiben und ohne Gelegenheit, einen laufenden Ladezwang zurückzunehmen. Das
  Update ruft jetzt `dienst.sh stop` auf, das zehn Sekunden Zeit lässt.
- **`dienst.sh` löst Symlinks auf** (`readlink -f`). Von
  `system/daemons/plugins/` aus aufgerufen hätte der Dienst PID-Datei und
  Protokoll unter `data/plugins/plugins/` angelegt — die Oberfläche hätte ihn
  nie laufen sehen und der Wächter ihn im Minutentakt ein zweites Mal
  gestartet.
- **Keine Zeilenumbrüche mehr ins MQTT-Gateway.** Der UDP-Eingang wertet einen
  Zeilenumbruch als Ende des Befehls; ein mehrzeiliger Fehlertext zerfiel dort
  in erfundene Topics.
- **Ungültiges UTF-8 legt die Schnittstelle nicht mehr lahm.** Die Ausgabe von
  `stty` hängt an der Spracheinstellung des Systems. Ein einzelnes Latin-1-Byte
  daraus ließ `json_encode` scheitern: `loxone.json` blieb stumm auf dem alten
  Stand stehen, und `?aktion=roh` lieferte eine leere Seite mit Status 200.
  Solcher Text wird jetzt an der Eintrittsstelle bereinigt, das Schreiben des
  Abbilds wird geprüft und gemeldet, und der Endpunkt antwortet im Fehlerfall
  mit 500 statt mit Leere.
- **Nebendateien beim atomaren Schreiben sind eindeutig.** Sie hießen schlicht
  `<datei>.tmp`; schrieben Dienst und Oberfläche gleichzeitig, war das Ergebnis
  eine Mischung aus zwei JSON-Dokumenten.

Dazu drei Verbesserungen, die keine Fehlerbehebung sind:

- **Offene Modbus-Verbindungen werden wiederverwendet.** Bisher schloss der
  Statusabruf die Verbindung, und der Zelldatenabruf öffnete unmittelbar
  danach eine neue. Die BYD-BCU lässt nur **eine** Verbindung gleichzeitig zu
  und gibt die alte nicht in derselben Millisekunde frei — das war die
  häufigste Ursache für „Verbindung abgewiesen" im Protokoll. Schlägt eine
  Anforderung auf einer wiederverwendeten Verbindung fehl, wird sie verworfen
  und genau einmal frisch aufgebaut.
- **Ein totes Gerät blockiert die anderen nicht mehr.** Nach drei
  Fehlschlägen in Folge wird es nur noch alle 60 s gefragt. Bei drei Speichern
  und dem voreingestellten Zeitlimit spart das 45 % der Wartezeit; meldet sich
  das Gerät wieder, ist die Pause sofort aufgehoben.
- **Die serielle Schnittstelle lässt sich aus einer Liste wählen.**
  `/dev/ttyUSB0` ist keine Eigenschaft des Adapters, sondern eine Reihenfolge.
  Die Oberfläche bietet jetzt an, was tatsächlich steckt, stellt die
  gleichbleibenden Namen unter `/dev/serial/by-id/` voran und weist darauf hin,
  wenn für einen eingetragenen Pfad ein stabiler existiert. Umgestellt wird
  nichts von selbst.

Der Reiter **Test** prüft vier der sechs Korrekturen ohne angeschlossenen
Speicher nach: den Pylontech-Parser, die Zeilenumbrüche ins Gateway, das
ungültige UTF-8 und die eindeutigen Nebendateien. Für „SIGTERM wirkt sofort"
und „`dienst.sh` löst Symlinks auf" gibt es **keine** Prüfzeile – dort steht
nur, ob PHP die nötige Funktion überhaupt kennt.

## Fassung 0.9.14 — der Stat-Zwischenspeicher
Die Protokollkappung (262 144 Byte bzw. 512 000 Byte) stand in
`webfrontend/html/bm_lib.php:895`, `webfrontend/html/bm_lib.php:902`,
`webfrontend/html/bm_lib.php:2366`. PHP merkt sich aber die Antworten von
`stat()`: innerhalb **eines** Prozesses sieht `filesize()` die erste Größe
und danach nie wieder eine neue — `file_put_contents(…, FILE_APPEND)` macht
den Eintrag nicht ungültig. Die Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. **Hier war der
Fehler wirksam, nicht nur latent**: `bin/bms_dienst.php` ruft `bm_log()` in
seiner Warteschleife. Das Protokoll wuchs auf der Ramdisk unbegrenzt weiter,
und niemand sah es.

Ein `clearstatcache` stand hier schon **unter der Sperre** — erreicht wurde
es nur nie, weil bereits das äußere Tor am veralteten Wert hängenblieb.
Gemessen mit genau diesem Bau: 1 220 000 Byte, ungekappt.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Lizenz

MIT.
