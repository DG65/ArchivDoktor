<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Immer wiederkehrende Fehlerwerte bei Messwerten, z. B. 999,99 beim Preis oder 0 bei einem
 * Ladestand von 44 %. Ein einzelner Ausschlag fällt GaugeAnalyzer auf. Hier zählt die Wiederholung:
 * genau derselbe Wert ist mehrmals kurz da, und davor und danach geht es auf gleicher Höhe weiter.
 *
 * Zwei Fälle, beides nur für den kleinsten bzw. größten Wert der Reihe:
 * - Fehlerwert: Er liegt weit abseits von allem, was sonst vorkommt.
 * - Aussetzer: Der Wert fällt auf 0, obwohl er sich sonst nur in kleinen Schritten ändert. Bleibt er
 *   nach so einem Fall auch einmal länger auf 0, ist es ein Gerät, das abschaltet, und kein Aussetzer.
 *
 * Kann trotzdem echt sein, deshalb nie "eindeutig". Speicherbedarf unabhängig von der Länge der Reihe.
 */
class RepeatedError
{
    public const TYPE = 'repeat';

    /** So oft muss der Wert auftreten */
    private const MIN_ERRORS = 2;
    private const MIN_DROPOUTS = 3;
    /** So lange darf er höchstens stehen bleiben (Sekunden) */
    private const MAX_ERROR_SECONDS = 3600;
    private const MAX_DROPOUT_SECONDS = 600;
    /** Abstand eines Fehlerwerts als Vielfaches der Spanne aller übrigen Werte */
    private const DISTANCE = 10;
    /** So viel genügt, wenn er zugleich so viel größer ist als jeder übrige Wert (999,99 bei Preisen bis 136) */
    private const DISTANCE_LARGE = 5;
    /** Tiefe eines Aussetzers als Vielfaches der üblichen Schritte */
    private const DEPTH = 10;
    /** Weniger verschiedene Werte hat eher ein Schalter als ein Messwert */
    private const MIN_DISTINCT = 8;
    /** Vergleichsschritte: mindestens und höchstens gemerkt */
    private const MIN_STEPS = 20;
    private const MAX_STEPS = 4096;
    /** Mehr Ausschläge werden nicht gemerkt, so oft irrt sich kein Gerät */
    private const MAX_HITS = 5000;
    /** Mehr Stellen passen nicht in einen Befund */
    public const MAX_PARTS = 300;

    /** @var array{0:int,1:float}|null */
    private ?array $a = null;
    /** @var array{0:int,1:float}|null */
    private ?array $x = null;
    private int $count = 0;
    /** @var array<string,bool> */
    private array $distinct = [];
    /** Je Richtung: Randwert, nächster anderer Wert, Stellen [davor, Wert, danach] */
    private array $low = ['value' => null, 'next' => null, 'hits' => []];
    private array $high = ['value' => null, 'next' => null, 'hits' => []];
    /** @var array<int,float> */
    private array $steps = [];
    private int $stride = 1;
    private int $seen = 0;
    /** Größte Höhe, aus der der Wert auf 0 fiel und dort länger blieb: Das Gerät schaltet ab */
    private float $switchedOff = 0.0;

    /**
     * @param bool $connected false = dazwischen lagen Werte, die schon als Fehler gelten
     */
    public function push(int $ts, float $value, bool $connected): void
    {
        $b = [$ts, $value];
        $this->count++;
        if (count($this->distinct) <= self::MIN_DISTINCT) {
            $this->distinct[(string) $value] = true;
        }
        $this->extreme($this->low, $value, -1);
        $this->extreme($this->high, $value, 1);
        if (!$connected) {
            $this->a = null;
            $this->x = $b;
            return;
        }
        if ($this->x !== null) {
            if ($value != 0.0 && $this->x[1] != 0.0) {
                $this->addStep(abs($value - $this->x[1]));
            }
            if ($this->a !== null) {
                $this->hit($this->a, $this->x, $b);
            }
        }
        $this->a = $this->x;
        $this->x = $b;
    }

    /**
     * @return array [[Stelle, ...], ...] je gefundenem Fehlerwert, Stelle = [davor, Wert, danach]
     */
    public function finish(): array
    {
        $result = [];
        foreach ([[$this->low, $this->high], [$this->high, $this->low]] as [$side, $other]) {
            $hits = $this->isErrorValue($side, $other) ? $side['hits'] : $this->dropouts($side);
            if (count($hits) > 0) {
                $result[] = $hits;
            }
        }
        return $result;
    }

    private function extreme(array &$side, float $value, int $direction): void
    {
        if ($side['value'] === null || ($value - $side['value']) * $direction > 0) {
            $side = ['value' => $value, 'next' => $side['value'], 'hits' => []];
        } elseif ($value != $side['value'] && ($side['next'] === null || ($value - $side['next']) * $direction > 0)) {
            $side['next'] = $value;
        }
    }

    /**
     * Merkt sich kurze Ausschläge auf den Randwert, wenn es davor und danach ähnlich weitergeht.
     */
    private function hit(array $a, array $x, array $b): void
    {
        if ($x[1] == 0.0 && $b[0] - $x[0] > self::MAX_DROPOUT_SECONDS) {
            $this->switchedOff = max($this->switchedOff, abs($a[1]));
        }
        $height = min(abs($x[1] - $a[1]), abs($x[1] - $b[1]));
        if (($x[1] - $a[1]) * ($x[1] - $b[1]) <= 0 || $b[0] - $x[0] > self::MAX_ERROR_SECONDS || abs($b[1] - $a[1]) > $height / 4) {
            return;
        }
        if ($x[1] < $a[1] && $x[1] == $this->low['value'] && count($this->low['hits']) < self::MAX_HITS) {
            $this->low['hits'][] = [$a, $x, $b];
        } elseif ($x[1] > $a[1] && $x[1] == $this->high['value'] && count($this->high['hits']) < self::MAX_HITS) {
            $this->high['hits'][] = [$a, $x, $b];
        }
    }

    private function isErrorValue(array $side, array $other): bool
    {
        if (count($side['hits']) < self::MIN_ERRORS || !$this->isRare($side['hits']) || $side['next'] === null) {
            return false;
        }
        $spread = abs($side['next'] - $other['value']);
        $distance = abs($side['value'] - $side['next']);
        $largest = max(abs($side['next']), abs($other['value']));
        return $spread > 0 && ($distance >= self::DISTANCE * $spread
            || ($distance >= self::DISTANCE_LARGE * $spread && abs($side['value']) >= self::DISTANCE_LARGE * $largest));
    }

    private function dropouts(array $side): array
    {
        if ($side['value'] != 0.0 || count($this->steps) < self::MIN_STEPS) {
            return [];
        }
        $steps = $this->steps;
        sort($steps);
        $usual = $steps[(int) floor(0.9 * (count($steps) - 1))];
        if ($this->switchedOff > 0 && $this->switchedOff >= self::DEPTH * $usual) {
            return [];
        }
        $hits = array_values(array_filter($side['hits'], function (array $hit) use ($usual)
        {
            [$a, $x, $b] = $hit;
            $depth = min(abs($a[1]), abs($b[1]));
            return $depth >= self::DEPTH * $usual && abs($b[1] - $a[1]) <= max($usual, $depth / 10)
                && $b[0] - $x[0] <= self::MAX_DROPOUT_SECONDS;
        }));
        return count($hits) >= self::MIN_DROPOUTS && $this->isRare($hits) ? $hits : [];
    }

    /**
     * Zu häufig ist es kein Fehler, sondern das Verhalten des Geräts.
     */
    private function isRare(array $hits): bool
    {
        return count($this->distinct) > self::MIN_DISTINCT && count($hits) < self::MAX_HITS && count($hits) <= 0.05 * $this->count;
    }

    /**
     * Gleichmäßig ausgedünnte Stichprobe: Ist sie voll, bleibt jeder zweite Schritt.
     */
    private function addStep(float $step): void
    {
        if ($this->seen++ % $this->stride != 0) {
            return;
        }
        $this->steps[] = $step;
        if (count($this->steps) >= self::MAX_STEPS) {
            $this->steps = array_values(array_filter($this->steps, function (int $i)
            {
                return $i % 2 == 0;
            }, ARRAY_FILTER_USE_KEY));
            $this->stride *= 2;
        }
    }
}
