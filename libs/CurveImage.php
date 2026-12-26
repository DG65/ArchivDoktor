<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Kleine Kurve zu einem Befund als SVG: Werte davor und danach in Blau, die betroffenen in Rot,
 * geplante Stützwerte in Grün.
 * Treppenlinie, weil ein geloggter Wert bis zum nächsten gilt. Kennt Symcon nicht.
 */
class CurveImage
{
    private const WIDTH = 900;
    private const HEIGHT = 320;
    private const LEFT = 20;
    private const RIGHT = 20;
    private const TOP = 34;
    private const BOTTOM = 40;
    /** Liegen Stützwerte im Mittel enger (Pixel), bleibt nur ihre Linie, Punkte liefen ineinander */
    private const DOT_DISTANCE = 6;
    /** So breit (Pixel) muss ein flacher Abschnitt sein, damit seine Beschriftung hineinpasst */
    private const FLAT_WIDTH = 100;

    /**
     * @param array    $records [[Zeit, Wert], ...] aufsteigend
     * @param int      $from    betroffener Zeitraum
     * @param int      $to
     * @param bool     $gap     true = im Zeitraum fehlen Werte, false = die Werte darin sind fraglich
     * @param callable $number  Zahl als Text
     * @param array    $planned geplante Stützwerte [[Zeit, Wert], ...] aufsteigend
     * @param callable|null $flat (Sekunden, Zuwachs danach) => Textzeilen für lange flache Abschnitte
     */
    public static function svg(array $records, int $from, int $to, bool $gap, callable $number, array $planned = [], ?callable $flat = null): string
    {
        if (count($records) == 0) {
            return '';
        }
        $times = array_column($records, 0);
        $values = array_merge(array_column($records, 1), array_column($planned, 1));
        $times = array_merge($times, array_column($planned, 0));
        $t0 = min($times);
        $t1 = max(max($times), $t0 + 1);
        $low = min($values);
        $high = max($values);
        $span = $high > $low ? $high - $low : 1.0;
        $x = function (int $ts) use ($t0, $t1): float
        {
            $ts = max($t0, min($t1, $ts));
            return self::LEFT + ($ts - $t0) / ($t1 - $t0) * (self::WIDTH - self::LEFT - self::RIGHT);
        };
        $y = function (float $value) use ($low, $high, $span): float
        {
            $part = $high > $low ? ($value - $low) / $span : 0.5;
            return self::HEIGHT - self::BOTTOM - $part * (self::HEIGHT - self::TOP - self::BOTTOM);
        };

        $svg = sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" font-family="sans-serif" font-size="14">', self::WIDTH, self::HEIGHT, self::WIDTH, self::HEIGHT);
        $svg .= '<rect width="100%" height="100%" fill="#ffffff"/>';
        foreach ([$low, $high] as $value) {
            $svg .= sprintf('<line x1="%d" x2="%d" y1="%.1F" y2="%.1F" stroke="#dddddd"/>', self::LEFT, self::WIDTH - self::RIGHT, $y($value), $y($value));
        }
        //Betroffener Bereich, mindestens so breit, dass man ihn sieht
        $width = max(6.0, $x($to) - $x($from));
        $svg .= sprintf('<rect x="%.1F" y="%d" width="%.1F" height="%d" fill="%s"/>', $x($from) - ($width == 6.0 ? 3 : 0), self::TOP - 6, $width, self::HEIGHT - self::TOP - self::BOTTOM + 12, $gap ? '#fff3c4' : '#ffe3e3');

        $path = '';
        $last = null;
        foreach ($records as [$ts, $value]) {
            $path .= $last === null
                ? sprintf('M%.1F %.1F', $x($ts), $y($value))
                : sprintf('H%.1FV%.1F', $x($ts), $y($value));
            $last = $value;
        }
        $svg .= '<path d="' . $path . '" fill="none" stroke="#4a6fa5" stroke-width="2"/>';
        foreach ($records as [$ts, $value]) {
            $bad = !$gap && $ts >= $from && $ts <= $to;
            $svg .= sprintf('<circle cx="%.1F" cy="%.1F" r="%s" fill="%s"/>', $x($ts), $y($value), $bad ? '5' : '2.5', $bad ? '#d62828' : '#4a6fa5');
        }

        $svg .= self::planned($records, $planned, $x, $y);

        $text = function (float $px, float $py, string $anchor, string $content): string
        {
            return sprintf('<text x="%.1F" y="%.1F" text-anchor="%s" fill="#444444">%s</text>', $px, $py, $anchor, htmlspecialchars($content, ENT_XML1));
        };
        if ($flat !== null) {
            foreach (self::flatSections($records, $x) as [$a, $b]) {
                //Unter der Linie ist bei einem Zähler Platz, nur ganz unten im Bild nicht
                $lines = $flat($b[0] - $a[0], $b[1] - $a[1]);
                $below = $y($a[1]) + 17 * count($lines) <= self::HEIGHT - self::BOTTOM + 4;
                foreach ($lines as $i => $content) {
                    $svg .= $text(($x($a[0]) + $x($b[0])) / 2, $y($a[1]) + ($below ? 17 * ($i + 1) : 17 * ($i + 1 - count($lines)) - 7), 'middle', $content);
                }
            }
        }
        $svg .= $text(self::LEFT, self::TOP - 14, 'start', $number($high));
        if ($high > $low) {
            $svg .= $text(self::LEFT, self::HEIGHT - self::BOTTOM + 16, 'start', $number($low));
        }
        $svg .= $text(self::LEFT, self::HEIGHT - 6, 'start', date('d.m.Y H:i:s', $t0));
        $svg .= $text(self::WIDTH - self::RIGHT, self::HEIGHT - 6, 'end', date('d.m.Y H:i:s', $t1));
        return $svg . '</svg>';
    }

    /**
     * Auffällig lange Abschnitte ohne neuen Wert. Der übliche Abstand der Werte zählt nicht dazu.
     */
    private static function flatSections(array $records, callable $x): array
    {
        $steps = [];
        for ($i = 1; $i < count($records); $i++) {
            $steps[] = $records[$i][0] - $records[$i - 1][0];
        }
        $sorted = $steps;
        sort($sorted);
        $usual = $sorted[intdiv(count($sorted), 2)] ?? 0;
        $out = [];
        foreach ($steps as $i => $seconds) {
            if ($seconds > 3 * $usual && $x($records[$i + 1][0]) - $x($records[$i][0]) >= self::FLAT_WIDTH) {
                $out[] = [$records[$i], $records[$i + 1]];
            }
        }
        return $out;
    }

    /**
     * Verlauf nach der Reparatur: vom letzten Wert vor der Lücke über die Stützwerte zum ersten danach.
     */
    private static function planned(array $records, array $planned, callable $x, callable $y): string
    {
        if (count($planned) == 0) {
            return '';
        }
        $first = $planned[0][0];
        $last = $planned[count($planned) - 1][0];
        $line = $planned;
        foreach ($records as $r) {
            if ($r[0] < $first) {
                $start = $r;
            } elseif ($r[0] > $last) {
                $line[] = $r;
                break;
            }
        }
        if (isset($start)) {
            array_unshift($line, $start);
        }
        //Mehrere Stufen auf demselben Pixel sieht niemand, das Bild bliebe nur unnötig groß
        $path = '';
        $column = null;
        foreach ($line as $i => [$ts, $value]) {
            $px = $x($ts);
            if ($column !== null && (int) $px === $column && $i < count($line) - 1) {
                continue;
            }
            $path .= sprintf($column === null ? 'M%.1F %.1F' : 'H%.1FV%.1F', $px, $y($value));
            $column = (int) $px;
        }
        $svg = '<path d="' . $path . '" fill="none" stroke="#2a9d4b" stroke-width="2"/>';
        if (($x($last) - $x($first)) / count($planned) >= self::DOT_DISTANCE || count($planned) == 1) {
            foreach ($planned as [$ts, $value]) {
                $svg .= sprintf('<circle cx="%.1F" cy="%.1F" r="3" fill="#2a9d4b"/>', $x($ts), $y($value));
            }
        }
        return $svg;
    }
}
