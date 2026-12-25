<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// Validates a decoded extension.json against the API 1.4 schema and reports every problem at once.
// Unknown fields are refused so a typo never silently disables a rule.
final class ManifestValidator
{
    private const REQUIRED = ['id', 'name', 'version', 'api', 'entry', 'autoload'];
    private const OPTIONAL = [
        '$schema', 'description', 'authors', 'license', 'homepage', 'hooks', 'settings',
        'provides', 'permissions', 'content', 'ingame_page', 'image', 'page',
    ];
    public const PERMISSIONS = ['http.routes', 'storage.tables', 'automations'];
    public const ROUTE_PATTERN = '/^(GET|POST|PUT|PATCH|DELETE) ([a-z0-9_-]+|\{[a-z][a-z0-9_]*\})(\/([a-z0-9_-]+|\{[a-z][a-z0-9_]*\}))*$/D';
    public const WORKER_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    public const NAMESPACE_ROOT = 'Synth\\Extensions\\';

    private const SETTING_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';
    private const SETTING_FIELDS = [
        'type', 'default', 'label', 'description', 'options', 'min', 'max', 'group',
        'step', 'max_length', 'option_labels', 'visible_if', 'ingame', 'renamed_from',
    ];
    private const MAX_SETTING_LABEL = 60;
    private const MAX_SETTING_DESCRIPTION = 300;
    private const MAX_SETTING_GROUP = 40;
    private const MAX_SETTING_OPTIONS = 200;
    private const MAX_SETTING_OPTION = 40;
    private const MAX_RENAMED_FROM = 8;

    public const INGAME_FOLDER = 'ingame';
    public const WEB_FOLDER = 'web';
    private const INGAME_PAGE_PATTERN = '#\Aingame/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.html?\z#';
    private const IMAGE_PATH_PATTERN = '#\Aassets/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:png|jpe?g|webp|gif)\z#';
    private const MAX_IMAGE_BYTES = 1048576;
    private const PAGE_FIELDS = ['title', 'url', 'icon', 'frame'];
    private const PAGE_FRAMES = ['shell', 'none'];
    private const PAGE_URL_PATTERN = '#\Aweb/(?:(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*)?\z#';

    /**
     * @return list<string> problems; empty when the manifest is valid.
     *   $folder is the extension's directory name; $directory, when given, checks file paths on disk.
     */
    public static function validate(mixed $manifest, string $folder, ?string $directory = null): array
    {
        if (!is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            return ['manifest must be a JSON object'];
        }
        $errors = [];
        foreach (array_diff(array_keys($manifest), self::REQUIRED, self::OPTIONAL) as $key) {
            $errors[] = "unknown field: {$key}";
        }
        foreach (self::REQUIRED as $key) {
            if (!array_key_exists($key, $manifest)) {
                $errors[] = "missing field: {$key}";
            }
        }

        $id = $manifest['id'] ?? null;
        if (array_key_exists('id', $manifest)) {
            if (!is_string($id) || strlen($id) > 64 || preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D', $id) !== 1) {
                $errors[] = 'id must be lowercase words joined by hyphens, at most 64 characters';
            } elseif ($id !== $folder) {
                $errors[] = "id must equal the folder name ({$folder})";
            }
        }
        if (array_key_exists('name', $manifest) && (!is_string($manifest['name']) || trim($manifest['name']) === '' || strlen($manifest['name']) > 100)) {
            $errors[] = 'name must be 1-100 characters';
        }
        if (array_key_exists('version', $manifest) && (!is_string($manifest['version'])
            || preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', $manifest['version']) !== 1)) {
            $errors[] = 'version must be SemVer such as 1.2.0';
        }
        if (array_key_exists('api', $manifest) && !self::apiSupported($manifest['api'])) {
            $errors[] = 'api must be a caret range this server supports, such as ^' . Hooks::API_VERSION;
        }
        foreach (['$schema', 'description', 'license', 'homepage'] as $key) {
            if (array_key_exists($key, $manifest) && !is_string($manifest[$key])) {
                $errors[] = "{$key} must be a string";
            }
        }
        if (array_key_exists('authors', $manifest)) {
            $authors = $manifest['authors'];
            if (!is_array($authors) || !array_is_list($authors)) {
                $errors[] = 'authors must be a list of {"name": ...}';
            } else {
                foreach ($authors as $author) {
                    if (!is_array($author) || !is_string($author['name'] ?? null)) {
                        $errors[] = 'authors must be a list of {"name": ...}';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('entry', $manifest)) {
            $errors = [...$errors, ...self::entryErrors($manifest)];
        }
        if (array_key_exists('hooks', $manifest)) {
            $hooks = $manifest['hooks'];
            if (!is_array($hooks) || !array_is_list($hooks)) {
                $errors[] = 'hooks must be a list of hook names';
            } else {
                foreach ($hooks as $hook) {
                    if (!is_string($hook) || !in_array($hook, Hooks::all(), true)) {
                        $errors[] = 'unknown hook: ' . (is_string($hook) ? $hook : gettype($hook));
                    }
                }
            }
        }
        if (array_key_exists('settings', $manifest)) {
            $errors = [...$errors, ...self::settingsErrors($manifest['settings'])];
        }
        if (array_key_exists('ingame_page', $manifest)) {
            $errors = [...$errors, ...self::ingamePageErrors($manifest['ingame_page'], $directory)];
        }
        if (array_key_exists('image', $manifest)) {
            $errors = [...$errors, ...self::imageErrors($manifest['image'], $directory)];
        }
        if (array_key_exists('page', $manifest)) {
            $errors = [...$errors, ...self::pageErrors($manifest['page'], $directory)];
        }

        return [...$errors, ...self::capabilityErrors($manifest)];
    }

    // permissions, content, provides.routes and provides.workers: what the extension adds beyond hooks, declared up front.
    private static function capabilityErrors(array $manifest): array
    {
        $errors = [];
        $permissions = $manifest['permissions'] ?? [];
        if (!is_array($permissions) || !array_is_list($permissions)) {
            return ['permissions must be a list'];
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !in_array($permission, self::PERMISSIONS, true)) {
                $errors[] = 'unknown permission: ' . (is_string($permission) ? $permission : gettype($permission));
            }
        }
        $content = $manifest['content'] ?? [];
        if (!is_array($content) || ($content !== [] && array_is_list($content))) {
            $errors[] = 'content must be an object';
        } else {
            foreach ($content as $key => $path) {
                if (!in_array($key, ['scripts', 'triggers'], true)) {
                    $errors[] = "content: unknown field {$key}";
                } elseif (!is_string($path) || str_contains($path, '..') || preg_match('~^[A-Za-z0-9_-][A-Za-z0-9._/-]*\.json$~D', $path) !== 1) {
                    $errors[] = "content.{$key} must be the relative path of a .json file inside the extension";
                }
            }
            if ($content !== [] && !in_array('automations', $permissions, true)) {
                $errors[] = 'content needs the automations permission';
            }
        }
        $provides = $manifest['provides'] ?? [];
        if (!is_array($provides) || ($provides !== [] && array_is_list($provides))) {
            return [...$errors, 'provides must be an object'];
        }
        foreach (array_diff(array_keys($provides), ['routes', 'workers']) as $key) {
            $errors[] = "provides: unknown field {$key}";
        }
        $routes = $provides['routes'] ?? [];
        if (!is_array($routes) || !array_is_list($routes) || count($routes) > 20) {
            $errors[] = 'provides.routes must be a list of at most 20 "METHOD path" entries';
        } else {
            foreach ($routes as $route) {
                if (!is_string($route) || preg_match(self::ROUTE_PATTERN, $route) !== 1) {
                    $errors[] = 'provides.routes: bad entry ' . (is_string($route) ? $route : gettype($route));
                }
            }
            if ($routes !== [] && !in_array('http.routes', $permissions, true)) {
                $errors[] = 'provides.routes needs the http.routes permission';
            }
        }
        $workers = $provides['workers'] ?? [];
        if (!is_array($workers) || !array_is_list($workers) || count($workers) > 5 || count(array_unique(array_map('strval', $workers))) !== count($workers)) {
            $errors[] = 'provides.workers must be a list of at most 5 distinct names';
        } else {
            foreach ($workers as $worker) {
                if (!is_string($worker) || strlen($worker) > 40 || preg_match(self::WORKER_PATTERN, $worker) !== 1) {
                    $errors[] = 'provides.workers: bad name';
                }
            }
        }

        return $errors;
    }

    // Does a stored value fit a declared setting?
    public static function settingValueValid(array $definition, mixed $value): bool
    {
        return ExtensionSettings::fits($value, $definition);
    }

    private static function apiSupported(mixed $range): bool
    {
        if (!is_string($range) || preg_match('/^\^(\d+)\.(\d+)$/D', $range, $match) !== 1) {
            return false;
        }
        [$major, $minor] = array_map('intval', explode('.', Hooks::API_VERSION));

        return intval($match[1]) === $major && intval($match[2]) <= $minor;
    }

    private static function entryErrors(array $manifest): array
    {
        $errors = [];
        $entry = $manifest['entry'];
        $autoload = $manifest['autoload'] ?? null;
        $psr4 = is_array($autoload) ? ($autoload['psr-4'] ?? null) : null;
        if (!is_string($entry) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/D', $entry) !== 1) {
            $errors[] = 'entry must be a fully qualified class name';
        }
        if (array_key_exists('autoload', $manifest)) {
            if (!is_array($autoload) || array_diff(array_keys($autoload), ['psr-4']) !== [] || !is_array($psr4) || $psr4 === []) {
                $errors[] = 'autoload must be {"psr-4": {"<prefix>\\\\": "<folder>/"}}';
            } else {
                foreach ($psr4 as $prefix => $folder) {
                    if (!is_string($prefix) || !str_starts_with($prefix, self::NAMESPACE_ROOT) || !str_ends_with($prefix, '\\')) {
                        $errors[] = 'autoload prefix must be inside ' . self::NAMESPACE_ROOT . ' and end with a backslash: ' . $prefix;
                    }
                    if (!is_string($folder) || $folder === '' || str_starts_with($folder, '/') || str_contains($folder, '..')
                        || str_contains($folder, '\\') || preg_match('/^[A-Za-z]:/', $folder) === 1) {
                        $errors[] = 'autoload folder must be a relative path inside the extension';
                    }
                }
            }
            if (is_string($entry) && is_array($psr4) && $errors === []
                && array_filter(array_keys($psr4), static fn ($prefix) => str_starts_with($entry, strval($prefix))) === []) {
                $errors[] = 'entry must be inside one of the autoload namespaces';
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function settingsErrors(mixed $settings): array
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            return ['settings must be an object'];
        }
        $errors = [];
        $valid = [];
        foreach ($settings as $name => $setting) {
            $name = strval($name);
            if (preg_match(self::SETTING_NAME_PATTERN, $name) !== 1) {
                $errors[] = "Setting \"{$name}\" must be snake_case of at most 64 characters.";
                continue;
            }
            $where = "Setting \"{$name}\"";
            if (!is_array($setting) || array_is_list($setting) || !in_array($setting['type'] ?? null, ExtensionSettings::TYPES, true)) {
                $errors[] = "{$where} needs a \"type\": " . implode(', ', ExtensionSettings::TYPES) . '.';
                continue;
            }
            $before = count($errors);
            foreach (array_keys($setting) as $field) {
                if (!in_array($field, self::SETTING_FIELDS, true)) {
                    $errors[] = "{$where} has unknown field \"{$field}\".";
                }
            }
            $type = $setting['type'];
            if ($type === 'secret' && ($setting['default'] ?? '') !== '') {
                $errors[] = "{$where} is a secret: its \"default\" must be \"\".";
                continue;
            }
            if (!array_key_exists('default', $setting)) {
                $errors[] = "{$where} needs a \"default\".";
                continue;
            }
            self::settingText($setting, 'label', self::MAX_SETTING_LABEL, $where, $errors);
            self::settingText($setting, 'description', self::MAX_SETTING_DESCRIPTION, $where, $errors);
            self::settingText($setting, 'group', self::MAX_SETTING_GROUP, $where, $errors);
            if (array_key_exists('ingame', $setting) && !is_bool($setting['ingame'])) {
                $errors[] = "{$where} must give \"ingame\" as true or false.";
            }
            $numeric = in_array($type, ['integer', 'number'], true);
            $bound = static fn (mixed $value): bool => $type === 'integer'
                ? is_int($value)
                : (is_int($value) || is_float($value)) && is_finite((float) $value);
            if (array_key_exists('min', $setting) || array_key_exists('max', $setting)) {
                if (!$numeric || (array_key_exists('min', $setting) && !$bound($setting['min']))
                    || (array_key_exists('max', $setting) && !$bound($setting['max']))
                    || (isset($setting['min'], $setting['max']) && $setting['min'] > $setting['max'])) {
                    $errors[] = "{$where}: \"min\" and \"max\" are for integer and number settings, as numbers of that type with min at most max.";
                }
            }
            if (array_key_exists('step', $setting) && (!$numeric || !$bound($setting['step']) || $setting['step'] <= 0)) {
                $errors[] = "{$where}: \"step\" is for integer and number settings, as a number of that type above 0.";
            }
            if (array_key_exists('max_length', $setting)) {
                $maxLength = $setting['max_length'];
                if (!isset(ExtensionSettings::DEFAULT_MAX_LENGTH[$type]) || !is_int($maxLength) || $maxLength < 1
                    || $maxLength > ExtensionSettings::MAX_MAX_LENGTH) {
                    $errors[] = "{$where}: \"max_length\" is for string, text and secret settings, as a whole number from 1 to "
                        . ExtensionSettings::MAX_MAX_LENGTH . '.';
                }
            }
            self::settingOptions($setting, $where, $errors);
            if (count($errors) !== $before) {
                continue;
            }
            if (ExtensionSettings::problem($setting['default'], $setting) !== null) {
                $limit = ExtensionSettings::maxLength($setting);
                $errors[] = "{$where} has a default that is not a {$type}" . ($limit !== null ? " of at most {$limit} characters" : '') . '.';
                continue;
            }
            $valid[$name] = $setting;
        }
        self::relatedSettings($valid, $errors);

        return $errors;
    }

    /**
     * @param array<string, mixed> $setting
     * @param list<string> $errors
     */
    private static function settingText(array $setting, string $field, int $maxLength, string $where, array &$errors): void
    {
        if (!array_key_exists($field, $setting)) {
            return;
        }
        $value = $setting[$field];
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $maxLength) {
            $errors[] = "{$where} must give \"{$field}\" as a text of 1 to {$maxLength} characters.";
        }
    }

    /**
     * @param array<string, mixed> $setting
     * @param list<string> $errors
     */
    private static function settingOptions(array $setting, string $where, array &$errors): void
    {
        $options = $setting['options'] ?? null;
        if ($setting['type'] !== 'enum') {
            if (array_key_exists('options', $setting) || array_key_exists('option_labels', $setting)) {
                $errors[] = "{$where}: \"options\" and \"option_labels\" are for enum settings.";
            }
            return;
        }
        $valid = is_array($options) && $options !== [] && array_is_list($options) && count($options) <= self::MAX_SETTING_OPTIONS
            && count(array_unique($options, SORT_REGULAR)) === count($options)
            && array_filter($options, static fn (mixed $option): bool => is_string($option) && $option !== ''
                && mb_strlen($option) <= self::MAX_SETTING_OPTION) === $options;
        if (!$valid) {
            $errors[] = "{$where} needs \"options\": a list of 1 to " . self::MAX_SETTING_OPTIONS . ' unique texts of at most '
                . self::MAX_SETTING_OPTION . ' characters.';
            return;
        }
        if (!array_key_exists('option_labels', $setting)) {
            return;
        }
        $labels = $setting['option_labels'];
        if (!is_array($labels) || ($labels !== [] && array_is_list($labels))) {
            $errors[] = "{$where} must give \"option_labels\" as an object from option to label.";
            return;
        }
        foreach ($labels as $option => $label) {
            if (!in_array((string) $option, $options, true)) {
                $errors[] = "{$where}: \"option_labels\" names \"{$option}\", which is not one of its options.";
            } elseif (!is_string($label) || trim($label) === '' || mb_strlen($label) > self::MAX_SETTING_LABEL) {
                $errors[] = "{$where}: the label of \"{$option}\" must be a text of 1 to " . self::MAX_SETTING_LABEL . ' characters.';
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $settings
     * @param list<string> $errors
     */
    private static function relatedSettings(array $settings, array &$errors): void
    {
        $oldNames = [];
        foreach ($settings as $name => $setting) {
            $where = "Setting \"{$name}\"";
            if (array_key_exists('visible_if', $setting)) {
                $rule = $setting['visible_if'];
                $target = is_array($rule) && is_string($rule['setting'] ?? null) ? ($settings[$rule['setting']] ?? null) : null;
                $keys = is_array($rule) ? array_keys($rule) : [];
                sort($keys);
                if ($target === null || !in_array($keys, [['equals', 'setting'], ['in', 'setting']], true)) {
                    $errors[] = "{$where} must give \"visible_if\" as {\"setting\": \"<another setting>\", \"equals\": <value>}"
                        . ' or {"setting": "<another setting>", "in": [<values>]}.';
                } elseif ($rule['setting'] === $name || array_key_exists('visible_if', $target)
                    || !in_array($target['type'], ['boolean', 'enum'], true)) {
                    $errors[] = "{$where}: \"visible_if\" must name another boolean or enum setting that has no \"visible_if\" itself.";
                } elseif (($setting['ingame'] ?? true) !== false && ($target['ingame'] ?? true) === false) {
                    $errors[] = "{$where} is shown in game, so the setting its \"visible_if\" names must be too.";
                } else {
                    $values = array_key_exists('equals', $rule) ? [$rule['equals']] : $rule['in'];
                    $fit = is_array($values) && $values !== [] && array_is_list($values)
                        && array_filter($values, static fn (mixed $value): bool => ExtensionSettings::fits($value, $target)) === $values;
                    if (!$fit) {
                        $errors[] = "{$where}: the values in its \"visible_if\" must be values \"{$rule['setting']}\" can take.";
                    }
                }
            }
            if (array_key_exists('renamed_from', $setting)) {
                $old = $setting['renamed_from'];
                $valid = is_array($old) && $old !== [] && array_is_list($old) && count($old) <= self::MAX_RENAMED_FROM
                    && count(array_unique($old, SORT_REGULAR)) === count($old)
                    && array_filter($old, static fn (mixed $key): bool => is_string($key) && preg_match(self::SETTING_NAME_PATTERN, $key) === 1
                        && !array_key_exists($key, $settings)) === $old;
                if (!$valid) {
                    $errors[] = "{$where} must give \"renamed_from\" as a list of 1 to " . self::MAX_RENAMED_FROM
                        . ' old setting names that are no longer declared.';
                } else {
                    foreach ($old as $key) {
                        if (isset($oldNames[$key])) {
                            $errors[] = "{$where} and \"{$oldNames[$key]}\" both list \"{$key}\" in \"renamed_from\".";
                        }
                        $oldNames[$key] = $name;
                    }
                }
            }
        }
    }

    /** @return list<string> */
    private static function ingamePageErrors(mixed $page, ?string $directory): array
    {
        if (!is_string($page) || preg_match(self::INGAME_PAGE_PATTERN, $page) !== 1 || str_contains($page, '..')) {
            return ['"ingame_page" must name an .html file in the extension\'s ingame/ folder, such as "ingame/index.html".'];
        }
        if ($directory === null) {
            return [];
        }
        $root = realpath($directory);
        $folderPath = $root === false ? '' : $root . DIRECTORY_SEPARATOR . self::INGAME_FOLDER;
        $folder = ($root === false || is_link($folderPath)) ? false : realpath($folderPath);
        $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $page);
        if ($file === false || $folder === false || $folder !== $folderPath || !is_file($file) || !str_starts_with($file, $folder . DIRECTORY_SEPARATOR)) {
            return ['"ingame_page" must name an .html file in the extension\'s ingame/ folder, such as "ingame/index.html".'];
        }

        return [];
    }

    /** @return list<string> */
    private static function imageErrors(mixed $image, ?string $directory): array
    {
        if (!is_string($image) || preg_match(self::IMAGE_PATH_PATTERN, $image) !== 1 || str_contains($image, '..')) {
            return ['"image" must name a .png, .jpg, .jpeg, .webp or .gif file under assets/ of at most 1 MiB.'];
        }
        if ($directory === null) {
            return [];
        }
        $root = realpath($directory);
        $assetsPath = $root === false ? '' : $root . DIRECTORY_SEPARATOR . 'assets';
        $assets = ($root === false || is_link($assetsPath)) ? false : realpath($assetsPath);
        $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $image);
        if ($file === false || $assets === false || $assets !== $assetsPath || !is_file($file)
            || !str_starts_with($file, $assets . DIRECTORY_SEPARATOR) || filesize($file) > self::MAX_IMAGE_BYTES) {
            return ['"image" must name a .png, .jpg, .jpeg, .webp or .gif file under assets/ of at most 1 MiB.'];
        }

        return [];
    }

    /** @return list<string> */
    private static function pageErrors(mixed $page, ?string $directory): array
    {
        if (!is_array($page) || array_is_list($page)) {
            return ['"page" must be an object with a "title" and, optionally, "url", "icon" and "frame".'];
        }
        $errors = [];
        foreach (array_keys($page) as $field) {
            if (!in_array($field, self::PAGE_FIELDS, true)) {
                $errors[] = "\"page\" has unknown field \"{$field}\".";
            }
        }
        $title = $page['title'] ?? null;
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 60) {
            $errors[] = '"page" needs a "title" of 1 to 60 characters.';
        }
        $url = $page['url'] ?? (self::WEB_FOLDER . '/');
        if (!is_string($url) || preg_match(self::PAGE_URL_PATTERN, $url) !== 1 || str_contains($url, '..')) {
            $errors[] = '"page" needs a "url" inside the extension\'s web/ folder, such as "web/index.php".';
        } elseif ($directory !== null) {
            $root = realpath($directory);
            $webPath = $root === false ? '' : $root . DIRECTORY_SEPARATOR . self::WEB_FOLDER;
            $webFolder = ($root === false || is_link($webPath)) ? false : realpath($webPath);
            $target = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . rtrim($url, '/'));
            if ($webFolder === false || $webFolder !== $webPath || $target === false || !is_dir($webFolder)
                || ($target !== $webFolder && !str_starts_with($target, $webFolder . DIRECTORY_SEPARATOR))) {
                $errors[] = '"page" needs a "url" inside the extension\'s web/ folder, such as "web/index.php".';
            }
        }
        if (array_key_exists('frame', $page) && !in_array($page['frame'], self::PAGE_FRAMES, true)) {
            $errors[] = '"page" must give "frame" as ' . implode(' or ', self::PAGE_FRAMES) . '.';
        }
        if (array_key_exists('icon', $page)) {
            $icon = $page['icon'];
            if (!is_string($icon) || $icon === '' || mb_strlen($icon) > 8 || preg_match('/[\p{L}\p{N}\s]/u', $icon) === 1) {
                $errors[] = '"page" must give "icon" as one emoji.';
            }
        }

        return $errors;
    }
}
