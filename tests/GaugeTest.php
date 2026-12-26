<?php

declare(strict_types=1);

use ArchivDoktor\AnalyzerConfig;
use ArchivDoktor\CounterAnalyzer;
use ArchivDoktor\GaugeAnalyzer as G;

const G0 = 1764547200;

/** Temperaturverlauf um 20, der steigt und fällt */
function wave(int $start, int $count, int $dt = 60): array
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $out[] = [$start + $i * $dt, round(20 + 3 * sin($i / 7) + 0.1 * ($i % 3), 2)];
    }
    return $out;
}

function gauge(array $records, ?float $min = null, ?float $max = null, ?AnalyzerConfig $config = null): array
{
    $analyzer = new G($config ?? new AnalyzerConfig(), $min, $max);
    foreach ($records as $r) {
        $analyzer->push($r[0], $r[1]);
    }
    return $analyzer->finish();
}

TestKit::test('Steigen und Fallen ist bei Messwerten kein Befund', function ()
{
    TestKit::same([], gauge(wave(G0, 500), -20.0, 50.0));
});

TestKit::test('ein Wert außerhalb des Bereichs ist eindeutig falsch', function ()
{
    $data = wave(G0, 60);
    $data[30][1] = -127.0;
    $f = gauge($data, -20.0, 50.0);
    TestKit::same(1, count($f));
    TestKit::same([G::TYPE_RANGE, CounterAnalyzer::ACTION_DELETE, true], [$f[0]['Type'], $f[0]['Action'], $f[0]['Sure']]);
    TestKit::same([$data[30][0], $data[30][0]], [$f[0]['From'], $f[0]['To']]);
});

TestKit::test('mehrere Werte außerhalb: ein Befund, aber nicht eindeutig, auch am Anfang und Ende', function ()
{
    foreach ([0, 30, 57] as $at) {
        $data = wave(G0, 60);
        $data[$at][1] = $data[$at + 1][1] = $data[$at + 2][1] = 85.0;
        $f = gauge($data, -20.0, 50.0);
        TestKit::same(1, count($f), 'ab ' . $at);
        TestKit::same([3, false, $data[$at][0], $data[$at + 2][0]], [$f[0]['Count'], $f[0]['Sure'], $f[0]['From'], $f[0]['To']]);
        $context = array_values(array_filter($data, function ($r) use ($f)
        {
            return $r[0] >= $f[0]['CtxFrom'] && $r[0] <= $f[0]['CtxTo'];
        }));
        TestKit::same($f[0]['CtxHash'], CounterAnalyzer::hashRecords($context));
    }
});

TestKit::test('die Grenzen selbst sind erlaubt', function ()
{
    $data = wave(G0, 60);
    $values = array_column($data, 1);
    TestKit::same([], gauge($data, min($values), max($values)));
});

TestKit::test('auffälliger Einzelwert ohne Bereich, auch in steigender Reihe', function ()
{
    $rise = [];
    for ($i = 0; $i < 60; $i++) {
        $rise[] = [G0 + $i * 60, 10 + $i * 0.05];
    }
    foreach ([wave(G0, 60), $rise] as $data) {
        $data[30][1] = 0.0;
        $f = gauge($data);
        TestKit::same([G::TYPE_GAUGE_SPIKE], array_column($f, 'Type'));
        TestKit::same(false, $f[0]['Sure']);
    }
});

TestKit::test('Schalten, bleibender Sprung und zu wenig Vergleich sind kein Befund', function ()
{
    //Gerät schaltet regelmäßig: große Schritte sind hier üblich
    $data = [];
    for ($i = 0; $i < 120; $i++) {
        $data[] = [G0 + $i * 60, $i % 6 == 0 ? 2000.0 : 5.0 + $i % 2];
    }
    TestKit::same([], gauge($data));
    //Neues Niveau
    $data = wave(G0, 60);
    for ($i = 30; $i < 60; $i++) {
        $data[$i][1] += 50;
    }
    TestKit::same([], gauge($data));
    $data = wave(G0, 10);
    $data[5][1] = 85.0;
    TestKit::same([], gauge($data));
});

TestKit::test('mögliche Lücke wird nur gemeldet, Stillstand und Anlauf aus 0 nicht', function ()
{
    $pause = function (float $offset)
    {
        $data = wave(G0, 60);
        for ($i = 30; $i < 60; $i++) {
            $data[$i][0] += 6 * 3600;
            $data[$i][1] += $offset;
        }
        return $data;
    };
    $f = gauge($pause(10.0));
    TestKit::same([G::TYPE_GAUGE_GAP], array_column($f, 'Type'));
    TestKit::same(CounterAnalyzer::ACTION_NONE, $f[0]['Action']);
    TestKit::same([], gauge($pause(0.0)));

    $data = $pause(10.0);
    $data[29][1] = 0.0;
    TestKit::same([], array_filter(gauge($data), function ($f)
    {
        return $f['Type'] === G::TYPE_GAUGE_GAP;
    }));
});

TestKit::test('sehr viele Werte außerhalb werden nicht zum Löschen vorgeschlagen', function ()
{
    $config = new AnalyzerConfig();
    $config->maxExcursionRecords = 20;
    $data = wave(G0, 60);
    for ($i = 10; $i < 40; $i++) {
        $data[$i][1] = 85.0;
    }
    $f = gauge($data, -20.0, 50.0, $config);
    TestKit::same([20, 10], array_column($f, 'Count'));
    TestKit::same(CounterAnalyzer::ACTION_NONE, $f[0]['Action']);
});

/** Ladestand, der langsam von $from fällt und sich dann hält; $zeros = Stellen, an denen kurz 0 steht */
function battery(float $from, float $floor, array $zeros, int $seconds = 100): array
{
    $data = [];
    for ($i = 0; $i < 100; $i++) {
        $value = max($floor, $from - $i) + ($from - $i < $floor ? $i % 2 : 0);
        $data[] = [G0 + $i * 900, $value];
        if (in_array($i, $zeros)) {
            $data[] = [G0 + $i * 900 + 200, 0.0];
            $data[] = [G0 + $i * 900 + 200 + $seconds, $value];
        }
    }
    return $data;
}

function repeats(array $records): array
{
    return array_values(array_filter(gauge($records), function ($f)
    {
        return $f['Type'] === ArchivDoktor\RepeatedError::TYPE;
    }));
}

TestKit::test('Aussetzer: Ladestand fällt mehrmals kurz auf 0, auch dicht hintereinander', function ()
{
    $f = repeats(battery(80, 40, [20, 21, 30, 31]));
    TestKit::same([4], array_column($f, 'Count'));
    TestKit::same([false], array_column($f, 'Sure'));
    TestKit::same(4, count($f[0]['Parts']));
});

TestKit::test('Aussetzer: leere Batterie, lange Null, zu selten und häufiges Schalten zählen nicht', function ()
{
    //wirklich leer: 2 → 0 → 2
    TestKit::same([], repeats(battery(60, 2, [80, 85, 90, 95])));
    //20 Minuten auf 0 ist kein Aussetzer
    TestKit::same([], repeats(battery(80, 40, [20, 30, 60], 660)));
    TestKit::same([], repeats(battery(80, 40, [20, 30])));
    TestKit::same([], repeats(battery(80, 40, range(10, 90, 4))));
});

TestKit::test('Aussetzer: Gerät, das auch länger ausgeht, wird nicht gemeldet, leere Batterie stört nicht', function ()
{
    //Kompressor: kurze Stopps (Abtauen) und eine lange Pause
    $data = battery(80, 40, [20, 30, 60]);
    foreach ($data as $i => $r) {
        $data[$i][0] += $r[0] >= G0 + 71 * 900 ? 7200 : 0;
    }
    $compressor = array_merge($data, [[G0 + 70 * 900 + 300, 0.0]]);
    usort($compressor, function ($a, $b)
    {
        return $a[0] <=> $b[0];
    });
    TestKit::same([], repeats($compressor));
    //Ladestand mit Aussetzern, der später wirklich leer ist und lange auf 0 bleibt
    $empty = battery(80, 1, [20, 30, 60]);
    $end = $empty[count($empty) - 1][0];
    $empty[] = [$end + 900, 0.0];
    $empty[] = [$end + 9000, 1.0];
    $empty[] = [$end + 9900, 2.0];
    TestKit::same([3], array_column(repeats($empty), 'Count'));
});

TestKit::test('Fehlerwert wird auch bei stark schwankenden Preisen erkannt', function ()
{
    $data = [];
    for ($i = 0; $i < 600; $i++) {
        $data[] = [G0 + $i * 900, $i % 96 == 95 ? 999.99 : round(76 + 60 * sin($i / 40), 2)];
    }
    TestKit::same([6], array_column(repeats($data), 'Count'));
});

TestKit::test('Fehlerwert: Schalter, normale Höchstwerte und Pumpen zählen nicht', function ()
{
    $switch = $peaks = $pump = [];
    for ($i = 0; $i < 400; $i++) {
        $switch[] = [G0 + $i * 600, $i % 50 == 7 ? 100.0 : ($i % 2 ? 0.0 : 1.0)];
        //derselbe Höchstwert kommt öfter vor, liegt aber nicht abseits
        $peaks[] = [G0 + $i * 600, $i % 90 == 45 ? 60.0 : round(30 + 10 * sin($i / 9) + ($i % 5) * 0.4, 2)];
        $pump[] = [G0 + $i * 600, $i % 90 == 45 ? 27.7 : 16.6 + ($i % 12) * 0.1];
    }
    TestKit::same([], repeats($switch));
    TestKit::same([], repeats($peaks));
    TestKit::same([], repeats($pump));
});
