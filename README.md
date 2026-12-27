# DG65-Toolkit Archiv-Doktor

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Modul Version](https://img.shields.io/badge/Modul%20Version-0.9.6-blue.svg)](https://github.com/DG65/ArchivDoktor)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-7.0%2B-blue.svg)](https://www.symcon.de/de/service/dokumentation/installation/)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-green.svg)](LICENSE)
[![PayPal](https://img.shields.io/badge/PayPal-Spenden-00457C.svg)](https://paypal.me/DietmarGureth)

🇬🇧 [English version](README.en.md)

Teil des **DG65-Toolkit** — Werkzeuge ohne Energiebezug, für jede Symcon-Installation.

Prüft auf Knopfdruck alle geloggten Variablen im Symcon-Archiv und repariert sie auf Klick: Zähler auf Lücken,
Ausreißer, vorübergehenden Versatz und Resets, normale Messwerte (Temperatur, Leistung,
Prozent …) auf unmögliche und auffällige Werte. Jede Reparatur wird vorher gezeigt,
im Journal festgehalten und lässt sich zurücknehmen. Danach wird neu aggregiert.

Stand: v0.9.6, siehe [CHANGELOG.md](CHANGELOG.md). Die Zählerprüfung wurde am 24.12.2026 an einem echten Symcon 10.0 mit Testvariablen (Float und Integer,
jeweils kWh und Wh) getestet: Analyse, Vorschau, Reparatur von Ausreißer, Lücke und Versatz, Neuaggregation und
Rückgängig. Mit 514.080 Werten (30 Tage, alle 5 s) dauerte die Analyse 3 s, eine Reparatur mit
15.000 verschobenen Werten samt neuer Analyse 11 s. Auch das Formular
wurde dort in der Konsole durchgeklickt. Am 25.12.2026 kamen Messwerte (Testvariable: Analyse, Reparatur,
Rückgängig) und die automatische Prüfung dazu.

## Voraussetzungen

- Symcon ab 7.0, geprüft bisher nur mit Symcon 10.0
- Variablen vom Typ Integer oder Float, Logging aktiv, Aggregationstyp „Zähler“ oder „Standard“

## Installation

1. Im Module Store nach dem genauen Namen `DG65-Toolkit Archiv-Doktor` suchen und installieren. Eine Beta zeigt der Store nur bei genauem Namen an.
2. „Instanz hinzufügen“ → „DG65-Toolkit Archiv-Doktor“. Eine einzige genügt für die ganze Installation.

## Einrichten

Nichts. Mit dem Haken „Alle geloggten Variablen prüfen“ (Standard) findet das Modul die Variablen,
ihre Art und Einheit selbst:

- Geprüft werden alle geloggten Zähler und Messwerte, die im Zeitraum noch Werte bekommen haben.
- Ganze Zahlen ohne Einheit, die kein Zähler sind, bleiben draußen. Das sind meist Zustände und Betriebsarten.
- Unmögliche Werte erkennt es an der Einheit (unter −273,15 °C, negative Helligkeit, CO₂ oder Luftdruck).
- Leistung und Strom springen beim Schalten von Natur aus, dort werden auffällige Einzelwerte nicht gemeldet.
- Schlägt ein Messwert ständig verschieden hoch aus, gehört das zu ihm und wird nicht gemeldet.
- Fällt ein „Zähler“ mindestens dreimal mitten im Bereich, ist er vermutlich keiner. Dann gibt es nur einen Hinweis.
- Resets von Zählern und mögliche Lücken bei Messwerten werden nur gezählt, je Variable erscheinen höchstens 10 Befunde, die wichtigsten zuerst.

Ohne Haken werden nur die Variablen aus der Liste geprüft.

Die Zeile unter dem Haken zeigt, ob das Archiv gefunden wurde und wie viele Variablen geprüft werden.

Unter „🪟 Formular: Aufbau“ lässt sich je Bereich festlegen, ob er beim Öffnen aufgeklappt, zugeklappt oder
ausgeblendet ist und an welcher Stelle er steht. Ausgeblendete Bereiche behalten ihre Einstellungen.

### Feineinstellung (freiwillig)

Ein Eintrag lohnt sich nur, wenn du es genauer weißt als die Automatik, oder um eine Variable auszulassen.
Eigene Angaben gehen vor.

| Feld | Bedeutung |
|---|---|
| Variablen | Jede geloggte Variable vom Typ Integer oder Float |
| Art und Einheit | Wird aus Archiv und Variable gelesen, nichts einzutragen |
| Zähler: max. Zuwachs | Was der Zähler höchstens zulegen kann, mit Reserve: bei Energie (Wh, kWh, MWh, GWh) in kW, sonst in der Einheit der Variable pro Stunde, z. B. m³/h. Daraus ergibt sich, wie viel der Zähler zwischen zwei Werten höchstens steigen darf. 0 = keine Leistungsprüfung: Einzelne Spitzen werden meist trotzdem erkannt, bleibende Sprünge nach oben nur, wenn sie riesig sind |
| Nicht prüfen | Diese Variable auslassen |
| Kleinster / größter Wert | Nur für Messwerte: was überhaupt vorkommen kann, z. B. 0 und 100 bei Prozent. Alles außerhalb ist ein Fehler. Beide 0 = kein Bereich |
| Journal-Einträge behalten | Ab dieser Anzahl bietet das Journal an, die ältesten zu entfernen (Standard 20) |
| Zähler: Referenz | Anderer geloggter Zähler mit ähnlichem Verlauf. Lücken werden dann nicht linear, sondern nach dessen Verlauf gefüllt. Die Summe bleibt gleich |
| Lücke ab | Mindestabstand zwischen zwei Werten für eine Lücke (Standard 900 s). Ob es wirklich eine ist, entscheidet der Vergleich mit den Schritten davor und danach, siehe „Lücke oder Stillstand“ |
| Lücke nur bei Zuwachs über | Stillstand ist keine Lücke (Standard 0,05 kWh) |
| Abstand der Stützwerte | Raster beim Füllen (Standard 300 s) |
| Toleranz | Erlaubtes Rückwärtswackeln (Standard 0,001 kWh) |
| Versatz gilt als bleibend nach | Kommt der Zähler so lange nicht auf sein altes Niveau zurück, ist es ein Reset (Standard 168 h) |

Schwellen in kWh gelten für Energiezähler, bei anderen Zählern gilt dieselbe Zahl in deren Einheit.
Für Messwerte gilt davon nur „Lücke ab“.

## Bedienen

1. „Jetzt prüfen“ klicken (Standard: die letzten 7 Tage) oder festen Zeitraum eintragen, übernehmen,
   „Festen Zeitraum prüfen“. Die Prüfung liest nur und läuft im Hintergrund, bei mehreren Hundert
   Variablen einige Minuten. Über dem Balken stehen Prozent und geschätzte Restzeit. „Anhalten“ bricht sie ab.
2. Die Befundliste ansehen: grün = eindeutiger Fehler, gelb = bitte prüfen, ohne Farbe = nur Hinweis.
   Die Knöpfe darüber zeigen nur eine dieser Gruppen. „zeigen“ in der Spalte „Kurve“ öffnet die Werte rund um
   den Befund, die fraglichen in Rot. Bei einer Lücke
   sind die geplanten Stützwerte grün eingezeichnet, geschrieben wird dabei nichts. An langen flachen
   Abschnitten stehen Dauer und Zuwachs danach. So sieht man schnell, ob ein Wert echt sein kann.
3. Haken setzen. „Eindeutige Ausreißer auswählen“ nimmt nur einzelne falsche Werte, „Lücken dazu
   auswählen“ ergänzt die Lücken. Ein Versatz wird immer einzeln angehakt.
4. „Vorschau“ zeigt, was genau geschrieben und gelöscht würde.
5. „Ausgewählte reparieren“. Danach werden die reparierten Variablen neu geprüft.
6. „Kein Fehler“: Stimmt ein gemeldeter Wert doch, anhaken und „Kein Fehler“ klicken, oder „zeigen“ öffnen und dort
   „Das ist kein Fehler, nicht wieder melden“. Der zweite Weg geht auch bei reinen Hinweisen. Der Befund bleibt dann bei
   jeder weiteren Prüfung weg, außer der Wert im Archiv ändert sich. Zurücknehmen lässt es sich im Bereich „Kein Fehler“ über dem Journal.
   Am Archiv ändert sich dabei nichts.
7. Zurücknehmen: „Journal“ aufklappen, Eintrag markieren → „rückgängig machen“.

Knöpfe erscheinen erst, wenn sie etwas bewirken, „Vorschau“ und „Reparieren“ also nach dem ersten Haken.

Die Befundliste übersteht einen Neustart von Symcon und Updates. Eine unterbrochene Prüfung läuft danach von selbst weiter.
Geleert wird die Liste bei einer neuen Prüfung und wenn du eine Einstellung änderst, von der die Befunde abhängen.

| Befund | Vorschlag |
|---|---|
| Lücke | Stützwerte einfügen |
| Ausreißer (ein einzelner Wert) | löschen |
| Unplausibler Abschnitt (mehrere Werte) | nur Hinweis |
| Vorübergehender Versatz | Werte um den Offset verschieben |
| Reset / Rücksprung / Sprung nach oben (bleibend) | nur Hinweis |

Springt der Zähler unerklärlich hoch und läuft danach genau dort weiter, wo er vorher stand
(42 → 4.198.522 → 42), ist das ein Ausreißer und wird zum Löschen vorgeschlagen. Tageszähler, die jeden Tag
zurückfallen, sind davon nicht betroffen. Zum Vergleich liest das Modul bis zu 60 Werte vor und nach dem Zeitraum mit.

Ohne max. Zuwachs wird ein bleibender Sprung erst ab dem Hundertfachen der üblichen Schritte
und mehr als 10 % des Zählerstands gemeldet. Springt er in einer Pause schneller, als er je gezählt hat,
gilt das als Sprung und nicht als Lücke zum Auffüllen.

Aufgefüllte Stützwerte zählen beim Vergleich mit den üblichen Schritten nicht mit, solange die Reparatur im Journal steht.

### Folgefehler

Hat ein Zähler einen Fehlwert, sucht das Modul in allen anderen geloggten Zählern nach derselben Differenz
zur selben Zeit (bis eine Stunde später). So fallen Summenzähler auf, die den Fehlwert übernommen haben.
Wh und kWh werden umgerechnet, auch schon reparierte Ursachen aus dem Journal zählen mit.

- Ist der abhängige Zähler inzwischen wieder richtig, lassen sich seine falschen Werte um die Differenz verschieben.
- Steht er heute noch falsch, bleibt es beim Hinweis: Der nächste Messwert brächte den Sprung zurück. Erst den
  Zähler korrigieren, dann neu prüfen.

### Messwerte

| Befund | Vorschlag |
|---|---|
| Außerhalb des Bereichs | löschen; nur ein einzelner Wert gilt als eindeutig |
| Auffälliger Einzelwert | löschen, wird aber nie automatisch gewählt, denn er kann echt sein (Wasserkocher) |
| Wiederkehrender Fehlerwert | alle Stellen zusammen löschen, wird aber nie automatisch gewählt |
| Mögliche Lücke | nur Hinweis, Zwischenwerte wären erfunden |

Auffällig ist ein Wert, der weit aus den Schritten davor und danach herausragt und sofort zurückspringt.
Bei weniger als acht Schritten auf einer Seite wird nichts beurteilt.

Ein wiederkehrender Fehlerwert ist mehrmals genau derselbe Wert, der nur kurz dasteht. Danach geht es auf
ähnlicher Höhe weiter wie davor. Das Modul kennt zwei Fälle:

- **Fehlerwert:** Er liegt weit abseits von allem anderen, z. B. 999,99 bei einem Preis um 35. Ab zweimal.
- **Aussetzer:** Der Wert fällt auf 0, obwohl er sich sonst nur in kleinen Schritten ändert, z. B. ein
  Ladestand 44 → 0 → 44. Ab dreimal, jeweils höchstens zehn Minuten. Eine wirklich leere Batterie (2 → 0) zählt nicht,
  ebenso wenig ein Gerät, das auch einmal länger ausgeht (Kompressor).

Alle Stellen stehen als ein Befund in der Liste, höchstens 300 auf einmal. Bei Leistung und Strom wird nicht danach gesucht.

### Lücke oder Stillstand

Das Archiv speichert nur Änderungen. Eine lange Pause kann also ein Ausfall sein oder ein Zähler,
der einfach stillstand. Als Lücke gilt sie nur, wenn der Zuwachs deutlich größer ist, als er nach
einem Stillstand in einem Schritt sein kann. Grundlage sind die bis zu 25 Schritte davor und danach
(Abstand, Zuwachs, Auflösung) und die max. Leistung. Im Zweifel wird nichts gemeldet, kleine Lücken
bleiben dadurch unerwähnt. Bei weniger als fünf Vergleichsschritten wird keine Lücke gemeldet.

### Resets

Läuft der Zähler nach einem Rücksprung ohne weiteren Sprung normal weiter, gilt der Reset als echt.
Ein Tageszähler ergibt deshalb höchstens einen Hinweis pro Tag und sonst nichts. Fällt ein Zähler an mindestens drei
Tagen um Mitternacht zurück und sonst kaum, gilt er als Tageszähler, auch wenn der erste Wert des Tages nicht 0 ist. Fehlt das
Zurücksetzen um Mitternacht wegen eines Ausfalls, erkennt das Modul das am üblichen Takt.

Nach dem Löschen eines Ausreißers kann an der Stelle eine Lücke übrig bleiben. Sie
erscheint in der neuen Analyse und kann im zweiten Durchgang gefüllt werden.

## Erst einmal ausprobieren

Wer sehen möchte, wie eine Reparatur abläuft, nimmt am besten eine Testvariable:

1. Float-Variable anlegen, Logging als Zähler einschalten.
2. Per Skript mit `AC_AddLoggedValues` eine Reihe mit einer Lücke und einem 0-Wert schreiben,
   `AC_ReAggregateVariable` aufrufen.
3. Analysieren, Vorschau, reparieren, im Diagramm prüfen, rückgängig machen.

Im Formular geprüft sind Zählervariablen hinzufügen, ändern und löschen, Haken, Auswahlknöpfe,
Vorschau, Rückfragen, Popups, Journal, fester Zeitraum und Fortschrittsbalken. Das Modul liest nach jedem Löschen und Schreiben zurück. Steht dort etwas anderes als
erwartet, meldet es einen Fehler und stellt die Originalwerte wieder her.

## Stunden- und Tageswerte

Symcon speichert neben den Einzelwerten auch fertige Stunden- und Tageswerte. Diagramme und viele Module lesen nur diese.
Das Modul rechnet sie bei jeder Prüfung aus den Einzelwerten nach und meldet je Variable einen Befund, wenn

- ein Tageswert mehr als 2 % daneben liegt oder fehlt, oder
- mindestens drei Stundenwerte mehr als 5 % daneben liegen oder fehlen.

Geprüft werden nur ganze, abgeschlossene Stunden und Tage. „zeigen“ stellt gespeicherte und richtige Werte gegenüber.
Zum Beheben anhaken und „Stunden-/Tageswerte neu berechnen“ klicken. Symcon rechnet dann im Hintergrund, die
Variablen kommen nacheinander an die Reihe. Die Einzelwerte bleiben, die alten Stunden- und Tageswerte werden überschrieben.
**Das lässt sich nicht rückgängig machen.**

„sofortige Verdichtung“ in den Einzelheiten heißt: Im Archiv ist für die Variable eine sofortige Verdichtung eingestellt. Auf einem Symcon 10.0
waren falsche Werte bei Messwerten nur dort zu finden, der Fehler kann also wiederkommen. Das Modul ändert die Einstellung nicht.
In den ersten 15 Minuten nach einer Reparatur wird die Variable hier ausgelassen, weil Symcon dann noch rechnet.

## Werte aus anderen Variablen

Hing ein Messwert fest oder war er falsch, haben oft andere Variablen dasselbe aufgezeichnet, z. B. die einzelnen Strings
einer PV-Anlage. Im Bereich „🔁 Werte aus anderen Variablen“ die Variable, den Zeitraum und eine bis vier Quellen
wählen (mehrere werden addiert) und „Vorschau“ klicken. Sie zeigt Anzahl, Mittelwert vorher und nachher und die neue Kurve in Grün.
Erst danach erscheint „Wie in der Vorschau ersetzen“. Aus der Kurve eines Befunds heraus lassen sich Variable und Zeitraum übernehmen.

- Nur für Messwerte. Lücken von Zählern füllt das Modul nach dem Verlauf einer Referenz, siehe „Feineinstellung“.
- W, kW und MW sowie Wh, kWh und MWh werden umgerechnet, andere verschiedene Einheiten abgelehnt.
- Hat sich das Archiv seit der Vorschau geändert, wird nichts geschrieben.

## Was nie repariert wird

Diese Variablen werden geprüft, aber nur gemeldet:

- Messwerte mit einer Aktion, also Schalter, Sollwerte, Positionen
- Steuerwerte von Modulen (Ident beginnt mit `ctl_` oder `svc_`)
- Positionen von Behängen und Zustände von Kontakten, auch ohne Aktion (erkannt an Darstellung, Profil oder Name zusammen mit % oder Position)
- Batterieanzeigen von Geräten (Matter, Z-Wave, Zigbee, HomeMatic), nicht aber der Ladestand von Hausspeichern und Autos

Rechnet eine Ladestromabrechnung (DG65-Modul) mit der Variable, steht 🧾 mit deren Namen am Befund, und Vorschau und Rückfrage warnen:
Schon abgerechnete Monate können sich ändern. Erkannt werden nur Variablen, die dort ausgewählt sind, nicht ein
automatisch gefundener Netzzähler.

## Journal

Einträge verschwinden nie von selbst. Ist das Journal länger als unter „Feineinstellung“ eingestellt, erscheinen dort ein Hinweis
und der Knopf „Älteste Einträge entfernen“. Danach lassen sich diese Reparaturen nicht mehr rückgängig machen, welche
Zeiträume repariert wurden, bleibt aber bekannt. Aufgefüllte Lücken gelten dann als gemessen (siehe „Befunde“).

## Funktionen

    array  ARDOK_AnalyzeDays(int $InstanzID, int $Tage)
    array  ARDOK_AnalyzeConfigured(int $InstanzID)
    array  ARDOK_AnalyzeRange(int $InstanzID, int $Von, int $Bis)
    void   ARDOK_StopCheck(int $InstanzID)
    array  ARDOK_GetFindings(int $InstanzID)                  Ergebnis der letzten Prüfung
    void   ARDOK_SelectAll(int $InstanzID, bool $Auswahl)     nur eindeutige Ausreißer
    void   ARDOK_SelectGaps(int $InstanzID)                   Lücken zusätzlich
    void   ARDOK_SetSelected(int $InstanzID, string $BefundID, bool $Auswahl)
    string ARDOK_Preview(int $InstanzID)
    string ARDOK_Repair(int $InstanzID, bool $Bestaetigt)
    string ARDOK_Undo(int $InstanzID, string $JournalID, bool $Bestaetigt)
    array  ARDOK_GetJournal(int $InstanzID)
    string ARDOK_Dismiss(int $InstanzID, string $BefundID)   // „kein Fehler“, nicht wieder melden
    string ARDOK_DismissSelected(int $InstanzID)            // alle angehakten
    string ARDOK_Undismiss(int $InstanzID, string $Key)     // wieder melden
    array  ARDOK_GetDismissed(int $InstanzID)
    void   ARDOK_ShowOnly(int $InstanzID, string $Gruppe)   // all, sure, check, totals, note
    void   ARDOK_SelectTotals(int $InstanzID)               // Stunden-/Tageswerte zusätzlich
    string ARDOK_RecomputeSelected(int $InstanzID, bool $Bestaetigt)   // angehakte Stunden-/Tageswerte neu berechnen
    string ARDOK_PreviewReplace(int $InstanzID, int $Ziel, string $Von, string $Bis, string $Quellen)
                                                            // Zeitstempel als Text, Quellen als JSON-Liste: '[123, 456]'
    string ARDOK_ReplacePreviewed(int $InstanzID, bool $Bestaetigt)    // schreibt, was die letzte Vorschau gezeigt hat
    string ARDOK_CleanJournal(int $InstanzID, bool $Bestaetigt)        // älteste Einträge über der Anzahl entfernen
    array  ARDOK_GetRepairedPeriods(int $InstanzID, int $Von, int $Bis)
    string ARDOK_ShowCurve(int $InstanzID, string $BefundID) // Bild als Data-URI

Bei automatischer Auswahl liefern die drei Analyze-Funktionen eine leere Liste, weil die Prüfung im
Hintergrund läuft. Das Ergebnis steht danach in `ARDOK_GetFindings`.

Funktionen mit `$Bestaetigt` ändern das Archiv oder das Journal. Im Formular kommt vorher eine Rückfrage, in Skripten bestätigst du mit
`true`. Bei `false` ändert sich nichts.

## Andere Module

`ARDOK_GetRepairedPeriods` nennt die Zeiträume, in denen Werte geändert wurden. Prognosen und Auswertungen können sie auslassen.
0 bei `$Von` oder `$Bis` heißt: ohne Grenze. Zurückgenommene Reparaturen fehlen.

    ['contractVersion' => '1.0', 'periods' => [[
        'variableID' => 12345, 'from' => 1766700000, 'to' => 1766703600,
        'kind'       => 'filled',      // filled, deleted, shifted, replaced
        'estimated'  => true,          // Werte sind errechnet, nicht gemessen (aufgefüllte Lücke)
        'repairedAt' => 1766750000, 'journalID' => '...'
    ], ...]]

Beim Löschen eines einzelnen Werts sind `from` und `to` gleich.

Manche Module speichern Tageswerte selbst. Nach einer Reparatur zeigen sie für diese Tage weiter die alten Werte.
Beim NRG-Stack EMS hilft dort der Knopf „🔄 Letzte 30 Tage neu rechnen“. Ist ein EMS installiert, weist der
Archiv-Doktor nach jeder Reparatur darauf hin. Er löst das nicht selbst aus.

## Grenzen

- Höchstens 300 Befunde je Lauf, ein Versatz wird bis 20.000 Werte verschoben. Ein längerer
  erscheint als zwei Hinweise (Rücksprung und Sprung nach oben).
- Interpolation ist eine Annahme. Hat der Zähler in der Lücke gar nicht gezählt, fehlt
  die Energie weiterhin.
- Lange Zeiträume mit dichten Daten dauern: lieber in Teilen prüfen.
- Ist im Archiv für die Variable eine Verdichtung eingestellt, kann die Neuaggregation nah beieinander
  liegende Werte zusammenfassen, auch neben den reparierten. „Rückgängig“ bringt diese nicht zurück.
  Vorschau und Sicherheitsabfrage weisen darauf hin.
- Die Neuaggregation läuft im Hintergrund weiter, nachdem „Reparieren“ fertig ist.
- Andere Module speichern Tageswerte teils selbst, z. B. ein Dashboard oder ein Energiemanagement. Für reparierte Tage können sie noch die alten Werte zeigen, bis sie ihre Daten neu aufbauen.

## Aufbau

    library.json
    ArchivDoktor/        module.json, module.php (Symcon-Anbindung), form.json,
                         locale.json (Quelltexte englisch, Übersetzung deutsch)
    libs/
      CounterAnalyzer.php   Erkennung, ohne Symcon-Bezug
      FormLayout.php        Bereich „Formular: Aufbau“
      FormPanels.php        feste Bereiche des Formulars (Wozu, Neu, Doku, Feedback, Über)
                            Feedback nur mit FORUM_URL (in module.php)
      FollowError.php       dieselbe Differenz in anderen Zählern finden
      JournalCare.php       Journal aufräumen, reparierte Zeiträume für andere Module
      ProtectedVariable.php Variablen, die nur gemeldet werden
      ReplaceValues.php     Werte aus anderen Variablen
      StoredTotals.php      Stunden-/Tageswerte nachrechnen, ohne Symcon-Bezug
      TotalsRepair.php      Stunden-/Tageswerte neu berechnen lassen
      GaugeAnalyzer.php     Erkennung bei Messwerten, ohne Symcon-Bezug
      VariableUnit.php      Einheit aus der Variable lesen
      RepairPlanner.php     Befund → Reparaturblock
      RepeatedError.php     Wiederkehrende Fehlerwerte bei Messwerten
      CurveImage.php        Kurve zu einem Befund (SVG)
      Dismissed.php         als „kein Fehler“ markierte Befunde
      SavedState.php        Befundliste und laufende Prüfung über einen Neustart retten
      RepairEngine.php      Ausführen, Journal, Rückgängig
      SymconAdapters.php    AC_-Funktionen, Journal als Media-Dokument
    tests/               php tests/run.php

## Tests

    php tests/run.php

Nur synthetische Daten, kein Symcon nötig. `ModuleTest.php` und `UpkeepTest.php` laufen gegen den kleinen Ersatz in
`tests/SymconMini.php`.

## Lizenz

PolyForm Noncommercial 1.0.0, siehe [LICENSE](LICENSE). Private Nutzung ist frei, gewerbliche
Nutzung braucht eine Lizenz.
