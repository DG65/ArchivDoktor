<?php

declare(strict_types=1);

use ArchivDoktor\CounterAnalyzer as A;
use ArchivDoktor\RepairPlanner;

/** Wie Symcon 10.0: mehrere Werte je Sekunde, Reihenfolge bleibt, Löschen trifft die ganze Sekunde */
class ListArchive extends FakeArchive
{
    public array $list = [];

    public function read(int $variableID, int $from, int $to): array
    {
        return array_values(array_filter($this->list, function ($r) use ($from, $to)
        {
            return $r[0] >= $from && $r[0] <= $to;
        }));
    }

    public function delete(int $variableID, int $from, int $to): int
    {
        $n = count($this->list);
        $this->list = array_values(array_filter($this->list, function ($r) use ($from, $to)
        {
            return $r[0] < $from || $r[0] > $to;
        }));
        return $n - count($this->list);
    }

    public function add(int $variableID, array $records): bool
    {
        $this->list = array_merge($this->list, $records);
        usort($this->list, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        return true;
    }
}

function temperatures(): array
{
    $data = [];
    for ($i = 0; $i < 60; $i++) {
        $data[] = [R0 + $i * 300, 23.0 + 0.1 * ($i % 5)];
    }
    return $data;
}

TestKit::test('gleiche Sekunde: nur der falsche Wert verschwindet, Rückgängig bringt beide zurück', function ()
{
    $data = temperatures();
    $t = $data[30][0];
    array_splice($data, 30, 0, [[$t, 235.0]]);
    $archive = new ListArchive();
    $archive->list = $data;
    $f = gauge($data);
    TestKit::same(1, count($f));
    $block = (new RepairPlanner())->plan($f[0], $archive->read(VAR_ID, $f[0]['CtxFrom'], $f[0]['CtxTo']));
    TestKit::same([[$t, 23.0]], $block['add']);
    $journal = new MemoryJournal();
    $entry = engineAt($archive, $journal)->apply(VAR_ID, [$block], 'Test');
    TestKit::same(temperatures(), $archive->list);
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same($data, $archive->list);
});

TestKit::test('gleiche Sekunde am Rand des Befunds verhindert die Reparatur nicht', function ()
{
    $data = temperatures();
    $data[30][1] = 235.0;
    array_splice($data, 30, 0, [[$data[29][0], 23.3]]);
    $f = gauge($data);
    $ctx = array_values(array_filter($data, function ($r) use ($f)
    {
        return $r[0] >= $f[0]['CtxFrom'] && $r[0] <= $f[0]['CtxTo'];
    }));
    TestKit::same(4, count($ctx));
    TestKit::same([], (new RepairPlanner())->plan($f[0], $ctx)['add']);
    //Eine echte Änderung wird weiterhin erkannt
    $ctx[0][1] = 20.0;
    TestKit::same(null, (new RepairPlanner())->plan($f[0], $ctx));
});

TestKit::test('gleiche Sekunde bei Versatz und Lücke', function ()
{
    $first = [[R0, 100.0], [R0 + 60, 0.0], [R0 + 120, 0.1], [R0 + 180, 100.2]];
    $f = ['Action' => A::ACTION_SHIFT, 'From' => R0 + 60, 'To' => R0 + 120, 'Count' => 2, 'Offset' => 100.0, 'CtxHash' => A::hashRecords($first)];
    $ctx = $first;
    array_splice($ctx, 2, 0, [[R0 + 60, 100.05]]);
    TestKit::same([[R0 + 60, 100.0], [R0 + 60, 100.05], [R0 + 120, 100.1]], (new RepairPlanner())->plan($f, $ctx)['add']);

    $first = [[R0, 100.0], [R0 + 1200, 104.0]];
    $f = ['Action' => A::ACTION_INTERPOLATE, 'From' => R0 + 1, 'To' => R0 + 1199, 'CtxHash' => A::hashRecords($first)];
    $points = (new RepairPlanner())->plan($f, [$first[0], [R0, 102.0], $first[1]])['add'];
    TestKit::near(102.5, $points[0][1]);
});

/** Tageszähler, dem am Tag $missing die Werte von 20 Uhr bis $until Uhr am übernächsten Tag fehlen */
function dailyWithOutage(array $powers, int $missing, int $until = 33): array
{
    $from = T0 + $missing * 86400 + 20 * 3600;
    return array_values(array_filter(dailyCounter($powers), function ($r) use ($from, $until)
    {
        return $r[0] < $from || $r[0] >= $from + ($until - 20) * 3600;
    }));
}

TestKit::test('Tageszähler: fehlt Mitternacht wegen eines Ausfalls, ist das ein normales Zurücksetzen', function ()
{
    foreach ([33, 57] as $until) {
        $types = array_unique(array_column(analyze(dailyWithOutage([1.0, 1.1, 1.2, 1.3, 1.0, 1.1, 1.0, 1.5, 1.1], 4, $until)), 'Type'));
        TestKit::same([A::TYPE_RESET], array_values($types), 'bis ' . $until);
    }
});

TestKit::test('Tageszähler: Rücksprung mitten am Tag bleibt ein Befund', function ()
{
    $data = dailyCounter([1.0, 1.1, 1.2, 1.3, 1.0]);
    //Am letzten Tag ab 14 Uhr fünf kWh zu wenig, nach einer Pause von zwei Stunden
    $from = T0 + 4 * 86400 + 12 * 3600;
    $data = array_values(array_filter($data, function ($r) use ($from)
    {
        return $r[0] < $from || $r[0] >= $from + 7200;
    }));
    foreach ($data as &$r) {
        $r[1] -= $r[0] >= $from ? 5.0 : 0.0;
    }
    unset($r);
    TestKit::true(in_array(A::TYPE_DROP, array_column(analyze($data), 'Type'), true));
});

TestKit::test('Tageszähler: nach Tagen mit wenig Zuwachs schneller als zuvor ist kein Fehler', function ()
{
    $data = dailyCounter([0.5, 0.5, 0.5, 2.0]);
    //Langsamer Tag, danach kleinere Tage, dann sehr schnelles Laden über den alten Stand
    foreach ([1.0, 1.0, 1.0] as $i => $kW) {
        $data = array_merge($data, series(T0 + (4 + $i) * 86400, 1440, 60, 0.0, $kW));
    }
    $data = array_merge($data, series(T0 + 7 * 86400, 200, 60, 0.0, 60.0));
    //Wie im automatischen Betrieb: keine Leistungsgrenze eingetragen
    $config = defaultConfig();
    $config->maxRate = 0.0;
    $analyzer = new A($config);
    foreach ($data as $r) {
        $analyzer->push($r[0], $r[1]);
    }
    TestKit::same([A::TYPE_RESET], array_values(array_unique(array_column($analyzer->finish(), 'Type'))));
});
