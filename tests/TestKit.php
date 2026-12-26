<?php

declare(strict_types=1);

/**
 * Kleiner Testläufer ohne Abhängigkeiten: php tests/run.php
 */
class TestKit
{
    public static int $passed = 0;
    public static array $failed = [];
    private static string $current = '';

    public static function test(string $name, callable $fn): void
    {
        self::$current = $name;
        try {
            $fn();
            self::$passed++;
            echo "  ok    $name\n";
        } catch (\Throwable $e) {
            self::$failed[] = $name;
            echo "  FEHLER $name\n         " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
        }
    }

    public static function same($expected, $actual, string $what = ''): void
    {
        if ($expected !== $actual) {
            throw new \Exception($what . ' erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
        }
    }

    public static function near(float $expected, float $actual, float $eps = 1e-6, string $what = ''): void
    {
        if (abs($expected - $actual) > $eps) {
            throw new \Exception($what . ' erwartet ' . $expected . ', erhalten ' . $actual);
        }
    }

    public static function true($condition, string $what = ''): void
    {
        if (!$condition) {
            throw new \Exception($what . ' ist nicht erfüllt');
        }
    }

    public static function throws(callable $fn, string $contains = ''): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($contains !== '' && strpos($e->getMessage(), $contains) === false) {
                throw new \Exception('Fehlermeldung "' . $e->getMessage() . '" enthält nicht "' . $contains . '"');
            }
            return;
        }
        throw new \Exception('Es wurde kein Fehler ausgelöst');
    }
}

/**
 * Archiv im Speicher. Verhält sich wie in der Symcon-Doku beschrieben:
 * Löschen mit beiden Grenzen inklusive, Lesen aufsteigend.
 */
class FakeArchive implements ArchivDoktor\ArchiveGateway
{
    /** @var array<int,array<int,float>> Variable => [ts => wert] */
    public array $data = [];
    public array $reaggregated = [];
    public bool $failAdd = false;

    public function fill(int $variableID, array $records): void
    {
        foreach ($records as $r) {
            $this->data[$variableID][$r[0]] = (float) $r[1];
        }
        ksort($this->data[$variableID]);
    }

    public function read(int $variableID, int $from, int $to): array
    {
        $out = [];
        foreach ($this->data[$variableID] ?? [] as $ts => $value) {
            if ($ts >= $from && $ts <= $to) {
                $out[] = [$ts, $value];
            }
        }
        return $out;
    }

    public function readBefore(int $variableID, int $before, int $limit): array
    {
        return array_slice($this->read($variableID, 1, $before - 1), -$limit);
    }

    public function readAfter(int $variableID, int $after, int $until, int $limit): array
    {
        return array_slice($this->read($variableID, $after + 1, $until), 0, $limit);
    }

    /** Verdichtung von Symcon: Werte, die gleich dem Vorgänger sind, verschwinden */
    public function compact(int $variableID): void
    {
        $last = null;
        foreach ($this->data[$variableID] as $ts => $value) {
            if ($value === $last) {
                unset($this->data[$variableID][$ts]);
            }
            $last = $value;
        }
    }

    public function delete(int $variableID, int $from, int $to): int
    {
        if ($from < 1 || $to < $from) {
            throw new \Exception('Unzulässiger Löschbereich');
        }
        $n = 0;
        foreach (array_keys($this->data[$variableID] ?? []) as $ts) {
            if ($ts >= $from && $ts <= $to) {
                unset($this->data[$variableID][$ts]);
                $n++;
            }
        }
        return $n;
    }

    public function add(int $variableID, array $records): bool
    {
        if ($this->failAdd) {
            return false;
        }
        foreach ($records as $r) {
            if (isset($this->data[$variableID][$r[0]])) {
                throw new \Exception('Doppelter Zeitstempel ' . $r[0]);
            }
        }
        $this->fill($variableID, $records);
        return true;
    }

    public function reaggregate(int $variableID): bool
    {
        $this->reaggregated[] = $variableID;
        return true;
    }

    public function all(int $variableID): array
    {
        return $this->read($variableID, 1, PHP_INT_MAX);
    }

    /**
     * Summe der positiven Deltas je Stunde, wie die Zähler-Aggregation von Symcon.
     */
    public function hourly(int $variableID): array
    {
        $out = [];
        $prev = null;
        foreach ($this->data[$variableID] as $ts => $value) {
            if ($prev !== null && $value > $prev) {
                $hour = intdiv($ts, 3600) * 3600;
                $out[$hour] = ($out[$hour] ?? 0.0) + ($value - $prev);
            }
            $prev = $value;
        }
        return $out;
    }
}

class MemoryJournal implements ArchivDoktor\JournalStore
{
    public array $entries = [];

    public function save(array $entry): void
    {
        $this->entries[$entry['ID']] = $entry;
    }

    public function load(string $id): ?array
    {
        return $this->entries[$id] ?? null;
    }

    public function listEntries(): array
    {
        return array_reverse(array_values($this->entries));
    }
}

/**
 * Synthetische Zählerreihe: alle $interval Sekunden ein Wert, konstante Leistung.
 */
function series(int $start, int $count, int $interval, float $startValue, float $powerKW): array
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $out[] = [$start + $i * $interval, round($startValue + $powerKW * $i * $interval / 3600, 4)];
    }
    return $out;
}

function analyze(array $records, ?ArchivDoktor\AnalyzerConfig $config = null): array
{
    $analyzer = new ArchivDoktor\CounterAnalyzer($config ?? defaultConfig());
    foreach ($records as $r) {
        $analyzer->push($r[0], (float) $r[1]);
    }
    return $analyzer->finish();
}

function defaultConfig(): ArchivDoktor\AnalyzerConfig
{
    $c = new ArchivDoktor\AnalyzerConfig();
    $c->maxRate = 10.0 / 3600; //10 kW, Einheit kWh
    $c->tolerance = 0.001;
    $c->maxGap = 900;
    $c->gapMinDelta = 0.05;
    return $c;
}
