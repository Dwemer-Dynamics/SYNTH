<?php

/** Validate edits to the shared Studio filler library. */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\TtsFillerDao;
use DomainException;

final class TtsFiller {
    /** Keep the picker and selected voice scoped to the same save. */
    public static function actors(string $save, ?int $id = null): array {
        return TtsFillerDao::current()->actors($save, $id);
    }

    /** Return server-owned identities and revisions with each editable row. */
    public static function library(): array {
        return ['lines' => TtsFillerDao::current()->lines()];
    }

    /** Validate a single action. Never accept markup, speech instructions or multiline dialogue. */
    public static function save(array $input): void {
        ['action' => $action, 'id' => $id, 'revision' => $revision, 'value' => $value] = $input;
        if ($action === 'add' || $action === 'edit') {
            if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>\[\]]/u', $value)) {
                throw new DomainException('invalid_filler');
            }
            $value = preg_replace('/\s+/u', ' ', $value);
            $value = trim($value);
            if (strlen($value) > 64 || !preg_match('/\p{L}/u', $value)) {
                throw new DomainException('invalid_filler');
            }
        } elseif (!(($action === 'toggle' && is_bool($value)) || ($action === 'delete' && $value === null))) {
            throw new DomainException('invalid_input');
        }
        // New lines have no server identity. All other writes require the displayed revision.
        if ($action === 'add' && $id === null && $revision === null) {
            TtsFillerDao::current()->add($value);
            return;
        }
        if ($action === 'add' || !is_int($id) || $id < 1 || $id > 2147483647 || !is_int($revision) || $revision < 1 || $revision >= 2147483647) {
            throw new DomainException('invalid_input');
        }
        if (!TtsFillerDao::current()->change($id, $revision, $action, $value)) {
            throw new DomainException('filler_changed');
        }
    }
}
