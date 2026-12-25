<?php

declare(strict_types=1);

namespace Synth\Managers\WorldManager;

/**
 * Pure Fallout 4 / DLC / mod WTHR EditorID normalizer and environmental hazard detector.
 *
 * Converts raw Fallout 4 engine weather EditorIDs (e.g. `CommonwealthMistyRainy`, `DLC03_RadFogWeather`,
 * `DLC04_NukaWorldClear`) into natural, grounded weather prose for `<weather>`, while leaving already-human-readable
 * strings (e.g. `Rain`, `Fog`) intact. Also detects Far Harbor's radioactive Fog and Glowing Sea toxic weather cues
 * without duplicating the client's `world.radstorm` flag.
 */
final class WeatherNormalizer
{
    /** Exact case-insensitive map of known Fallout 4, DLC, and workshop WTHR EditorIDs to natural weather prose. */
    private const KNOWN_WEATHERS = [
        // Commonwealth (Fallout4.esm)
        'commonwealthclear' => 'Clear skies',
        'commonwealthclear2' => 'Clear skies',
        'commonwealthclearnocloud' => 'Clear, cloudless skies',
        'commonwealthclearsanctuary' => 'Clear skies',
        'commonwealthcleardiamondcity' => 'Clear skies',
        'commonwealthcleargoodneighbor' => 'Clear skies',
        'commonwealthcleartrailer' => 'Clear skies',
        'commonwealthclearvicious' => 'Clear, bright skies',
        'commonwealthclear_vicious' => 'Clear, bright skies',
        'commonwealthcleardark' => 'Clear, dark skies',
        'commonwealthsanctuaryclear' => 'Clear skies',
        'defaultweather' => 'Clear skies',
        'neutralweather' => 'Clear skies',
        'prewarclear' => 'Clear skies',
        'commonwealthmisty' => 'Misty',
        'commonwealthmistyrainy' => 'Misty and rainy',
        'commonwealthrain' => 'Rainy',
        'commonwealthrainlight' => 'Light rain',
        'commonwealthrainheavy' => 'Heavy rain',
        'commonwealthrainstorm' => 'Rainstorm',
        'commonwealthstorm' => 'Stormy',
        'commonwealthovercast' => 'Overcast',
        'commonwealthovercastlight' => 'Lightly overcast',
        'commonwealthpartlycloudy' => 'Partly cloudy',
        'commonwealthcloudy' => 'Cloudy',
        'commonwealthfoggy' => 'Foggy',
        'commonwealthfog' => 'Foggy',
        'commonwealthdensefog' => 'Dense fog',
        'commonwealthdusty' => 'Dusty haze',
        'commonwealthduststorm' => 'Dust storm',
        'commonwealthpolluted' => 'Polluted, hazy skies',
        'commonwealthdarkskies' => 'Dark, overcast skies',
        'commonwealthgsovercast' => 'Toxic, irradiated Glowing Sea haze',
        'commonwealthgsradstorm' => 'Radioactive storm (radstorm)',
        'commonwealthgsradstormbackup' => 'Radioactive storm (radstorm)',
        'commonwealthgsradstormold' => 'Radioactive storm (radstorm)',
        'dlc05commonwealthgsradstormfasttransition' => 'Radioactive storm (radstorm)',
        'vrworkshopshared_commonwealthgsradstormnohazard' => 'Stormy, eerie green skies',

        // Far Harbor (DLCCoast.esm / DLC03)
        'dlc03_radfogweather' => 'Radioactive Island Fog',
        'dlc03_radfog' => 'Radioactive Island Fog',
        'dlc03_radfogheavy' => 'Heavy radioactive Island Fog',
        'dlc03_radfoglight' => 'Light radioactive Island Fog',
        'dlc03_radmist' => 'Radioactive Island mist',
        'dlc03_radmistweather' => 'Radioactive Island mist',
        'dlc03_radmistweatherfast' => 'Radioactive Island mist',
        'dlc03_farharborradfog' => 'Radioactive Island Fog',
        'dlc03_foggy' => 'Thick coastal fog',
        'dlc03_foggyweather' => 'Thick coastal fog',
        'dlc03_misty' => 'Coastal mist',
        'dlc03_mistyweather' => 'Coastal mist',
        'dlc03_mistyrainy' => 'Misty coastal rain',
        'dlc03_mistyrainyweather' => 'Misty coastal rain',
        'dlc03_rain' => 'Coastal rain',
        'dlc03_rainweather' => 'Coastal rain',
        'dlc03_overcast' => 'Overcast coastal skies',
        'dlc03_overcastweather' => 'Overcast coastal skies',
        'dlc03_clear' => 'Clear coastal skies',
        'dlc03_clearweather' => 'Clear coastal skies',
        'dlc03_clearweatherfast' => 'Clear coastal skies',
        'dlc03_partlycloudy' => 'Partly cloudy coastal skies',
        'dlc03_radstorm' => 'Radioactive storm (radstorm)',
        'dlc03atomm01_radstorm' => 'Radioactive storm (radstorm)',

        // Nuka-World (DLCNukaWorld.esm / DLC04 — canonical IDs omit underscore after DLC04)
        'dlc04nukaworldclear' => 'Clear, dry desert skies',
        'dlc04nukaworldcleardusty' => 'Clear, dusty desert skies',
        'dlc04nukaworlddust' => 'Dry, dusty winds',
        'dlc04nukaworldrain' => 'Desert rain',
        'dlc04nukaworldendgamedark' => 'Dark, ominous desert skies',
        'dlc04_nukaworldclear' => 'Clear, dry desert skies',
        'dlc04_nukaworldclear2' => 'Clear, dry desert skies',
        'dlc04_nukaworldovercast' => 'Overcast, dusty skies',
        'dlc04_nukaworlddusty' => 'Dry, dusty winds',
        'dlc04_nukaworldmisty' => 'Hazy desert mist',
        'dlc04_nukaworldrain' => 'Desert rain',
        'dlc04_nukaworldfoggy' => 'Dusty fog',
        'dlc04_nukaworldradstorm' => 'Radioactive storm (radstorm)',
    ];

    /**
     * Normalizes a raw WTHR EditorID into readable weather prose while preserving already-natural labels.
     */
    public static function normalize(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || WorldManager::isUnknown($trimmed)) {
            return '';
        }

        $key = strtolower($trimmed);
        if (isset(self::KNOWN_WEATHERS[$key])) {
            return self::KNOWN_WEATHERS[$key];
        }

        // Preserve already human-readable weather strings (e.g. "Rain", "Fog", "Light rain").
        if (!self::looksLikeEditorId($trimmed)) {
            return $trimmed;
        }

        // Heuristic fallback for unknown vanilla/DLC/mod WTHR EditorIDs.
        $cleaned = $trimmed;
        $cleaned = (string) preg_replace('/^(?:VRWorkshopShared_|WTHR_|FX_)/i', '', $cleaned);
        $cleaned = (string) preg_replace('/^(?:DLC\d+(?:[A-Za-z0-9]+)?_+|DLC\d+(?=[A-Z]))/i', '', $cleaned);
        $cleaned = (string) preg_replace('/^(?:Commonwealth|FarHarbor|NukaWorld|TrueStorms|Vivid|Calamity|PollutedClimate|NAC|TS)_?/i', '', $cleaned);
        $cleaned = (string) preg_replace('/(?:FastTransition|Fast|Backup|Old|NoHazard)$/i', '', $cleaned);
        $cleaned = (string) preg_replace('/Weather$/i', '', $cleaned);
        $cleaned = (string) preg_replace('/(?:FastTransition|Fast|Backup|Old|NoHazard)$/i', '', $cleaned);
        $cleaned = (string) preg_replace('/\d+$/', '', $cleaned);
        $cleaned = str_replace(['_', '-'], ' ', $cleaned);
        // Split CamelCase boundaries ("MistyRainy" -> "Misty Rainy", "GSRadstorm" -> "GS Radstorm").
        $cleaned = (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $cleaned);
        $cleaned = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1 $2', $cleaned);
        $cleaned = trim((string) preg_replace('/\s+/', ' ', $cleaned));

        if ($cleaned === '') {
            // Fall back to splitting the original token cleanly rather than returning blank or leaking underscores.
            $fallback = str_replace(['_', '-'], ' ', $trimmed);
            $fallback = (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $fallback);
            $fallback = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1 $2', $fallback);
            $cleaned = trim((string) preg_replace('/\s+/', ' ', $fallback));
        }

        $prose = strtolower($cleaned);
        $prose = (string) preg_replace('/\bgs\b/', 'Glowing Sea', $prose);
        $prose = (string) preg_replace('/\brad\s+fog\b/', 'radioactive fog', $prose);
        $prose = (string) preg_replace('/\brad\s+mist\b/', 'radioactive mist', $prose);
        $prose = (string) preg_replace('/\brad\s+storm\b/', 'radstorm', $prose);
        $prose = (string) preg_replace('/\bnuka\s*world\b/', 'Nuka-World', $prose);
        $prose = (string) preg_replace('/\bfar\s*harbor\b/', 'Far Harbor', $prose);
        $prose = trim((string) preg_replace('/\s+/', ' ', $prose));

        if ($prose === '') {
            return '';
        }

        return ucfirst($prose);
    }

    /**
     * Whether $raw represents Far Harbor's radioactive Fog / mist (distinct from a radstorm per radstorm_weather.hpp).
     */
    public static function isFarHarborRadFog(string $raw): bool
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || stripos($trimmed, 'nohazard') !== false) {
            return false;
        }

        return preg_match('/(?:dlc03[_a-z0-9]*rad(?:fog|mist)|rad[_ ]?(?:fog|mist))/i', $trimmed) === 1;
    }

    /**
     * Whether $raw represents a Glowing Sea toxic atmosphere or Glowing Sea storm WTHR EditorID.
     */
    public static function isGlowingSeaHazard(string $raw): bool
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || stripos($trimmed, 'nohazard') !== false) {
            return false;
        }

        return preg_match('/(?:commonwealthgs(?:overcast|radstorm|storm|toxic|fog)|glowing\s*sea)/i', $trimmed) === 1;
    }

    /**
     * Whether $raw names a radstorm WTHR EditorID (excluding radiation-free NoHazard variants).
     */
    public static function isRadstormEditorId(string $raw): bool
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || stripos($trimmed, 'nohazard') !== false) {
            return false;
        }

        return preg_match('/rad[_ ]?storm/i', $trimmed) === 1;
    }

    /**
     * Environmental hazard cue for `<world>`, or an empty string when none applies.
     *
     * Respects `radstorm_weather.hpp`'s deliberate separation: Far Harbor's radioactive Fog gets its own distinct
     * environmental hazard cue, while radstorm/Glowing Sea storm cues are suppressed whenever `$radstormActive` is
     * already true so the existing `<radstorm>` cue is never duplicated.
     */
    public static function hazardCue(string $raw, bool $radstormActive = false): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || WorldManager::isUnknown($trimmed) || stripos($trimmed, 'nohazard') !== false) {
            return '';
        }

        if (self::isFarHarborRadFog($trimmed)) {
            return "Far Harbor's radioactive Fog hangs heavy in the air, carrying steady radiation and low visibility.";
        }

        if ($radstormActive) {
            return '';
        }

        if (self::isRadstormEditorId($trimmed)) {
            if (self::isGlowingSeaHazard($trimmed)) {
                return 'A toxic Glowing Sea radstorm rolls overhead with green lightning and radiation outdoors.';
            }

            return 'A radioactive storm rolls overhead with green lightning and radiation outdoors.';
        }

        if (self::isGlowingSeaHazard($trimmed)) {
            return 'Toxic, irradiated Glowing Sea haze hangs in the air, exposing anyone outdoors to radiation.';
        }

        return '';
    }

    private static function looksLikeEditorId(string $value): bool
    {
        if (str_contains($value, '_')) {
            return true;
        }
        if (preg_match('/^(?:Commonwealth|DLC\d+|FarHarbor|NukaWorld|DefaultWeather|NeutralWeather|Prewar|VRWorkshop|TrueStorms|WTHR|FX)/i', $value) === 1) {
            return true;
        }
        if (preg_match('/Weather$/i', $value) === 1 && !str_contains($value, ' ')) {
            return true;
        }
        if (!str_contains($value, ' ') && preg_match('/[a-z][A-Z]/', $value) === 1) {
            return true;
        }

        return false;
    }
}
