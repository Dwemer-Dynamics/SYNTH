<?php

// Validate dashboard autocomplete requests and return only linkable names.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\Profile;

final class NameCatalog {
    /** Check both wire fields before trusting PHP's normalized, last-value-wins parameters. */
    public static function query(string $raw, array $params): ?string {
        if (strlen($raw) > 800 || count($params) !== 2
            || !in_array($params['kind'] ?? null, ['profile', 'npc'], true)
            || !is_string($params['q'] ?? null)) {
            return null;
        }

        $fields = explode('&', $raw);
        if (count($fields) !== 2 || preg_match('/%(?![a-fA-F0-9]{2})/', $raw)) {
            return null;
        }
        if ($fields[1] === 'kind=' . $params['kind']) {
            $fields = array_reverse($fields);
        }
        if ($fields[0] !== 'kind=' . $params['kind'] || !str_starts_with($fields[1], 'q=')
            || urldecode(substr($fields[1], 2)) !== $params['q']) {
            return null;
        }

        // Reject controls even at the edges. Count Unicode characters after trimming spaces.
        $text = $params['q'];
        if (strlen($text) > 256 || preg_match('/\p{Cc}/u', $text) !== 0) {
            return null;
        }
        $text = preg_replace('/^\s+|\s+$/u', '', $text);
        return preg_match('/^.{2,64}$/uD', $text) === 1 ? $text : null;
    }

    /** Keep duplicate names distinct and never offer an ambiguous target. */
    public static function read(string $kind, string $query): array {
        $items = [];
        $rows = match ($kind) {
            'profile' => Profile::searchNames($query),
            'npc' => Npc::searchNames($query),
        };
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($items[$id])) {
                throw new \UnexpectedValueException('Duplicate record ID.');
            }
            $items[$id] = ['id' => $id, 'label' => (string) $row['label']];
        }
        return ['items' => array_values($items)];
    }
}
