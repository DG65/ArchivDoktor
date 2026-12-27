<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Einstellungen der Analyse. Alle Mengen in der Einheit der Zählervariable.
 */
class AnalyzerConfig
{
    /** Max. plausibler Zuwachs je Sekunde (0 = keine Leistungsprüfung) */
    public float $maxRate = 0.0;
    /** Erlaubte Abweichung nach unten und Zuschlag nach oben */
    public float $tolerance = 0.0;
    /** Ab diesem Abstand (Sekunden) gilt ein Schritt mit Zuwachs als Lücke */
    public int $maxGap = 900;
    /** Mindestzuwachs, damit eine Pause als Lücke zählt (Stillstand ist keine Lücke) */
    public float $gapMinDelta = 0.0;
    /** Länger als so lange (Sekunden) auf falschem Niveau = bleibend */
    public int $maxExcursionSeconds = 604800;
    /** Mehr Werte als so viele auf falschem Niveau = bleibend */
    public int $maxExcursionRecords = 20000;
    /** Untergrenze für dt bei der Leistungsprüfung (Meldungen im Sekundentakt) */
    public int $minDt = 60;
    /** Höchstzahl Befunde je Lauf */
    public int $maxFindings = 300;
}

/**
 * Prüft eine Zählerreihe im Durchlauf. Die Datensätze werden aufsteigend mit push()
 * übergeben, finish() liefert die Befunde. Kein Symcon-Bezug, dadurch ohne Symcon testbar.
 *
 * Zustände: "normal" (letzter guter Wert = Anker) und "Exkursion" (Werte passen nicht
 * zum Anker). Eine Exkursion endet, sobald ein Wert wieder plausibel zum Anker passt.
 * Endet sie nicht innerhalb der Grenzen, ist sie bleibend: Das neue Niveau wird Anker
 * und die gepufferten Werte laufen noch einmal durch die normale Prüfung.
 *
 * Grundsatz: Im Zweifel nur melden. Zum Löschen vorgeschlagen werden ausschließlich
 * einzelne Werte, längere Abschnitte bekommen höchstens einen Hinweis.
 * - Wächst der Zähler nach einem Rücksprung ohne Sprung wieder über den alten Stand
 *   hinaus, war es ein echter Reset (Tageszähler) und kein vorübergehender Fehler.
 * - Passen die Werte nach einem Rücksprung zum vorletzten guten Wert, war der letzte
 *   "gute" Wert selbst der Ausreißer.
 * - Das Archiv speichert nur Änderungen. Eine Pause ist nur dann eine Lücke, wenn der
 *   Zuwachs größer ist, als er nach einem Stillstand in einem Schritt sein kann.
 */
class CounterAnalyzer
{
    public const TYPE_GAP = 'gap';
    public const TYPE_SPIKE = 'spike';
    public const TYPE_GARBAGE = 'garbage';
    public const TYPE_SHIFT = 'shift';
    public const TYPE_RESET = 'reset';
    public const TYPE_DROP = 'drop';
    public const TYPE_STEP_UP = 'step_up';

    public const ACTION_NONE = 'none';
    public const ACTION_DELETE = 'delete';
    public const ACTION_INTERPOLATE = 'interpolate';
    public const ACTION_SHIFT = 'shift';

    private AnalyzerConfig $c;
    /** @var array{0:int,1:float}|null */
    private ?array $anchor = null;
    private int $lastTs = PHP_INT_MIN;
    /** @var array<int,array{0:int,1:float}> */
    private array $exc = [];
    private bool $noisy = false;
    /** @var array<int,array{0:int,1:float}> Stapel, oberstes Element wird zuerst verarbeitet */
    private array $stack = [];
    private array $findings = [];
    private bool $truncated = false;
    private int $count = 0;

    /** Schritte vor und nach einer möglichen Lücke, an denen sie gemessen wird */
    private const WINDOW = 25;
    /** So viel größer als üblich muss ein Schritt ohne Leistungsgrenze für einen Hinweis sein */
    private const JUMP_FACTOR = 100;
    /** So oft muss ein Zähler regelmäßig zurückgesetzt worden sein, um als Tageszähler zu gelten */
    private const MIN_RESETS = 3;
    /** Mit weniger Vergleichsschritten wird nichts beurteilt */
    private const MIN_STEPS = 5;
    /** So lange (Sekunden) nach Mitternacht darf ein Tageszähler zurückfallen, falls seine Uhr nachgeht */
    private const LATE_RESET = 900;

    /** Wert vor dem Anker, nur wenn beide im Archiv direkt aufeinander folgen */
    private ?array $previous = null;
    /** @var array<int,array{0:int,1:float}> letzte gute Schritte [Dauer, Zuwachs] */
    private array $steps = [];
    /** @var array<int,array> mögliche Lücken, die auf Vergleichsschritte danach warten */
    private array $pending = [];
    /** @var array<int,int> Zeitpunkte, zu denen der Zähler auf 0 zurückfiel */
    private array $resets = [];
    /** @var array<int,float> Stützwerte, die der Archiv-Doktor selbst geschrieben hat [ts => wert] */
    private array $filled;
    /** @var array{0:int,1:float}|null letzter echter Wert vor einer aufgefüllten Strecke */
    private ?array $fillStart = null;
    /** Tageszähler: Der erste Rückfall je Tag um Mitternacht ist gewollt */
    private bool $daily;
    /** @var array{0:int,1:float}|null letzter übergebener Wert */
    private ?array $last = null;
    private int $midnight = PHP_INT_MIN;
    private int $nextMidnight = PHP_INT_MIN;
    private bool $fellToday = false;
    private int $days = 0;
    private int $midnightFalls = 0;
    private int $otherFalls = 0;

    /**
     * @param array $filled Eigene Stützwerte [ts => wert], siehe RepairEngine::filledPoints()
     * @param bool  $daily  Zweiter Durchgang für einen erkannten Tageszähler, siehe isDaily()
     */
    public function __construct(AnalyzerConfig $config, array $filled = [], bool $daily = false)
    {
        $this->c = $config;
        $this->filled = $filled;
        $this->daily = $daily;
    }

    /**
     * Fiel der Zähler (fast) jeden Tag um Mitternacht zurück und sonst kaum? Der erste Wert des Tages muss
     * dafür nicht 0 sein: Wer selten abfragt, sieht erst einen Stand, der schon wieder gezählt hat.
     */
    public function isDaily(): bool
    {
        return $this->midnightFalls >= self::MIN_RESETS && 3 * $this->midnightFalls >= 2 * $this->days
            && 2 * $this->otherFalls <= $this->midnightFalls
            //Mit nur ein, zwei Werten am Tag sind es Tagesergebnisse, kein zählender Tageszähler
            && $this->count > 2 * $this->days;
    }

    public function push(int $ts, float $value): void
    {
        //Gleiche oder ältere Zeitstempel können nicht eingeordnet werden
        if ($ts <= $this->lastTs) {
            return;
        }
        $this->lastTs = $ts;
        $this->count++;
        if ($this->fallsAtMidnight($ts, $value) && $this->daily) {
            $this->startNewDay([$ts, $value]);
            return;
        }
        $this->stack[] = [$ts, $value];
        $this->drain();
    }

    /**
     * Zählt mit, wann der Zähler zurückfällt. Ergebnis: Ist dies der erste Rückfall seit Mitternacht?
     */
    private function fallsAtMidnight(int $ts, float $value): bool
    {
        $last = $this->last;
        $this->last = [$ts, $value];
        if ($ts >= $this->nextMidnight) {
            $this->midnight = (int) strtotime('today', $ts);
            $this->nextMidnight = (int) strtotime('tomorrow', $ts);
            $this->fellToday = false;
            $this->days += $last === null ? 0 : 1;
        }
        if ($last === null || $value >= $last[1] - $this->c->tolerance) {
            return false;
        }
        if ($this->fellToday || $last[0] >= $this->midnight + self::LATE_RESET) {
            $this->otherFalls++;
            return false;
        }
        $this->fellToday = true;
        $this->midnightFalls++;
        return true;
    }

    /**
     * Gewolltes Zurücksetzen: Was vom Vortag noch offen ist, wird abgeschlossen, danach zählt nur der neue Tag.
     */
    private function startNewDay(array $r): void
    {
        while (count($this->exc) > 0) {
            $this->finalizePermanent();
            $this->drain();
        }
        //Der Vortag endete auf einem zu kleinen Wert: Dann ist das hier für den Zähler kein Rückfall
        if ($this->anchor === null || $r[1] >= $this->anchor[1] - $this->c->tolerance) {
            $this->stack[] = $r;
            $this->drain();
            return;
        }
        $this->exc = [$r];
        $this->finalizePermanent(true);
    }

    public function finish(): array
    {
        while (count($this->exc) > 0) {
            $this->finalizePermanent();
            $this->drain();
        }
        foreach ($this->pending as $candidate) {
            $this->decideGap($candidate);
        }
        $this->pending = [];
        $this->markMissedResets();
        //Lücken werden verzögert entschieden, deshalb hier zeitlich ordnen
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
     * Prüfsumme über Datensätze [[ts, wert], ...]. Damit wird vor einer Reparatur
     * festgestellt, ob das Archiv noch so aussieht wie bei der Analyse.
     */
    public static function hashRecords(array $records): string
    {
        $h = hash_init('md5');
        foreach ($records as $r) {
            hash_update($h, $r[0] . ':' . number_format((float) $r[1], 6, '.', '') . ';');
        }
        return substr(hash_final($h), 0, 16);
    }

    private function isFilled(array $r): bool
    {
        return isset($this->filled[$r[0]]) && abs($this->filled[$r[0]] - $r[1]) <= 0.0005 + 1e-9 * abs($r[1]);
    }

    private function drain(): void
    {
        while (count($this->stack) > 0) {
            $this->step(array_pop($this->stack));
        }
    }

    private function valid(array $a, array $b): bool
    {
        $d = $b[1] - $a[1];
        if ($d < -$this->c->tolerance) {
            return false;
        }
        if ($this->c->maxRate > 0) {
            $dt = max($b[0] - $a[0], $this->c->minDt);
            if ($d > $this->c->maxRate * $dt + $this->c->tolerance) {
                return false;
            }
        }
        return true;
    }

    private function step(array $r): void
    {
        if ($this->anchor === null) {
            $this->anchor = $r;
            return;
        }

        if (count($this->exc) == 0) {
            if ($this->valid($this->anchor, $r)) {
                $this->noteJump($this->anchor, $r);
                $this->acceptStep($this->anchor, $r);
                $this->previous = $this->anchor;
                $this->anchor = $r;
            } else {
                $this->exc = [$r];
                $this->noisy = false;
            }
            return;
        }

        //Exkursion: passt der Wert wieder zum letzten guten Wert?
        if ($this->valid($this->anchor, $r)) {
            if ($this->isRealDrop($r)) {
                //Kein vorübergehender Fehler: neues Niveau übernehmen, $r danach normal prüfen
                $this->stack[] = $r;
                $this->finalizePermanent();
                return;
            }
            $this->closeExcursion($r);
            $this->previous = null;
            $this->anchor = $r;
            return;
        }

        if (!$this->valid($this->exc[count($this->exc) - 1], $r)) {
            $this->noisy = true;
        }
        $this->exc[] = $r;
        if (count($this->exc) == 2 && $this->blameAnchor()) {
            return;
        }
        if (($r[0] - $this->exc[0][0] > $this->c->maxExcursionSeconds) ||
            (count($this->exc) > $this->c->maxExcursionRecords)) {
            $this->finalizePermanent();
        }
    }

    /**
     * Der letzte gute Wert war selbst zu hoch: Die beiden Werte danach passen zueinander
     * und zum Wert davor. Dann ist er der Ausreißer, nicht alles, was folgt.
     */
    private function blameAnchor(): bool
    {
        [$first, $second] = $this->exc;
        $a = $this->anchor;
        $p = $this->previous;
        if ($p === null || $first[1] >= $a[1] || !$this->valid($p, $first) || !$this->valid($first, $second)) {
            return false;
        }
        //Tageszähler fallen jeden Tag auf fast denselben Anfangswert zurück. Nach einem tiefen Fall ist $a
        //nur dann ein Fehlwert, wenn der Schritt dorthin für diesen Zähler ungewöhnlich war (42 → 4.198.522 → 42)
        if ($first[1] <= 0.5 * $a[1]) {
            $before = array_slice($this->steps, 0, -1);
            if ($p[1] <= 0 || count($before) < self::MIN_STEPS || $this->usualStep($before, $p, $a) || !$this->usualStep($before, $p, $first)) {
                return false;
            }
        }
        $this->addFinding([
            'Type'        => self::TYPE_SPIKE,
            'Action'      => self::ACTION_DELETE,
            'Sure'        => true,
            'From'        => $a[0],
            'To'          => $a[0],
            'Count'       => 1,
            'Offset'      => 0.0,
            'AnchorTS'    => $p[0],
            'AnchorValue' => $p[1],
            'FirstValue'  => $a[1],
            'ReturnTS'    => $first[0],
            'ReturnValue' => $first[1],
            'CtxFrom'     => $p[0],
            'CtxTo'       => $first[0],
            'CtxHash'     => self::hashRecords([$p, $a, $first])
        ]);
        //Der Schritt auf den Ausreißer war kein bleibender Sprung
        $this->findings = array_values(array_filter($this->findings, function ($finding) use ($a)
        {
            return $finding['Type'] !== self::TYPE_STEP_UP || $finding['From'] !== $a[0];
        }));
        //und zählt weder als Vergleich noch als Lücke
        if (!$this->isFilled($a)) {
            array_pop($this->steps);
        }
        $this->pending = array_values(array_filter($this->pending, function ($candidate) use ($a)
        {
            return $candidate['b'][0] !== $a[0];
        }));
        $this->anchor = $p;
        $this->previous = null;
        $this->exc = [];
        $this->noisy = false;
        $this->stack[] = $second;
        $this->stack[] = $first;
        return true;
    }

    /**
     * $r passt zum Anker. Ist der Zähler aber ohne Sprung dorthin gewachsen, war der
     * Rücksprung echt (Reset, Tageszähler, Zählertausch).
     */
    private function isRealDrop(array $r): bool
    {
        $first = $this->exc[0];
        $last = $this->exc[count($this->exc) - 1];
        if ($first[1] >= $this->anchor[1]) {
            return false;
        }
        [$onlyResets, $steps] = $this->excursionSteps();
        //Am Tag des Rücksprungs kann der Zähler langsamer gelaufen sein als danach (Akku: tags wenig Sonne,
        //nachts volle Ladung). Deshalb zählen auch die Schritte seitdem als Vergleich.
        if (!$this->explainable($last, $r)
            && !($onlyResets && count($steps) >= 2 * self::MIN_STEPS && $this->valid($last, $r) && $this->usualStep($steps, $last, $r))) {
            return false;
        }
        if (count($this->exc) == 1) {
            //Ein einzelner, nur wenig zu kleiner Wert ist kein Reset
            return $first[1] <= 0.5 * $this->anchor[1];
        }
        return !$this->noisy || $onlyResets || $this->isReset($this->anchor, $first);
    }

    /**
     * Verlauf seit dem Rücksprung: Fiel der Zähler darin nur auf 0 zurück (Tageszähler über mehrere
     * Tage) und stieg sonst an? Dazu die letzten Anstiege als Vergleich.
     *
     * @return array [bool, Schritte]
     */
    private function excursionSteps(): array
    {
        $steps = [];
        for ($i = 1; $i < count($this->exc); $i++) {
            [$a, $b] = [$this->exc[$i - 1], $this->exc[$i]];
            if ($this->valid($a, $b)) {
                $steps[] = [$b[0] - $a[0], max(0.0, $b[1] - $a[1])];
            } elseif ($b[1] >= $a[1] || !$this->isReset($a, $b)) {
                return [false, []];
            }
        }
        return [true, array_slice($steps, -self::WINDOW)];
    }

    /**
     * Fehlen Werte über Mitternacht, fällt ein Tageszähler danach nicht auf 0, sondern auf den Stand,
     * den er seit dem verpassten Zurücksetzen erreicht hat. Lag der übliche Zeitpunkt in der Pause,
     * ist das ein normales Zurücksetzen und kein Rücksprung.
     */
    private function markMissedResets(): void
    {
        if (count($this->resets) < self::MIN_RESETS) {
            return;
        }
        $distances = [];
        for ($i = 1; $i < count($this->resets); $i++) {
            $distances[] = $this->resets[$i] - $this->resets[$i - 1];
        }
        $period = $this->quantile($distances, 0.5);
        $regular = array_filter($distances, function ($distance) use ($period)
        {
            return abs($distance - $period) <= 0.1 * $period;
        });
        if ($period < 3600 || count($regular) < self::MIN_RESETS - 1 || 2 * count($regular) < count($distances)) {
            return;
        }
        foreach ($this->findings as $i => $finding) {
            $pause = $finding['From'] - $finding['AnchorTS'];
            if ($finding['Type'] !== self::TYPE_DROP || $pause <= $this->c->maxGap) {
                continue;
            }
            //Nächstgelegenes Zurücksetzen als Taktgeber, damit sich Abweichungen nicht aufsummieren
            $nearest = $this->resets[0];
            foreach ($this->resets as $reset) {
                if (abs($reset - $finding['From']) < abs($nearest - $finding['From'])) {
                    $nearest = $reset;
                }
            }
            $latest = $nearest + floor(($finding['From'] - $nearest) / $period) * $period;
            if ($latest > $finding['AnchorTS']) {
                $this->findings[$i]['Type'] = self::TYPE_RESET;
            }
        }
    }

    /**
     * Ist der Schritt mit normalem Verbrauch zu erklären? Ohne Leistungsgrenze zählt der
     * Vergleich mit den letzten Schritten. Ohne Vergleich gilt: ja, also nicht eingreifen.
     */
    private function explainable(array $a, array $b): bool
    {
        if (!$this->valid($a, $b)) {
            return false;
        }
        if ($this->c->maxRate > 0 || count($this->steps) < self::MIN_STEPS) {
            return true;
        }
        return $this->usualStep($this->steps, $a, $b);
    }

    private function usualStep(array $steps, array $a, array $b): bool
    {
        $interval = max(1.0, $this->quantile(array_column($steps, 0), 0.5));
        $usual = $this->quantile(array_column($steps, 1), 0.9);
        return $b[1] - $a[1] <= 20 * $usual * max(1.0, ($b[0] - $a[0]) / $interval) + $this->c->tolerance;
    }

    /**
     * Ohne eingetragene Leistungsgrenze: Ein Schritt, der weit über allem Üblichen liegt, wird
     * gemeldet. Zum Löschen taugt das nicht, es kann ein echter Nachtrag sein.
     */
    private function noteJump(array $a, array $b): void
    {
        if ($this->c->maxRate > 0 || count($this->steps) < self::WINDOW || $this->isFilled($a) || $this->isFilled($b)) {
            return;
        }
        $last = $this->steps[count($this->steps) - 1];
        if ($b[1] - $a[1] <= self::JUMP_FACTOR * $last[1]) {
            return;
        }
        $interval = max(1.0, $this->quantile(array_column($this->steps, 0), 0.5));
        $largest = max(array_column($this->steps, 1));
        if ($b[1] - $a[1] <= self::JUMP_FACTOR * $largest * max(1.0, ($b[0] - $a[0]) / $interval) + $this->c->tolerance) {
            return;
        }
        //Verglichen mit dem Zählerstand unbedeutend: nach langem Stillstand ist jeder Schritt "riesig"
        if ($b[1] - $a[1] <= max(0.1 * abs($a[1]), 10 * $this->c->gapMinDelta)) {
            return;
        }
        $this->addStepUp($a, $b);
    }

    private function addStepUp(array $a, array $b): void
    {
        $this->addFinding([
            'Type'        => self::TYPE_STEP_UP,
            'Action'      => self::ACTION_NONE,
            'Sure'        => false,
            'From'        => $b[0],
            'To'          => $b[0],
            'Count'       => 1,
            'Offset'      => 0.0,
            'AnchorTS'    => $a[0],
            'AnchorValue' => $a[1],
            'FirstValue'  => $b[1],
            'ReturnTS'    => 0,
            'ReturnValue' => 0.0,
            'CtxFrom'     => $a[0],
            'CtxTo'       => $b[0],
            'CtxHash'     => self::hashRecords([$a, $b])
        ]);
    }

    private function quantile(array $values, float $q): float
    {
        sort($values);
        return (float) $values[(int) floor($q * (count($values) - 1))];
    }

    /**
     * Guter Schritt: als Vergleich merken und auf eine mögliche Lücke prüfen.
     */
    private function acceptStep(array $a, array $b): void
    {
        //Aufgefüllte Strecken zählen als der eine Schritt, der sie vorher waren. Sonst drücken die kleinen
        //Stützwerte das Übliche, und Pausen in der Nachbarschaft wirken plötzlich wie Lücken.
        $wasFilled = $this->isFilled($a);
        if ($this->isFilled($b)) {
            $this->fillStart = $wasFilled ? $this->fillStart : $a;
            return;
        }
        if ($wasFilled) {
            if ($this->fillStart === null) {
                return;
            }
            $a = $this->fillStart;
        }
        $this->fillStart = null;
        $dt = $b[0] - $a[0];
        $d = max(0.0, $b[1] - $a[1]);
        foreach ($this->pending as $i => $candidate) {
            $this->pending[$i]['after'][] = [$dt, $d];
            if (count($this->pending[$i]['after']) >= self::WINDOW) {
                $this->decideGap($this->pending[$i]);
                unset($this->pending[$i]);
            }
        }
        if (!$wasFilled && $dt > $this->c->maxGap && $d > $this->c->gapMinDelta && $dt >= 2) {
            $this->pending[] = ['a' => $a, 'b' => $b, 'before' => $this->steps, 'after' => []];
        }
        $this->steps[] = [$dt, $d];
        if (count($this->steps) > self::WINDOW) {
            array_shift($this->steps);
        }
    }

    /**
     * Lücke oder Stillstand? Nach einem Stillstand kann der erste Schritt nur so groß sein
     * wie der Verbrauch in einem Meldeabstand oder die Auflösung des Zählers. Erst ein
     * deutlich größerer Zuwachs muss sich während der Pause angesammelt haben.
     */
    private function decideGap(array $candidate): void
    {
        $steps = array_merge($candidate['before'], $candidate['after']);
        if (count($steps) < self::MIN_STEPS) {
            return;
        }
        [$a, $b] = [$candidate['a'], $candidate['b']];
        $interval = $this->quantile(array_column($steps, 0), 0.5);
        $growth = array_column($steps, 1);
        $limit = max($this->c->gapMinDelta, 3 * $this->quantile($growth, 0.5));
        if ($this->c->maxRate > 0) {
            //Bei grober Auflösung ist der Abstand der Werte länger als der Meldeabstand
            $limit = max($limit, $this->c->maxRate * min($interval, $this->c->maxGap / 3));
        } else {
            $limit = max($limit, 1.5 * $this->quantile($growth, 0.9));
        }
        if ($b[0] - $a[0] <= 3 * $interval || $b[1] - $a[1] <= $limit + $this->c->tolerance) {
            return;
        }
        foreach ($this->findings as $finding) {
            if ($finding['Type'] === self::TYPE_STEP_UP && $finding['From'] === $b[0]) {
                return;
            }
        }
        if ($this->c->maxRate <= 0) {
            //So schnell hat der Zähler nie gezählt: ein Sprung (Tausch, falscher Wert), nichts zum Auffüllen
            $fastest = max(array_map(function ($step)
            {
                return $step[1] / max(1, $step[0]);
            }, $steps));
            if (($b[1] - $a[1]) / ($b[0] - $a[0]) > 20 * $fastest) {
                $this->addStepUp($a, $b);
                return;
            }
        }
        $this->addFinding([
            'Type'        => self::TYPE_GAP,
            'Action'      => self::ACTION_INTERPOLATE,
            'Sure'        => false,
            'From'        => $a[0] + 1,
            'To'          => $b[0] - 1,
            'Count'       => 0,
            'Offset'      => 0.0,
            'AnchorTS'    => $a[0],
            'AnchorValue' => $a[1],
            'FirstValue'  => $b[1],
            'ReturnTS'    => $b[0],
            'ReturnValue' => $b[1],
            'CtxFrom'     => $a[0],
            'CtxTo'       => $b[0],
            'CtxHash'     => self::hashRecords([$a, $b])
        ]);
    }

    /**
     * Die Exkursion ist vorbei: $r passt wieder zum Anker.
     */
    private function closeExcursion(array $r): void
    {
        $a = $this->anchor;
        $first = $this->exc[0];
        $last = $this->exc[count($this->exc) - 1];
        $n = count($this->exc);

        $type = self::TYPE_SPIKE;
        $action = self::ACTION_DELETE;
        $offset = 0.0;
        if ($n > 1) {
            //Mehrere Werte werden nie zum Löschen vorgeschlagen, nur gemeldet
            $type = self::TYPE_GARBAGE;
            $action = self::ACTION_NONE;
            if (!$this->noisy) {
                $offset = $this->shiftOffset($a, $first);
                //Der verschobene Verlauf darf nicht über den Rückkehrwert hinausragen
                if ($last[1] + $offset <= $r[1] + $this->c->tolerance) {
                    $type = self::TYPE_SHIFT;
                    $action = self::ACTION_SHIFT;
                } else {
                    $offset = 0.0;
                }
            }
        }

        $this->addFinding([
            'Type'        => $type,
            'Action'      => $action,
            'Sure'        => $type === self::TYPE_SPIKE,
            'From'        => $first[0],
            'To'          => $last[0],
            'Count'       => $n,
            'Offset'      => $offset,
            'AnchorTS'    => $a[0],
            'AnchorValue' => $a[1],
            'FirstValue'  => $first[1],
            'ReturnTS'    => $r[0],
            'ReturnValue' => $r[1],
            'CtxFrom'     => $a[0],
            'CtxTo'       => $r[0],
            'CtxHash'     => self::hashRecords(array_merge([$a], $this->exc, [$r]))
        ]);
        $this->exc = [];
        $this->noisy = false;
    }

    private function shiftOffset(array $a, array $first): float
    {
        if ($first[1] < $a[1]) {
            //Nahe 0 = Neustart des Zählers: er hat ab 0 weitergezählt
            if ($this->isReset($a, $first)) {
                return $a[1];
            }
            return $a[1] - $first[1];
        }
        return $a[1] - $first[1];
    }

    private function isReset(array $a, array $first): bool
    {
        return $first[1] <= max($this->c->tolerance, 0.01 * abs($a[1]));
    }

    /**
     * Die Exkursion kommt nicht zurück: als bleibend melden, das neue Niveau wird Anker
     * und die übrigen gepufferten Werte werden normal geprüft.
     */
    private function finalizePermanent(bool $newDay = false): void
    {
        $a = $this->anchor;
        $first = $this->exc[0];
        if ($first[1] < $a[1]) {
            $type = $newDay || $this->isReset($a, $first) ? self::TYPE_RESET : self::TYPE_DROP;
            if ($type === self::TYPE_RESET) {
                $this->resets[] = $first[0];
            }
        } else {
            $type = self::TYPE_STEP_UP;
        }
        $this->addFinding([
            'Type'        => $type,
            'Action'      => self::ACTION_NONE,
            'Sure'        => false,
            'From'        => $first[0],
            'To'          => $first[0],
            'Count'       => 1,
            'Offset'      => 0.0,
            'AnchorTS'    => $a[0],
            'AnchorValue' => $a[1],
            'FirstValue'  => $first[1],
            'ReturnTS'    => 0,
            'ReturnValue' => 0.0,
            'CtxFrom'     => $a[0],
            'CtxTo'       => $first[0],
            'CtxHash'     => self::hashRecords([$a, $first])
        ]);

        $rest = array_slice($this->exc, 1);
        $this->anchor = $first;
        $this->previous = null;
        $this->exc = [];
        $this->noisy = false;
        //Umgekehrt auf den Stapel, damit der älteste Wert zuerst verarbeitet wird
        for ($i = count($rest) - 1; $i >= 0; $i--) {
            $this->stack[] = $rest[$i];
        }
    }

    private function addFinding(array $finding): void
    {
        if (count($this->findings) >= $this->c->maxFindings) {
            $this->truncated = true;
            return;
        }
        $this->findings[] = $finding;
    }
}
