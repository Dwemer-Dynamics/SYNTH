<?php

/**
 * The Slim/Twig dashboard's shared navigation data (R13d; moved from ui/tmpl/nav_bridge.php with the classic shell): the
 * lists of ui/nav.php, the development-build flag of the wordmark and the legacy redirect lookup over
 * ui/public/legacy-redirects.php. ui/public/index.php loads it.
 *
 * Include-only: ui/public/ serves only index.php.
 */
declare(strict_types=1);

if (!function_exists('synth_nav')) {

    /** The navigation lists of ui/nav.php, read once per request. */
    function synth_nav(): array
    {
        static $navigation = null;
        if ($navigation === null) {
            $loaded = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'nav.php';
            $navigation = is_array($loaded) ? $loaded : [];
        }

        return $navigation;
    }

    /** True for a development build (.version_number.txt contains "dev"): the wordmark then reads SYNTH DEV. */
    function synth_nav_dev_build(): bool
    {
        $versionFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.version_number.txt';
        $version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';

        return stripos($version, 'dev') !== false;
    }

    /**
     * Where an old dashboard URL now lives, by ui/public/legacy-redirects.php: the full new URL (starting with $uiBase),
     * or null when no rule names this path and query. $path is relative to ui/ (control_panel.php, configuration).
     */
    function synth_legacy_redirect(string $path, array $query, string $uiBase): ?string
    {
        static $table = null;
        if ($table === null) {
            $loaded = require __DIR__ . DIRECTORY_SEPARATOR . 'legacy-redirects.php';
            $table = is_array($loaded) ? $loaded : [];
        }
        $tab = isset($query['tab']) && is_string($query['tab']) ? $query['tab'] : null;
        foreach ($table[$path] ?? [] as $rule) {
            if ((isset($rule['tab']) && $rule['tab'] !== $tab) || (!empty($rule['no_tab']) && $tab !== null)) {
                continue;
            }
            foreach ($rule['match'] ?? [] as $name => $value) {
                if (($query[$name] ?? null) !== $value) {
                    continue 2;
                }
            }
            // A fragment (#player-quests) stays at the end, after any carried arguments.
            [$to, $fragment] = array_pad(explode('#', (string) $rule['to'], 2), 2, null);
            parse_str((string) parse_url($to, PHP_URL_QUERY), $fixed);
            $carried = array_diff_key($query, array_flip($rule['drop'] ?? ['tab', 'embed']), $fixed);
            $carried = empty($rule['root']) ? array_filter($carried, static fn ($value): bool => is_string($value)) : [];
            if ($carried !== []) {
                $to .= (str_contains($to, '?') ? '&' : '?') . http_build_query($carried, '', '&', PHP_QUERY_RFC3986);
            }

            // A root rule's URL is relative to the install root (the /api/v1 downloads), any other to the UI base path.
            $base = rtrim($uiBase, '/');
            if (!empty($rule['root']) && str_ends_with($base, '/ui')) {
                $base = substr($base, 0, -3);
            }

            return $base . $to . ($fragment !== null ? '#' . $fragment : '');
        }

        return null;
    }
}
