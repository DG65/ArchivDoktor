<?php

declare(strict_types=1);

/*
 * Neu in 0.9.0: Journal ohne stilles Verdrängen, reparierte Zeiträume, geschützte Variablen,
 * Stunden- und Tageswerte, Werte aus anderen Variablen.
 */

require_once __DIR__ . '/SymconMini.php';
require_once __DIR__ . '/../ArchivDoktor/module.php';

/** Mitternacht, damit ganze Tage im Zeitraum liegen */
const C0 = 1764547200 - 3600;

function field(ArchivDoktor $module, string $name): array
{
    $found = [];
    $walk = function (array $items) use (&$walk, &$found, $name)
    {
        foreach ($items as $item) {
            if (($item['name'] ?? '') === $name) {
                $found = $item;
            }
            $walk($item['items'] ?? []);
            $walk($item['popup']['items'] ?? []);
        }
    };
    $form = json_decode($module->GetConfigurationForm(), true);
    $walk($form['actions']);
    return $found;
}

/** Modul mit automatischer Auswahl */
function autoModule(): ArchivDoktor
{
    $module = new ArchivDoktor(Mini::id());
    $module->Create();
    $module->ApplyChanges();
    return $module;
}

function check(ArchivDoktor $module, int $from, int $to): array
{
    $module->AnalyzeRange($from, $to);
    while ($module->timers['Check'] > 0) {
        $module->ContinueCheck();
    }
    return $module->GetFindings();
}

function gaugeVar(array $records, string $unit = 'W', int $type = 2): int
{
    $id = Mini::counter($records, $type);
    Mini::$aggregation[$id] = 0;
    Mini::$presentations[$id] = ['PRESENTATION' => '{X}', 'SUFFIX' => ' ' . $unit];
    return $id;
}

/** Leistung über $days Tage, alle 10 Minuten, unregelmäßig */
function power(int $days, int $seed = 1, float $size = 1000.0): array
{
    mt_srand($seed);
    $out = [];
    for ($ts = C0 - 7200; $ts < C0 + $days * 86400 + 7200; $ts += mt_rand(300, 900)) {
        $out[] = [$ts, round($size + mt_rand(-300, 300) + 200 * sin($ts / 9000), 1)];
    }
    return $out;
}

/** Zähler mit Ausreißern, jeder wird einzeln repariert */
function repairs(ArchivDoktor $module, int $id, int $first, int $last): void
{
    for ($i = $first; $i <= $last; $i++) {
        Mini::$archive[$id][M0 + 60 * 5 * $i + 30] = 9999999.0;
        ksort(Mini::$archive[$id]);
        $module->AnalyzeRange(M0, M0 + 7200);
        $module->SelectAll(true);
        $module->Repair(true);
    }
}

TestKit::test('Journal: nichts verschwindet von selbst, erst der Knopf entfernt die ältesten', function ()
{
    [$id, $module] = setupModule(series(M0, 100, 60, 1000.0, 3.0));
    $module->setProperty('JournalCount', 3);
    $original = Mini::$archive[$id];
    repairs($module, $id, 1, 3);
    TestKit::same([3, false, false], [count($module->GetJournal()), field($module, 'JournalHint')['visible'], field($module, 'CleanJournal')['visible']]);
    TestKit::same(false, strpos(end($module->log), 'länger als eingestellt'));
    repairs($module, $id, 4, 8);
    TestKit::same(8, count($module->GetJournal()));
    TestKit::true(strpos(end($module->log), 'länger als eingestellt') !== false, 'Hinweis nach der Reparatur');
    $button = field($module, 'CleanJournal');
    TestKit::same([true, 'Älteste Einträge entfernen (5)'], [$button['visible'], $button['caption']]);
    TestKit::true(strpos($button['confirm'], 'ältesten 5') !== false && strpos($button['confirm'], '%') === false);

    $all = $module->GetJournal();
    $periods = $module->GetRepairedPeriods(0, 0);
    TestKit::same(8, count($periods['periods']));
    //Ein unvollständiger Eintrag wird noch gebraucht
    $store = new ArchivDoktor\MediaJournalStore($module->InstanceID);
    $oldest = $store->load($all[7]['ID']);
    $store->save(['State' => 'pending'] + $oldest);
    $module->CleanJournal(true);
    TestKit::same(array_merge(array_column(array_slice($all, 0, 3), 'ID'), [$all[7]['ID']]), array_column($module->GetJournal(), 'ID'));
    TestKit::same($original, Mini::$archive[$id], 'Archiv unberührt');
    TestKit::same($periods, $module->GetRepairedPeriods(0, 0), 'Zeiträume bleiben bekannt');
    TestKit::same(false, field($module, 'CleanJournal')['visible']);
    $module->CleanJournal(true);
    TestKit::same(4, count($module->GetJournal()));
    TestKit::same($periods, $module->GetRepairedPeriods(0, 0), 'nichts doppelt');
});

TestKit::test('reparierte Zeiträume: Art, Zeitraum, Zurückgenommenes fehlt', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $data = array_merge($data, series(M0 + 5 * 3600, 10, 60, 1016.0, 3.0));
    [$id, $module] = setupModule($data);
    TestKit::same(['contractVersion' => '1.0', 'periods' => []], $module->GetRepairedPeriods(0, 0));
    $module->AnalyzeRange(M0 - 3600, M0 + 6 * 3600);
    $module->SelectAll(true);
    $module->SelectGaps();
    $module->Repair(true);
    $periods = $module->GetRepairedPeriods(0, 0)['periods'];
    TestKit::same([['deleted', false], ['filled', true]], array_map(function ($p)
    {
        return [$p['kind'], $p['estimated']];
    }, $periods));
    TestKit::same([$id, M0 + 600, M0 + 600], [$periods[0]['variableID'], $periods[0]['from'], $periods[0]['to']]);
    TestKit::true($periods[1]['from'] > M0 + 29 * 60 && $periods[1]['to'] < M0 + 5 * 3600);
    TestKit::same(['filled'], array_column($module->GetRepairedPeriods(M0 + 601, 0)['periods'], 'kind'));
    TestKit::same(['deleted'], array_column($module->GetRepairedPeriods(0, M0 + 600)['periods'], 'kind'));
    TestKit::same([], $module->GetRepairedPeriods(M0 + 86400, 0)['periods']);
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same([], $module->GetRepairedPeriods(0, 0)['periods']);
});

TestKit::test('geschützt: Schalter, Steuerwerte und Batterieanzeigen nur melden', function ()
{
    $wave = wave(C0, 60);
    $wave[30][1] = -500.0;
    foreach ([['', 0, true], ['ctl_power', 0, false], ['SVC_x', 0, false], ['BatPercentRemaining', 0, false], ['LOWBAT', 0, false], ['battery_soc', 0, true], ['battery_level', 0, true], ['', 12345, false], ['', 1, true]] as [$ident, $action, $free]) {
        Mini::reset();
        $id = gaugeVar($wave, '°C');
        Mini::$idents[$id] = $ident;
        Mini::$actions[$id] = $action;
        $module = autoModule();
        $before = Mini::$archive[$id];
        $findings = check($module, C0, C0 + 7200);
        TestKit::same(['range'], array_column($findings, 'Type'), $ident);
        TestKit::same($free ? 'delete' : 'none', $findings[0]['Action'], $ident . $action);
        TestKit::same($free, field($module, 'Findings')['values'][0]['editable']);
        $module->SelectAll(true);
        $module->SetSelected($findings[0]['ID'], true);
        $module->Repair(true);
        TestKit::same(!$free, Mini::$archive[$id] === $before, 'Archiv ' . $ident . $action);
        if (!$free) {
            TestKit::same(0, strpos(field($module, 'Findings')['values'][0]['ActionText'], 'nur Hinweis: '));
        }
    }
});

TestKit::test('geschützt: auch wenn die Variable erst nach der Prüfung einen Schalter bekommt; Zähler mit Aktion bleiben frei', function ()
{
    Mini::reset();
    $wave = wave(C0, 60);
    $wave[30][1] = -500.0;
    $id = gaugeVar($wave, '°C');
    $module = autoModule();
    check($module, C0, C0 + 7200);
    $module->SelectAll(true);
    Mini::$actions[$id] = 12345;
    $before = Mini::$archive[$id];
    TestKit::true(strpos($module->Repair(true), 'Schalter oder Vorgabe') !== false);
    TestKit::same($before, Mini::$archive[$id]);

    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$counter, $module] = setupModule($data);
    Mini::$actions[$counter] = 12345;
    TestKit::same('delete', $module->AnalyzeRange(M0, M0 + 3600)[0]['Action']);
});

TestKit::test('Ladestromabrechnung: Warnung in Befund, Vorschau und Rückfrage, sonst keine', function ()
{
    foreach ([true, false] as $used) {
        $data = series(M0, 30, 60, 1000.0, 3.0);
        $data[10][1] = 0.0;
        [$id, $module] = setupModule($data);
        Mini::$billing = [54321 => ['GridVariable' => 0, 'ChargePoints' => json_encode([['CounterID' => $used ? $id : $id + 999]]), 'Zahl' => 4]];
        $module->AnalyzeRange(M0, M0 + 3600);
        TestKit::same($used, strpos(findingRows($module)[0]['Detail'], '🧾 Var54321') !== false);
        TestKit::same(false, strpos(field($module, 'RepairButton')['confirm'], 'Ladestromabrechnung'), 'noch nichts gewählt');
        $module->SelectAll(true);
        TestKit::same($used, strpos(field($module, 'RepairButton')['confirm'], 'Ladestromabrechnung „Var54321“') !== false);
        TestKit::same($used, strpos($module->Preview(), 'Ladestromabrechnung „Var54321“') !== false);
    }
});

TestKit::test('Stunden-/Tageswerte: richtige werden nie gemeldet', function ()
{
    for ($seed = 1; $seed <= 12; $seed++) {
        Mini::reset();
        gaugeVar(power(4, $seed));
        gaugeVar(power(4, $seed, 0.0));
        gaugeVar(array_map(function ($r)
        {
            return [$r[0], round($r[1] / 100)];
        }, power(4, $seed)), '%', 1);
        $sum = 0.0;
        Mini::counter(array_map(function ($r) use (&$sum)
        {
            return [$r[0], $sum += $r[1] / 5000];
        }, power(4, $seed)));
        $module = autoModule();
        TestKit::same([], array_values(array_filter(check($module, C0, C0 + 4 * 86400), function ($f)
        {
            return $f['Type'] === 'totals';
        })), 'Reihe ' . $seed);
    }
});

TestKit::test('Stunden-/Tageswerte: falsche und fehlende finden, neu berechnen, Einzelwerte bleiben', function ()
{
    Mini::reset();
    $wrong = gaugeVar(power(4));
    $missing = gaugeVar(power(4, 2));
    $fine = gaugeVar(power(4, 3));
    Mini::$stored[$wrong][1][C0 + 86400] = 400.0;
    for ($d = 0; $d < 4; $d++) {
        Mini::$stored[$missing][1][C0 + $d * 86400] = null;
    }
    Mini::$compaction[$wrong] = [['MonthOffset' => -1, 'CompactionType' => 0]];
    //Zwei falsche Stunden allein sind noch kein Befund
    Mini::$stored[$fine][0] = [C0 + 3600 => 0.0, C0 + 7200 => 0.0];
    $archive = Mini::$archive;
    $module = autoModule();
    $findings = check($module, C0, C0 + 4 * 86400);
    TestKit::same([[$wrong, 'totals', 1, 0, true], [$missing, 'totals', 0, 4, false]], array_map(function ($f)
    {
        return [$f['VariableID'], $f['Type'], $f['Days']['wrong'], $f['Days']['missing'], $f['Direct']];
    }, $findings));
    TestKit::same([C0 + 86400, C0 + 2 * 86400 - 1], [$findings[0]['From'], $findings[0]['To']]);
    TestKit::same(['Tage: 1 falsch · sofortige Verdichtung', '#C0E0FF', true], [field($module, 'Findings')['values'][0]['Detail'], field($module, 'Findings')['values'][0]['rowColor'], field($module, 'Findings')['values'][0]['editable']]);

    //„zeigen“: gespeichert gegen richtig
    $module->ShowCurve($findings[0]['ID']);
    TestKit::true(strpos($module->fields['PopupText']['caption'], date('d.m.Y', C0 + 86400) . ': gespeichert 400, aus den Einzelwerten') !== false, $module->fields['PopupText']['caption']);

    //Eindeutige Ausreißer wählen nimmt sie nicht mit, „Reparieren“ fasst sie nicht an
    $module->SelectAll(true);
    TestKit::same(false, field($module, 'RecomputeButton')['visible']);
    $module->SelectTotals();
    TestKit::same([true, 'Stunden-/Tageswerte neu berechnen (2)', false], [field($module, 'RecomputeButton')['visible'], field($module, 'RecomputeButton')['caption'], field($module, 'RepairButton')['visible']]);
    TestKit::true(strpos(field($module, 'RecomputeButton')['confirm'], 'nicht rückgängig') !== false);
    $module->Repair(true);
    TestKit::same([[], []], [Mini::$reaggregated, $module->GetJournal()]);

    $module->RecomputeSelected(true);
    TestKit::same([], $module->AnalyzeRange(C0, C0 + 86400), 'währenddessen keine Prüfung');
    TestKit::same(2, count($module->GetFindings()));
    $rounds = 0;
    while ($module->timers['Totals'] > 0 && $rounds++ < 50) {
        $module->ContinueTotals();
    }
    TestKit::same([[$wrong, $missing], []], [Mini::$reaggregated, $module->GetFindings()]);
    TestKit::same($archive, Mini::$archive, 'Einzelwerte');
    TestKit::same([], check($module, C0, C0 + 4 * 86400));
});

TestKit::test('Stunden-/Tageswerte: startet Symcon die Berechnung nicht, bleibt der Befund stehen', function ()
{
    Mini::reset();
    $id = gaugeVar(power(2));
    Mini::$stored[$id][1][C0] = 1.0;
    Mini::$reaggregateBroken = true;
    $module = autoModule();
    check($module, C0, C0 + 2 * 86400);
    $module->SelectTotals();
    $module->RecomputeSelected(true);
    $rounds = 0;
    while ($module->timers['Totals'] > 0 && $rounds++ < 50) {
        $module->ContinueTotals();
    }
    TestKit::same(10, $rounds);
    TestKit::same(['totals'], array_column($module->GetFindings(), 'Type'));
    TestKit::true(strpos($module->fields['PopupText']['caption'], 'Nicht gestartet: Var' . $id) !== false);
});

TestKit::test('Stunden-/Tageswerte: „Kein Fehler“, geschützt, gleich nach einer Reparatur', function ()
{
    Mini::reset();
    $id = gaugeVar(power(3));
    Mini::$stored[$id][1][C0] = 1.0;
    $module = autoModule();
    check($module, C0, C0 + 2 * 86400);
    $module->Dismiss($id . '_totals');
    TestKit::same([], check($module, C0, C0 + 3 * 86400), 'auch bei anderem Zeitraum');
    $module->Undismiss($module->GetDismissed()[0]['Key']);
    TestKit::same(1, count(check($module, C0, C0 + 3 * 86400)));

    Mini::$idents[$id] = 'ctl_x';
    TestKit::same('none', check($module, C0, C0 + 3 * 86400)[0]['Action']);
    //Ohne Haken bleibt der Weg über „zeigen“
    $module->ShowCurve($id . '_totals');
    TestKit::same(true, $module->fields['PopupDismiss']['visible']);
    $module->DismissShown();
    TestKit::same([[], false], [$module->GetFindings(), $module->fields['PopupDismiss']['visible']]);
    $module->Undismiss($module->GetDismissed()[0]['Key']);
    check($module, C0, C0 + 3 * 86400);
    $module->SelectTotals();
    TestKit::same(false, field($module, 'RecomputeButton')['visible']);
    Mini::$idents[$id] = '';

    //Symcon rechnet nach einer Reparatur noch
    (new ArchivDoktor\MediaJournalStore($module->InstanceID))->save(['ID' => 'x', 'Created' => time() - 60, 'VariableID' => $id, 'Label' => '', 'State' => 'applied', 'Removed' => 0, 'Added' => 0, 'Blocks' => []]);
    TestKit::same([], check($module, C0, C0 + 3 * 86400));
});

TestKit::test('Stunden-/Tageswerte: Tage der Zeitumstellung und lange Zeiträume', function ()
{
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    try {
        foreach ([mktime(0, 0, 0, 10, 24, 2026), mktime(0, 0, 0, 3, 27, 2026)] as $start) {
            Mini::reset();
            $data = [];
            for ($ts = $start - 3600; $ts < $start + 4 * 86400; $ts += 700) {
                $data[] = [$ts, 500.0 + ($ts % 7000) / 10];
            }
            $id = gaugeVar($data);
            $module = autoModule();
            TestKit::same([], check($module, $start, $start + 4 * 86400 - 7200));
            $change = strtotime('tomorrow', $start);
            Mini::$stored[$id][1][$change] = 100.0;
            TestKit::same([$change, strtotime('tomorrow', $change) - 1], array_values(array_intersect_key(check($module, $start, $start + 4 * 86400 - 7200)[0], ['From' => 0, 'To' => 0])));
        }
    } finally {
        date_default_timezone_set($zone);
    }
    //Mehr Stunden, als auf einmal verglichen werden
    $calls = [];
    $totals = new ArchivDoktor\StoredTotals(false, false, false, C0, C0 + 200 * 86400, function ($level, $from, $to) use (&$calls)
    {
        $calls[] = $level;
        $step = $level == 0 ? 3600 : 86400;
        return array_fill_keys(range($from, $to, $step), 5.0);
    });
    for ($ts = C0; $ts <= C0 + 200 * 86400; $ts += 1800) {
        $totals->push($ts, $ts < C0 + 190 * 86400 ? 5.0 : 6.0);
    }
    $found = $totals->finish();
    TestKit::true(count($calls) > 4, 'in Stücken');
    TestKit::same([4800, 240, 10], [$found['Hours']['checked'], $found['Hours']['wrong'], $found['Days']['wrong']]);
});

/** Drei Strings, die Summe hängt ab der dritten Stunde bei 0 */
function strings(): array
{
    Mini::reset();
    $a = $b = $sum = [];
    for ($i = 0; $i < 60; $i++) {
        $a[] = [C0 + 600 * $i, 100.0 + $i];
        $b[] = [C0 + 600 * $i + 60, 0.5 + $i / 1000];
        $sum[] = [C0 + 600 * $i + 90, $i > 18 && $i < 40 ? 0.0 : 600.0 + 2 * $i];
    }
    return [gaugeVar($sum), gaugeVar($a), gaugeVar($b, 'kW'), autoModule()];
}

function dateValue(int $ts): string
{
    return json_encode(['year' => (int) date('Y', $ts), 'month' => (int) date('n', $ts), 'day' => (int) date('j', $ts), 'hour' => (int) date('G', $ts), 'minute' => (int) date('i', $ts), 'second' => (int) date('s', $ts)]);
}

TestKit::test('Werte aus anderen Variablen: Summe mit Umrechnung, Vorschau, schreiben, zurücknehmen', function ()
{
    [$sum, $a, $b, $module] = strings();
    $before = Mini::$archive;
    $from = C0 + 600 * 19;
    $to = C0 + 600 * 40 - 1;
    TestKit::true(strpos($module->ReplacePreviewed(true), 'Vorschau') !== false, 'ohne Vorschau geht nichts');
    $text = $module->PreviewReplace($sum, dateValue($from), dateValue($to), json_encode([$a, $b, 1, 0]));
    TestKit::same($before, Mini::$archive, 'Vorschau schreibt nichts');
    TestKit::true(strpos($text, '21 Werte entfernen, 42 schreiben') !== false, $text);
    TestKit::same([true, true, false, false], [$module->fields['ReplaceButton']['visible'], $module->fields['CurvePopup']['visible'], $module->fields['CurveDismiss']['visible'], $module->fields['CurveReplace']['visible']]);
    TestKit::true(strpos($module->fields['ReplaceButton']['confirm'], '21 Werte') !== false);

    $module->ReplacePreviewed(true);
    $expected = $before[$sum];
    foreach ($expected as $ts => $v) {
        if ($ts >= $from && $ts <= $to) {
            unset($expected[$ts]);
        }
    }
    TestKit::same($expected, array_filter(Mini::$archive[$sum], function ($ts) use ($from, $to)
    {
        return $ts < $from || $ts > $to;
    }, ARRAY_FILTER_USE_KEY), 'außerhalb unverändert');
    //Jeder geschriebene Wert ist die Summe der letzten bekannten Werte
    foreach (Mini::$archive[$sum] as $ts => $v) {
        if ($ts >= $from && $ts <= $to) {
            TestKit::near(100 + intdiv($ts - C0, 600) + 500 + intdiv($ts - C0 - 60, 600), $v, 1e-6);
        }
    }
    TestKit::same($from, array_values(array_filter(array_keys(Mini::$archive[$sum]), function ($ts) use ($from)
    {
        return $ts >= $from;
    }))[0]);
    TestKit::same([$before[$a], $before[$b]], [Mini::$archive[$a], Mini::$archive[$b]]);
    $period = $module->GetRepairedPeriods(0, 0)['periods'][0];
    TestKit::same([$sum, $from, $to, 'replaced', false], [$period['variableID'], $period['from'], $period['to'], $period['kind'], $period['estimated']]);
    TestKit::same([$sum], Mini::$reaggregated);
    TestKit::same(false, $module->fields['ReplaceButton']['visible']);
    $module->ReplacePreviewed(true);
    TestKit::same(1, count($module->GetJournal()), 'nur einmal');
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same($before, Mini::$archive);
});

TestKit::test('Werte aus anderen Variablen: was nicht geht, wird erklärt und ändert nichts', function ()
{
    [$sum, $a, $b, $module] = strings();
    $counter = Mini::counter(series(C0, 60, 600, 5.0, 1.0));
    $temperature = gaugeVar(series(C0, 60, 600, 5.0, 1.0), '°C');
    $late = gaugeVar(series(C0 + 20000, 5, 600, 5.0, 1.0));
    $switch = gaugeVar(series(C0, 60, 600, 5.0, 1.0));
    Mini::$actions[$switch] = 23456;
    $before = Mini::$archive;
    $t = [(string) (C0 + 11400), (string) (C0 + 23000)];
    foreach ([
        [0, ...$t, [$a], 'mindestens eine Quelle'],
        [1, ...$t, [$a], 'mindestens eine Quelle'],
        [$sum, ...$t, [0, 1], 'mindestens eine Quelle'],
        [$sum, '{"year":0,"month":0,"day":0}', $t[1], [$a], 'Von und Bis'],
        [$sum, 'Unsinn', $t[1], [$a], 'Von und Bis'],
        [$sum, $t[1], $t[0], [$a], 'Vergangenheit'],
        [$sum, $t[0], (string) (time() + 100), [$a], 'Vergangenheit'],
        [$sum, ...$t, [$a, $sum], 'eigene Quelle'],
        [$sum, ...$t, [$counter], 'ist ein Zähler'],
        [$counter, ...$t, [$a], 'ist ein Zähler'],
        [$sum, ...$t, [$temperature], 'Einheit °C'],
        [$sum, ...$t, [$late], 'noch keinen Wert'],
        [$sum, ...$t, [424242], 'gibt es nicht'],
        [$switch, ...$t, [$a], 'Schalter oder Vorgabe'],
        [$sum, (string) (C0 + 601), (string) (C0 + 610), [$a], 'keinen neuen Wert'],
    ] as [$target, $from, $to, $sources, $message]) {
        $text = $module->PreviewReplace($target, $from, $to, json_encode($sources));
        $wanted = $message === 'gibt es nicht' ? $module->Translate('Variable does not exist.') : $message;
        TestKit::true(strpos($text, $wanted) !== false || strpos($text, 'neuen Wert') !== false && $message === 'keinen neuen Wert', $message . ' / ' . $text);
        TestKit::same(false, $module->fields['ReplaceButton']['visible'], $message);
        $module->ReplacePreviewed(true);
        TestKit::same($before, Mini::$archive, $message);
    }
    TestKit::same([], $module->GetJournal());
});

TestKit::test('Werte aus anderen Variablen: Archiv ändert sich nach der Vorschau, Warnungen, ganze Zahlen', function ()
{
    [$sum, $a, $b, $module] = strings();
    $span = [(string) (C0 + 11400), (string) (C0 + 23000)];
    $module->PreviewReplace($sum, $span[0], $span[1], json_encode([$a, $b]));
    Mini::$archive[$a][C0 + 12000] = 7.0;
    $before = Mini::$archive;
    TestKit::true(strpos($module->ReplacePreviewed(true), 'seit der Vorschau geändert') !== false);
    TestKit::same($before, Mini::$archive);

    $quiet = gaugeVar([[C0, 40.0]]);
    $plain = gaugeVar([[C0, 1.0], [C0 + 12000, 2.0]], '');
    Mini::$compaction[$sum] = [['MonthOffset' => 1, 'CompactionType' => 1]];
    Mini::$billing = [54321 => ['GridVariable' => $sum]];
    $text = $module->PreviewReplace($sum, $span[0], $span[1], json_encode([$a, $quiet, $plain]));
    foreach (['Var' . $quiet . ' #' . $quiet . ' hat im Zeitraum keinen neuen Wert, der letzte (40)', 'Einheit von Var' . $plain, 'Verdichtung', 'Ladestromabrechnung „Var54321“'] as $part) {
        TestKit::true(strpos($text, $part) !== false && strpos($module->fields['ReplaceButton']['confirm'], $part) !== false, $part);
    }

    $whole = gaugeVar([[C0, 1], [C0 + 12000, 2], [C0 + 30000, 3]], 'W', 1);
    $module->PreviewReplace($whole, $span[0], $span[1], json_encode([$b]));
    $module->ReplacePreviewed(true);
    TestKit::same([1, 518, 519], array_slice(array_values(Mini::$archive[$whole]), 0, 3));
});

TestKit::test('aus der Kurve heraus: Variable und Zeitraum stehen schon im Formular', function ()
{
    Mini::reset();
    $wave = wave(C0, 60);
    $wave[30][1] = -500.0;
    $id = gaugeVar($wave, '°C');
    $module = autoModule();
    $finding = check($module, C0, C0 + 7200)[0];
    $module->ShowCurve($finding['ID']);
    TestKit::same([true, true], [$module->fields['CurveDismiss']['visible'], $module->fields['CurveReplace']['visible']]);
    $module->UseForReplace();
    TestKit::same([$id, dateValue($finding['From'])], [$module->fields['ReplaceTarget']['value'], $module->fields['ReplaceFrom']['value']]);
    //Zähler: kein Knopf
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [, $module] = setupModule($data);
    $module->ShowCurve($module->AnalyzeRange(M0, M0 + 3600)[0]['ID']);
    TestKit::same(false, $module->fields['CurveReplace']['visible']);
});

TestKit::test('Rückgängig: nur die betroffene Variable wird neu geprüft, die übrige Liste bleibt samt Haken', function ()
{
    Mini::reset();
    $spike = function (int $at): int
    {
        $values = wave(M0, 60);
        $values[$at][1] = 85.0;
        return gaugeVar($values, '°C');
    };
    [$a, $b] = [$spike(20), $spike(40)];
    $module = autoModule();
    check($module, M0, M0 + 7200);
    $ids = array_column($module->GetFindings(), 'ID');
    TestKit::same([$a, $b], array_column($module->GetFindings(), 'VariableID'));
    $module->SetSelected($ids[0], true);
    $module->Repair(true);
    TestKit::same([$b], array_column($module->GetFindings(), 'VariableID'));
    $module->SetSelected($ids[1], true);
    $module->Undo($module->GetJournal()[0]['ID'], true);
    $after = array_column($module->GetFindings(), 'Repair', 'VariableID');
    ksort($after);
    TestKit::same([$a => false, $b => true], $after);
});

TestKit::test('Hintergrundprüfung: Pause so lang wie der Abschnitt, höchstens 5 Sekunden', function ()
{
    $pause = new ReflectionMethod(ArchivDoktor::class, 'pause');
    foreach ([[0.0, 300], [0.1, 300], [1.2, 1200], [4.9, 4900], [5.1, 5000], [185.0, 5000]] as [$worked, $expected]) {
        TestKit::same($expected, $pause->invoke(null, $worked));
    }
});

TestKit::test('geschützt: Behänge und Kontakte ohne Aktion nur melden, Speicher-Ladestand und Leistung bleiben reparierbar', function ()
{
    $shutter = '{6075FC22-69AF-B110-3749-C24138883082}';
    $switch = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    $enumeration = '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}';
    $value = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    $legacy = '{4153A8D4-5C33-C65F-C1F3-7B61AAF99B1C}';
    foreach ([
        //Darstellung, Einheit, Profil, Name, Ident, Name darüber, reparierbar
        [$shutter, '', '', 'Wert', '', '', false],
        [$switch, '', '', 'Wert', '', '', false],
        [$enumeration, '', '', 'Wert', '', '', false],
        [$legacy, '', '~Shutter', 'Position', 'IntensityVariable', 'Jalousie Wohnen', false],
        [$legacy, '', '~Window.Reversed', 'Status', '', 'Bad', false],
        [$value, '%', '', 'Rollladen Küche', '', '', false],
        [$value, '%', '', 'Öffnung', 'x', 'Rolladen Bad', false],
        [$value, '%', '', 'Öffnung', 'x', 'Rolläden', false],
        [$value, '', '', 'Position', '', 'Markise', false],
        [$value, '', '', 'Fensterkontakt', '', '', false],
        [$value, '%', '', 'Ladezustand', 'battery_soc', 'InverterHub', true],
        [$value, '%', '', 'SoC', 'soc', 'Speicher', true],
        [$value, '%', '', 'Luftfeuchtigkeit', '', 'Fensterkontakt Bad', true],
        [$value, '°C', '', 'Temperatur', '', 'Rollladen Küche', true],
        [$legacy, '', 'Watt.I', 'Jalousien', '', 'Verbrauch Haus', true],
        [$value, '', '', 'Position', '', 'Schneeflocke', true],
        //Rollladen-Profil nur zur Anzeige in Prozent
        [$legacy, '', '~Shutter', 'Autarkiequote', '', 'Strom', true],
        [$legacy, '', '~Shutter', 'Ladezustand', '', 'Speicher', true],
        [$shutter, '', '', 'SoC', '', 'Speicher', true],
        [$legacy, '', '~Shutter', 'Associations', '', '', false]
    ] as [$presentation, $unit, $profile, $name, $ident, $parent, $free]) {
        Mini::reset();
        $values = array_map(function ($i)
        {
            return [M0 + 60 * $i, $i == 30 ? 0.0 : 80.0 + $i % 2];
        }, range(0, 59));
        $id = gaugeVar($values);
        Mini::$presentations[$id] = ['PRESENTATION' => $presentation, 'SUFFIX' => $unit === '' ? '' : ' ' . $unit, 'PROFILE' => $profile];
        Mini::$names[$id] = $name;
        Mini::$idents[$id] = $ident;
        Mini::$parents[$id] = 77;
        Mini::$names[77] = $parent;
        $label = $name . ' unter ' . $parent;
        TestKit::same($free ? '' : 'state', ArchivDoktor\ProtectedVariable::reason($id, false), $label);
        TestKit::same('', ArchivDoktor\ProtectedVariable::reason($id, true), 'Zähler ' . $label);
        $module = autoModule();
        $before = Mini::$archive[$id];
        $findings = check($module, M0, M0 + 3600);
        TestKit::same(['gauge_spike'], array_column($findings, 'Type'), $label);
        $module->SetSelected($findings[0]['ID'], true);
        $module->Repair(true);
        TestKit::same(!$free, Mini::$archive[$id] === $before, 'Archiv ' . $label);
    }
});

TestKit::test('Bestätigung: ohne sie ändern Skripte weder Archiv noch Journal, das Formular bestätigt nach der Rückfrage', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$id, $module] = setupModule($data);
    $broken = Mini::$archive[$id];
    $module->AnalyzeRange(M0, M0 + 3600);
    $module->SelectAll(true);
    TestKit::same(0, strpos($module->Repair(false), 'Es wurde nichts geändert.'));
    TestKit::same([$broken, []], [Mini::$archive[$id], $module->GetJournal()]);
    $module->Repair(true);
    $fixed = Mini::$archive[$id];
    TestKit::true($fixed !== $broken);
    $entry = $module->GetJournal()[0]['ID'];
    TestKit::same(0, strpos($module->Undo($entry, false), 'Es wurde nichts geändert.'));
    TestKit::same([$fixed, 'applied'], [Mini::$archive[$id], $module->GetJournal()[0]['State']]);

    [$sum, $a, $b, $module] = strings();
    $module->PreviewReplace($sum, (string) (C0 + 11400), (string) (C0 + 23000), json_encode([$a, $b]));
    $before = Mini::$archive;
    TestKit::same(0, strpos($module->ReplacePreviewed(false), 'Es wurde nichts geändert.'));
    TestKit::same([$before, []], [Mini::$archive, $module->GetJournal()]);
    //Die Vorschau gilt weiter
    $module->ReplacePreviewed(true);
    TestKit::same(1, count($module->GetJournal()));
    foreach (['RecomputeSelected', 'CleanJournal'] as $function) {
        TestKit::same(0, strpos($module->$function(false), 'Es wurde nichts geändert.'), $function);
    }
    TestKit::same([1, 0], [count($module->GetJournal()), $module->timers['Totals']]);
    foreach (['Repair' => 'RepairButton', 'RecomputeSelected' => 'RecomputeButton', 'ReplacePreviewed' => 'ReplaceButton', 'CleanJournal' => 'CleanJournal', 'Undo' => 'UndoButton'] as $function => $button) {
        $item = field($module, $button);
        TestKit::true(strpos($item['onClick'], 'ARDOK_' . $function . '(') === 0 && substr($item['onClick'], -7) === ' true);', $button);
        TestKit::true($item['confirm'] !== '' || !$item['visible'], $button);
    }
});

TestKit::test('Rückgängig: die Rückfrage nennt die Verdichtung, wenn eine Variable im Journal betroffen ist', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$id, $module] = setupModule($data);
    $module->AnalyzeRange(M0, M0 + 3600);
    $module->SelectAll(true);
    $module->Repair(true);
    TestKit::same(0, strpos(field($module, 'UndoButton')['confirm'], 'Die Originalwerte'));
    Mini::$compaction[$id] = [['CompactionType' => 0, 'MonthOffset' => -1]];
    $question = field($module, 'UndoButton')['confirm'];
    TestKit::true(strpos($question, 'kommen nicht zurück') !== false && substr($question, -11) === 'Fortfahren?', $question);
});
