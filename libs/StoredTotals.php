<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Vergleicht die Stunden- und Tageswerte, die Symcon neben den Einzelwerten speichert, mit den
 * Einzelwerten selbst. Bekommt die Einzelwerte aufsteigend und rechnet mit: beim Messwert das
 * zeitgewichtete Mittel, beim Zähler die Summe der Zuwächse. Kennt Symcon nicht.
 */
class StoredTotals
{
    public const TYPE = 'totals';
    public const HOUR = 0;
    public const DAY = 1;

    /** Ab dieser Abweichung gilt ein Wert als falsch, bezogen auf die übliche Größe in diesem Zeitraum */
    private const LIMIT = [self::HOUR => 0.05, self::DAY => 0.02];
    /** Einzelne Stunden daneben sind meist nur Rundung an der Stundengrenze */
    private const MIN_HOURS = 3;
    /** So viele Stunden werden höchstens gesammelt, bevor verglichen wird */
    private const CHUNK = 2000;
    private const EXAMPLES = 10;

    private bool $counter;
    private bool $ignoreZeros;
    private float $unit;
    private int $from;
    private int $to;
    /** @var callable (Stufe, von, bis) => [Beginn => Wert] */
    private $stored;
    private ?array $last = null;
    private array $open = [];
    private array $done = [self::HOUR => [], self::DAY => []];
    private array $result = [
        self::HOUR => ['checked' => 0, 'wrong' => 0, 'missing' => 0],
        self::DAY  => ['checked' => 0, 'wrong' => 0, 'missing' => 0]
    ];
    private array $examples = [self::HOUR => [], self::DAY => []];
    private int $first = 0;
    private int $lastBad = 0;

    /**
     * @param bool     $counter     Zähler statt Messwert
     * @param bool     $integer     ganze Zahl, der gespeicherte Mittelwert kann gerundet sein
     * @param bool     $ignoreZeros Einstellung des Archivs: Nullen und negative Werte zählen nicht mit
     * @param callable $stored      liefert die gespeicherten Werte einer Stufe
     */
    public function __construct(bool $counter, bool $integer, bool $ignoreZeros, int $from, int $to, callable $stored)
    {
        $this->counter = $counter;
        $this->ignoreZeros = $counter && $ignoreZeros;
        $this->unit = $integer ? 1.0 : 0.0;
        $this->from = $from;
        $this->to = $to;
        $this->stored = $stored;
    }

    public function push(int $ts, float $value): void
    {
        if ($this->ignoreZeros && $value <= 0) {
            return;
        }
        if ($this->last === null) {
            $this->last = [$ts, $value];
            return;
        }
        [$start, $old] = $this->last;
        if ($ts < $start) {
            return;
        }
        foreach ([self::HOUR, self::DAY] as $level) {
            $this->advance($level, $start, $ts, $old, $value);
        }
        $this->last = [$ts, $value];
        if (count($this->done[self::HOUR]) >= self::CHUNK) {
            $this->compare();
        }
    }

    /**
     * @return array|null Befund ohne Variable, null wenn alles stimmt
     */
    public function finish(): ?array
    {
        $this->compare();
        $hours = $this->result[self::HOUR];
        $days = $this->result[self::DAY];
        if ($days['wrong'] + $days['missing'] == 0 && $hours['wrong'] + $hours['missing'] < self::MIN_HOURS) {
            return null;
        }
        return [
            'Type'     => self::TYPE,
            'Action'   => self::TYPE,
            'Sure'     => false,
            'From'     => $this->first,
            'To'       => $this->lastBad,
            'Count'    => $days['wrong'] + $days['missing'],
            'Hours'    => $hours,
            'Days'     => $days,
            //Tage sagen mehr, Stunden nur, wenn alle Tage stimmen
            'Level'    => count($this->examples[self::DAY]) > 0 ? self::DAY : self::HOUR,
            'Examples' => $this->examples[self::DAY] ?: $this->examples[self::HOUR]
        ];
    }

    public static function begin(int $level, int $ts): int
    {
        if ($level === self::DAY) {
            return (int) mktime(0, 0, 0, (int) date('n', $ts), (int) date('j', $ts), (int) date('Y', $ts));
        }
        //Zeitzonen mit halben Stunden
        return $ts - ($ts + (int) date('Z', $ts)) % 3600;
    }

    private static function end(int $level, int $begin): int
    {
        if ($level === self::DAY) {
            //An Tagen der Zeitumstellung sind es 23 oder 25 Stunden
            return (int) mktime(0, 0, 0, (int) date('n', $begin), (int) date('j', $begin) + 1, (int) date('Y', $begin));
        }
        return $begin + 3600;
    }

    /**
     * Verteilt den Abschnitt vom letzten zum neuen Wert auf die Stunden bzw. Tage, die er berührt.
     */
    private function advance(int $level, int $start, int $ts, float $old, float $value): void
    {
        if (!isset($this->open[$level])) {
            $begin = self::begin($level, $start);
            //Beginnt die Reihe mittendrin, ist der erste Abschnitt nicht vollständig
            $this->open[$level] = ['begin' => $begin, 'end' => self::end($level, $begin), 'sum' => 0.0, 'abs' => 0.0, 'values' => 0, 'whole' => $start == $begin];
        }
        while ($ts >= $this->open[$level]['end']) {
            $end = $this->open[$level]['end'];
            $this->hold($level, max($start, $this->open[$level]['begin']), $end, $old);
            $this->close($level);
            $this->open[$level] = ['begin' => $end, 'end' => self::end($level, $end), 'sum' => 0.0, 'abs' => 0.0, 'values' => 0, 'whole' => true];
        }
        $this->hold($level, max($start, $this->open[$level]['begin']), $ts, $old);
        $this->open[$level]['values']++;
        if ($this->counter && $value > $old) {
            $this->open[$level]['sum'] += $value - $old;
            $this->open[$level]['abs'] += $value - $old;
        }
    }

    private function hold(int $level, int $from, int $to, float $value): void
    {
        if (!$this->counter && $to > $from) {
            $this->open[$level]['sum'] += $value * ($to - $from);
            $this->open[$level]['abs'] += abs($value) * ($to - $from);
        }
    }

    private function close(int $level): void
    {
        $o = $this->open[$level];
        if (!$o['whole'] || $o['begin'] < $this->from || $o['end'] > $this->to + 1) {
            return;
        }
        $length = $this->counter ? 1 : $o['end'] - $o['begin'];
        $this->done[$level][$o['begin']] = [$o['sum'] / $length, $o['abs'] / $length, $o['values']];
    }

    private function compare(): void
    {
        foreach ([self::HOUR, self::DAY] as $level) {
            $done = $this->done[$level];
            $this->done[$level] = [];
            if (count($done) == 0) {
                continue;
            }
            $stored = ($this->stored)($level, min(array_keys($done)), max(array_keys($done)));
            foreach ($done as $begin => [$right, $size, $values]) {
                $this->result[$level]['checked']++;
                $found = $stored[$begin] ?? null;
                if ($found === null) {
                    //Ohne einen einzigen neuen Wert muss dort auch nichts stehen
                    if ($values == 0) {
                        continue;
                    }
                    $this->result[$level]['missing']++;
                } elseif (abs($found - $right) <= max(1e-6, $this->unit, self::LIMIT[$level] * $size)) {
                    continue;
                } else {
                    $this->result[$level]['wrong']++;
                }
                $this->first = $this->first == 0 ? $begin : min($this->first, $begin);
                $this->lastBad = max($this->lastBad, self::end($level, $begin) - 1);
                if (count($this->examples[$level]) < self::EXAMPLES) {
                    $this->examples[$level][] = [$begin, $found, $right];
                }
            }
        }
    }
}
