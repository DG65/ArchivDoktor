<?php

declare(strict_types=1);

use ArchivDoktor\CounterAnalyzer as A;

const T0 = 1764547200; //01.12.2025 00:00 UTC

TestKit::test('saubere Reihe ergibt keinen Befund', function ()
{
    TestKit::same([], analyze(series(T0, 500, 60, 1000.0, 3.0)));
});

TestKit::test('Stillstand ist keine Lücke', function ()
{
    $data = series(T0, 10, 60, 1000.0, 3.0);
    //6 Stunden kein Verbrauch, danach geht es mit fast gleichem Stand weiter
    $data = array_merge($data, series(T0 + 6 * 3600, 10, 60, 1000.47, 3.0));
    TestKit::same([], analyze($data));
});

TestKit::test('Lücke mit Zuwachs wird erkannt', function ()
{
    $data = series(T0, 10, 60, 1000.0, 3.0);          //bis 1000.45 um T0+540
    $data = array_merge($data, series(T0 + 4 * 3600, 10, 60, 1012.0, 3.0));
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_GAP, $f[0]['Type']);
    TestKit::same(A::ACTION_INTERPOLATE, $f[0]['Action']);
    TestKit::same(T0 + 540, $f[0]['AnchorTS']);
    TestKit::same(T0 + 4 * 3600, $f[0]['ReturnTS']);
    TestKit::near(1000.45, $f[0]['AnchorValue']);
    TestKit::near(1012.0, $f[0]['ReturnValue']);
});

TestKit::test('Ausreißer nach oben: ein Wert, löschen', function ()
{
    $data = series(T0, 20, 60, 1000.0, 3.0);
    $data[10][1] = 99999.0;
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_SPIKE, $f[0]['Type']);
    TestKit::same(A::ACTION_DELETE, $f[0]['Action']);
    TestKit::same($data[10][0], $f[0]['From']);
    TestKit::same($data[10][0], $f[0]['To']);
    TestKit::same(1, $f[0]['Count']);
});

TestKit::test('Ausreißer nach unten (0-Wert): ein Wert, löschen', function ()
{
    $data = series(T0, 20, 60, 1000.0, 3.0);
    $data[7][1] = 0.0;
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_SPIKE, $f[0]['Type']);
    TestKit::same($data[7][0], $f[0]['From']);
});

TestKit::test('0-Wert wird auch ohne Leistungsgrenze als Ausreißer erkannt', function ()
{
    $c = defaultConfig();
    $c->maxRate = 0.0;
    $data = series(T0, 20, 60, 1000.0, 3.0);
    $data[7][1] = 0.0;
    $f = analyze($data, $c);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_SPIKE, $f[0]['Type']);
});

TestKit::test('zwei Ausreißer hintereinander ergeben zwei Befunde', function ()
{
    $data = series(T0, 30, 60, 1000.0, 3.0);
    $data[5][1] = 0.0;
    $data[20][1] = 5000.0;
    $f = analyze($data);
    TestKit::same(2, count($f));
    TestKit::same($data[5][0], $f[0]['From']);
    TestKit::same($data[20][0], $f[1]['From']);
});

TestKit::test('vorübergehender Versatz nach unten: Offset = Differenz', function ()
{
    $data = series(T0, 30, 60, 1000.0, 3.0);
    //Werte 10..19 liegen 800 zu tief, laufen aber normal weiter
    for ($i = 10; $i < 20; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_SHIFT, $f[0]['Type']);
    TestKit::same(A::ACTION_SHIFT, $f[0]['Action']);
    TestKit::same(10, $f[0]['Count']);
    //Offset bezieht sich auf den letzten guten Wert, der Schritt in den Versatz wird zu 0
    TestKit::near($data[9][1] - $data[10][1], $f[0]['Offset'], 1e-6);
    TestKit::same($data[10][0], $f[0]['From']);
    TestKit::same($data[19][0], $f[0]['To']);
});

TestKit::test('vorübergehender Neustart bei 0: Offset = letzter guter Wert', function ()
{
    $data = series(T0, 10, 60, 1000.0, 3.0);            //endet bei 1000.45
    $reset = series(T0 + 600, 10, 60, 0.02, 3.0);       //zählt ab 0 weiter bis 0.47
    $back = series(T0 + 1200, 10, 60, 1001.0, 3.0);     //danach wieder der echte Stand
    $f = analyze(array_merge($data, $reset, $back));
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_SHIFT, $f[0]['Type']);
    TestKit::near(1000.45, $f[0]['Offset'], 1e-6);
});

TestKit::test('Versatz, der über den Rückkehrwert hinausragen würde, wird nur gemeldet', function ()
{
    $data = series(T0, 10, 60, 1000.0, 3.0);            //endet bei 1000.45
    $wrong = series(T0 + 600, 10, 60, 500.0, 9.0);      //wächst um 1.35
    $back = series(T0 + 1200, 10, 60, 1000.9, 3.0);     //Rückkehr nur 0.45 über dem Anker
    $f = analyze(array_merge($data, $wrong, $back));
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_GARBAGE, $f[0]['Type']);
    TestKit::same(A::ACTION_NONE, $f[0]['Action']);
    TestKit::same(10, $f[0]['Count']);
});

TestKit::test('mehrere unzusammenhängende Müllwerte werden gemeldet, aber nicht gelöscht', function ()
{
    $data = series(T0, 20, 60, 1000.0, 3.0);
    $data[8][1] = 200.0;
    $data[9][1] = 90000.0;
    $data[10][1] = 3.0;
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_GARBAGE, $f[0]['Type']);
    TestKit::same(A::ACTION_NONE, $f[0]['Action']);
    TestKit::same(3, $f[0]['Count']);
    TestKit::same($data[8][0], $f[0]['From']);
    TestKit::same($data[10][0], $f[0]['To']);
});

TestKit::test('bleibender Reset: Hinweis ohne Reparatur, spätere Fehler werden gefunden', function ()
{
    $c = defaultConfig();
    $c->maxExcursionSeconds = 3600;
    $data = series(T0, 10, 60, 1000.0, 3.0);
    $after = series(T0 + 600, 300, 60, 0.0, 3.0);       //5 Stunden auf neuem Niveau
    $after[200][1] = 77777.0;                           //Ausreißer lange nach dem Reset
    $f = analyze(array_merge($data, $after), $c);
    TestKit::same(2, count($f));
    TestKit::same(A::TYPE_RESET, $f[0]['Type']);
    TestKit::same(A::ACTION_NONE, $f[0]['Action']);
    TestKit::same(T0 + 600, $f[0]['From']);
    TestKit::same(A::TYPE_SPIKE, $f[1]['Type']);
    TestKit::same($after[200][0], $f[1]['From']);
});

TestKit::test('Reset am Ende des Zeitraums wird als bleibend gemeldet', function ()
{
    $data = array_merge(series(T0, 10, 60, 1000.0, 3.0), series(T0 + 600, 5, 60, 0.0, 3.0));
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_RESET, $f[0]['Type']);
});

TestKit::test('bleibender Rücksprung auf älteren Stand ist kein Reset', function ()
{
    $data = array_merge(series(T0, 10, 60, 1000.0, 3.0), series(T0 + 600, 5, 60, 900.0, 3.0));
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_DROP, $f[0]['Type']);
});

TestKit::test('bleibender Sprung nach oben: Hinweis ohne Reparatur', function ()
{
    $data = array_merge(series(T0, 10, 60, 1000.0, 3.0), series(T0 + 600, 5, 60, 5000.0, 3.0));
    $f = analyze($data);
    TestKit::same(1, count($f));
    TestKit::same(A::TYPE_STEP_UP, $f[0]['Type']);
    TestKit::same(A::ACTION_NONE, $f[0]['Action']);
});

TestKit::test('Wh-Zähler: gleiche Regeln mit umgerechneter Grenze', function ()
{
    $c = defaultConfig();
    $c->maxRate = 10.0 / 3600 / 0.001;
    $c->tolerance = 1.0;
    $c->gapMinDelta = 50.0;
    $data = [];
    foreach (series(T0, 20, 60, 1000.0, 3.0) as $r) {
        $data[] = [$r[0], round($r[1] * 1000)];
    }
    TestKit::same([], analyze($data, $c));
    $data[10][1] = 0;
    TestKit::same(1, count(analyze($data, $c)));
});

TestKit::test('Befundzahl ist begrenzt', function ()
{
    $c = defaultConfig();
    $c->maxFindings = 5;
    $data = series(T0, 100, 60, 1000.0, 3.0);
    for ($i = 5; $i < 100; $i += 5) {
        $data[$i][1] = 0.0;
    }
    $analyzer = new A($c);
    foreach ($data as $r) {
        $analyzer->push($r[0], $r[1]);
    }
    TestKit::same(5, count($analyzer->finish()));
    TestKit::true($analyzer->isTruncated());
});

TestKit::test('doppelte Zeitstempel werden ignoriert', function ()
{
    $data = series(T0, 10, 60, 1000.0, 3.0);
    array_splice($data, 5, 0, [[$data[4][0], 0.0]]);
    TestKit::same([], analyze($data));
});

function configWithPower(float $kW): ArchivDoktor\AnalyzerConfig
{
    $c = defaultConfig();
    $c->maxRate = $kW / 3600;
    return $c;
}

/** Tageszähler: beginnt jeden Tag bei 0 und wird jeden Tag etwas größer oder kleiner */
function dailyCounter(array $powers): array
{
    $data = [];
    foreach ($powers as $day => $kW) {
        $data = array_merge($data, series(T0 + $day * 86400, 1440, 60, 0.0, $kW));
    }
    return $data;
}

TestKit::test('Tageszähler: jeder Reset ist ein Hinweis, nichts wird gelöscht oder verschoben', function ()
{
    foreach ([[0.5, 0.6, 0.7], [0.7, 0.4, 0.3, 0.9], [0.5, 0.5, 0.5]] as $powers) {
        foreach ([10.0, 0.0] as $maxPower) {
            $f = analyze(dailyCounter($powers), configWithPower($maxPower));
            TestKit::same(array_fill(0, count($powers) - 1, A::TYPE_RESET), array_column($f, 'Type'));
            TestKit::same([A::ACTION_NONE], array_values(array_unique(array_column($f, 'Action'))));
        }
    }
});

TestKit::test('Tageszähler: ein 0-Wert mitten am Tag wird trotzdem gefunden', function ()
{
    $data = dailyCounter([0.5, 0.6]);
    $data[1440 + 700][1] = 0.0;
    $f = analyze($data);
    TestKit::same([A::TYPE_RESET, A::TYPE_SPIKE], array_column($f, 'Type'));
    TestKit::same($data[1440 + 700][0], $f[1]['From']);
});

TestKit::test('Reset mit nur einem kleinen Wert vor dem Überholen wird nicht gelöscht', function ()
{
    //Stündlich geloggt: 0,5 kWh, Reset, nach einer Stunde schon 0,6 kWh
    $data = [[T0, 0.3], [T0 + 3600, 0.5], [T0 + 7200, 0.0], [T0 + 10800, 0.6], [T0 + 14400, 1.0]];
    $f = analyze($data);
    TestKit::same([A::TYPE_RESET], array_column($f, 'Type'));
});

TestKit::test('kleine Spitze nach oben: nur der falsche Wert wird vorgeschlagen', function ()
{
    foreach ([[22.0, 0.3], [0.0, 3.0], [0.0, 90000.0]] as [$maxPower, $excess]) {
        $data = series(T0, 600, 60, 1000.0, 0.5);
        $data[100][1] += $excess;
        $f = analyze($data, configWithPower($maxPower));
        TestKit::same(1, count($f));
        TestKit::same(A::TYPE_SPIKE, $f[0]['Type']);
        TestKit::same([$data[100][0], $data[100][0], 1], [$f[0]['From'], $f[0]['To'], $f[0]['Count']]);
        $block = (new ArchivDoktor\RepairPlanner())->plan($f[0], array_slice($data, 99, 3));
        TestKit::same(['from' => $data[100][0], 'to' => $data[100][0], 'add' => []], $block);
    }
});

TestKit::test('kleine Spitze direkt nach einer Pause erzeugt nicht zusätzlich eine Lücke', function ()
{
    $data = array_merge(series(T0, 30, 60, 1000.0, 0.5), series(T0 + 6 * 3600, 30, 60, 1000.25, 0.5));
    $data[30][1] += 5.0;
    $f = analyze($data);
    TestKit::same([A::TYPE_SPIKE], array_column($f, 'Type'));
    TestKit::same($data[30][0], $f[0]['From']);
});

TestKit::test('Wallbox nach Stillstand: erster Ladewert ist keine Lücke', function ()
{
    foreach ([22.0, 0.0] as $maxPower) {
        $data = array_merge(series(T0, 30, 60, 1000.0, 11.0), series(T0 + 6 * 3600, 30, 60, 1005.5, 11.0));
        TestKit::same([], analyze($data, configWithPower($maxPower)));
    }
});

TestKit::test('Wallbox: Ladung während eines Ausfalls ist eine Lücke', function ()
{
    $data = array_merge(series(T0, 30, 60, 1000.0, 11.0), series(T0 + 6 * 3600, 30, 60, 1020.0, 11.0));
    foreach ([22.0, 0.0] as $maxPower) {
        TestKit::same([A::TYPE_GAP], array_column(analyze($data, configWithPower($maxPower)), 'Type'));
    }
});

TestKit::test('grobe Auflösung: normale Schritte sind keine Lücke, ein Ausfall schon', function ()
{
    foreach ([0.1, 1.0] as $resolution) {
        $data = [];
        for ($i = 0; $i < 48; $i++) {
            $data[] = [T0 + $i * 1800, round(1000 + $i * $resolution, 1)];
        }
        TestKit::same([], analyze($data));
        //12 Stunden fehlen, der Zähler hat weitergezählt
        array_splice($data, 12, 24);
        $f = analyze($data);
        TestKit::same([A::TYPE_GAP], array_column($f, 'Type'));
        TestKit::same($data[11][0], $f[0]['AnchorTS']);
    }
});

TestKit::test('stündlich gemeldeter Zähler mit schwankendem Verbrauch hat keine Lücken', function ()
{
    $data = [];
    $value = 1000.0;
    foreach ([0.2, 0.2, 0.3, 0.2, 2.5, 0.2, 0.3, 1.8, 0.2, 0.2, 0.3, 0.2] as $i => $energy) {
        $data[] = [T0 + $i * 3600, $value += $energy];
    }
    TestKit::same([], analyze($data));
});

TestKit::test('zu wenige Werte zum Vergleichen: keine Lücke behaupten', function ()
{
    TestKit::same([], analyze([[T0, 1000.0], [T0 + 86400, 1010.0], [T0 + 2 * 86400, 1020.0]]));
});

TestKit::test('nur einzelne Ausreißer gelten als eindeutig', function ()
{
    $data = series(T0, 60, 60, 1000.0, 3.0);
    $data[5][1] = 0.0;
    for ($i = 20; $i < 30; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $data = array_merge($data, series(T0 + 5 * 3600, 10, 60, 1020.0, 3.0));
    $f = analyze($data);
    TestKit::same([A::TYPE_SPIKE, A::TYPE_SHIFT, A::TYPE_GAP], array_column($f, 'Type'));
    TestKit::same([true, false, false], array_column($f, 'Sure'));
});

TestKit::test('Zufallsreihen ohne Fehler: nie ein Vorschlag, der etwas ändert', function ()
{
    mt_srand(4711);
    for ($run = 0; $run < 200; $run++) {
        $resolution = [0.0001, 0.01, 0.1, 1.0][$run % 4];
        $daily = $run % 3 == 0;
        $true = $daily ? 0.0 : 500.0;
        $data = [];
        $last = null;
        $power = 0.0;
        for ($m = 0; $m < 4 * 1440; $m++) {
            if ($m % 30 == 0) {
                $power = mt_rand(0, 2) == 0 ? 0.0 : mt_rand(0, 9000) / 1000;
            }
            $true = $daily && $m % 1440 == 0 ? 0.0 : $true + $power / 60;
            $value = round(floor($true / $resolution + 1e-9) * $resolution, 4);
            //Wie das Archiv: nur Änderungen speichern
            if ($value !== $last) {
                $data[] = [T0 + $m * 60, $value];
                $last = $value;
            }
        }
        foreach (analyze($data, configWithPower($run % 2 ? 10.0 : 0.0)) as $f) {
            TestKit::same(A::ACTION_NONE, $f['Action'], "Lauf $run, Auflösung $resolution, " . json_encode($f));
        }
    }
});

TestKit::test('ohne Leistungsgrenze: riesiger bleibender Sprung wird gemeldet, Spitze nur als Ausreißer', function ()
{
    $config = new ArchivDoktor\AnalyzerConfig();
    $config->tolerance = 0.001;
    $run = function (array $data) use ($config)
    {
        $analyzer = new A($config);
        foreach ($data as $r) {
            $analyzer->push($r[0], $r[1]);
        }
        return $analyzer->finish();
    };
    $data = array_merge(series(T0, 60, 60, 1000.0, 3.0), series(T0 + 3600, 60, 60, 99999.0, 3.0));
    $f = $run($data);
    TestKit::same([A::TYPE_STEP_UP], array_column($f, 'Type'));
    TestKit::same(A::ACTION_NONE, $f[0]['Action']);

    $data = series(T0, 120, 60, 1000.0, 3.0);
    $data[60][1] = 99999.0;
    TestKit::same([A::TYPE_SPIKE], array_column($run($data), 'Type'));
    TestKit::same([], $run(series(T0, 120, 60, 1000.0, 3.0)));
});

TestKit::test('ohne Leistungsgrenze: Riesensprung nach langer Pause ist keine Lücke zum Auffüllen', function ()
{
    $config = new ArchivDoktor\AnalyzerConfig();
    $config->tolerance = 0.001;
    foreach ([[4198522.0, A::TYPE_STEP_UP], [1000.0 + 60 * 3.0, A::TYPE_GAP]] as [$next, $expected]) {
        $analyzer = new A($config);
        //zwölf Schritte davor: zu wenig für noteJump, genug für die Lückenprüfung
        foreach (array_merge(series(T0, 12, 60, 1000.0, 60.0), series(T0 + 43200, 40, 60, $next, 60.0)) as $r) {
            $analyzer->push($r[0], $r[1]);
        }
        TestKit::same([$expected], array_column($analyzer->finish(), 'Type'), (string) $next);
    }
});

TestKit::test('Tageszähler mit wenigen Werten: kein Tageswert gilt als Fehlwert', function ()
{
    //je Tag 0,1 am Morgen und 5 am Abend, dazu eine Variante mit drei Werten
    foreach ([[0.1, 5.0], [0.1, 2.5, 5.0], [0.1, 0.2, 9.0]] as $pattern) {
        $config = new ArchivDoktor\AnalyzerConfig();
        $config->tolerance = 0.001;
        $analyzer = new A($config);
        for ($day = 0; $day < 40; $day++) {
            foreach ($pattern as $i => $value) {
                $analyzer->push(T0 + $day * 86400 + $i * 28800, $value + ($i > 0 ? ($day % 7) * 0.3 : 0.0));
            }
        }
        $deleted = array_filter($analyzer->finish(), function ($f)
        {
            return $f['Action'] === A::ACTION_DELETE;
        });
        TestKit::same(0, count($deleted), json_encode($pattern));
    }
});
