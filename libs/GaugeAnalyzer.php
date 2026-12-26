<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Prüft normale Messwerte (Temperatur, Leistung, Prozent ...), die steigen und fallen dürfen.
 * Bedienung wie CounterAnalyzer: push() aufsteigend, finish() liefert die Befunde.
 *
 * Grundsatz: Im Zweifel nur melden.
 * - Eindeutig falsch ist nur ein Wert außerhalb des eingetragenen Bereichs.
 * - Ein auffälliger Wert ragt weit aus allen Schritten davor und danach heraus und springt
 *   sofort wieder zurück. Das kann echt sein (Wasserkocher), deshalb nie "Sure".
 * - Das Archiv speichert nur Änderungen. Eine Pause ist nur dann eine Lücke, wenn der Wert
 *   danach weiter weg ist als bei jedem Schritt in der Umgebung. Sie wird nur gemeldet: Was
 *   dazwischen war, weiß niemand, und ein Zwischenwert wäre erfunden.
 */
class GaugeAnalyzer
{
    public const TYPE_RANGE = 'range';
    public const TYPE_GAUGE_SPIKE = 'gauge_spike';
    public const TYPE_GAUGE_GAP = 'gauge_gap';

    /** Schritte davor und danach, an denen gemessen wird */
    private const WINDOW = 25;
    /** So viele Schritte braucht es auf jeder Seite, sonst wird nichts beurteilt */
    private const MIN_STEPS = 8;

    private AnalyzerConfig $c;
    private ?float $min;
    private ?float $max;
    private int $lastTs = PHP_INT_MIN;
    private int $count = 0;
    private bool $truncated = false;
    private array $findings = [];
    /** @var array<int,array{0:int,1:float,2:bool}> Gleitendes Fenster aus Werten im Bereich */
    private array $window = [];
    /** Stelle im Fenster, die als Nächstes beurteilt wird */
    private int $position = 0;
    /** @var array{0:int,1:float}|null letzter Wert im Bereich */
    private ?array $good = null;
    /** @var array<int,array{0:int,1:float}> laufender Abschnitt außerhalb des Bereichs */
    private array $outside = [];
    private bool $interrupted = false;
    private RepeatedError $repeated;

    public function __construct(AnalyzerConfig $config, ?float $min = null, ?float $max = null)
    {
        $this->c = $config;
        $this->min = $min;
        $this->max = $max;
        $this->repeated = new RepeatedError();
    }

    public function push(int $ts, float $value): void
    {
        if ($ts <= $this->lastTs) {
            return;
        }
        $this->lastTs = $ts;
        $this->count++;
        $r = [$ts, $value];
        if (($this->min !== null && $value < $this->min) || ($this->max !== null && $value > $this->max)) {
            $this->outside[] = $r;
            if (count($this->outside) >= $this->c->maxExcursionRecords) {
                $this->closeOutside(null);
                $this->interrupted = true;
            }
            return;
        }
        //Merken, dass davor Werte außerhalb des Bereichs lagen: kein direkter Nachbar
        $interrupted = $this->interrupted || count($this->outside) > 0;
        $this->interrupted = false;
        if (count($this->outside) > 0) {
            $this->closeOutside($r);
        }
        $this->repeated->push($ts, $value, !$interrupted);
        $this->good = $r;
        $this->window[] = [$ts, $value, $interrupted];
        if (count($this->window) - $this->position > self::WINDOW + 1) {
            $this->judge();
        }
    }

    public function finish(): array
    {
        if (count($this->outside) > 0) {
            $this->closeOutside(null);
        }
        while ($this->position < count($this->window)) {
            $this->judge();
        }
        foreach ($this->repeated->finish() as $hits) {
            $this->addRepeated($hits);
        }
        usort($this->findings, function ($a, $b)
        {
            return $a['From'] <=> $b['From'];
        });
        return $this->findings;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    public function getRecordCount(): int
    {
        return $this->count;
    }

    /**
     * Beurteilt den Wert an $position und den Schritt zu ihm hin.
     */
    private function judge(): void
    {
        $i = $this->position++;
        $w = $this->window;
        if ($i >= 1 && !$w[$i][2]) {
            $this->checkGap($w, $i);
        }
        if ($i >= 1 && $i < count($w) - 1 && !$w[$i][2] && !$w[$i + 1][2]) {
            $this->checkSpike($w, $i);
        }
        if ($this->position > self::WINDOW + 1) {
            array_shift($this->window);
            $this->position--;
        }
    }

    private function checkSpike(array $w, int $i): void
    {
        [$a, $x, $b] = [$w[$i - 1], $w[$i], $w[$i + 1]];
        $up = $x[1] - $a[1];
        $down = $x[1] - $b[1];
        if ($up * $down <= 0) {
            return;
        }
        $height = min(abs($up), abs($down));
        //Billige Vorprüfung: Schon ein Nachbarschritt ist zu groß (spart das Sortieren bei fast allen Werten)
        if (($i >= 2 && $height <= 4 * abs($a[1] - $w[$i - 2][1])) || (isset($w[$i + 2]) && $height <= 4 * abs($w[$i + 2][1] - $b[1]))) {
            return;
        }
        $around = $this->around($w, $i - 1, $i + 1);
        if ($around === null) {
            return;
        }
        //Der Wert davor und danach passen zusammen, der dazwischen ragt weit heraus
        if ($height <= 10 * $around['usual'] || $height <= 4 * $around['largest'] || abs($b[1] - $a[1]) > 2 * $around['largest']) {
            return;
        }
        //Wer lange auf dem Wert bleibt, ist kein einzelner Fehlwert
        if ($b[0] - $x[0] > max(60, 3 * $around['interval'])) {
            return;
        }
        $this->add(self::TYPE_GAUGE_SPIKE, CounterAnalyzer::ACTION_DELETE, false, [$a], [$x], $b);
    }

    private function checkGap(array $w, int $i): void
    {
        [$a, $b] = [$w[$i - 1], $w[$i]];
        $dt = $b[0] - $a[0];
        if ($dt <= $this->c->maxGap) {
            return;
        }
        $around = $this->around($w, $i - 1, $i);
        if ($around === null || $dt <= 10 * $around['interval'] || $dt <= 3 * $around['longest']
            || abs($b[1] - $a[1]) <= 3 * $around['largest']) {
            return;
        }
        //Ein Gerät, das bei 0 ruht und wieder anläuft, hat keine Lücke
        if ($a[1] == 0.0) {
            return;
        }
        $this->add(self::TYPE_GAUGE_GAP, CounterAnalyzer::ACTION_NONE, false, [$a], [], $b);
    }

    /**
     * Übliche Schritte links von $from und rechts von $to, null bei zu wenig Vergleich.
     */
    private function around(array $w, int $from, int $to): ?array
    {
        $dt = [];
        $d = [];
        $sides = [
            [max(1, $from - self::WINDOW + 1), $from],
            [$to + 1, min(count($w) - 1, $to + self::WINDOW)]
        ];
        foreach ($sides as [$first, $last]) {
            if ($last - $first + 1 < self::MIN_STEPS) {
                return null;
            }
            for ($k = $first; $k <= $last; $k++) {
                $dt[] = $w[$k][0] - $w[$k - 1][0];
                $d[] = abs($w[$k][1] - $w[$k - 1][1]);
            }
        }
        sort($dt);
        sort($d);
        $n = count($d);
        return [
            'interval' => $dt[intdiv($n - 1, 2)],
            'longest'  => $dt[$n - 1],
            'usual'    => $d[(int) floor(0.9 * ($n - 1))],
            'largest'  => $d[$n - 1]
        ];
    }

    /**
     * Ein Befund für alle Stellen, an denen derselbe Fehlerwert steht. Er ersetzt die Einzelbefunde dazu.
     */
    private function addRepeated(array $hits): void
    {
        $times = [];
        $parts = [];
        foreach ($hits as [$a, $x, $b]) {
            $times[$x[0]] = true;
            $parts[] = [
                'From'    => $x[0],
                'To'      => $x[0],
                'Action'  => CounterAnalyzer::ACTION_DELETE,
                'CtxFrom' => $a[0],
                'CtxTo'   => $b[0],
                'CtxHash' => CounterAnalyzer::hashRecords([$a, $x, $b])
            ];
        }
        $this->findings = array_values(array_filter($this->findings, function ($f) use ($times)
        {
            return $f['Type'] !== self::TYPE_GAUGE_SPIKE || !isset($times[$f['From']]);
        }));
        $before = count($this->findings);
        $this->add(RepeatedError::TYPE, CounterAnalyzer::ACTION_DELETE, false, [$hits[0][0]], [$hits[0][1]], $hits[0][2]);
        $last = count($this->findings) - 1;
        if ($last >= $before) {
            $this->findings[$last]['Parts'] = $parts;
            $this->findings[$last]['Count'] = count($parts);
            $this->findings[$last]['To'] = $parts[count($parts) - 1]['To'];
        }
    }

    private function closeOutside(?array $next): void
    {
        $tooMany = count($this->outside) >= $this->c->maxExcursionRecords;
        $this->add(
            self::TYPE_RANGE,
            $tooMany ? CounterAnalyzer::ACTION_NONE : CounterAnalyzer::ACTION_DELETE,
            !$tooMany && count($this->outside) == 1,
            $this->good === null ? [] : [$this->good],
            $this->outside,
            $next
        );
        $this->outside = [];
    }

    /**
     * @param array      $before höchstens ein Wert davor
     * @param array      $bad    betroffene Werte, leer bei einer Lücke
     * @param array|null $after  Wert danach
     */
    private function add(string $type, string $action, bool $sure, array $before, array $bad, ?array $after): void
    {
        if (count($this->findings) >= $this->c->maxFindings) {
            $this->truncated = true;
            return;
        }
        $context = array_merge($before, $bad, $after === null ? [] : [$after]);
        $first = $context[0];
        $last = $context[count($context) - 1];
        $values = array_column($bad, 1);
        $this->findings[] = [
            'Type'        => $type,
            'Action'      => $action,
            'Sure'        => $sure,
            'From'        => count($bad) > 0 ? $bad[0][0] : $first[0] + 1,
            'To'          => count($bad) > 0 ? $bad[count($bad) - 1][0] : $last[0] - 1,
            'Count'       => count($bad),
            'Offset'      => 0.0,
            'AnchorTS'    => $first[0],
            'AnchorValue' => $first[1],
            'FirstValue'  => count($values) > 0 ? $values[0] : $last[1],
            'Lowest'      => count($values) > 0 ? min($values) : 0.0,
            'Highest'     => count($values) > 0 ? max($values) : 0.0,
            'ReturnTS'    => $last[0],
            'ReturnValue' => $last[1],
            'CtxFrom'     => $first[0],
            'CtxTo'       => $last[0],
            'CtxHash'     => CounterAnalyzer::hashRecords($context)
        ];
    }
}
