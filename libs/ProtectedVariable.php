<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Variablen, an denen nie etwas repariert wird: Schalter, Vorgaben, Behänge, Kontakte und Batterieanzeigen von Geräten.
 * Ihr Verlauf ist ein Protokoll von Ereignissen, dort gibt es keinen „richtigen“ Zwischenwert.
 */
final class ProtectedVariable
{
    public const REASONS = [
        'action'  => 'only reported: switch or set point',
        'control' => 'only reported: control value',
        'battery' => 'only reported: battery indicator',
        'state'   => 'only reported: position or state'
    ];

    /** Idents der Batterieanzeigen (Matter, Z-Wave, Zigbee, HomeMatic). Speicher und Autos heißen anders */
    private const BATTERY = [
        'batpercentremaining', 'batchargelevel', 'batreplacementneeded', 'lowbat', 'low_bat', 'lowbattery', 'low_battery',
        'battery_low', 'batterylow', 'batterylowvariable', 'batteryvariable', 'battery', 'battery_state', 'batterie', 'batteriestatus'
    ];

    /** Darstellungen Rollladen, Schalter und Aufzählung: nie ein Messwert */
    private const STATE_PRESENTATIONS = [
        '{6075FC22-69AF-B110-3749-C24138883082}', '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}', '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}'
    ];
    private const STATE_PROFILE = '/^~(shutter|window|door|lock|motion|presence|contact|switch|alert)/i';
    private const COVER = '/rol+(a|ä|ae)den|rollo|jalousie|raffstore|markise|behang|lamelle|shutter|blinds?\b|awning/iu';
    private const POSITION = '/^(position|behangposition|stellung|lamellen?|slat|tilt|intensityvariable)/iu';
    /** Messwerte in Prozent, die das Rollladen-Profil nur für die Anzeige tragen */
    private const PERCENT_VALUE = '/quote|autarkie|anteil|lade(zu)?stand|\bsoc\b|state of charge|feuchte|humidity|f(ü|ue)llstand/iu';
    private const CONTACT = '/kontakt|contact/iu';

    /**
     * @param bool $counter Zähler mit Aktion bleiben reparierbar, die Aktion setzt sie meist nur zurück
     *
     * @return string Schlüssel aus REASONS, leer wenn repariert werden darf
     */
    public static function reason(int $variableID, bool $counter): string
    {
        $ident = strtolower((string) IPS_GetObject($variableID)['ObjectIdent']);
        if (preg_match('/^(ctl|svc)_/', $ident) === 1) {
            return 'control';
        }
        if (in_array($ident, self::BATTERY, true)) {
            return 'battery';
        }
        $variable = IPS_GetVariable($variableID);
        //Eigene Aktion 1 heißt in Symcon: abgeschaltet
        if (!$counter && (($variable['VariableAction'] ?? 0) > 0 || ($variable['VariableCustomAction'] ?? 0) > 1)) {
            return 'action';
        }
        return !$counter && self::isState($variableID, $variable, $ident) ? 'state' : '';
    }

    /**
     * Behänge und Kontakte ohne eigene Aktion. Der Name allein genügt nie: „Jalousien“ kann auch deren Verbrauch sein.
     */
    private static function isState(int $variableID, array $variable, string $ident): bool
    {
        $presentation = [];
        if (function_exists('IPS_GetVariablePresentation')) {
            try {
                $presentation = IPS_GetVariablePresentation($variableID);
            } catch (\Throwable $e) {
                $presentation = [];
            }
        }
        $presentation = is_array($presentation) ? $presentation : [];
        $profile = (string) ($presentation['PROFILE'] ?? '');
        if ($profile === '') {
            $custom = (string) ($variable['VariableCustomProfile'] ?? '');
            $profile = $custom !== '' ? $custom : (string) ($variable['VariableProfile'] ?? '');
        }
        $name = IPS_GetName($variableID);
        $type = strtoupper((string) ($presentation['PRESENTATION'] ?? ''));
        if (in_array($type, self::STATE_PRESENTATIONS, true) || preg_match(self::STATE_PROFILE, $profile) === 1) {
            $isShutter = $type === self::STATE_PRESENTATIONS[0] || stripos($profile, '~shutter') === 0;
            return !$isShutter || preg_match(self::PERCENT_VALUE, $name . ' ' . $ident) !== 1;
        }
        $unit = VariableUnit::read($variableID);
        if ($unit !== '' && $unit !== '%') {
            return false;
        }
        $parentID = IPS_GetParent($variableID);
        $isCover = preg_match(self::COVER, $name . ' ' . $ident . ' ' . ($parentID > 0 ? IPS_GetName($parentID) : '')) === 1;
        $isPosition = preg_match(self::POSITION, $name) === 1 || preg_match(self::POSITION, $ident) === 1;
        return ($isCover && ($unit === '%' || $isPosition)) || ($unit === '' && preg_match(self::CONTACT, $name . ' ' . $ident) === 1);
    }
}
