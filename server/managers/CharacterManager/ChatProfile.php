<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\Entities\System\NpcProfileRevision;
use Synth\Managers\BglManager\BglRoster;

/** Closed native menu contract. No browser session, dashboard authority or caller-selected database key. */
final class ChatProfile
{
    public const TYPES = ['profile.read', 'profile.portrait.read', 'profile.portrait.missing', 'profile.assign', 'profile.middle_term', 'profile.roleplay',
        'profile.bgl'];

    /** Echo only the checked correlation and actor fields. A write always returns a new authoritative snapshot. */
    public static function handle(array $input): array
    {
        $type = $input['type'] ?? null;
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id', 'request_id'] as $key) {
            if (!is_string($input[$key] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence'] as $key) {
            if (!is_int($input[$key] ?? null) || $input[$key] < 1) {
                throw new \InvalidArgumentException();
            }
        }
        $form = $input['form_id'] ?? null;
        $plugin = $input['origin_plugin'] ?? null;
        if (!is_string($form) || !preg_match('/^0x(?!00000000)[A-Fa-f0-9]{8}$/D', $form)
            || !is_string($plugin) || strlen($plugin) > 255 || !preg_match('~^[^/\\\\\x00-\x1f]+\.es[mpl]$~iD', $plugin)) {
            throw new \InvalidArgumentException();
        }
        $keys = ['type', 'session_id', 'playthrough_id', 'generation', 'context_request_id', 'context_sequence',
            'request_id', 'form_id', 'origin_plugin'];
        if (strtoupper(substr($form, 2, 2)) === 'FF') {
            // Native dialogue does not admit runtime actors, even with a registered UUID.
            throw new \DomainException();
        }
        $echo = array_intersect_key($input, array_flip($keys));
        if (!in_array($type, ['profile.read', 'profile.portrait.read', 'profile.portrait.missing'], true)) {
            $keys[] = 'expected_revision';
            $revision = $input['expected_revision'] ?? null;
            if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
                throw new \InvalidArgumentException();
            }
            if ($type === 'profile.assign') {
                $keys[] = 'profile';
                if (!is_int($input['profile'] ?? null) || $input['profile'] < 1 || $input['profile'] > 2147483647) {
                    throw new \InvalidArgumentException();
                }
            } elseif ($type === 'profile.roleplay') {
                $keys[] = 'roleplay';
                $roleplay = $input['roleplay'] ?? null;
                if (!is_array($roleplay) || array_keys($roleplay) !== array_keys(NpcProfileRevision::ROLEPLAY)) {
                    throw new \InvalidArgumentException();
                }
                foreach ($roleplay as $text) {
                    if (!is_string($text) || str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8')
                        || strlen($text) > NpcProfileRevision::ROLEPLAY_LIMIT) {
                        throw new \InvalidArgumentException();
                    }
                }
            } else {
                $keys[] = 'enabled';
                if (!is_bool($input['enabled'] ?? null)) {
                    throw new \InvalidArgumentException();
                }
            }
        }
        if (array_diff_key($input, array_flip($keys))) {
            throw new \InvalidArgumentException();
        }

        // Ask only whether the bound NPC needs a picture. A broken thumbnail still belongs to its owner.
        if ($type === 'profile.portrait.missing') {
            $input['type'] = 'profile.portrait.read';
            $portrait = NpcProfileRevision::chatProfile($input + ['bgl_max' => 0]);

            return $echo + ['data' => ['missing' => $portrait['picture'] === null && $portrait['media'] === null]];
        }

        // Background Life settings travel beside the checked request: the roster cap, or 0 while Background Life is off.
        // Portrait reads do not return BGL roster caps, so both snapshots use bgl_max = 0 (matching profile.portrait.missing).
        $bglMax = $type === 'profile.portrait.read' ? 0 : (BglRoster::enabled() ? BglRoster::rosterMax() : 0);
        $data = NpcProfileRevision::chatProfile($input + ['bgl_max' => $bglMax]);
        if ($type === 'profile.portrait.read') {
            $jpeg = ChatPortrait::thumbnail($data['picture'], $data['media']);
            if ($jpeg !== null && $data !== NpcProfileRevision::chatProfile($input + ['bgl_max' => $bglMax])) {
                throw new \DomainException();
            }
            $data = ['jpeg_base64' => $jpeg === null ? null : base64_encode($jpeg)];
        }

        return $echo + ['data' => $data];
    }
}
