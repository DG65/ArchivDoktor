# Changelog

## 0.9.6 — 27.12.2026

- Behoben: Tageszähler, deren erster Wert nach Mitternacht nicht 0 ist (zum Beispiel bei Abfrage alle 15 Minuten), wurden jeden Tag als „Rücksprung (bleibend)“ gemeldet. Das Modul erkennt sie jetzt daran, dass sie an mindestens drei Tagen um Mitternacht zurückfallen und sonst kaum.
- Behoben: Nach einer einzelnen falschen Spitze in einem Tageszähler konnte der Verlauf des ganzen Tages als „Vorübergehender Versatz“ zum Verschieben vorgeschlagen werden. Jetzt wird nur die Spitze gemeldet.

## 0.9.5 — 27.12.2026

- Behoben: Die Prüfung brach auf Systemen, deren PHP `set_time_limit` nicht kennt, sofort ab (gemeldet für Symcon 9.1 unter Windows).

## 0.9.4 — 26.12.2026

- Neu: Bereich „Feedback im Symcon-Forum“ mit Link zum Forum-Thread. Er lässt sich ausblenden.

## 0.9.3 — 26.12.2026

Erste öffentliche Version (Beta). Die Versionen darunter waren nur intern.

- Neu: Positionen von Behängen und Zustände von Kontakten werden nur noch gemeldet, auch wenn die Variable keine Aktion hat. Der Ladestand eines Hausspeichers bleibt reparierbar.
- Geändert: `ARDOK_Repair`, `ARDOK_Undo`, `ARDOK_ReplacePreviewed`, `ARDOK_RecomputeSelected` und `ARDOK_CleanJournal` brauchen einen weiteren Parameter als Bestätigung. Bestehende Skripte bitte anpassen.
- Geändert: Die Rückfrage zu „Rückgängig“ sagt, wenn wegen einer Verdichtung nicht alle Werte zurückkommen.

## 0.9.2 — 26.12.2026

- Geändert: Nach einer großen Variable pausiert die Hintergrundprüfung höchstens 5 Sekunden. Bisher war die Pause so lang wie der Abschnitt davor, das konnten Minuten sein.

## 0.9.1 — 26.12.2026

- Behoben: „Werte aus anderen Variablen“ meldete im Formular „#1: Variable existiert nicht“, sobald ein Quellfeld leer blieb.
- Behoben: „Rückgängig“ leerte die ganze Befundliste. Jetzt wird nur die betroffene Variable neu geprüft, alles andere bleibt samt Haken stehen.
- Neu: Befunde zu Stunden- und Tageswerten lassen sich über „zeigen“ als „Kein Fehler“ markieren, auch wenn sie nur Hinweise sind.
- Geändert: Kürzere Texte in der Befundliste, damit nichts abgeschnitten wird.

## 0.9.0 — 26.12.2026

- Neu: Stunden- und Tageswerte werden aus den Einzelwerten nachgerechnet. Falsche oder fehlende stehen als eigener Befund in der Liste (blau) und lassen sich neu berechnen.
- Neu: „Werte aus anderen Variablen“. Ein Messwert lässt sich für einen Zeitraum durch eine andere Variable oder die Summe von bis zu vier ersetzen, mit Vorschau, Rückfrage, Journal und Rückgängig.
- Neu: Schalter, Steuerwerte und Batterieanzeigen von Geräten werden nur gemeldet, nie repariert.
- Neu: Warnung, wenn eine Ladestromabrechnung mit der Variable rechnet.
- Neu: `ARDOK_GetRepairedPeriods` nennt anderen Modulen alle reparierten Zeiträume.
- Geändert: Journal-Einträge verschwinden nicht mehr von selbst. Ist das Journal länger als eingestellt, erscheinen ein Hinweis und ein Knopf zum Entfernen der ältesten.

## 0.8.2 — 26.12.2026

- Behoben: Nach dem Auffüllen einer Lücke wurden harmlose Pausen in der Nähe plötzlich als Lücken gemeldet. Selbst geschriebene Stützwerte zählen beim Vergleich nicht mehr mit, solange die Reparatur im Journal steht.

## 0.8.1 — 26.12.2026

- Neu: Die Befundliste samt Haken übersteht einen Neustart von Symcon und Updates des Moduls.
- Neu: Eine durch einen Neustart unterbrochene Prüfung läuft etwa eine halbe Minute danach von selbst weiter. Liegt die Unterbrechung über eine Stunde zurück, wird sie beendet und das im Formular gesagt.
- Geändert: „Übernehmen“ leert die Liste nur noch, wenn sich eine Einstellung geändert hat, von der die Befunde abhängen.
- Behoben: Eine als „Kein Fehler“ markierte Stelle kam als „Folgefehler“ zurück, wenn ein anderer Zähler zur selben Zeit denselben Fehler hatte.

## 0.8.0 — 25.12.2026

- Neu: „Kein Fehler“. Befunde lassen sich als richtig markieren und werden dann nicht wieder gemeldet, angehakt oder über die Kurve (auch reine Hinweise). Im Bereich „Kein Fehler“ lässt sich das zurücknehmen. Ändert sich der Wert im Archiv, erscheint der Befund wieder.
- Geändert: Die Spalte mit den Haken heißt „Auswahl“ statt „Reparieren“.

## 0.7.3 — 25.12.2026

- Neu: Über dem Fortschrittsbalken stehen Prozent und geschätzte Restzeit. Beides richtet sich nach der Datenmenge statt nach der Zahl der Variablen, weil dichte Variablen viel länger dauern.

## 0.7.2 — 25.12.2026

- Neu: Bei einer Lücke zeigt die Kurve die geplanten Stützwerte in Grün, dazu Anzahl und Verfahren. Es sind genau die Werte, die „Reparieren“ schreiben würde.
- Neu: An langen flachen Abschnitten dieser Kurve stehen Dauer und Zuwachs danach, auch neben der gemeldeten Lücke.

## 0.7.1 — 25.12.2026

- Neu: Vorschau und Sicherheitsabfrage warnen, wenn für eine ausgewählte Variable im Archiv eine Verdichtung eingestellt ist. Die Neuaggregation kann dann weitere Werte zusammenfassen, die „Rückgängig“ nicht zurückbringt.

## 0.7.0 — 25.12.2026

- Neu: „🪟 Formular: Aufbau“. Je Bereich wählbar: aufgeklappt, zugeklappt, ausgeblendet und die Position.
- Neu: Eine Zeile oben zeigt, ob das Archiv gefunden wurde und wie viele Variablen geprüft werden.
- Neu: Nach Reparatur und Rückgängig weist das Modul auf die gespeicherte Tagesbilanz hin, wenn ein EMS installiert ist.
- Neu: Unter jeder Schwelle steht, was sie bewirkt. Meldungen beginnen mit ✅, ⚠️, ⛔ oder ℹ️.
- Vorbereitet: Panel „Feedback im Symcon-Forum“, erscheint sobald es einen Forum-Thread gibt.
- Geändert: „Neu“ und die Links zum Repository erscheinen erst ab der ersten Veröffentlichung.

## 0.6.1 — 25.12.2026

- Behoben: Standen ein richtiger und ein falscher Wert in derselben Sekunde, wurde die Reparatur mit der Meldung „das Archiv hat sich geändert“ übersprungen. Jetzt wird nur der falsche gelöscht, der andere bleibt.
- Behoben: Tageszähler wurden als „Unplausibler Abschnitt“ gemeldet, wenn wegen eines Ausfalls das Zurücksetzen um Mitternacht fehlte oder der Zähler nach mehreren Tagen schneller lief als vorher.

## 0.6.0 — 25.12.2026

- Neu: Kurve zu jedem Befund. Sie zeigt die Werte davor und danach, die fraglichen in Rot.
- Neu: Befunde sind farbig (grün = eindeutiger Fehler, gelb = bitte prüfen, ohne Farbe = nur Hinweis) und lassen sich danach filtern.
- Geändert: Befundliste und Journal sind so hoch wie nötig (höchstens 60 bzw. 40 Zeilen), der Fortschrittsbalken geht über die ganze Breite.
- Behoben: Bei sehr dicht geloggten Variablen reichte der Speicher nicht, die Prüfung blieb ohne Meldung stehen. Das Modul liest jetzt in kleinen Stücken. Bricht das System einen Abschnitt trotzdem ab, läuft die Prüfung nach 11 Minuten ohne diese Variable weiter und nennt sie.
- Geändert: Das Journal ist einklappbar und zeigt den Namen der Variable. Zu sehen sind nur Knöpfe, die gerade etwas bewirken.

## 0.5.0 — 25.12.2026

- Neu: Wiederkehrende Fehlerwerte bei Messwerten werden erkannt, z. B. 999,99 beim Preis jede Nacht oder ein Ladestand, der immer wieder kurz auf 0 fällt. Sie stehen als ein Befund in der Liste und lassen sich zusammen löschen und zurücknehmen.

## 0.4.1 — 25.12.2026

- Behoben: Rückgängig wurde abgelehnt, wenn für die Variable im Archiv eine Verdichtung eingestellt ist. Dort können Werte fehlen, die gleich dem vorherigen sind.
- Behoben: Aus demselben Grund konnte nach dem Zurücknehmen der erste richtige Wert hinter dem Fehlwert fehlen. Er steht jetzt mit im Journal.
- Behoben: Ein Fehlwert kurz vor dem Ende des Zeitraums galt als bleibender Sprung und war nicht reparierbar. Das Modul liest jetzt auch Werte danach zum Vergleichen mit.

## 0.4.0 — 25.12.2026

- Neu: Nichts mehr einzutragen. Das Modul prüft alle geloggten Variablen selbst, im Hintergrund und mit Pausen. Der Haken lässt sich abschalten.
- Neu: Eigene Angaben sind freiwillig und stehen unter „Feineinstellung“, dort lassen sich Variablen auch auslassen.
- Neu: Folgefehler. Hat ein Zähler einen Fehlwert, sucht das Modul dieselbe Differenz in allen anderen Zählern und bietet die Reparatur an, sobald diese wieder richtig stehen.
- Neu: Riesige bleibende Sprünge bei Zählern werden auch ohne eingetragenen max. Zuwachs gemeldet.
- Behoben: Ein einzelner Fehlwert am Anfang des Zeitraums galt als bleibender Sprung und war nicht reparierbar. Das Modul liest jetzt Werte davor zum Vergleichen mit.
- Behoben: Bei Tageszählern mit nur zwei Werten am Tag konnte ein guter Tageswert als eindeutiger Ausreißer gelten.
- Geändert: Befunde zeigen den Namen der Variable. Nach einer Reparatur werden nur die reparierten Variablen neu geprüft. Voreinstellung 7 statt 30 Tage.

## 0.3.0 — 25.12.2026

- Neu: Prüfung normaler Messwerte (Temperatur, Leistung, Prozent …): Werte außerhalb eines eingetragenen Bereichs, auffällige Einzelwerte, mögliche Lücken.
- Neu: Art und Einheit liest das Modul aus Archiv und Variable. Das Eingabefeld für die Einheit entfällt, auch Zähler in m³, €, Stunden usw. funktionieren.
- Neu: Formularaufbau wie bei allen DG65-Modulen (Wozu, Neu, Dokumentation & Hilfe, Über dieses Modul).

## 0.2.0 — 24.12.2026

- Zählerprüfung mit Vorschau, Reparatur, Journal und Rückgängig.
