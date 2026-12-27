🇩🇪 [Deutsche Fassung](README.md)

# DG65-Toolkit Archiv-Doktor

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/Module%20Version-0.9.5-blue.svg)](https://github.com/DG65/ArchivDoktor)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-7.0%2B-blue.svg)](https://www.symcon.de/de/service/dokumentation/installation/)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-green.svg)](LICENSE)
[![PayPal](https://img.shields.io/badge/PayPal-Donate-00457C.svg)](https://paypal.me/DietmarGureth)

Part of the **DG65-Toolkit** — tools without an energy focus, for every Symcon installation.

Checks all logged variables in the Symcon archive and repairs them on request: counters for gaps, outliers,
temporary offsets and resets, normal measured values (temperature, power, percent …) for impossible and
conspicuous values. Every repair is shown beforehand, recorded in a journal and can be undone. Afterwards
the variable is reaggregated.

## Requirements

- Symcon 7.0 or later, tested with Symcon 10.0 only so far
- Variables of type integer or float, logging active, aggregation type "Counter" or "Standard"

## Installation

1. Search the Module Store for the exact name `DG65-Toolkit Archiv-Doktor` and install it. The store only shows a beta when the exact name is entered.
2. Add an instance "DG65-Toolkit Archiv-Doktor". A single one is enough for the whole installation.

## Setup

None. With "Check all logged variables" ticked (default) the module finds the variables, their kind and unit by itself.
Integers without a unit that are not counters are left out, they are mostly states. Conspicuous single values of power
and current are not reported, because these jump whenever a device switches. Counter resets and possible gaps in measured values are only
counted. A "counter" that keeps falling in mid-range is probably none and only gives a note.

The line below the tick shows whether the archive was found and how many variables are checked.
Under "🪟 Form: layout" you choose for every area whether it is opened, closed or hidden, and where it stands.

### Fine tuning (optional)

An entry only makes sense if you know better than the automatic check, or want to leave out a variable.

| Field | Meaning |
|---|---|
| Variables | Any logged integer or float variable |
| Kind and unit | Read from the archive and the variable, nothing to enter |
| Counter: max. increase | The most the counter can gain, with reserve: for energy (Wh, kWh, MWh, GWh) in kW, otherwise in the unit of the variable per hour, e.g. m³/h. 0 turns the check off; permanent jumps upwards are then only noted if they are huge |
| Counter: reference | Another logged counter with a similar course. Gaps are then filled following its course instead of linearly. The total stays the same |
| Do not check | Leave out this variable |
| Smallest / largest value | Measured values only: what can occur at all, e.g. 0 and 100 for percent. Everything outside is an error. Both 0 = no range |

Thresholds in kWh apply to energy counters; for other counters the same number applies in their own unit.
Of these, only "Gap from" applies to measured values.

## Use

1. Press "Check now" (default: the last 7 days), or enter a fixed time range, apply the changes and choose
   "Check fixed time range". The check only reads and runs in the background; several hundred variables take minutes.
   Percentage and estimated time left are shown above the bar.
2. Look at the findings: green = clear error, yellow = please check, no colour = note only. The buttons above
   the list show only one of these groups. "show" in the "Curve" column opens the values around the finding,
   the questionable ones in red. For a gap the planned values are drawn in green; nothing is written by that. Long flat sections show their duration and the gain afterwards.
3. Tick findings. "Select clear outliers" only takes single wrong values.
4. "Preview" shows exactly what would be written and deleted.
5. "Repair selected". The repaired variables are then checked again.
6. "No error": if a reported value is correct, tick it and press "No error", or open "show" and mark it there (also
   works for notes). It is not reported again unless the value in the archive changes. The area "No error" above the
   journal takes this back. The archive is not changed.
7. To undo, open "Journal", select an entry and press the button below it.

Buttons only appear when they do something, so "Preview" and "Repair selected" come up after the first tick.

The list of findings survives a restart of Symcon and updates. An interrupted check then continues by itself.
The list is cleared by a new check and when you change a setting the findings depend on.

Values written to fill a gap are left out when judging what is usual, as long as the repair is in the journal.

| Finding | Suggestion |
|---|---|
| Counter: gap | insert values |
| Counter: outlier (a single value) | delete |
| Counter: implausible section (several values) | note only |
| Counter: temporary offset | shift the values by the offset |
| Counter: reset / drop / jump upwards (permanent) | note only |
| Measured value: outside the range | delete |
| Measured value: conspicuous single value | delete, but never selected automatically, because it may be real |
| Measured value: possible gap | note only |

If a counter has a wrong value, the module looks for the same difference at the same time in all other logged
counters (follow-on error). If such a counter is right again by now, its wrong values can be shifted. If it is still
wrong today, correct the counter first and check again.

## Hour and day values

Symcon stores hour and day values next to the single values; charts and many modules only read those. The module works them out from
the single values and reports one finding per variable if a day value is more than 2 % off or missing, or at least three hour values
are more than 5 % off or missing. Tick it and press "Recalculate hour and day values". The single values stay, the old hour and
day values are overwritten, **this cannot be undone**. With direct compaction configured in the archive the error can come back.
The module does not change that setting.

## Values from other variables

If a measured value was stuck or wrong, choose the variable, the time range and up to four sources (several are added up) and press
"Preview". Only then "Replace as in the preview" appears. For measured values only. W/kW/MW and Wh/kWh/MWh are converted.

## Never repaired

Only reported: measured values with an action (switches, set points), positions of blinds and states of contacts, control values of modules (`ctl_`, `svc_`) and
battery indicators of devices. If a charging bill (DG65 module) uses a variable selected there, preview and confirmation warn you.

## Journal

Entries never disappear by themselves. If the journal is longer than set, a button removes the oldest ones.

## Scripts

`ARDOK_Repair`, `ARDOK_Undo`, `ARDOK_ReplacePreviewed`, `ARDOK_RecomputeSelected` and `ARDOK_CleanJournal` change the archive or the journal.
Pass `true` as the last parameter to confirm, with `false` nothing is changed.

## Other modules

`ARDOK_GetRepairedPeriods(int $InstanceID, int $From, int $To)` returns `contractVersion` and all repaired `periods` (`variableID`, `from`, `to`,
`kind`: filled, deleted, shifted or replaced, `estimated`, `repairedAt`, `journalID`), so that forecasts can leave them out. 0 = no limit.

Some modules store daily values of their own and keep showing the old ones after a repair. In the NRG-Stack EMS
use the button "🔄 Recalculate the last 30 days". If an EMS is installed, Archiv-Doktor reminds you after every
repair. It does not trigger the recalculation itself.

## Limits

- At most 300 findings per run; an offset is shifted for up to 20,000 values.
- Inserted values are an assumption, not a measurement.
- Long periods with dense data take a while; check them in parts.
- If compaction is configured for the variable, reaggregation may merge values that are close together, also
  outside the repaired ones. "Undo" does not bring those back. Preview and confirmation point this out.
- Reaggregation continues in the background after the repair has finished.
- Other modules may store daily values of their own, e.g. a dashboard or an energy management. They can keep showing the old values for repaired days until they rebuild their data.

## License

PolyForm Noncommercial 1.0.0, see [LICENSE](LICENSE).
