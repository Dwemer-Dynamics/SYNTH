<?php

/** Validate TTS Studio edits and expose only enabled filler text to dialogue. */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\TtsFillerDao;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;

final class TtsFiller {
    public static function actors(string $save, ?int $id = null): array
    {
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
        try {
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
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('duplicate_filler');
        }
    }
}
