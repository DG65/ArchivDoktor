<?php

declare(strict_types=1);

use ArchivDoktor\CounterAnalyzer as A;
use ArchivDoktor\RepairEngine;
use ArchivDoktor\RepairPlanner;

const R0 = 1764547200;
const VAR_ID = 41000;

function engineAt(FakeArchive $archive, MemoryJournal $journal): RepairEngine
{
    return new RepairEngine($archive, $journal, function ()
    {
        return R0 + 30 * 86400;
    });
}

/** Alle reparierbaren Befunde einer Variable reparieren, wie es das Modul tut */
function repairAll(FakeArchive $archive, MemoryJournal $journal, array $ref = []): ?array
{
    $planner = new RepairPlanner();
    $blocks = [];
    foreach (analyze($archive->all(VAR_ID)) as $f) {
        if ($f['Action'] === A::ACTION_NONE) {
            continue;
        }
        $block = $planner->plan($f, $archive->read(VAR_ID, $f['CtxFrom'], $f['CtxTo']), $ref);
        if ($block !== null) {
            $blocks[] = $block;
        }
    }
    if (count($blocks) == 0) {
        return null;
    }
    return engineAt($archive, $journal)->apply(VAR_ID, $blocks, 'Test');
}

TestKit::test('Interpolation linear: Endpunkte bleiben, Werte steigen, Raster stimmt', function ()
{
    $p = new RepairPlanner();
    $points = $p->interpolate([R0, 1000.0], [R0 + 3600, 1012.0]);
    TestKit::same(11, count($points));
    TestKit::same(R0 + 300, $points[0][0]);
    TestKit::near(1001.0, $points[0][1]);
    TestKit::same(R0 + 3300, $points[10][0]);
    TestKit::near(1011.0, $points[10][1]);
    $prev = 1000.0;
    foreach ($points as $pt) {
        TestKit::true($pt[1] > $prev && $pt[1] < 1012.0, 'streng steigend unterhalb des Endwerts');
        $prev = $pt[1];
    }
});

TestKit::test('Interpolation nach Referenzprofil verteilt den Zuwachs wie die Referenz', function ()
{
    $p = new RepairPlanner();
    //Referenz: erste halbe Stunde nichts, zweite halbe Stunde alles
    $ref = [[R0, 50.0], [R0 + 1800, 50.0], [R0 + 3600, 60.0]];
    $points = $p->interpolate([R0, 1000.0], [R0 + 3600, 1012.0], $ref);
    TestKit::true(count($points) > 0);
    foreach ($points as $pt) {
        TestKit::true($pt[0] > R0 + 1800, 'kein Zuwachs in der ersten Hälfte');
    }
    //Nach drei Vierteln der Zeit ist die Hälfte des Zuwachses erreicht
    foreach ($points as $pt) {
        if ($pt[0] == R0 + 2700) {
            TestKit::near(1006.0, $pt[1]);
        }
    }
});

TestKit::test('Referenz ohne Zuwachs fällt auf linear zurück', function ()
{
    $p = new RepairPlanner();
    $ref = [[R0, 50.0], [R0 + 3600, 50.0]];
    TestKit::same(11, count($p->interpolate([R0, 1000.0], [R0 + 3600, 1012.0], $ref)));
});

TestKit::test('Integer-Zähler bekommt ganze, unterschiedliche Werte', function ()
{
    $p = new RepairPlanner();
    $p->integer = true;
    $points = $p->interpolate([R0, 1000.0], [R0 + 3600, 1004.0]);
    $seen = [];
    foreach ($points as $pt) {
        TestKit::same(round($pt[1]), $pt[1]);
        TestKit::true(!isset($seen[(string) $pt[1]]), 'kein Wert doppelt');
        $seen[(string) $pt[1]] = true;
    }
    TestKit::same(3, count($points));
});

TestKit::test('Schrittweite wird vergrößert, wenn zu viele Stützwerte entstünden', function ()
{
    $p = new RepairPlanner();
    $p->maxPoints = 100;
    $points = $p->interpolate([R0, 1000.0], [R0 + 30 * 86400, 5000.0]);
    TestKit::true(count($points) <= 100);
    TestKit::true(count($points) >= 90);
});

TestKit::test('Plan wird verweigert, wenn sich das Archiv seit der Analyse geändert hat', function ()
{
    $data = series(R0, 20, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $f = analyze($data)[0];
    $p = new RepairPlanner();
    $ctx = array_slice($data, 9, 3);
    TestKit::true($p->plan($f, $ctx) !== null);
    $ctx[1][1] = 1.0;
    TestKit::same(null, $p->plan($f, $ctx));
});

TestKit::test('Lücke reparieren: Verbrauch wird über die Stunden verteilt, Summe bleibt', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $archive->fill(VAR_ID, series(R0, 10, 60, 1000.0, 3.0));
    $archive->fill(VAR_ID, series(R0 + 4 * 3600, 10, 60, 1012.0, 3.0));
    $before = $archive->hourly(VAR_ID);
    TestKit::true($before[R0 + 4 * 3600] > 11.5, 'vorher steckt alles in der Stunde der Rückkehr');

    $entry = repairAll($archive, $journal);
    TestKit::same(RepairEngine::STATE_APPLIED, $entry['State']);
    TestKit::same(0, $entry['Removed']);
    TestKit::true($entry['Added'] > 40);

    $after = $archive->hourly(VAR_ID);
    TestKit::near(array_sum($before), array_sum($after), 1e-6, 'Gesamtsumme');
    foreach ([R0 + 3600, R0 + 2 * 3600, R0 + 3 * 3600] as $hour) {
        TestKit::near(3.0, $after[$hour], 0.3, 'Stunde in der Lücke');
    }
    TestKit::same([], analyze($archive->all(VAR_ID)));
    TestKit::same([VAR_ID], $archive->reaggregated);
});

TestKit::test('Ausreißer reparieren: Scheinverbrauch verschwindet', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 60, 60, 1000.0, 3.0);
    $data[30][1] = 0.0;
    $archive->fill(VAR_ID, $data);
    TestKit::true(array_sum($archive->hourly(VAR_ID)) > 1000, 'vorher zählt die Rückkehr von 0 als Verbrauch');

    $entry = repairAll($archive, $journal);
    TestKit::same(1, $entry['Removed']);
    TestKit::same(0, $entry['Added']);
    TestKit::near(2.95, array_sum($archive->hourly(VAR_ID)), 1e-6);
    TestKit::same(59, count($archive->all(VAR_ID)));
});

TestKit::test('Versatz reparieren: Reihe ist danach durchgehend plausibel', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 30, 60, 1000.0, 3.0);
    for ($i = 10; $i < 20; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $archive->fill(VAR_ID, $data);
    $entry = repairAll($archive, $journal);
    TestKit::same(10, $entry['Removed']);
    TestKit::same(10, $entry['Added']);
    TestKit::same([], analyze($archive->all(VAR_ID)));
    TestKit::same(30, count($archive->all(VAR_ID)));
    TestKit::near(1.45, array_sum($archive->hourly(VAR_ID)), 1e-6);
});

TestKit::test('Rückgängig stellt das Archiv exakt wieder her', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 30, 60, 1000.0, 3.0);
    $data[5][1] = 0.0;
    for ($i = 10; $i < 20; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $data = array_merge($data, series(R0 + 5 * 3600, 10, 60, 1020.0, 3.0));
    $archive->fill(VAR_ID, $data);
    $original = $archive->all(VAR_ID);

    $entry = repairAll($archive, $journal);
    TestKit::same(3, count($entry['Blocks']));
    TestKit::true($archive->all(VAR_ID) !== $original);

    $undone = engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same(RepairEngine::STATE_UNDONE, $undone['State']);
    TestKit::same($original, $archive->all(VAR_ID));
});

TestKit::test('Rückgängig bricht ohne Änderung ab, wenn das Archiv verändert wurde', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $archive->fill(VAR_ID, series(R0, 10, 60, 1000.0, 3.0));
    $archive->fill(VAR_ID, series(R0 + 4 * 3600, 10, 60, 1012.0, 3.0));
    $entry = repairAll($archive, $journal);
    $archive->fill(VAR_ID, [[R0 + 3601, 1003.3333]]);
    $state = $archive->all(VAR_ID);
    TestKit::throws(function () use ($archive, $journal, $entry)
    {
        engineAt($archive, $journal)->undo($entry['ID']);
    }, 'has changed');
    TestKit::same($state, $archive->all(VAR_ID));
});

TestKit::test('zweimal Rückgängig geht nicht', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 20, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $archive->fill(VAR_ID, $data);
    $entry = repairAll($archive, $journal);
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::throws(function () use ($archive, $journal, $entry)
    {
        engineAt($archive, $journal)->undo($entry['ID']);
    }, 'state');
});

TestKit::test('Schreibfehler: Originalwerte werden wiederhergestellt, Journal sagt "failed"', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 30, 60, 1000.0, 3.0);
    for ($i = 10; $i < 20; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $archive->fill(VAR_ID, $data);
    $original = $archive->all(VAR_ID);
    $f = analyze($original)[0];
    $block = (new RepairPlanner())->plan($f, $archive->read(VAR_ID, $f['CtxFrom'], $f['CtxTo']));

    //Schreiben schlägt fehl, erst das Zurückrollen darf wieder schreiben
    $failing = new class($archive) implements ArchivDoktor\ArchiveGateway {
        public int $adds = 0;
        private FakeArchive $inner;

        public function __construct(FakeArchive $inner)
        {
            $this->inner = $inner;
        }

        public function read(int $variableID, int $from, int $to): array
        {
            return $this->inner->read($variableID, $from, $to);
        }

        public function readBefore(int $variableID, int $before, int $limit): array
        {
            return $this->inner->readBefore($variableID, $before, $limit);
        }

        public function readAfter(int $variableID, int $after, int $until, int $limit): array
        {
            return $this->inner->readAfter($variableID, $after, $until, $limit);
        }

        public function delete(int $variableID, int $from, int $to): int
        {
            return $this->inner->delete($variableID, $from, $to);
        }

        public function add(int $variableID, array $records): bool
        {
            return ++$this->adds == 1 ? false : $this->inner->add($variableID, $records);
        }

        public function reaggregate(int $variableID): bool
        {
            return true;
        }
    };
    TestKit::throws(function () use ($failing, $journal, $block)
    {
        (new RepairEngine($failing, $journal, function ()
        {
            return R0 + 30 * 86400;
        }))->apply(VAR_ID, [$block], 'Test');
    }, 'were restored');
    TestKit::same($original, $archive->all(VAR_ID));
    TestKit::same(RepairEngine::STATE_FAILED, array_values($journal->entries)[0]['State']);
});

TestKit::test('Engine lehnt gefährliche Blöcke ab', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $archive->fill(VAR_ID, series(R0, 10, 60, 1000.0, 3.0));
    $engine = engineAt($archive, $journal);
    $bad = [
        'Bereich 0/0'  => [['from' => 0, 'to' => 0, 'add' => []]],
        'von nach bis' => [['from' => R0 + 100, 'to' => R0, 'add' => []]],
        'überlappend'  => [['from' => R0, 'to' => R0 + 100, 'add' => []], ['from' => R0 + 50, 'to' => R0 + 200, 'add' => []]],
        'Zukunft'      => [['from' => R0, 'to' => R0 + 400 * 86400, 'add' => []]],
        'Wert außen'   => [['from' => R0 + 1, 'to' => R0 + 59, 'add' => [[R0 + 60, 1.0]]]]
    ];
    foreach ($bad as $name => $blocks) {
        TestKit::throws(function () use ($engine, $blocks)
        {
            $engine->apply(VAR_ID, $blocks, 'Test');
        });
    }
    TestKit::same(10, count($archive->all(VAR_ID)));
    TestKit::same(0, count($journal->entries));
});

TestKit::test('Gesamtlauf: Shelly-Reihe mit Lücke, 0-Wert, Spitze und Versatz', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    //3 Tage im Minutentakt, 2,4 kW
    $data = series(R0, 3 * 1440, 60, 5000.0, 2.4);
    $data[300][1] = 0.0;
    $data[900][1] = 123456.0;
    for ($i = 2000; $i < 2060; $i++) {
        $data[$i][1] = round($data[$i][1] - $data[1999][1], 4);
    }
    //Ausfall von 5 Stunden: Werte fehlen, der Zähler hat intern weitergezählt
    array_splice($data, 3000, 300);
    $archive->fill(VAR_ID, $data);
    $trueTotal = $data[count($data) - 1][1] - $data[0][1];

    $findings = analyze($archive->all(VAR_ID));
    TestKit::same(4, count($findings));
    TestKit::same([A::TYPE_SPIKE, A::TYPE_SPIKE, A::TYPE_SHIFT, A::TYPE_GAP], array_column($findings, 'Type'));
    TestKit::true(array_sum($archive->hourly(VAR_ID)) > 100000, 'vorher ist die Summe grob falsch');

    repairAll($archive, $journal);
    TestKit::same([], analyze($archive->all(VAR_ID)));
    TestKit::near($trueTotal, array_sum($archive->hourly(VAR_ID)), 1e-6, 'Summe nach Reparatur');
    foreach ($archive->hourly(VAR_ID) as $hour => $energy) {
        TestKit::true($energy < 2.4 * 1.1 + 0.01, 'keine Stunde über der echten Leistung');
    }
});

TestKit::test('Integer-Zähler ohne Platz für Zwischenwerte: eigener Grund', function ()
{
    $ctx = [[R0, 1000.0], [R0 + 3600, 1001.0]];
    $finding = ['Action' => A::ACTION_INTERPOLATE, 'CtxHash' => A::hashRecords($ctx)];
    $p = new RepairPlanner();
    $p->integer = true;
    TestKit::same(null, $p->plan($finding, $ctx));
    TestKit::same(RepairPlanner::REASON_NO_POINTS, $p->reason);
    $ctx[1][1] = 1005.0;
    TestKit::same(null, $p->plan($finding, $ctx));
    TestKit::same(RepairPlanner::REASON_CHANGED, $p->reason);
});

TestKit::test('Journal nicht gespeichert: Archiv bleibt unberührt', function ()
{
    $archive = new FakeArchive();
    $data = series(R0, 20, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $archive->fill(VAR_ID, $data);
    $original = $archive->all(VAR_ID);
    $journal = new class() extends MemoryJournal {
        public function save(array $entry): void
        {
        }
    };
    TestKit::throws(function () use ($archive, $journal)
    {
        repairAll($archive, $journal);
    }, 'journal could not be saved');
    TestKit::same($original, $archive->all(VAR_ID));
    TestKit::same([], $archive->reaggregated);
});

TestKit::test('Löschen ohne Wirkung wird bemerkt, nichts wird doppelt geschrieben', function ()
{
    $archive = new class() extends FakeArchive {
        public function delete(int $variableID, int $from, int $to): int
        {
            return 0;
        }
    };
    $journal = new MemoryJournal();
    $data = series(R0, 30, 60, 1000.0, 3.0);
    for ($i = 10; $i < 20; $i++) {
        $data[$i][1] = round($data[$i][1] - 800.0, 4);
    }
    $archive->fill(VAR_ID, $data);
    $original = $archive->all(VAR_ID);
    TestKit::throws(function () use ($archive, $journal)
    {
        repairAll($archive, $journal);
    }, 'Deleting from the archive failed. The original values were restored');
    TestKit::same($original, $archive->all(VAR_ID));
    TestKit::same(RepairEngine::STATE_FAILED, array_values($journal->entries)[0]['State']);
});

TestKit::test('Fehler beim Rückgängigmachen: alle Blöcke bleiben repariert', function ()
{
    $archive = new class() extends FakeArchive {
        public int $failAt = 0;
        private int $adds = 0;

        public function add(int $variableID, array $records): bool
        {
            return ++$this->adds === $this->failAt ? false : parent::add($variableID, $records);
        }
    };
    $journal = new MemoryJournal();
    $data = series(R0, 60, 60, 1000.0, 3.0);
    $data[5][1] = 0.0;
    $data[40][1] = 0.0;
    $archive->fill(VAR_ID, $data);
    $entry = repairAll($archive, $journal);
    $repaired = $archive->all(VAR_ID);
    $archive->failAt = 2;
    TestKit::throws(function () use ($archive, $journal, $entry)
    {
        engineAt($archive, $journal)->undo($entry['ID']);
    }, 'repaired state was restored');
    TestKit::same($repaired, $archive->all(VAR_ID));
    //Danach klappt es
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same(60, count($archive->all(VAR_ID)));
});

TestKit::test('abgebrochene Reparatur (pending) lässt sich zurücknehmen, wenn sie vollständig ist', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $data = series(R0, 20, 60, 1000.0, 3.0);
    $data[10][1] = 0.0;
    $archive->fill(VAR_ID, $data);
    $original = $archive->all(VAR_ID);
    $entry = repairAll($archive, $journal);
    $journal->entries[$entry['ID']]['State'] = RepairEngine::STATE_PENDING;
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same($original, $archive->all(VAR_ID));
});

TestKit::test('Verdichtung entfernt gleiche Werte: Verschieben lässt sich trotzdem zurücknehmen', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    //Verlauf eines echten Summenzählers
    $archive->fill(VAR_ID, [[R0, 352.61], [R0 + 600, 352.62], [R0 + 1200, 5369061.74], [R0 + 3600, 5369061.75], [R0 + 4080, 352.63], [R0 + 4200, 352.64]]);
    $original = $archive->all(VAR_ID);
    $block = ['from' => R0 + 1200, 'to' => R0 + 3600, 'add' => [[R0 + 1200, 352.62], [R0 + 3600, 352.63]]];
    $entry = engineAt($archive, $journal)->apply(VAR_ID, [$block], 'Test');
    $archive->compact(VAR_ID);
    TestKit::same(4, count($archive->all(VAR_ID)));
    engineAt($archive, $journal)->undo($entry['ID']);
    //auch der erste Wert danach ist wieder da
    TestKit::same($original, $archive->all(VAR_ID));
});

TestKit::test('Verdichtung nach dem Löschen: der Rückkehrwert kommt mit zurück', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $archive->fill(VAR_ID, [[R0, 220.06], [R0 + 600, 220.07], [R0 + 1200, 5368929.19], [R0 + 4080, 220.07], [R0 + 20000, 220.08]]);
    $original = $archive->all(VAR_ID);
    $entry = engineAt($archive, $journal)->apply(VAR_ID, [['from' => R0 + 1200, 'to' => R0 + 1200, 'add' => []]], 'Test');
    $archive->compact(VAR_ID);
    TestKit::same(3, count($archive->all(VAR_ID)));
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same($original, $archive->all(VAR_ID));
});

TestKit::test('Journal aus älteren Fassungen (ohne Folgewert) lässt sich zurücknehmen', function ()
{
    $archive = new FakeArchive();
    $journal = new MemoryJournal();
    $archive->fill(VAR_ID, [[R0, 352.62], [R0 + 1200, 5369061.74], [R0 + 3600, 5369061.75], [R0 + 4080, 352.64]]);
    $original = $archive->all(VAR_ID);
    $block = ['from' => R0 + 1200, 'to' => R0 + 3600, 'add' => [[R0 + 1200, 352.62], [R0 + 3600, 352.63]]];
    $entry = engineAt($archive, $journal)->apply(VAR_ID, [$block], 'Test');
    unset($journal->entries[$entry['ID']]['Blocks'][0]['Next']);
    $archive->compact(VAR_ID);
    engineAt($archive, $journal)->undo($entry['ID']);
    TestKit::same($original, $archive->all(VAR_ID));
});

TestKit::test('Fehlt ein anderer Wert als ein gleicher, wird nichts zurückgenommen', function ()
{
    foreach (['fehlt' => null, 'geändert' => 352.99] as $value) {
        $archive = new FakeArchive();
        $journal = new MemoryJournal();
        $archive->fill(VAR_ID, [[R0, 352.62], [R0 + 1200, 5369061.74], [R0 + 3600, 5369061.75], [R0 + 4080, 352.64]]);
        $block = ['from' => R0 + 1200, 'to' => R0 + 3600, 'add' => [[R0 + 1200, 352.62], [R0 + 3600, 352.63]]];
        $entry = engineAt($archive, $journal)->apply(VAR_ID, [$block], 'Test');
        $archive->delete(VAR_ID, R0 + 3600, R0 + 3600);
        if ($value !== null) {
            $archive->fill(VAR_ID, [[R0 + 3600, $value]]);
        }
        $state = $archive->all(VAR_ID);
        TestKit::throws(function () use ($archive, $journal, $entry)
        {
            engineAt($archive, $journal)->undo($entry['ID']);
        }, 'has changed');
        TestKit::same($state, $archive->all(VAR_ID));
    }
});
