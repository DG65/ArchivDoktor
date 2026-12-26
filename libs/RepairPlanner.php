<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Macht aus einem Befund und dem aktuellen Umfeld im Archiv einen Reparaturblock:
 * ['from' => int, 'to' => int, 'add' => [[ts, wert], ...]]
 * Bedeutung: Inhalt des Zeitbereichs [from, to] durch 'add' ersetzen.
 */
class RepairPlanner
{
    /** Schrittweite der Stützwerte in Sekunden */
    public int $step = 300;
    /** Höchstzahl Stützwerte je Lücke, die Schrittweite wird sonst vergrößert */
    public int $maxPoints = 5000;
    /** Zielvariable ist Integer */
    public bool $integer = false;
    /** Nachkommastellen der Stützwerte bei Float */
    public int $precision = 4;

    /** Grund, wenn plan() null liefert */
    public const REASON_NONE = '';
    public const REASON_CHANGED = 'changed';
    public const REASON_NO_POINTS = 'no_points';
    public string $reason = self::REASON_NONE;

    /**
     * @param array $finding Befund aus CounterAnalyzer
     * @param array $ctx     Datensätze [[ts, wert], ...] aufsteigend aus [CtxFrom, CtxTo]
     * @param array $ref     Optional: Datensätze einer Referenz-Zählervariable (aufsteigend)
     *
     * @return array|null null, wenn der Befund nicht (mehr) reparierbar ist
     */
    public function plan(array $finding, array $ctx, array $ref = []): ?array
    {
        $this->reason = self::REASON_NONE;
        //Die Analyse sieht je Sekunde nur den ersten Wert, im Archiv können mehrere stehen
        $first = self::firstPerSecond($ctx);
        if (CounterAnalyzer::hashRecords($first) !== $finding['CtxHash'] && CounterAnalyzer::hashRecords($ctx) !== $finding['CtxHash']) {
            $this->reason = self::REASON_CHANGED;
            return null;
        }
        switch ($finding['Action']) {
            case CounterAnalyzer::ACTION_DELETE:
                return ['from' => (int) $finding['From'], 'to' => (int) $finding['To'], 'add' => $this->others($finding, $ctx)];

            case CounterAnalyzer::ACTION_SHIFT:
                $add = [];
                $level = array_column($first, 1, 0);
                foreach ($ctx as $r) {
                    if ($r[0] >= $finding['From'] && $r[0] <= $finding['To']) {
                        //Ein weiterer Wert derselben Sekunde kann schon auf dem richtigen Niveau liegen
                        $target = $level[$r[0]] + $finding['Offset'];
                        $moved = $r[1] + $finding['Offset'];
                        $add[] = [$r[0], abs($r[1] - $target) < abs($moved - $target) ? $r[1] : $this->round($moved)];
                    }
                }
                return ['from' => (int) $finding['From'], 'to' => (int) $finding['To'], 'add' => $add];

            case CounterAnalyzer::ACTION_INTERPOLATE:
                if (count($first) != 2) {
                    $this->reason = self::REASON_CHANGED;
                    return null;
                }
                [$a, $b] = $first;
                foreach ($ctx as $r) {
                    //Letzter Stand vor der Lücke, falls in dieser Sekunde noch ein höherer folgte
                    if ($r[0] == $a[0] && $r[1] >= $a[1] && $r[1] <= $b[1]) {
                        $a = $r;
                    }
                }
                $add = $this->interpolate($a, $b, $ref);
                if (count($add) == 0) {
                    //z. B. Integer-Zähler mit einem Zuwachs von nur 1
                    $this->reason = self::REASON_NO_POINTS;
                    return null;
                }
                return ['from' => $a[0] + 1, 'to' => $b[0] - 1, 'add' => $add];
        }
        return null;
    }

    /**
     * Je Sekunde nur der erste Wert, so wie ihn die Analyse sieht.
     */
    public static function firstPerSecond(array $records): array
    {
        $out = [];
        $last = null;
        foreach ($records as $r) {
            if ($r[0] !== $last) {
                $out[] = $r;
            }
            $last = $r[0];
        }
        return $out;
    }

    /**
     * Symcon löscht nur nach Uhrzeit. Steht in derselben Sekunde außer dem Fehlwert noch ein anderer
     * Wert, muss er danach wieder ins Archiv: Gelöscht wird nur, was der Befund genannt hat.
     */
    private function others(array $finding, array $ctx): array
    {
        $bad = array_column(self::firstPerSecond($ctx), 1, 0);
        if (($finding['Count'] ?? 0) == 1 && isset($finding['FirstValue'])) {
            $bad[$finding['From']] = $finding['FirstValue'];
        }
        return array_values(array_filter($ctx, function ($r) use ($finding, $bad)
        {
            return $r[0] >= $finding['From'] && $r[0] <= $finding['To'] && $r[1] != $bad[$r[0]];
        }));
    }

    /**
     * Stützwerte zwischen zwei Datensätzen. Ohne brauchbare Referenz linear, sonst wird
     * der Zuwachs nach dem Verlauf der Referenz verteilt. Die Summe bleibt in beiden
     * Fällen gleich: Anfangs- und Endwert werden nicht verändert.
     */
    public function interpolate(array $a, array $b, array $ref = []): array
    {
        $dt = $b[0] - $a[0];
        if ($dt < 2) {
            return [];
        }
        $step = max(1, $this->step, (int) ceil($dt / ($this->maxPoints + 1)));

        $refStart = 0.0;
        $refTotal = 0.0;
        if (count($ref) >= 2) {
            $refStart = $this->valueAt($ref, $a[0]);
            $refTotal = $this->valueAt($ref, $b[0]) - $refStart;
        }

        $points = [];
        $lastValue = $a[1];
        $lastFraction = 0.0;
        for ($t = $a[0] + $step; $t < $b[0]; $t += $step) {
            //Zu nah am Endwert bringt der Punkt nichts mehr
            if ($b[0] - $t < $step / 2) {
                break;
            }
            if ($refTotal > 0) {
                $f = ($this->valueAt($ref, $t) - $refStart) / $refTotal;
            } else {
                $f = ($t - $a[0]) / $dt;
            }
            //Nie rückwärts, nie über den Endwert hinaus
            $f = max($lastFraction, min(1.0, $f));
            $lastFraction = $f;
            $value = $this->round($a[1] + ($b[1] - $a[1]) * $f);
            //Das Archiv enthält nur Änderungen: kein Wert doppelt, auch nicht der Endwert
            if ($value <= $lastValue || $value >= $b[1]) {
                continue;
            }
            $points[] = [$t, $value];
            $lastValue = $value;
        }
        return $points;
    }

    private function round(float $value): float
    {
        return $this->integer ? round($value) : round($value, $this->precision);
    }

    /**
     * Wert einer aufsteigenden Reihe zum Zeitpunkt $t, linear zwischen den Nachbarn.
     */
    private function valueAt(array $records, int $t): float
    {
        $n = count($records);
        if ($t <= $records[0][0]) {
            return (float) $records[0][1];
        }
        if ($t >= $records[$n - 1][0]) {
            return (float) $records[$n - 1][1];
        }
        $lo = 0;
        $hi = $n - 1;
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if ($records[$mid][0] <= $t) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        $span = $records[$hi][0] - $records[$lo][0];
        if ($span <= 0) {
            return (float) $records[$lo][1];
        }
        return $records[$lo][1] + ($records[$hi][1] - $records[$lo][1]) * ($t - $records[$lo][0]) / $span;
    }
}
