<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Folgefehler: Ein Zähler, der andere zusammenrechnet, übernimmt deren Fehlwerte. Gesucht wird
 * deshalb in den übrigen Zählern nach derselben Differenz zur selben Zeit.
 */
final class FollowError
{
    public const TYPE = 'follow';
    /** So viele Sekunden darf der abhängige Zähler früher oder später springen */
    private const EARLIER = 60;
    private const LATER = 3600;
    /** Kleinere Sprünge (kWh bzw. Einheit der Variable) sind nicht sicher zuzuordnen */
    private const MIN_JUMP = 0.5;

    /**
     * Der Anstieg, den ein Befund bei einem mitrechnenden Zähler auslöst. Nach einem Ausreißer nach
     * unten ist das die Rückkehr: Wer nur Zuwächse addiert, zählt dort alles noch einmal.
     *
     * @return array|null [Zeitpunkt, Sprung]
     */
    public static function rise(array $finding): ?array
    {
        if (!in_array($finding['Type'], [CounterAnalyzer::TYPE_SPIKE, CounterAnalyzer::TYPE_SHIFT], true)) {
            return null;
        }
        return $finding['FirstValue'] > $finding['AnchorValue']
            ? [(int) $finding['From'], $finding['FirstValue'] - $finding['AnchorValue']]
            : [(int) $finding['ReturnTS'], $finding['ReturnValue'] - $finding['FirstValue']];
    }

    /**
     * Umrechnung zwischen zwei Einheiten, null wenn sie nicht zusammenpassen.
     */
    public static function ratio(string $from, string $to): ?float
    {
        $a = VariableUnit::energyFactor($from);
        $b = VariableUnit::energyFactor($to);
        if ($a !== null && $b !== null) {
            return $a / $b;
        }
        return $from === $to ? 1.0 : null;
    }

    /**
     * Sucht den Sprung in den Werten eines anderen Zählers.
     *
     * @param array $before Werte davor als Maßstab, aufsteigend
     * @param array $around Werte ab dem Zeitfenster, aufsteigend
     * @param float $jump   gesuchter Sprung in der Einheit dieses Zählers
     * @param float $grain  Rundung der Werte in dieser Einheit
     *
     * @return array|null [letzter guter Wert, erster falscher Wert, Versatz]
     */
    public static function find(array $before, array $around, int $ts, float $jump, float $minJump, float $grain): ?array
    {
        if ($jump < $minJump || count($before) < 4) {
            return null;
        }
        $largest = 0.0;
        for ($i = 1; $i < count($before); $i++) {
            $largest = max($largest, $before[$i][1] - $before[$i - 1][1]);
        }
        //Einen Sprung, den dieser Zähler auch von sich aus macht, kann man nicht zuordnen
        if ($jump <= 20 * $largest) {
            return null;
        }
        $grain = max($grain, 1e-6 * $jump);
        $a = $before[count($before) - 1];
        foreach ($around as $b) {
            $rise = $b[1] - $a[1];
            //Mehr als der Sprung darf es sein (eigener Verbrauch), aber nur im üblichen Maß
            if ($b[0] >= $ts - self::EARLIER && $b[0] <= $ts + self::LATER && $rise >= $jump - $grain && $rise <= $jump + 20 * $largest + $grain) {
                return [$a, $b, min($jump, $rise)];
            }
            $a = $b;
        }
        return null;
    }

    public static function minJump(string $unit): float
    {
        return self::MIN_JUMP / (VariableUnit::energyFactor($unit) ?? 1.0);
    }

    public static function windowStart(int $ts): int
    {
        return $ts - self::EARLIER;
    }

    public static function windowEnd(int $ts): int
    {
        return $ts + self::LATER;
    }
}
