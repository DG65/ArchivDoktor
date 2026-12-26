<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Liest die Einheit einer Variable aus ihrer Darstellung oder ihrem Profil.
 */
final class VariableUnit
{
    /**
     * @return string Einheit ohne Leerzeichen am Rand, leer wenn die Variable keine trägt
     */
    public static function read(int $variableID): string
    {
        if (!IPS_VariableExists($variableID)) {
            return '';
        }
        if (function_exists('IPS_GetVariablePresentation')) {
            try {
                //Löst auch Vorlagen auf. Bei Darstellung "Profil" steht dort nur der Profilname
                $presentation = IPS_GetVariablePresentation($variableID);
            } catch (\Throwable $e) {
                $presentation = null;
            }
            if (is_array($presentation) && count($presentation) > 0) {
                $suffix = trim((string) ($presentation['SUFFIX'] ?? ''));
                return $suffix !== '' ? $suffix : self::profileSuffix((string) ($presentation['PROFILE'] ?? ''));
            }
        }
        $variable = IPS_GetVariable($variableID);
        $custom = (string) ($variable['VariableCustomProfile'] ?? '');
        return self::profileSuffix($custom !== '' ? $custom : (string) ($variable['VariableProfile'] ?? ''));
    }

    /**
     * kWh je Einheit, null wenn es keine Energie ist. "mWh" (Milli) ist bewusst nicht "MWh".
     */
    public static function energyFactor(string $unit): ?float
    {
        if ($unit === 'MWh') {
            return 1000.0;
        }
        return ['wh' => 0.001, 'kwh' => 1.0, 'gwh' => 1000000.0][strtolower($unit)] ?? null;
    }

    /**
     * Umrechnung von einer Einheit in die andere, null wenn sie nicht zusammenpassen.
     */
    public static function factor(string $from, string $to): ?float
    {
        if ($from === $to) {
            return 1.0;
        }
        $a = self::energyFactor($from);
        $b = self::energyFactor($to);
        if ($a === null || $b === null) {
            //"mW" (Milli) ist bewusst nicht "MW"
            $power = ['W' => 0.001, 'kW' => 1.0, 'KW' => 1.0, 'MW' => 1000.0];
            [$a, $b] = [$power[$from] ?? null, $power[$to] ?? null];
        }
        return $a !== null && $b !== null ? $a / $b : null;
    }

    /**
     * Bereich, den ein Messwert dieser Einheit physikalisch nicht verlassen kann.
     *
     * @return array [kleinster, größter], null = keine Grenze
     */
    public static function physicalRange(string $unit): array
    {
        if ($unit === '°C') {
            return [-273.15, null];
        }
        return [in_array($unit, ['lx', 'ppm', 'ppb', 'µg/m³', 'hPa', 'mbar'], true) ? 0.0 : null, null];
    }

    /**
     * Elektrische Größen springen beim Schalten von Geräten, ein Einzelwert sagt dort nichts.
     */
    public static function isJumpy(string $unit): bool
    {
        return in_array(strtolower($unit), ['w', 'kw', 'mw', 'va', 'kva', 'var', 'kvar', 'a', 'ma'], true);
    }

    private static function profileSuffix(string $profile): string
    {
        if ($profile === '' || !IPS_VariableProfileExists($profile)) {
            return '';
        }
        return trim((string) IPS_GetVariableProfile($profile)['Suffix']);
    }
}
