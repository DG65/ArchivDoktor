<?php

declare(strict_types=1);

require_once __DIR__ . '/SymconMini.php';
require_once __DIR__ . '/../ArchivDoktor/module.php';

const M0 = 1764547200;

/** @return array [Variablen-ID, Modul] */
function setupModule(array $records, float $maxPower = 10.0, int $type = 2): array
{
    Mini::reset();
    $variableID = Mini::counter($records, $type);
    $module = new ArchivDoktor(Mini::id());
    $module->Create();
    $module->setProperty('AutoAll', false);
    $module->setProperty('Variables', json_encode([['VariableID' => $variableID, 'MaxPower' => $maxPower, 'ReferenceID' => 0]]));
    $module->ApplyChanges();
    return [$variableID, $module];
}

function findingRows(ArchivDoktor $module): array
{
    foreach (json_decode($module->GetConfigurationForm(), true)['actions'] as $element) {
        if (($element['name'] ?? '') === 'Findings') {
            return $element['values'];
        }
    }
    return [];
}

TestKit::test('JSON-Dateien sind gültig und passen zusammen', function ()
{
    $library = json_decode(file_get_contents(__DIR__ . '/../library.json'), true, 512, JSON_THROW_ON_ERROR);
    $module = json_decode(file_get_contents(__DIR__ . '/../ArchivDoktor/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $form = json_decode(file_get_contents(__DIR__ . '/../ArchivDoktor/form.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ([$library['id'], $module['id']] as $guid) {
        TestKit::same(1, preg_match('/^\{[0-9A-F]{8}-([0-9A-F]{4}-){3}[0-9A-F]{12}\}$/', $guid), 'GUID ' . $guid);
    }
    TestKit::same('ARDOK', $module['prefix']);
    TestKit::same(['elements', 'actions', 'status'], array_keys($form));

    //Jede Funktion, die das Formular aufruft, gibt es im Modul
    preg_match_all('/ARDOK_(\w+)\(/', json_encode($form), $matches);
    TestKit::true(count($matches[1]) >= 6);
    foreach (array_unique($matches[1]) as $function) {
        TestKit::true(method_exists('ArchivDoktor', $function), 'Methode ' . $function);
    }
    //Jede Eigenschaft im Formular ist registriert
    $source = file_get_contents(__DIR__ . '/../ArchivDoktor/module.php');
    $names = [];
    $walk = function (array $items) use (&$walk, &$names)
    {
        foreach ($items as $item) {
            if (isset($item['name']) && !in_array($item['type'] ?? '', ['Label', 'ExpansionPanel'], true)) {
                $names[] = $item['name'];
            }
            $walk($item['items'] ?? $item['columns'] ?? []);
        }
    };
    $walk($form['elements']);
    foreach (array_diff($names, ['VariableID', 'MaxPower', 'UnitText', 'ReferenceID', 'MinValue', 'MaxValue', 'Skip']) as $name) {
        TestKit::true(strpos($source, "('" . $name . "'") !== false, 'Eigenschaft ' . $name);
    }
});

TestKit::test('Status: ohne Variable inaktiv, mit Variable aktiv', function ()
{
    [, $module] = setupModule(series(M0, 5, 60, 1000.0, 3.0));
    TestKit::same(102, $module->status);
    $module->setProperty('Variables', '[]');
    $module->ApplyChanges();
    TestKit::same(104, $module->status);
});

TestKit::test('Analyse findet Lücke und Ausreißer, ändert nichts', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $data = array_merge($data, series(M0 + 5 * 3600, 10, 60, 1016.0, 3.0));
    [$variableID, $module] = setupModule($data);

    $findings = $module->AnalyzeRange(M0 - 3600, M0 + 6 * 3600);
    TestKit::same(['spike', 'gap'], array_column($findings, 'Type'));
    TestKit::same(40, count(AC_GetLoggedValues(Mini::ARCHIVE_ID, $variableID, 1, M0 + 86400, 0)));

    $form = json_decode($module->GetConfigurationForm(), true);
    foreach ($form['actions'] as $element) {
        if (($element['name'] ?? '') === 'Findings') {
            TestKit::same(2, count($element['values']));
            TestKit::same('Ausreißer', $element['values'][0]['TypeText']);
            TestKit::same(false, $element['values'][0]['Repair']);
        }
    }
});

/** Messwert mit Grenzen, sonst wie setupModule() */
function setupGauge(array $records, float $min, float $max, int $type = 2): array
{
    [$id, $module] = setupModule($records, 0.0, $type);
    Mini::$aggregation[$id] = 0;
    $module->setProperty('Variables', json_encode([['VariableID' => $id, 'MinValue' => $min, 'MaxValue' => $max]]));
    $module->ApplyChanges();
    return [$id, $module];
}

TestKit::test('Messwert: Fehlwert finden, löschen und zurückholen', function ()
{
    $data = wave(M0, 60);
    $data[30][1] = -127.0;
    [$id, $module] = setupGauge($data, -40.0, 60.0);
    $before = AC_GetLoggedValues(Mini::ARCHIVE_ID, $id, 1, M0 + 86400, 0);
    TestKit::same(['range'], array_column($module->AnalyzeRange(M0, M0 + 7200), 'Type'));
    TestKit::same('Außerhalb des Bereichs', findingRows($module)[0]['TypeText']);
    $module->SelectAll(true);
    $module->Repair(true);
    TestKit::same(59, count(AC_GetLoggedValues(Mini::ARCHIVE_ID, $id, 1, M0 + 86400, 0)));
    TestKit::same([], $module->AnalyzeRange(M0, M0 + 7200));
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same($before, AC_GetLoggedValues(Mini::ARCHIVE_ID, $id, 1, M0 + 86400, 0));
});

TestKit::test('Messwert: ohne Bereich nur auffällig, nie automatisch gewählt', function ()
{
    $data = wave(M0, 60);
    $data[30][1] = 85.0;
    [, $module] = setupGauge($data, 0.0, 0.0);
    TestKit::same(['gauge_spike'], array_column($module->AnalyzeRange(M0, M0 + 7200), 'Type'));
    $module->SelectAll(true);
    TestKit::same(false, findingRows($module)[0]['Repair']);
    $module->SelectGaps();
    TestKit::same(false, findingRows($module)[0]['Repair']);
});

TestKit::test('Messwert: vertauschte Grenzen werden genannt', function ()
{
    [, $module] = setupGauge(wave(M0, 60), 50.0, 10.0);
    TestKit::same([], $module->AnalyzeRange(M0, M0 + 7200));
    TestKit::true(strpos(json_encode($module->fields, JSON_UNESCAPED_UNICODE), 'Der kleinste Wert muss unter dem größten liegen') !== false);
});

TestKit::test('Vorschau ändert nichts, Reparatur löscht den Ausreißer und schreibt das Journal', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $module->AnalyzeRange(M0 - 3600, M0 + 3600);

    TestKit::true(strpos($module->Preview(), 'Kein Befund ausgewählt') !== false);
    TestKit::true(strpos($module->Repair(true), 'Nichts zu reparieren') !== false);

    $module->SelectAll(true);
    $preview = $module->Preview();
    TestKit::true(strpos($preview, '1 Wert(e) löschen') !== false, 'Vorschautext: ' . $preview);
    TestKit::same(30, count(AC_GetLoggedValues(Mini::ARCHIVE_ID, $variableID, 1, M0 + 86400, 0)));

    $result = $module->Repair(true);
    TestKit::true(strpos($result, '1 Werte entfernt') !== false, 'Ergebnistext: ' . $result);
    TestKit::true(strpos($result, 'Nach der Reparatur: 0 Befund(e)') !== false, 'Ergebnistext: ' . $result);
    $values = AC_GetLoggedValues(Mini::ARCHIVE_ID, $variableID, 1, M0 + 86400, 0);
    TestKit::same(29, count($values));
    foreach ($values as $value) {
        TestKit::true($value['Value'] >= 1000.0);
    }

    $journal = $module->GetJournal();
    TestKit::same(1, count($journal));
    TestKit::same('applied', $journal[0]['State']);
    TestKit::same(1, $journal[0]['Removed']);
    //Die Originalwerte liegen als Media-Dokument unter der Instanz
    $children = IPS_GetChildrenIDs($module->InstanceID);
    TestKit::same(1, count($children));
    $entry = json_decode(base64_decode(IPS_GetMediaContent($children[0])), true);
    TestKit::same([[$data[10][0], 0]], $entry['Blocks'][0]['Removed']);
});

TestKit::test('Auswahl einzelner Befunde, nicht reparierbare bleiben ohne Haken', function ()
{
    $data = array_merge(series(M0, 10, 60, 1000.0, 3.0), series(M0 + 600, 5, 60, 0.0, 3.0));
    $data[5][1] = 77777.0;
    [, $module] = setupModule($data);
    $findings = $module->AnalyzeRange(M0 - 3600, M0 + 3600);
    TestKit::same(['spike', 'reset'], array_column($findings, 'Type'));
    $module->SelectAll(true);
    $module->SetSelected($findings[1]['ID'], true);
    $form = json_decode($module->GetConfigurationForm(), true);
    foreach ($form['actions'] as $element) {
        if (($element['name'] ?? '') === 'Findings') {
            TestKit::same([true, false], array_column($element['values'], 'Repair'));
        }
    }
    $module->SetSelected($findings[0]['ID'], false);
    TestKit::true(strpos($module->Preview(), 'Kein Befund ausgewählt') !== false);
});

TestKit::test('veraltete Befunde werden nicht repariert', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $module->AnalyzeRange(M0 - 3600, M0 + 3600);
    $module->SelectAll(true);
    //Jemand löscht inzwischen den Nachbarwert
    AC_DeleteVariableData(Mini::ARCHIVE_ID, $variableID, $data[11][0], $data[11][0]);
    $result = $module->Repair(true);
    TestKit::true(strpos($result, 'Nichts zu reparieren') !== false && strpos($result, 'neu analysieren') !== false, 'Ergebnistext: ' . $result);
    TestKit::same(29, count(AC_GetLoggedValues(Mini::ARCHIVE_ID, $variableID, 1, M0 + 86400, 0)));
    TestKit::same([], $module->GetJournal());
});

TestKit::test('fester Zeitraum aus der Konfiguration', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [, $module] = setupModule($data);
    TestKit::same([], $module->AnalyzeConfigured());
    $module->setProperty('StartDate', '{"year":2025,"month":12,"day":1}');
    $module->setProperty('EndDate', '{"year":2025,"month":12,"day":1}');
    $module->ApplyChanges();
    TestKit::same(1, count($module->AnalyzeConfigured()));
    $module->setProperty('EndDate', '{"year":2025,"month":11,"day":1}');
    $module->ApplyChanges();
    TestKit::same(202, $module->status);
});

TestKit::test('Lücke reparieren und zurücknehmen, vom Modul bis ins Archiv', function ()
{
    $data = array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 5 * 3600, 30, 60, 1015.0, 3.0));
    [$variableID, $module] = setupModule($data);
    $original = Mini::$archive[$variableID];
    $module->AnalyzeRange(M0, M0 + 6 * 3600);

    //Lücken sind eine Annahme: "Eindeutige Ausreißer auswählen" nimmt sie nicht mit
    $module->SelectAll(true);
    TestKit::same([false], array_column(findingRows($module), 'Repair'));
    $module->SelectGaps();
    TestKit::same([true], array_column(findingRows($module), 'Repair'));

    TestKit::true(strpos($module->Preview(), 'Stützwerte einfügen (linear)') !== false);
    $module->Repair(true);
    TestKit::true(count(Mini::$archive[$variableID]) > 90);
    TestKit::same([$variableID], Mini::$reaggregated);
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same($original, Mini::$archive[$variableID]);
    TestKit::same('undone', $module->GetJournal()[0]['State']);
    TestKit::true(strpos($module->Undo($module->GetJournal()[0]['ID'], true), '(Status: rückgängig gemacht)') !== false);
});

TestKit::test('Rückgängig ohne markierten Eintrag: Hinweis statt Stille, Archiv unverändert', function ()
{
    [$variableID, $module] = setupModule(series(M0, 30, 60, 1000.0, 3.0));
    $original = Mini::$archive[$variableID];
    TestKit::same('Bitte zuerst einen Eintrag im Journal markieren.', $module->Undo('', true));
    TestKit::same($original, Mini::$archive[$variableID]);
});

TestKit::test('leere und doppelte Zeilen werden genannt, gezählt werden nur geprüfte Variablen', function ()
{
    [$variableID, $module] = setupModule(series(M0, 30, 60, 1000.0, 3.0));
    $row = ['VariableID' => $variableID, 'MaxPower' => 10, 'ReferenceID' => 0];
    $module->setProperty('Variables', json_encode([$row, ['VariableID' => 0] + $row, ['VariableID' => 99999] + $row, $row]));
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 3600);
    $text = $module->fields['PopupText']['caption'];
    TestKit::true(strpos($text, ' in 1 Variable(n)') !== false, $text);
    TestKit::true(strpos($text, 'Zeile 2: Keine Variable ausgewählt') !== false, $text);
    TestKit::true(strpos($text, 'Zeile 4: #' . $variableID . ' steht schon in Zeile 1') !== false, $text);
    TestKit::true(strpos($text, '#99999: ') !== false, $text);

    $module->setProperty('Variables', '[]');
    $module->ApplyChanges();
    TestKit::same([], $module->AnalyzeRange(M0, M0 + 3600));
    TestKit::same('⚠️ Keine Variable eingetragen', $module->fields['PopupText']['caption']);
});

TestKit::test('Einheit kommt aus der Variable: Darstellung, Profil oder keine', function ()
{
    [$id, $module] = setupModule(series(M0, 5, 60, 1000.0, 3.0));
    $text = function () use ($module)
    {
        foreach (json_decode($module->GetConfigurationForm(), true)['elements'] as $element) {
            foreach ($element['items'] ?? [] as $item) {
                if (($item['name'] ?? '') === 'Variables') {
                    return $item['values'][0]['UnitText'];
                }
            }
        }
        return null;
    };
    $cases = [
        [['SUFFIX' => ' Wh'], 'Zähler: Wh, max. in kW'],
        [['SUFFIX' => ' MWh'], 'Zähler: MWh, max. in kW'],
        [['PROFILE' => '~Electricity'], 'Zähler: kWh, max. in kW'],
        [['SUFFIX' => ' m³'], 'Zähler: m³, max. in m³/h'],
        [['SUFFIX' => ' mWh'], 'Zähler: mWh, max. in mWh/h'],
        [['PROFILE' => 'Test.Leer'], 'Zähler ohne Einheit, max. pro Stunde'],
        [['PROFILE' => 'gibt.es.nicht'], 'Zähler ohne Einheit, max. pro Stunde'],
        [['SUFFIX' => ''], 'Zähler ohne Einheit, max. pro Stunde']
    ];
    foreach ($cases as [$presentation, $expected]) {
        Mini::$presentations[$id] = $presentation;
        TestKit::same($expected, $text());
    }
    Mini::$aggregation[$id] = 0;
    TestKit::same('Messwert', $text());
    Mini::$presentations[$id] = ['SUFFIX' => ' °C'];
    TestKit::same('Messwert: °C', $text());
    Mini::$logging[$id] = false;
    TestKit::same('wird nicht geloggt', $text());
});

TestKit::test('dieselbe Höchstleistung wirkt in Wh, kWh und m³ richtig', function ()
{
    //Bleibender Sprung um 5 kWh in einer Minute = 300 kW, bei 10 kW unmöglich, bei 400 kW möglich
    foreach ([[' Wh', 1000.0], [' kWh', 1.0], [' MWh', 0.001], [' m³', 1.0]] as [$suffix, $scale]) {
        $data = array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 1800, 30, 60, 1006.5, 3.0));
        foreach ($data as &$r) {
            $r[1] *= $scale;
        }
        unset($r);
        foreach ([[10.0, 1], [400.0, 0]] as [$max, $count]) {
            [$id, $module] = setupModule($data, $max);
            Mini::$presentations[$id] = ['SUFFIX' => $suffix];
            TestKit::same($count, count($module->AnalyzeRange(M0, M0 + 3600)), $suffix . ' bei ' . $max);
        }
    }
});

TestKit::test('Lücken dazu auswählen behält die übrige Auswahl', function ()
{
    $data = array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 5 * 3600, 30, 60, 1015.0, 3.0));
    $data[10][1] = 0.0;
    [, $module] = setupModule($data);
    $module->AnalyzeRange(M0, M0 + 6 * 3600);
    $module->SelectAll(true);
    TestKit::same([true, false], array_column(findingRows($module), 'Repair'));
    $module->SelectGaps();
    TestKit::same([true, true], array_column(findingRows($module), 'Repair'));
    $module->SelectAll(false);
    TestKit::same([false, false], array_column(findingRows($module), 'Repair'));
});

TestKit::test('defektes Journal oder Löschen: klare Meldung, Archiv unverändert', function ()
{
    foreach (['mediaBroken' => 'Journal ließ sich nicht speichern', 'deleteBroken' => 'Löschen im Archiv fehlgeschlagen'] as $fault => $message) {
        $data = series(M0, 30, 60, 1000.0, 3.0);
        $data[10][1] = 0.0;
        [$variableID, $module] = setupModule($data);
        $original = Mini::$archive[$variableID];
        $module->AnalyzeRange(M0, M0 + 3600);
        $module->SelectAll(true);
        Mini::${$fault} = true;
        $result = $module->Repair(true);
        TestKit::true(strpos($result, $message) !== false, 'Ergebnistext: ' . $result);
        TestKit::same($original, Mini::$archive[$variableID]);
    }
});

TestKit::test('mehr als 10.000 Werte an einem Tag werden vollständig gelesen', function ()
{
    [, $module] = setupModule(series(M0, 25000, 3, 1000.0, 3.0));
    TestKit::same([], $module->AnalyzeRange(M0, M0 + 86400));
    TestKit::same(25000, count((new ArchivDoktor\SymconArchive(Mini::ARCHIVE_ID))->read(array_key_first(Mini::$archive), M0, M0 + 86400)));
});

TestKit::test('jeder Text ist ins Deutsche übersetzt, Platzhalter stimmen, Englisch ist ohne Umlaute', function ()
{
    $dir = __DIR__ . '/../';
    $de = json_decode(file_get_contents($dir . 'ArchivDoktor/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];
    $texts = ['ArchivDoktor'];
    $form = json_decode(file_get_contents($dir . 'ArchivDoktor/form.json'), true);
    array_walk_recursive($form, function ($value, $key) use (&$texts)
    {
        if (in_array($key, ['caption', 'confirm'], true) && !in_array($value, ['', 'ID', 'Status'], true)) {
            $texts[] = $value;
        }
    });
    foreach (['ArchivDoktor/module.php', 'libs/RepairEngine.php', 'libs/FormPanels.php', 'libs/FormLayout.php', 'libs/Dismissed.php', 'libs/SavedState.php', 'libs/JournalCare.php', 'libs/TotalsRepair.php', 'libs/ReplaceValues.php'] as $file) {
        preg_match_all("/(?:Translate|text)\\('((?:[^'\\\\\\\\]|\\\\\\\\.)+)'\\)/", file_get_contents($dir . $file), $m);
        TestKit::true(count($m[1]) >= 2, $file);
        $texts = array_merge($texts, $m[1]);
    }
    preg_match_all("/'caption'\\s*=> '((?:[^'\\\\]|\\\\.)+)'(?! \\.)/", file_get_contents($dir . 'libs/FormPanels.php') . file_get_contents($dir . 'libs/FormLayout.php'), $m);
    TestKit::true(count($m[1]) > 20);
    $m[1] = array_merge(array_map('stripslashes', $m[1]), ['🪟  Form: layout', 'No area is hidden.', 'Opened', 'Closed', '🙈 Hidden']);
    $class = new ReflectionClass('ArchivDoktor');
    $texts = array_merge($texts, $m[1], ...array_values($class->getConstant('NEWS_VERSIONS')));
    $texts = array_merge($texts, array_values($class->getConstant('TYPE_TEXT')), array_values($class->getConstant('STATE_TEXT')), array_values(ArchivDoktor\ProtectedVariable::REASONS));
    preg_match_all("/Exception\\('([^']+)'\\)/", file_get_contents($dir . 'libs/SymconAdapters.php'), $m);
    $texts = array_unique(array_merge($texts, $m[1]));
    foreach ($texts as $text) {
        TestKit::true(isset($de[$text]), 'Übersetzung für: ' . $text);
        TestKit::same(0, preg_match('/[äöüßÄÖÜ]/u', $text), 'Quelltext englisch: ' . $text);
        preg_match_all('/%[ds]/', $text, $a);
        preg_match_all('/%[ds]/', $de[$text], $b);
        TestKit::same($a[0], $b[0], 'Platzhalter in: ' . $text);
    }
    TestKit::same([], array_values(array_diff(array_keys($de), $texts)), 'unbenutzte Übersetzungen');
});

TestKit::test('Oberfläche auf Englisch', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [, $module] = setupModule($data);
    Mini::$language = 'en';
    $module->AnalyzeRange(M0, M0 + 3600);
    TestKit::same('Outlier', findingRows($module)[0]['TypeText']);
    TestKit::same('No finding selected.', $module->Preview());
});

class UnpublishedArchivDoktor extends ArchivDoktor
{
    protected const PUBLISHED = false;
    protected const FORUM_URL = '';
}

TestKit::test('Formularaufbau: feste Bereiche in der richtigen Reihenfolge, Hinweise ausblendbar', function ()
{
    [, $module] = setupModule(series(M0, 5, 60, 1000.0, 3.0));
    $captions = function () use ($module)
    {
        return array_values(array_filter(array_map(function ($e)
        {
            return $e['type'] === 'ExpansionPanel' ? $e['caption'] : null;
        }, json_decode($module->GetConfigurationForm(), true)['elements'])));
    };
    $module->AckNews();
    //Der Hinweis führt zum echten Thread und lässt sich ausblenden
    TestKit::true(strpos(json_encode(json_decode($module->GetConfigurationForm()), JSON_UNESCAPED_SLASHES), "echo 'https://community.symcon.de/t/beta-modul-dg65-toolkit-archiv-doktor-fehler-im-archiv-finden-und-reparieren/145343';") !== false);
    $module->AckForumHint();
    $all = $captions();
    TestKit::same('👋  What is this module for?', $all[0]);
    TestKit::same('📖  Documentation & help', $all[1]);
    TestKit::same('🪟  Form: layout', $all[count($all) - 2]);
    TestKit::same('🧡  About this module', $all[count($all) - 1]);
    //Ausgeblendet oder ohne Forum-Thread kein Feedback, ohne Veröffentlichung keine Neuigkeiten und keine toten Links
    TestKit::same(false, strpos($module->GetConfigurationForm(), 'ForumHintPanel'));
    $hidden = new UnpublishedArchivDoktor(Mini::id());
    $hidden->Create();
    $json = $hidden->GetConfigurationForm();
    foreach (['NewsPanel', 'ShowNews', 'ForumHintPanel', 'github.com'] as $missing) {
        TestKit::same(false, strpos($json, $missing), $missing);
    }
    $module->AckPurposeIntro();
    TestKit::same(array_slice($all, 1), $captions());
});

/** So sieht das Modul mit Forum-Thread aus */
class PublishedArchivDoktor extends ArchivDoktor
{
    protected const FORUM_URL = 'https://example.org/thread';
}

function elementsOf(ArchivDoktor $module): array
{
    return json_decode($module->GetConfigurationForm(), true)['elements'];
}

function panelNames(array $items): array
{
    return array_values(array_filter(array_map(function ($e)
    {
        return $e['type'] === 'ExpansionPanel' ? ($e['name'] ?? $e['caption']) : null;
    }, $items)));
}

TestKit::test('veröffentlicht: Neuigkeiten und Feedback nach der gemeinsamen Regel', function ()
{
    Mini::reset();
    $module = new PublishedArchivDoktor(Mini::id());
    $module->Create();
    $module->ApplyChanges();
    $all = panelNames(elementsOf($module));
    TestKit::same(['PurposeIntroPanel', 'NewsPanel', '📖  Documentation & help', 'TuningPanel', 'RangePanel', 'FormLayoutPanel', 'ForumHintPanel', '🧡  About this module'], $all);
    $elements = elementsOf($module);
    $version = json_decode(file_get_contents(__DIR__ . '/../library.json'), true)['version'];
    TestKit::same('🆕  Neu bis Version ' . $version, $elements[1]['caption']);
    $forum = $elements[count($elements) - 2];
    TestKit::same([true, 3], [$forum['expanded'], count($forum['items'])]);
    TestKit::same("echo 'https://example.org/thread';", $forum['items'][1]['onClick']);
    TestKit::same(true, $forum['items'][1]['link']);
    $module->AckForumHint();
    $module->AckNews();
    TestKit::same([], array_values(array_intersect(['ForumHintPanel', 'NewsPanel'], panelNames(elementsOf($module)))));
    $module->ShowNews();
    TestKit::true(in_array('NewsPanel', panelNames(elementsOf($module)), true));
});

TestKit::test('Formular-Aufbau: Reihenfolge, zugeklappt, ausgeblendet, Unbekanntes, Zurücksetzen', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [, $module] = setupModule($data);
    $module->AnalyzeRange(M0, M0 + 3600);
    $module->SelectAll(true);
    $module->Repair(true);
    $journal = function () use ($module)
    {
        foreach (json_decode($module->GetConfigurationForm(), true)['actions'] as $element) {
            if (($element['name'] ?? '') === 'JournalPanel') {
                return $element;
            }
        }
    };
    TestKit::same(true, $journal()['visible']);
    $module->setProperty('FormLayout', json_encode([
        ['Key' => 'tuning', 'Opened' => true, 'Closed' => true, 'Hidden' => false, 'Pos' => 9],
        ['Key' => 'range', 'Opened' => true, 'Closed' => false, 'Hidden' => false, 'Pos' => 2],
        ['Key' => 'journal', 'Hidden' => true],
        ['Key' => 'weg', 'Hidden' => true],
        'kaputt'
    ]));
    $elements = elementsOf($module);
    TestKit::same(['RangePanel', 'TuningPanel'], array_values(array_intersect(panelNames($elements), ['RangePanel', 'TuningPanel'])));
    $byName = array_column($elements, null, 'name');
    TestKit::same([true, false], [$byName['RangePanel']['expanded'], $byName['TuningPanel']['expanded']]);
    TestKit::same(false, $journal()['visible']);
    TestKit::same('🪟  Formular: Aufbau (1 ausgeblendet)', $byName['FormLayoutPanel']['caption']);
    //Ausgeblendete Felder bleiben im Formular, sonst gingen ihre Werte beim Übernehmen verloren
    $module->setProperty('FormLayout', json_encode([['Key' => 'tuning', 'Hidden' => true]]));
    $tuning = array_column(elementsOf($module), null, 'name')['TuningPanel'];
    TestKit::same(false, $tuning['visible']);
    TestKit::true(strpos(json_encode($tuning), 'JournalCount') !== false);
    TestKit::true(strpos($module->ResetFormLayout(), 'Übernehmen') !== false);
    $rows = json_decode($module->fields['FormLayout']['values'], true);
    TestKit::same([['tuning', false, 1], ['range', false, 2], ['replace', false, 3], ['dismissed', false, 4], ['journal', false, 5]], array_map(function ($r)
    {
        return [$r['Key'], $r['Hidden'], $r['Pos']];
    }, $rows));
});

TestKit::test('Statuszeile nennt Archiv und Zahl der Variablen und folgt dem Haken', function ()
{
    [, $module] = setupModule(series(time() - 600, 5, 60, 1000.0, 3.0));
    $status = function () use ($module)
    {
        return array_column(elementsOf($module), null, 'name')['AutoAllStatus']['caption'];
    };
    TestKit::same('ℹ️ Die automatische Auswahl ist aus. Zu prüfende Variablen aus „Feineinstellung“: 1.', $status());
    $module->ShowSelection(true);
    TestKit::same(0, strpos($module->fields['AutoAllStatus']['caption'], '✅ Archiv #' . Mini::ARCHIVE_ID . ' gefunden: 1 geloggte Variablen, davon werden bei 7 Tagen 1 geprüft.'));
    $module->setProperty('AutoAll', true);
    TestKit::same($module->fields['AutoAllStatus']['caption'], $status());
    $module->setProperty('AutoAll', false);
    $module->setProperty('Variables', '[]');
    TestKit::same(0, strpos($status(), '⚠️'));
});

TestKit::test('Hinweis auf die EMS-Tagesbilanz nach Reparatur und Rückgängig, nur mit EMS', function ()
{
    foreach ([false, true] as $ems) {
        $data = series(M0, 30, 60, 1000.0, 3.0);
        $data[10][1] = 0.0;
        [, $module] = setupModule($data);
        Mini::$ems = $ems;
        $module->AnalyzeRange(M0, M0 + 3600);
        $module->SelectAll(true);
        TestKit::same($ems, strpos($module->Repair(true), 'Letzte 30 Tage neu rechnen') !== false);
        TestKit::same(0, strpos($module->fields['PopupText']['caption'], '✅ '));
        TestKit::same($ems, strpos($module->Undo($module->GetJournal()[0]['ID'], true), 'Letzte 30 Tage neu rechnen') !== false);
        TestKit::same(0, strpos($module->fields['PopupText']['caption'], '✅ '));
    }
});

TestKit::test('Verdichtung: Warnung in Vorschau und Sicherheitsabfrage, nur für ausgewählte Variablen', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $question = function () use ($module)
    {
        $json = json_decode($module->GetConfigurationForm(), true)['actions'];
        foreach ($json as $element) {
            foreach ($element['items'] ?? [] as $item) {
                if (($item['name'] ?? '') === 'RepairButton') {
                    return $item['confirm'];
                }
            }
        }
    };
    $module->AnalyzeRange(M0, M0 + 3600);
    $module->SelectAll(true);
    //Ohne Verdichtung bleibt alles wie bisher
    TestKit::same(false, strpos($module->Preview(), 'Verdichtung'));
    TestKit::same(0, strpos($question(), 'Die ausgewählten Befunde'));
    Mini::$compaction[$variableID] = [['CompactionType' => 0, 'MonthOffset' => -1]];
    $module->SelectAll(false);
    TestKit::same(false, strpos($question(), 'Verdichtung'), 'nicht ausgewählt');
    $module->SelectAll(true);
    $before = Mini::$archive[$variableID];
    $preview = $module->Preview();
    TestKit::true(strpos($preview, 'eine Verdichtung eingestellt: ') !== false && strpos($preview, '#' . $variableID) !== false, $preview);
    TestKit::same($before, Mini::$archive[$variableID]);
    foreach ([$question(), $module->fields['RepairButton']['confirm']] as $text) {
        TestKit::true(strpos($text, 'Variablen mit Verdichtung im Archiv: 1.') !== false, $text);
        TestKit::same('Fortfahren?', substr($text, -11));
    }
    //Nach der Reparatur ist nichts mehr ausgewählt, die Warnung verschwindet
    $module->Repair(true);
    TestKit::same(false, strpos($question(), 'Verdichtung'));
});

TestKit::test('README und CHANGELOG nennen die aktuelle Version', function ()
{
    $dir = __DIR__ . '/../';
    $version = json_decode(file_get_contents($dir . 'library.json'), true)['version'];
    TestKit::true(strpos(file_get_contents($dir . 'README.md'), 'Modul%20Version-' . $version . '-blue') !== false, 'README.md');
    TestKit::true(strpos(file_get_contents($dir . 'README.en.md'), 'Module%20Version-' . $version . '-blue') !== false, 'README.en.md');
    preg_match('/^## (\\S+)/m', file_get_contents($dir . 'CHANGELOG.md'), $m);
    TestKit::same($version, $m[1]);
    TestKit::same($version, (string) array_key_first((new ReflectionClass('ArchivDoktor'))->getConstant('NEWS_VERSIONS')));
});

TestKit::test('Beschriftungen von Eingabefeldern höchstens 40 Zeichen, in beiden Sprachen', function ()
{
    $de = json_decode(file_get_contents(__DIR__ . '/../ArchivDoktor/locale.json'), true)['translations']['de'];
    $walk = function (array $items) use (&$walk, $de)
    {
        foreach ($items as $item) {
            if (in_array($item['type'] ?? '', ['NumberSpinner', 'SelectDate', 'SelectVariable', 'CheckBox', 'Select'], true)) {
                foreach ([$item['caption'], $de[$item['caption']]] as $caption) {
                    TestKit::true(mb_strlen($caption) <= 40, $caption);
                }
            }
            $walk($item['items'] ?? []);
        }
    };
    $form = json_decode(file_get_contents(__DIR__ . '/../ArchivDoktor/form.json'), true);
    $walk($form['elements']);
    $walk($form['actions']);
});

/** Automatik: nichts eingetragen, Timer von Hand weiterdrehen */
function runAutomatic(ArchivDoktor $module, int $from, int $to): array
{
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    TestKit::same([], $module->AnalyzeRange($from, $to));
    for ($i = 0; $i < 100 && $module->timers['Check'] > 0; $i++) {
        $module->ContinueCheck();
    }
    TestKit::same(0, $module->timers['Check'], 'Prüfung ist fertig');
    return $module->GetFindings();
}

TestKit::test('Automatik: prüft ohne jede Eingabe Zähler und Messwerte, Zustände nicht', function ()
{
    $data = series(M0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    [$counter, $module] = setupModule($data);
    $module->setProperty('Variables', '[]');
    $wave = wave(M0, 60);
    $wave[30][1] = 85.0;
    $gauge = Mini::counter($wave);
    Mini::$presentations[$gauge] = ['SUFFIX' => ' °C'];
    $power = Mini::counter($wave);
    Mini::$presentations[$power] = ['SUFFIX' => ' W'];
    $state = Mini::counter($wave, 1);
    $text = Mini::counter([], 3);
    $off = Mini::counter($data);
    Mini::$logging[$off] = false;
    Mini::$aggregation[$gauge] = Mini::$aggregation[$power] = Mini::$aggregation[$state] = 0;

    $findings = runAutomatic($module, M0, M0 + 7200);
    TestKit::same([[$counter, 'spike'], [$gauge, 'gauge_spike']], array_map(function ($f)
    {
        return [$f['VariableID'], $f['Type']];
    }, $findings));
    TestKit::same(102, $module->status);
    TestKit::true(strpos($module->fields['PopupText']['caption'], 'in 3 Variable(n)') !== false, $module->fields['PopupText']['caption']);

    //Reparatur ohne Eintrag in der Liste, der andere Befund bleibt stehen
    $module->SelectAll(true);
    $module->Repair(true);
    TestKit::same([$gauge], array_column($module->GetFindings(), 'VariableID'));
    TestKit::same(59, count(AC_GetLoggedValues(Mini::ARCHIVE_ID, $counter, 1, M0 + 86400, 0)));
});

TestKit::test('Automatik: eigene Angaben gehen vor, ausgelassene Variablen bleiben draußen', function ()
{
    $data = wave(M0, 60);
    $data[30][1] = 30.0;
    [$id, $module] = setupGauge($data, 0.0, 25.0);
    TestKit::same(['range'], array_column(runAutomatic($module, M0, M0 + 7200), 'Type'));
    $module->setProperty('Variables', json_encode([['VariableID' => $id, 'Skip' => true]]));
    TestKit::same([], (function () use ($module)
    {
        $module->ApplyChanges();
        $module->AnalyzeRange(M0, M0 + 7200);
        return $module->GetFindings();
    })());
    TestKit::true(strpos($module->fields['PopupText']['caption'], 'Keine geloggte Variable') !== false);
});

TestKit::test('Automatik: Tageszähler ergeben keine Befunde, nur eine Zahl', function ()
{
    $data = [];
    for ($day = 0; $day < 3; $day++) {
        $data = array_merge($data, series(M0 + $day * 86400, 1000, 60, 0.0, 3.0));
    }
    [, $module] = setupModule($data);
    $module->setProperty('Variables', '[]');
    TestKit::same([], array_column(runAutomatic($module, M0, M0 + 3 * 86400), 'Type'));
    TestKit::true(strpos($module->fields['PopupText']['caption'], '2 Zähler-Resets') !== false, $module->fields['PopupText']['caption']);
});

TestKit::test('Automatik: Anhalten beendet die Prüfung', function ()
{
    [, $module] = setupModule(series(M0, 30, 60, 1000.0, 3.0));
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 3600);
    TestKit::true($module->timers['Check'] > 0);
    $module->StopCheck();
    TestKit::same(0, $module->timers['Check']);
    $module->ContinueCheck();
    TestKit::same([], $module->GetFindings());
});

TestKit::test('Automatik: falscher Zähler ergibt nur einen Hinweis, keine Löschvorschläge', function ()
{
    $data = [];
    foreach ([15, 9, 16, 15, 6, 18, 19, 7, 20, 21, 8, 22] as $i => $value) {
        $data[] = [M0 + $i * 3600, (float) $value];
    }
    [, $module] = setupModule($data);
    $module->setProperty('Variables', '[]');
    $findings = runAutomatic($module, M0, M0 + 86400);
    TestKit::same(['no_counter'], array_column($findings, 'Type'));
    $module->SelectAll(true);
    TestKit::same([false], array_column($module->GetFindings(), 'Repair'));
    TestKit::true(strpos($module->fields['Findings']['values'], 'Vermutlich kein Z') !== false);
});

TestKit::test('Automatik: ständige Ausschläge sind normal, ein wiederkehrender Fehlerwert nicht', function ()
{
    //Der wiederkehrende steht als ein Befund mit allen sechs Stellen in der Liste
    foreach ([[false, []], [true, [6]]] as [$same, $expected]) {
        $data = wave(M0, 400);
        for ($i = 0; $i < 6; $i++) {
            $data[40 + $i * 55][1] = $same ? 999.99 : 500.0 + $i;
        }
        [, $module] = setupGauge($data, 0.0, 0.0);
        $module->setProperty('Variables', '[]');
        TestKit::same($expected, array_column(runAutomatic($module, M0, M0 + 86400), 'Count'));
    }
});

/** Selten zählender Zähler, z. B. ein einzelnes Licht: 0,01 kWh je Stunde, ein Fehlwert, danach geht es normal weiter */
function rareCounter(float $wrong): array
{
    $data = [];
    for ($i = 0; $i < 40; $i++) {
        $data[] = [M0 + $i * 3600, round(41.78 + $i * 0.01, 2)];
    }
    $data[] = [M0 + 39 * 3600 + 84484, $wrong];
    for ($i = 0; $i < 9; $i++) {
        $data[] = [M0 + 39 * 3600 + 86748 + $i * 3600, round(42.17 + $i * 0.01, 2)];
    }
    return $data;
}

TestKit::test('Fehlwert kurz nach Beginn des Zeitraums: löschen, zurücknehmen', function ()
{
    $data = rareCounter(4198522.0);
    [$id, $module] = setupModule($data);
    $module->setProperty('Variables', '[]');
    //Im Zeitraum liegt vor dem Fehlwert nur ein einziger Wert
    $findings = runAutomatic($module, M0 + 39 * 3600 - 60, M0 + 10 * 86400);
    TestKit::same(['spike'], array_column($findings, 'Type'));
    TestKit::same(true, $findings[0]['Sure']);
    TestKit::same(4198522.0, (float) $findings[0]['FirstValue']);
    $before = Mini::$archive[$id];
    $module->SelectAll(true);
    $module->Repair(true);
    TestKit::same([], $module->GetFindings());
    TestKit::same(count($before) - 1, count(Mini::$archive[$id]));
    TestKit::true(max(Mini::$archive[$id]) < 43.0);
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same($before, Mini::$archive[$id]);
});

TestKit::test('Fehlwert kurz vor dem Ende des Zeitraums: Ausreißer statt bleibender Sprung', function ()
{
    $wrong = M0 + 39 * 3600 + 84484;
    //Ende nach dem Fehlwert, einmal noch vor und einmal nach dem ersten richtigen Wert
    foreach ([60, 86748 - 84484 + 60] as $after) {
        [$id, $module] = setupModule(rareCounter(4198522.0));
        $module->setProperty('Variables', '[]');
        $findings = runAutomatic($module, M0 + 35 * 3600, $wrong + $after);
        TestKit::same(['spike'], array_column($findings, 'Type'));
        TestKit::same($wrong, $findings[0]['From']);
        $module->SelectAll(true);
        $module->Repair(true);
        TestKit::true(max(Mini::$archive[$id]) < 43.0);
    }
});

TestKit::test('Befunde nach dem Zeitraum erscheinen nicht', function ()
{
    [, $module] = setupModule(rareCounter(4198522.0));
    $module->setProperty('Variables', '[]');
    TestKit::same([], runAutomatic($module, M0, M0 + 39 * 3600 + 60));
});

TestKit::test('Werte nach einem Zeitpunkt: die ersten zuerst, auch über große Abstände', function ()
{
    $records = [[M0, 1.0], [M0 + 100, 2.0], [M0 + 5 * 86400, 3.0], [M0 + 60 * 86400, 4.0]];
    [$id] = setupModule($records);
    $archive = new ArchivDoktor\SymconArchive(IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}')[0]);
    TestKit::same(array_slice($records, 1, 2), $archive->readAfter($id, M0, M0 + 90 * 86400, 2));
    TestKit::same(array_slice($records, 1), $archive->readAfter($id, M0, M0 + 90 * 86400, 10));
    TestKit::same([$records[1]], $archive->readAfter($id, M0, M0 + 86400, 10));
    TestKit::same([], $archive->readAfter($id, M0, M0, 10));
});

TestKit::test('Befunde vor dem Zeitraum erscheinen nicht', function ()
{
    [, $module] = setupModule(rareCounter(4198522.0));
    $module->setProperty('Variables', '[]');
    TestKit::same([], runAutomatic($module, M0 + 39 * 3600 + 86748 + 3600, M0 + 10 * 86400));
});

/**
 * Summenzähler zu rareCounter(): übernimmt den Fehlwert 10 s später und behält ihn. Wird er korrigiert,
 * fällt er nach acht Werten auf den richtigen Stand zurück.
 */
function totalCounter(float $jump, bool $corrected, float $factor = 1.0): array
{
    $data = [];
    for ($i = 0; $i < 50; $i++) {
        $data[] = [M0 + $i * 2400 + 10, round((363.5 + $i * 0.01) * $factor, 2)];
    }
    $wrong = M0 + 39 * 3600 + 84484 + 10;
    for ($i = 0; $i < 8; $i++) {
        $data[] = [$wrong + $i * 3600, round((364.0 + $jump + $i * 0.01) * $factor, 2)];
    }
    if ($corrected) {
        for ($i = 0; $i < 5; $i++) {
            $data[] = [$wrong + (8 + $i) * 3600, round((364.08 + $i * 0.01) * $factor, 2)];
        }
    }
    return $data;
}

/** @return array Befunde je Variable: [ID => [Typ => Befund]] */
function byVariable(array $findings): array
{
    $out = [];
    foreach ($findings as $f) {
        $out[$f['VariableID']][$f['Type']] = $f;
    }
    return $out;
}

TestKit::test('Folgefehler: Summenzähler steht noch falsch, nur gemeldet', function ()
{
    $jump = 4198522.0 - 42.17;
    [$source, $module] = setupModule(rareCounter(4198522.0));
    $total = Mini::counter(totalCounter($jump, false));
    $other = Mini::counter(totalCounter(0.0, false));
    $module->setProperty('Variables', '[]');
    $found = byVariable(runAutomatic($module, M0, M0 + 10 * 86400));
    TestKit::same(['spike'], array_keys($found[$source]));
    TestKit::same(['follow'], array_keys($found[$total]));
    TestKit::same('none', $found[$total]['follow']['Action']);
    TestKit::same($source, $found[$total]['follow']['SourceID']);
    TestKit::true(!isset($found[$other]));
    TestKit::true(strpos($module->fields['PopupText']['caption'], '1 Folgefehler') !== false, $module->fields['PopupText']['caption']);
    TestKit::true(strpos($module->fields['Findings']['values'], 'erst Z') !== false);
});

TestKit::test('Folgefehler: korrigierter Summenzähler wird verschoben und lässt sich zurücknehmen', function ()
{
    $jump = 4198522.0 - 42.17;
    //Einheit kWh, Wh und ein nicht eingetragener Zähler bei Prüfung nach Liste
    foreach ([['kWh', 1.0, true], ['Wh', 1000.0, true], ['kWh', 1.0, false]] as [$unit, $factor, $auto]) {
        [$source, $module] = setupModule(rareCounter(4198522.0), 0.0);
        Mini::$presentations[$source] = ['SUFFIX' => ' kWh'];
        $total = Mini::counter(totalCounter($jump, true, $factor));
        Mini::$presentations[$total] = ['SUFFIX' => ' ' . $unit];
        $found = byVariable($auto ? runAutomatic($module, M0, M0 + 10 * 86400) : $module->AnalyzeRange(M0, M0 + 10 * 86400));
        $follow = $found[$total]['follow'] ?? null;
        TestKit::true($follow !== null, $unit);
        TestKit::same(['shift', 8], [$follow['Action'], $follow['Count']], $unit);
        $before = Mini::$archive[$total];
        //Nie automatisch angehakt
        $module->SelectAll(true);
        TestKit::same([$source], array_column(array_filter($module->GetFindings(), function ($f)
        {
            return $f['Repair'];
        }), 'VariableID'));
        $module->SelectAll(false);
        $module->SetSelected($follow['ID'], true);
        $module->Repair(true);
        TestKit::true(max(Mini::$archive[$total]) < 365.0 * $factor, $unit);
        $values = array_values(Mini::$archive[$total]);
        $sorted = $values;
        sort($sorted);
        TestKit::same($sorted, $values, 'steigt durchgehend ' . $unit);
        $module->Undo($module->GetJournal()[0]['ID'], true);
        TestKit::same($before, Mini::$archive[$total]);
    }
});

TestKit::test('Folgefehler wird auch gefunden, wenn die Ursache schon repariert ist', function ()
{
    [$source, $module] = setupModule(rareCounter(4198522.0));
    $total = Mini::counter(totalCounter(4198522.0 - 42.17, true));
    $module->setProperty('Variables', '[]');
    runAutomatic($module, M0, M0 + 10 * 86400);
    $module->SelectAll(true);
    $module->Repair(true);
    $found = byVariable(runAutomatic($module, M0, M0 + 10 * 86400));
    TestKit::same([$total], array_keys($found));
    TestKit::same($source, $found[$total]['follow']['SourceID']);
});

TestKit::test('Folgefehler: anderer Sprung, andere Zeit oder normaler Zuwachs zählen nicht', function ()
{
    $jump = 4198522.0 - 42.17;
    [, $module] = setupModule(rareCounter(4198522.0));
    $ids = [Mini::counter(totalCounter($jump * 1.05, false))];
    $late = array_map(function ($r)
    {
        return [$r[0] + 8 * 3600, $r[1]];
    }, totalCounter($jump, false));
    $ids[] = Mini::counter($late);
    $module->setProperty('Variables', '[]');
    $found = byVariable(runAutomatic($module, M0, M0 + 10 * 86400));
    foreach ($ids as $id) {
        TestKit::true(!isset($found[$id]['follow']), '#' . $id);
    }
});

/** Viertelstundenpreis: um Mitternacht 999,99, eine halbe Minute später der neue Preis (nicht der alte) */
function priceSeries(int $days): array
{
    $data = [];
    for ($i = 0; $i < $days * 96; $i++) {
        $price = round(30 + 8 * sin($i / 15) + ($i % 7) * 0.3, 2);
        if ($i > 0 && $i % 96 == 0) {
            $data[] = [M0 + $i * 900, 999.99];
            $data[] = [M0 + $i * 900 + 31, $price];
        } else {
            $data[] = [M0 + $i * 900, $price];
        }
    }
    return $data;
}

TestKit::test('Wiederkehrender Fehlerwert: ein Befund, zusammen löschen und zurücknehmen', function ()
{
    [$id, $module] = setupGauge(priceSeries(8), 0.0, 0.0);
    $module->setProperty('Variables', '[]');
    $f = runAutomatic($module, M0, M0 + 9 * 86400);
    TestKit::same([['repeat', 7, false]], array_map(function ($f)
    {
        return [$f['Type'], $f['Count'], $f['Sure']];
    }, $f));
    TestKit::true(strpos(findingRows($module)[0]['Detail'], '7-mal') !== false);
    //nie von selbst gewählt
    $module->SelectAll(true);
    TestKit::same([false], array_column($module->GetFindings(), 'Repair'));
    $before = Mini::$archive[$id];
    $module->SetSelected($f[0]['ID'], true);
    TestKit::true(strpos($module->Preview(), '7 Wert(e)') !== false);
    TestKit::same($before, Mini::$archive[$id]);
    $module->Repair(true);
    TestKit::same(count($before) - 7, count(Mini::$archive[$id]));
    TestKit::true(max(Mini::$archive[$id]) < 50);
    TestKit::same([], $module->GetFindings());
    TestKit::same(1, count($module->GetJournal()));
    $module->Undo($module->GetJournal()[0]['ID'], true);
    TestKit::same($before, Mini::$archive[$id]);
});

TestKit::test('Wiederkehrender Fehlerwert: gelöscht wird nur im Zeitraum, geänderte Stellen bleiben', function ()
{
    [$id, $module] = setupGauge(priceSeries(8), 0.0, 0.0);
    $module->setProperty('Variables', '[]');
    $f = runAutomatic($module, M0 + 2 * 86400 + 3600, M0 + 5 * 86400 + 3600);
    TestKit::same([3], array_column($f, 'Count'));
    $module->SetSelected($f[0]['ID'], true);
    Mini::$archive[$id][M0 + 4 * 86400 + 31] = 12.34;
    $module->Repair(true);
    $left = array_keys(array_filter(Mini::$archive[$id], function ($value)
    {
        return $value > 900;
    }));
    TestKit::same([1, 2, 4, 6, 7], array_map(function ($ts)
    {
        return intdiv($ts - M0, 86400);
    }, $left));
});

TestKit::test('Wiederkehrender Fehlerwert: bei Leistung kein Befund', function ()
{
    [$id, $module] = setupGauge(priceSeries(8), 0.0, 0.0);
    Mini::$presentations[$id] = ['SUFFIX' => ' W'];
    $module->setProperty('Variables', '[]');
    TestKit::same([], runAutomatic($module, M0, M0 + 9 * 86400));
});

/** Alle benannten Elemente des unteren Formularteils, auch verschachtelte */
function actionFields(ArchivDoktor $module): array
{
    $fields = [];
    $walk = function (array $items) use (&$walk, &$fields)
    {
        foreach ($items as $item) {
            if (isset($item['name'])) {
                $fields[$item['name']] = $item;
            }
            $walk($item['items'] ?? $item['popup']['items'] ?? []);
        }
    };
    $walk(json_decode($module->GetConfigurationForm(), true)['actions']);
    return $fields;
}

/** Ein eindeutiger Ausreißer, eine Lücke und ein bleibender Sprung nach unten (nur Hinweis) */
function mixedModule(): ArchivDoktor
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $data = array_merge($data, series(M0 + 5 * 3600, 30, 60, 1016.0, 3.0), series(M0 + 5 * 3600 + 1800, 30, 60, 500.0, 3.0));
    [, $module] = setupModule($data);
    $module->AnalyzeRange(M0 - 3600, M0 + 7 * 3600);
    return $module;
}

TestKit::test('Formular: ohne Befunde und Journal ist der untere Teil leer', function ()
{
    [, $module] = setupModule(series(M0, 5, 60, 1000.0, 3.0));
    $f = actionFields($module);
    foreach (['Findings', 'FilterAll', 'FilterSure', 'SelectSure', 'SelectGaps', 'ClearSelection', 'PreviewButton', 'RepairButton', 'SelectionHint', 'JournalPanel', 'DismissedPanel', 'DismissButton', 'StopCheck', 'Progress', 'ProgressText'] as $name) {
        TestKit::same(false, $f[$name]['visible'], $name);
    }
    TestKit::same('100%', $f['Progress']['width']);
});

TestKit::test('Formular: Liste wächst mit, ist farbig, Hinweise lassen sich nicht anhaken', function ()
{
    $module = mixedModule();
    $f = actionFields($module);
    TestKit::same(3, $f['Findings']['rowCount']);
    TestKit::same(true, $f['Findings']['visible']);
    TestKit::same(['#C0FFC0', '#FFFFC0', ''], array_column($f['Findings']['values'], 'rowColor'));
    TestKit::same([true, true, false], array_column($f['Findings']['values'], 'editable'));
    TestKit::same('▶ Alle (3)', $f['FilterAll']['caption']);
    TestKit::same('🟢 Eindeutige Fehler (1)', $f['FilterSure']['caption']);
    TestKit::same(true, $f['SelectGaps']['visible']);
    TestKit::same(false, $f['RepairButton']['visible']);
});

TestKit::test('Formular: Filter blendet nur aus, Haken bleiben und werden genannt', function ()
{
    $module = mixedModule();
    $module->SelectAll(true);
    $module->ShowOnly('check');
    $f = actionFields($module);
    TestKit::same(['Lücke'], array_column($f['Findings']['values'], 'TypeText'));
    TestKit::same(1, $f['Findings']['rowCount']);
    TestKit::same('Ausgewählte reparieren (1)', $f['RepairButton']['caption']);
    TestKit::same('1 ausgewählt, 1 davon gerade durch den Filter ausgeblendet.', $f['SelectionHint']['caption']);
    TestKit::same(1, $module->fields['Findings']['rowCount'], 'auch im offenen Formular');
    $module->ShowOnly('unsinn');
    TestKit::same(3, count(findingRows($module)));
    //Nach einer neuen Prüfung ist wieder alles zu sehen
    $module->ShowOnly('note');
    $module->AnalyzeRange(M0 - 3600, M0 + 7 * 3600);
    TestKit::same(3, count(findingRows($module)));
});

TestKit::test('Formular: Journal zeigt Namen, Farbe und gekürzten Inhalt', function ()
{
    $module = mixedModule();
    $module->SelectAll(true);
    $module->SelectGaps();
    $module->Repair(true);
    $f = actionFields($module);
    TestKit::same(true, $f['JournalPanel']['visible']);
    TestKit::true(strpos($f['JournalPanel']['caption'], 'Journal: 1 Einträge') !== false);
    TestKit::same(1, $f['Journal']['rowCount']);
    $row = $f['Journal']['values'][0];
    TestKit::true(strpos($row['Label'], ' und 1 weitere') !== false, $row['Label']);
    TestKit::same('', $row['rowColor']);
    TestKit::true(preg_match('/^.+ #\d+$/', $row['VariableID']) === 1, $row['VariableID']);
    $module->Undo($row['ID'], true);
    TestKit::same('#DFDFDF', actionFields($module)['Journal']['values'][0]['rowColor']);
});

TestKit::test('Formular: jedes per Modul geänderte Feld gibt es auch', function ()
{
    $module = mixedModule();
    $module->ShowCurve($module->GetFindings()[0]['ID']);
    TestKit::same([], array_values(array_diff(array_keys($module->fields), array_keys(actionFields($module)))));
});

TestKit::test('Formular: Knöpfe während der Hintergrundprüfung', function ()
{
    [, $module] = setupModule(series(M0, 60, 60, 1000.0, 3.0));
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 3600);
    $f = actionFields($module);
    TestKit::same([false, false, true, true], [$f['CheckNow']['visible'], $f['CheckRange']['visible'], $f['StopCheck']['visible'], $f['Progress']['visible']]);
    $module->StopCheck();
    TestKit::same(true, $module->fields['CheckNow']['visible']);
    TestKit::same(false, $module->fields['StopCheck']['visible']);
    TestKit::same(true, actionFields($module)['CheckNow']['visible'] ?? true);
});

TestKit::test('Fortschritt: Prozent und Restzeit nach Datenmenge, nicht nach Anzahl der Variablen', function ()
{
    [$dense, $module] = setupModule(series(M0, 8001, 1, 1000.0, 3.0));
    //Zwei Variablen: 8.000 Werte im Zeitraum und fast keine
    $small = Mini::counter([[M0, 1.0], [M0 + 8000, 2.0]], 2);
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 8000);
    $f = actionFields($module);
    TestKit::same([true, '0 % · Restzeit wird berechnet ...', 0], [$f['ProgressText']['visible'], $f['ProgressText']['caption'], $f['Progress']['current']]);

    $check = json_decode((function ()
    {
        return $this->GetBuffer('Check');
    })->call($module), true);
    $set = function (array $check) use ($module)
    {
        (function () use ($check)
        {
            $this->SetBuffer('Check', json_encode($check));
        })->call($module);
    };
    TestKit::same([$dense, $small], array_column($check['rows'], 'VariableID'));
    TestKit::same([10001, 2002], $check['weights']);
    //Erste Variable fertig nach 600 s: 83 % geschafft, noch rund 2 von 12 Minuten
    $check['position'] = 1;
    $check['started'] = time() - 600;
    $set($check);
    $f = actionFields($module);
    TestKit::same([83, '83 % · noch etwa 3 min'], [$f['Progress']['current'], $f['ProgressText']['caption']]);
    $check['started'] = time() - 60;
    $set($check);
    TestKit::same('83 % · noch weniger als 1 min', actionFields($module)['ProgressText']['caption']);
    //Zu früh für eine Schätzung
    $check['started'] = time() - 5;
    $set($check);
    TestKit::same('83 % · Restzeit wird berechnet ...', actionFields($module)['ProgressText']['caption']);
    //Zweiter Durchgang
    $set($check + ['counters' => [1]]);
    TestKit::same('99 % · gleich fertig', actionFields($module)['ProgressText']['caption']);

    $module->StopCheck();
    TestKit::same(false, $module->fields['ProgressText']['visible']);
    TestKit::same(false, actionFields($module)['ProgressText']['visible']);
});

TestKit::test('Kein Fehler: angehakter Befund bleibt bei der nächsten Prüfung weg, übersteht Übernehmen, lässt sich zurückholen', function ()
{
    $module = mixedModule();
    $all = count($module->GetFindings());
    $spike = array_values(array_filter($module->GetFindings(), function ($f)
    {
        return $f['Type'] === 'spike';
    }))[0];
    $archive = Mini::$archive;
    $module->SetSelected($spike['ID'], true);
    TestKit::same([true, 'Kein Fehler (1)'], [actionFields($module)['DismissButton']['visible'], actionFields($module)['DismissButton']['caption']]);
    $module->DismissSelected();
    TestKit::same($all - 1, count($module->GetFindings()), 'sofort aus der Liste');
    TestKit::same($archive, Mini::$archive, 'Archiv unberührt');
    $f = actionFields($module);
    TestKit::same([true, 1], [$f['DismissedPanel']['visible'], count($f['Dismissed']['values'])]);

    $module->ApplyChanges();
    //Anderer Zeitraum, gleicher Befund
    $module->AnalyzeRange(M0 - 7200, M0 + 8 * 3600);
    TestKit::same($all - 1, count($module->GetFindings()), 'auch bei der nächsten Prüfung');
    TestKit::same(false, in_array($spike['ID'], array_column($module->GetFindings(), 'ID'), true));
    TestKit::true(strpos($module->fields['PopupText']['caption'], '1 als „kein Fehler“ markierte') !== false, $module->fields['PopupText']['caption']);

    $module->Undismiss($module->GetDismissed()[0]['Key']);
    TestKit::same(false, actionFields($module)['DismissedPanel']['visible']);
    $module->AnalyzeRange(M0 - 3600, M0 + 7 * 3600);
    TestKit::same($all, count($module->GetFindings()));
});

TestKit::test('Kein Fehler: steht später ein anderer Wert dort, wird er gemeldet', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $module->AnalyzeRange(M0, M0 + 3600);
    TestKit::same(1, count($module->GetFindings()));
    $module->Dismiss($module->GetFindings()[0]['ID']);
    $module->AnalyzeRange(M0, M0 + 3600);
    TestKit::same(0, count($module->GetFindings()));
    Mini::$archive[$variableID][M0 + 600] = 5.0;
    $module->AnalyzeRange(M0, M0 + 3600);
    TestKit::same(1, count($module->GetFindings()));
});

TestKit::test('Kein Fehler: reine Hinweise über die Kurve', function ()
{
    $module = mixedModule();
    $notes = array_values(array_filter($module->GetFindings(), function ($f)
    {
        return $f['Action'] === 'none';
    }));
    TestKit::true(count($notes) > 0);
    $all = count($module->GetFindings());
    $module->ShowCurve($notes[0]['ID']);
    $module->DismissShown();
    TestKit::same(false, $module->fields['CurvePopup']['visible']);
    TestKit::same($all - 1, count($module->GetFindings()));
    $module->AnalyzeRange(M0 - 3600, M0 + 7 * 3600);
    TestKit::same($all - 1, count($module->GetFindings()));
});

TestKit::test('Kein Fehler: dieselbe Stelle kommt nicht als Folgefehler zurück, der andere Zähler wird weiter gemeldet', function ()
{
    //Zwei Zähler mit demselben Ausreißer nach unten zur selben Zeit
    $data = series(M0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $other = Mini::counter($data);
    foreach ([$variableID, $other] as $id) {
        Mini::$presentations[$id] = ['SUFFIX' => ' kWh'];
    }
    $found = byVariable(runAutomatic($module, M0, M0 + 3600));
    TestKit::same([['spike'], ['spike']], [array_keys($found[$variableID]), array_keys($found[$other])]);
    $module->Dismiss($found[$variableID]['spike']['ID']);
    $found = byVariable(runAutomatic($module, M0, M0 + 3600));
    TestKit::true(!isset($found[$variableID]), json_encode($found[$variableID] ?? []));
    TestKit::same(['spike'], array_keys($found[$other]));
});

TestKit::test('Kein Fehler: ohne Auswahl oder mit unbekanntem Eintrag passiert nichts', function ()
{
    $module = mixedModule();
    $all = count($module->GetFindings());
    $module->DismissSelected();
    $module->Dismiss('gibt es nicht');
    $module->DismissShown();
    $module->Undismiss('');
    TestKit::same([$all, []], [count($module->GetFindings()), $module->GetDismissed()]);
});

TestKit::test('Kein Fehler: gelöschte Variable räumt ihre Markierung weg, Ausblenden wirkt', function ()
{
    $module = mixedModule();
    $module->Dismiss($module->GetFindings()[0]['ID']);
    $module->setProperty('FormLayout', json_encode([['Key' => 'dismissed', 'Hidden' => true]]));
    TestKit::same(false, actionFields($module)['DismissedPanel']['visible']);
    $module->Dismiss($module->GetFindings()[0]['ID']);
    TestKit::same(2, count($module->GetDismissed()));
    unset(Mini::$variables[$module->GetFindings()[0]['VariableID']]);
    $module->Undismiss($module->GetDismissed()[0]['Key']);
    TestKit::same([], $module->GetDismissed());
});

TestKit::test('Kurve: gültiges Bild, Fehlwert rot, Lücke als Fläche', function ()
{
    $module = mixedModule();
    $svg = function (string $type) use ($module): string
    {
        foreach ($module->GetFindings() as $finding) {
            if ($finding['Type'] === $type) {
                return base64_decode(explode(',', $module->ShowCurve($finding['ID']))[1]);
            }
        }
        return '';
    };
    $spike = $svg('spike');
    TestKit::true(simplexml_load_string($spike) !== false);
    TestKit::same(1, substr_count($spike, 'fill="#d62828"'));
    $gap = $svg('gap');
    TestKit::same(0, substr_count($gap, 'fill="#d62828"'));
    TestKit::true(strpos($gap, '#fff3c4') !== false);
    TestKit::true(strpos($module->fields['CurveText']['caption'], 'Lücke') !== false);
    TestKit::same('', $module->ShowCurve('gibt es nicht'));
});

TestKit::test('Kurve: geplante Stützwerte sind genau die, die Reparieren schreibt', function ()
{
    //2 Stunden Lücke, 300 s Schrittweite
    [$variableID, $module] = setupModule(array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 9000, 30, 60, 1008.0, 3.0)));
    $module->AnalyzeRange(M0 - 3600, M0 + 4 * 3600);
    $gap = array_values(array_filter($module->GetFindings(), function ($f)
    {
        return $f['Type'] === 'gap';
    }))[0];
    $before = Mini::$archive[$variableID];
    $svg = base64_decode(explode(',', $module->ShowCurve($gap['ID']))[1]);
    TestKit::same($before, Mini::$archive[$variableID], 'nur lesen');
    TestKit::same(false, $module->GetFindings()[0]['Repair'], 'kein Haken gesetzt');
    TestKit::true(simplexml_load_string($svg) !== false);
    $module->SetSelected($gap['ID'], true);
    $module->Repair(true);
    $added = count(Mini::$archive[$variableID]) - count($before);
    TestKit::true($added > 10, (string) $added);
    TestKit::same($added, substr_count($svg, 'r="3" fill="#2a9d4b"'));
    TestKit::same(1, substr_count($svg, 'stroke="#2a9d4b"'));
    $text = $module->fields['CurveText']['caption'];
    TestKit::true(strpos($text, 'Grün: ' . $added . ' geplante Stützwerte (linear)') !== false, $text);
});

TestKit::test('Kurve: ohne mögliche Stützwerte steht der Grund da, Ausreißer bekommen kein Grün', function ()
{
    $module = mixedModule();
    foreach ($module->GetFindings() as $finding) {
        if ($finding['Type'] !== 'gap') {
            TestKit::same(false, strpos(base64_decode(explode(',', $module->ShowCurve($finding['ID']))[1]), '#2a9d4b'));
            TestKit::same(false, strpos($module->fields['CurveText']['caption'], 'Grün'));
        }
    }
    //Archiv seit der Prüfung geändert
    [$variableID, $module] = setupModule(array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 9000, 30, 60, 1008.0, 3.0)));
    $module->AnalyzeRange(M0 - 3600, M0 + 4 * 3600);
    Mini::$archive[$variableID][M0 + 5000] = 1004.0;
    ksort(Mini::$archive[$variableID]);
    foreach ($module->GetFindings() as $finding) {
        if ($finding['Type'] === 'gap') {
            TestKit::same(false, strpos(base64_decode(explode(',', $module->ShowCurve($finding['ID']))[1]), '#2a9d4b'));
            TestKit::true(strpos($module->fields['CurveText']['caption'], 'übersprungen') !== false);
        }
    }
});

TestKit::test('Kurve: lange flache Abschnitte nennen Dauer und Zuwachs, übliche Abstände nicht', function ()
{
    $data = array_merge(series(M0, 30, 600, 20.0, 0.06), [[M0 + 5 * 86400, 22.29]], series(M0 + 20 * 86400, 30, 600, 25.23, 0.06));
    [$variableID, $module] = setupModule($data);
    Mini::$presentations[$variableID] = ['SUFFIX' => ' kWh'];
    $module->AnalyzeRange(M0 - 3600, M0 + 21 * 86400);
    $gaps = array_values(array_filter($module->GetFindings(), function ($f)
    {
        return $f['Type'] === 'gap';
    }));
    TestKit::same(2, count($gaps), 'beide Abschnitte sind Lücken');
    $svg = base64_decode(explode(',', $module->ShowCurve($gaps[0]['ID']))[1]);
    TestKit::true(simplexml_load_string($svg) !== false);
    //2 Abschnitte mit je 2 Zeilen
    TestKit::same(4, substr_count($svg, 'text-anchor="middle"'));
    TestKit::true(strpos($svg, '>4,8 Tage<') !== false && strpos($svg, '>15 Tage<') !== false, $svg);
    TestKit::true(strpos($svg, '>+2,94 kWh<') !== false, $svg);
    preg_match_all('/<text x="[\d.]+" y="([\d.]+)" text-anchor="middle"/', $svg, $m);
    TestKit::true(min($m[1]) > 0 && max($m[1]) <= 290, 'im Bild: ' . implode(' ', $m[1]));
    //Gleichmäßige Werte, auch wenige und weit auseinander: keine Beschriftung
    $even = ArchivDoktor\CurveImage::svg([[M0, 1.0], [M0 + 100, 2.0], [M0 + 200, 3.0]], M0, M0 + 100, true, 'strval', [], function ()
    {
        return ['x'];
    });
    TestKit::same(0, substr_count($even, 'text-anchor="middle"'));
});

TestKit::test('Kurve: sehr viele Stützwerte bleiben ein kleines Bild', function ()
{
    $planned = [];
    for ($i = 1; $i < 5000; $i++) {
        $planned[] = [M0 + $i * 300, 1000 + $i * 0.001];
    }
    $svg = ArchivDoktor\CurveImage::svg([[M0, 1000.0], [M0 + 1500000, 1005.0]], M0, M0 + 1500000, true, 'strval', $planned);
    TestKit::true(simplexml_load_string($svg) !== false);
    TestKit::same(0, substr_count($svg, 'r="3"'));
    TestKit::true(strlen($svg) < 20000, (string) strlen($svg));
    //Die Linie endet auf dem ersten Wert nach der Lücke
    TestKit::same(1, preg_match('/H880\.0V34\.0" fill="none" stroke="#2a9d4b"/', $svg));
});

TestKit::test('Kurve: ein einzelner Wert und gleiche Werte stören nicht', function ()
{
    $number = function (float $v)
    {
        return (string) $v;
    };
    TestKit::same('', ArchivDoktor\CurveImage::svg([], 1, 2, false, $number));
    foreach ([[[M0, 5.0]], [[M0, 5.0], [M0 + 60, 5.0]]] as $records) {
        $svg = ArchivDoktor\CurveImage::svg($records, M0, M0, false, $number);
        TestKit::true(simplexml_load_string($svg) !== false);
        TestKit::same(0, preg_match('/nan|inf/i', $svg));
    }
});

TestKit::test('Archiv: stückweises Lesen liefert dasselbe wie am Stück, auch bei wechselnder Dichte', function ()
{
    //Selten, dann 30.000 Werte im Sekundentakt, dann wieder selten
    $data = array_merge(series(M0, 20, 3600, 1.0, 1.0), series(M0 + 80000, 30000, 1, 100.0, 1.0), series(M0 + 200000, 50, 7200, 90000.0, 1.0));
    [$id] = setupModule($data);
    $archive = new ArchivDoktor\SymconArchive(Mini::ARCHIVE_ID);
    TestKit::true($archive->read($id, M0 + 5, M0 + 900000) === iterator_to_array($archive->stream($id, M0 + 5, M0 + 900000), false));
    TestKit::same(3, count($archive->readAfter($id, M0 + 79000, M0 + 900000, 3)));
    TestKit::same(M0 + 80000, $archive->readAfter($id, M0 + 79000, M0 + 900000, 3)[0][0]);
    TestKit::same([], $archive->readAfter($id, M0 + 900000, M0 + 1900000, 3));
});

TestKit::test('Automatik: nach einem harten Abbruch geht es ohne die Variable weiter', function ()
{
    $data = series(M0, 30, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    [$bad, $module] = setupModule($data);
    $good = Mini::counter($data, 2);
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 3600);
    //So sieht es aus, wenn PHP mitten in der Variable gestorben ist
    (function () use ($bad)
    {
        $this->SetBuffer('Current', (string) $bad);
    })->call($module);
    for ($i = 0; $i < 100 && $module->timers['Check'] > 0; $i++) {
        $module->ContinueCheck();
    }
    TestKit::same(0, $module->timers['Check']);
    TestKit::same([$good], array_values(array_unique(array_column($module->GetFindings(), 'VariableID'))));
    TestKit::true(strpos($module->fields['PopupText']['caption'], '#' . $bad . ': Die Prüfung wurde vom System abgebrochen') !== false);
    //Beim nächsten Mal ist sie wieder dabei
    $module->AnalyzeRange(M0, M0 + 3600);
    for ($i = 0; $i < 100 && $module->timers['Check'] > 0; $i++) {
        $module->ContinueCheck();
    }
    TestKit::same(2, count(array_unique(array_column($module->GetFindings(), 'VariableID'))));
});

function attribute(ArchivDoktor $module, string $name, ?string $value = null): string
{
    return (function () use ($name, $value)
    {
        if ($value !== null) {
            $this->WriteAttributeString($name, $value);
        }
        return $this->ReadAttributeString($name);
    })->call($module);
}

/** Drei Zähler mit je einem Ausreißer, Prüfung gestartet und nach dem ersten Zähler gesichert */
function interruptedCheck(): array
{
    $data = series(M0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    [, $module] = setupModule($data);
    Mini::counter($data);
    Mini::counter($data);
    foreach (array_keys(Mini::$variables) as $id) {
        Mini::$presentations[$id] = ['SUFFIX' => ' kWh'];
    }
    $module->setProperty('AutoAll', true);
    $module->ApplyChanges();
    $module->AnalyzeRange(M0, M0 + 3600);
    //Den Stand nach dem ersten Zähler nachstellen
    $saved = json_decode(attribute($module, 'Checkpoint'), true);
    $first = $saved['check']['rows'][0];
    $result = (function () use ($first)
    {
        return $this->checkRow(Mini::ARCHIVE_ID, $first, M0, M0 + 3600, function ()
        {
        });
    })->call($module);
    $saved['check']['position'] = 1;
    $saved['check']['checked'] = 1;
    $saved['check']['findings'] = $result['findings'];
    attribute($module, 'Checkpoint', json_encode($saved));
    return [$module, $saved];
}

function finishCheck(ArchivDoktor $module): array
{
    for ($i = 0; $i < 100 && $module->timers['Check'] > 0; $i++) {
        $module->ContinueCheck();
    }
    return $module->GetFindings();
}

TestKit::test('Neustart: Befunde, Haken und Zusammenfassung bleiben, reparieren geht danach', function ()
{
    $data = series(M0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    [$variableID, $module] = setupModule($data);
    $found = $module->AnalyzeRange(M0, M0 + 3600);
    $module->SetSelected($found[0]['ID'], true);
    $status = $module->fields['CheckStatus']['caption'];
    foreach ([true, false] as $kernel) {
        $before = $module->GetFindings();
        $module->restart($kernel);
        TestKit::same($before, $module->GetFindings());
        TestKit::true(strpos($module->GetConfigurationForm(), json_encode($status)) !== false, 'Zusammenfassung');
        TestKit::same(0, $module->timers['Check']);
    }
    $module->Repair(true);
    TestKit::true(!isset(Mini::$archive[$variableID][M0 + 1800]), 'Wert gelöscht');
    TestKit::same([], $module->GetFindings());
    $module->restart();
    TestKit::same([], $module->GetFindings());
});

TestKit::test('Übernehmen: nur geänderte Prüfeinstellungen verwerfen die Liste', function ()
{
    $data = series(M0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    [, $module] = setupModule($data);
    TestKit::same(1, count($module->AnalyzeRange(M0, M0 + 3600)));
    $module->setProperty('JournalCount', 50);
    $module->ApplyChanges();
    TestKit::same(1, count($module->GetFindings()));
    $module->setProperty('MaxGap', 1200);
    $module->ApplyChanges();
    TestKit::same([], $module->GetFindings());
    $module->restart();
    TestKit::same([], $module->GetFindings());
});

TestKit::test('Neustart: unterbrochene Prüfung läuft an derselben Stelle weiter', function ()
{
    foreach ([true, false] as $kernel) {
        [$module] = interruptedCheck();
        $first = array_key_first(Mini::$variables);
        //Der erste Zähler ist schon geprüft, eine neue Prüfung fände dort jetzt nichts mehr
        unset(Mini::$archive[$first][M0 + 1800]);
        $module->restart($kernel);
        TestKit::true($module->timers['Check'] > 0, 'Prüfung wartet auf Fortsetzung');
        TestKit::same(true, $module->fields['StopCheck']['visible']);
        TestKit::same(3, count(finishCheck($module)));
        TestKit::same('', attribute($module, 'Checkpoint'));
        $module->restart($kernel);
        TestKit::same(0, $module->timers['Check'], 'fertige Prüfung startet nicht erneut');
        TestKit::same(3, count($module->GetFindings()));
    }
});

TestKit::test('Neustart: vor dem Start des Kernels wird noch nicht weitergeprüft', function ()
{
    [$module] = interruptedCheck();
    (function ()
    {
        $this->SetBuffer('Check', '');
        $this->SetBuffer('Loaded', '');
        $this->SetTimerInterval('Check', 0);
    })->call($module);
    Mini::$runlevel = KR_INIT;
    $module->ApplyChanges();
    TestKit::same(0, $module->timers['Check']);
    $module->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
    TestKit::true($module->timers['Check'] > 0);
});

TestKit::test('Neustart: zu alte oder mehrfach gescheiterte Prüfung wird beendet und das gesagt', function ()
{
    [$module, $saved] = interruptedCheck();
    $saved['saved'] = time() - 7200;
    attribute($module, 'Checkpoint', json_encode($saved));
    $module->restart();
    TestKit::same(0, $module->timers['Check']);
    TestKit::true(strpos($module->fields['CheckStatus']['caption'], 'durch einen Neustart unterbrochen') !== false);

    //Immer wieder Neustart, ohne dass die Prüfung vorankommt
    [$module] = interruptedCheck();
    for ($i = 0; $i < 3; $i++) {
        $module->restart();
        TestKit::true($module->timers['Check'] > 0, 'Versuch ' . $i);
    }
    $module->restart();
    TestKit::same(0, $module->timers['Check']);
    TestKit::same('', attribute($module, 'Checkpoint'));
});

TestKit::test('Neustart: angehaltene Prüfung bleibt angehalten, Übernehmen stört eine laufende nicht', function ()
{
    [$module] = interruptedCheck();
    $module->ApplyChanges();
    TestKit::true($module->timers['Check'] > 0, 'läuft weiter');
    $module->StopCheck();
    $module->restart();
    TestKit::same(0, $module->timers['Check']);
});

/**
 * Zähler mit 0,1-kWh-Schritten, dazwischen Pausen mit unterschiedlich großem Zuwachs.
 */
function pausedCounter(int $seed): array
{
    mt_srand($seed);
    [$ts, $value, $out] = [M0, 1000.0, []];
    for ($i = 0; $i < 400; $i++) {
        $out[] = [$ts, round($value, 1)];
        $pause = mt_rand(0, 9) == 0;
        $ts += $pause ? mt_rand(950, 5000) : mt_rand(60, 400);
        $value += $pause ? mt_rand(2, 25) / 10 : mt_rand(1, 4) / 10;
    }
    return $out;
}

TestKit::test('Auffüllen: Pausen daneben werden dadurch nicht zu neuen Lücken', function ()
{
    $repaired = 0;
    for ($seed = 1; $seed <= 25; $seed++) {
        [$variableID, $module] = setupModule(pausedCounter($seed));
        $module->AnalyzeRange(M0 - 3600, M0 + 6 * 86400);
        $gaps = array_values(array_filter($module->GetFindings(), function ($f)
        {
            return $f['Type'] === 'gap';
        }));
        if (count($gaps) == 0) {
            continue;
        }
        //Alle, und bei jedem zweiten Durchlauf nur eine: Die übrigen müssen genau so stehen bleiben
        $chosen = $seed % 2 ? array_column($gaps, 'ID') : [$gaps[0]['ID']];
        $expected = array_values(array_diff(array_column($module->GetFindings(), 'ID'), $chosen));
        $before = array_column($module->GetFindings(), 'ID');
        foreach ($chosen as $id) {
            $module->SetSelected($id, true);
        }
        $module->Repair(true);
        TestKit::same($expected, array_column($module->GetFindings(), 'ID'), 'Reihe ' . $seed);
        $repaired += count($chosen);
        //Zurückgenommen: Die Lücken sind wieder da
        $module->Undo($module->GetJournal()[0]['ID'], true);
        $module->AnalyzeRange(M0 - 3600, M0 + 6 * 86400);
        TestKit::same($before, array_column($module->GetFindings(), 'ID'), 'zurück ' . $seed);
    }
    TestKit::true($repaired > 20, 'genug Lücken: ' . $repaired);
});

TestKit::test('Auffüllen: ein Ausreißer direkt nach den Stützwerten wird weiter gefunden', function ()
{
    [$variableID, $module] = setupModule(array_merge(series(M0, 30, 60, 1000.0, 3.0), series(M0 + 9000, 30, 60, 1008.0, 3.0)));
    $module->AnalyzeRange(M0 - 3600, M0 + 4 * 3600);
    $module->SelectGaps();
    $module->Repair(true);
    TestKit::same([], $module->GetFindings());
    foreach ([M0 + 9000, M0 + 9060] as $ts) {
        $good = Mini::$archive[$variableID][$ts];
        foreach ([0.0, 90000.0] as $bad) {
            Mini::$archive[$variableID][$ts] = $bad;
            $module->AnalyzeRange(M0 - 3600, M0 + 4 * 3600);
            TestKit::same([[$ts, 'spike']], array_map(function ($f)
            {
                return [$f['From'], $f['Type']];
            }, $module->GetFindings()));
        }
        Mini::$archive[$variableID][$ts] = $good;
    }
});

TestKit::test('PHP-Funktionen, die nicht jedes Symcon kennt, nur mit function_exists', function ()
{
    $sources = '';
    foreach (array_merge(glob(__DIR__ . '/../libs/*.php'), [__DIR__ . '/../ArchivDoktor/module.php']) as $file) {
        $sources .= file_get_contents($file);
    }
    $guarded = preg_replace('/if \(function_exists\(\'(\w+)\'\)\) \{\s*\1\([^;]*\);\s*\}/', '', $sources, -1, $count);
    TestKit::same(1, $count);
    TestKit::same(0, preg_match_all('/\b(set_time_limit|ini_set|ignore_user_abort|memory_get_usage|exec|shell_exec)\s*\(/', $guarded));
});

/**
 * Tageszähler ab Mitternacht, dessen erster Wert schon gezählt hat. Der 25.10.2026 hat 25 Stunden.
 */
function lateDailyCounter(int $days, int $interval, int $seed): array
{
    mt_srand($seed);
    $records = [];
    $start = strtotime('2026-10-20');
    for ($day = 0; $day < $days; $day++) {
        $sum = 0.0;
        $end = strtotime('+' . ($day + 1) . ' day', $start);
        for ($t = strtotime('+' . $day . ' day', $start) + mt_rand(1, intdiv($interval, 2)); $t < $end; $t += $interval) {
            $sum = round($sum + mt_rand(1, 30) / 1000 * $interval / 300, 3);
            $records[] = [$t, $sum];
        }
    }
    return $records;
}

function automaticFindings(array $records): array
{
    Mini::reset();
    Mini::counter($records);
    $module = new ArchivDoktor(Mini::id());
    $module->Create();
    $module->ApplyChanges();
    $module->AnalyzeRange($records[0][0], end($records)[0] + 1);
    for ($i = 0; $i < 3; $i++) {
        $module->ContinueCheck();
    }
    return $module->GetFindings();
}

TestKit::test('Tageszähler, der nicht bei 0 anfängt: kein Rücksprung, auch bei Zeitumstellung', function ()
{
    foreach ([300, 900, 3600, 21600] as $interval) {
        for ($seed = 1; $seed <= 5; $seed++) {
            TestKit::same([], automaticFindings(lateDailyCounter(10, $interval, $seed)), $interval . '/' . $seed);
        }
    }
});

TestKit::test('Tageszähler, der nicht bei 0 anfängt: nur der falsche Wert wird vorgeschlagen', function ()
{
    foreach ([300, 900, 3600] as $interval) {
        for ($seed = 1; $seed <= 5; $seed++) {
            $records = lateDailyCounter(10, $interval, $seed);
            $i = intdiv(count($records), 2) + 3;
            $records[$i][1] = 48000.5;
            $found = array_map(function ($f)
            {
                return [$f['From'], $f['To'], $f['Type']];
            }, automaticFindings($records));
            TestKit::same([[$records[$i][0], $records[$i][0], 'spike']], $found, $interval . '/' . $seed);
        }
    }
});

TestKit::test('Zurückfallen mitten am Tag bleibt beim Tageszähler ein Hinweis, normaler Zähler ist kein Tageszähler', function ()
{
    $records = lateDailyCounter(10, 900, 1);
    //Ab Mittag des sechsten Tages fehlt die Hälfte
    $noon = strtotime('2026-10-26 12:00');
    $level = null;
    foreach ($records as &$r) {
        if ($r[0] >= $noon && $r[0] < strtotime('2026-10-27')) {
            $level = $level ?? $r[1] / 2;
            $r[1] = round($r[1] - $level, 3);
        }
    }
    unset($r);
    TestKit::same([['drop', 'none']], array_map(function ($f)
    {
        return [$f['Type'], $f['Action']];
    }, automaticFindings($records)));
    //Zählertausch genau um Mitternacht auf einen anderen Stand: weiter ein Rücksprung
    $swap = array_merge(series(strtotime('2026-11-02'), 480, 900, 1000.0, 0.5), series(strtotime('2026-11-07'), 480, 900, 500.0, 0.5));
    TestKit::same(['drop'], array_column(automaticFindings($swap), 'Type'));
});
