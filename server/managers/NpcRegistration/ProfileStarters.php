<?php

/**
 * Starter profiles of the Profiles page (/api/v1/edit/profile-starters/{preview,create,remove}). One starter ships: the
 * Followers profile, which also becomes the follower profile (FOLLOWER_PROFILE_ID) when that is None. More starters are
 * added as data in PROFILES.
 *
 * Nothing is created on install. The page previews what Create would do, then Create makes only what is missing, in one
 * transaction on the shared session. A starter starts as a copy of the default NPC profile (connectors, voice, prompt and
 * settings), because the follower profile replaces an NPC's whole profile while it travels with you; the shipped settings
 * are then written over it through the profile save path (EntityEditor), never by raw SQL. Each starter stores
 * metadata.starter = {key, version}; a profile without that marker is never changed, so a user's own "Followers" stays
 * and the starter is named "Followers (starter)". A starter whose shipped keys still hold the values of its stored version
 * is unedited and takes a newer shipped version; an edited one is never overwritten. Existing NPCs keep their profile.
 * Remove deletes the starter when no NPC, rule, Narrator or default role uses it (EntityEditor::delete checks them) and
 * sets the follower profile back to None when it pointed at it.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

use Doctrine\DBAL\Connection;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\ConfigSetting;
use Synth\Managers\ConfigManager\ConfigManager;

final class ProfileStarters
{
    public const METADATA_KEY = 'starter';
    private const FOLLOWER_SETTING = 'FOLLOWER_PROFILE_ID';
    // The starter the follower profile is set to when that is None.
    private const FOLLOWER_STARTER = 'followers';
    // Columns copied from the default NPC profile; slot and the default flags are never copied.
    private const COPIED_COLUMNS = ['tts_connector_id', 'diary_connector_id', 'llm_primary_id', 'llm_secondary_id', 'llm_tertiary_id',
        'llm_quaternary_id', 'llm_formatter_id', 'llm_fallback_id', 'prompt'];
    // Written through the separate comment-chance save of the profile editor.
    private const COMMENT_KEYS = ['RPG_COMMENTS_COMPANION_CHANCE', 'RPG_COMMENTS_QUEST_CHANCE'];

    /**
     * The shipped starters. settings holds profile overrides by their conf_schema.json (or CommentChance) key; changes says
     * the same in plain words for the preview, including every extra model call.
     */
    public const PROFILES = [
        'followers' => [
            'label' => 'Followers', 'version' => 1,
            'summary' => 'For NPCs travelling with you: remember more, comment more and keep private thoughts.',
            'settings' => [
                'CONTEXT_HISTORY' => 80,
                'RPG_COMMENTS_COMPANION_CHANCE' => 40,
                'RPG_COMMENTS_QUEST_CHANCE' => 40,
                'PRIVATE_THOUGHTS_ENABLED' => true,
                'AUTO_DIARY_ENABLED' => true,
                'AUTO_DIARY_WAIT_ENABLED' => true,
            ],
            'changes' => [
                'Longer history: 80 events (the server default is 50)',
                'Comments more: after fights 40% and on quest updates 40% (the shared default is 20%), when those comments are on',
                'Private thoughts on (part of the same reply, no extra model call)',
                'Extra model call: Auto Diary on for NPCs assigned this profile. After a sleep nearby, or a wait in your party, each writes a diary entry (one extra model call each). Each NPC still needs its diary approval in NPC Info.',
            ],
        ],
    ];

    /**
     * The settings earlier versions shipped, by starter key and version, so an unedited older starter takes the current
     * version. Add the replaced settings here when a version is bumped.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private const HISTORY = [];

    private const NAME_SUFFIX = ' (starter)';
    private const MAX_NAME_TRIES = 20;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * What Create and Remove would do now: each starter with its status (missing, current, upgradable or edited) and
     * changes, the profile it would copy, the follower profile, and the revision Create and Remove must send back.
     *
     * @param array<string, mixed> $body {}
     * @return array<string, mixed>
     */
    public function preview(array $body): array
    {
        if ($body !== []) {
            throw EditError::invalid('The starter preview takes an empty JSON object.', 'bad_body');
        }
        $state = $this->state();

        return [
            'revision' => $state['revision'],
            'profiles' => array_map(static fn (array $profile): array => array_diff_key($profile, ['metadata' => true, 'revision' => true]),
                array_values($state['profiles'])),
            'copy_of' => $state['default'] === null ? null : ['id' => $state['default']['id'], 'label' => $state['default']['label']],
            'follower' => $state['follower'],
        ];
    }

    /**
     * Creates the missing starters, updates unedited older ones and sets the follower profile to the follower starter
     * when it is None, in one transaction, if nothing changed since the preview.
     *
     * @param array<string, mixed> $body {"expected_revision": string}
     * @return array<string, mixed>
     */
    public function create(array $body): array
    {
        $revision = self::revisionOf($body);
        $done = $this->inTransaction(function () use ($revision): array {
            $state = $this->lockedState($revision);
            $editor = new EntityEditor($this->connection);
            $created = [];
            $updated = [];
            $ids = [];
            foreach ($state['profiles'] as $key => $profile) {
                $shipped = self::PROFILES[$key];
                $marker = [self::METADATA_KEY => ['key' => $key, 'version' => $shipped['version']]];
                if ($profile['status'] === 'missing') {
                    $values = ['label' => $profile['label']];
                    $metadata = [];
                    if ($state['default'] !== null) {
                        $values += array_intersect_key($state['default']['row'], array_flip(self::COPIED_COLUMNS));
                        $metadata = $state['default']['metadata'];
                    }
                    $values['metadata'] = array_merge($metadata, $shipped['settings'], $marker);
                    $ids[$key] = (int) $editor->create('profile', $values)['id'];
                    $created[] = ['key' => $key, 'id' => $ids[$key], 'label' => $profile['label']];
                    continue;
                }
                $ids[$key] = $profile['id'];
                if ($profile['status'] !== 'upgradable') {
                    continue;
                }
                // Unedited: drop what the stored version shipped, then write the current version over the rest.
                $old = self::HISTORY[$key][$profile['stored_version']];
                $metadata = array_merge(array_diff_key($profile['metadata'], $old), $shipped['settings'], $marker);
                $item = $editor->update('profile', [(string) $profile['id']], ['metadata' => array_diff_key($metadata, array_flip(self::COMMENT_KEYS))], $profile['revision']);
                $chances = array_intersect_key($shipped['settings'], array_flip(self::COMMENT_KEYS));
                if ($chances !== []) {
                    $editor->update('profile', [(string) $profile['id']], ['comment_chances' => $chances], $item['revision']);
                }
                $updated[] = ['key' => $key, 'id' => $profile['id'], 'label' => $profile['label'], 'version' => $shipped['version']];
            }

            $follower = null;
            if ($state['follower']['status'] === 'empty') {
                $follower = $ids[self::FOLLOWER_STARTER];
                ConfigManager::shared()->setEditable(self::FOLLOWER_SETTING, $follower);
            }

            return ['created' => $created, 'updated' => $updated, 'follower_profile_id' => $follower];
        });

        return $done + ['preview' => $this->preview([])];
    }

    /**
     * Deletes the starter profiles and sets the follower profile back to None when it pointed at one, in one transaction,
     * if nothing changed since the preview. A starter still in use refuses the whole remove with the editor's reason.
     *
     * @param array<string, mixed> $body {"expected_revision": string}
     * @return array<string, mixed>
     */
    public function remove(array $body): array
    {
        $revision = self::revisionOf($body);
        $done = $this->inTransaction(function () use ($revision): array {
            $state = $this->lockedState($revision);
            $editor = new EntityEditor($this->connection);
            $removed = [];
            foreach ($state['profiles'] as $key => $profile) {
                if ($profile['id'] === null) {
                    continue;
                }
                $editor->delete('profile', [(string) $profile['id']], $profile['revision']);
                $removed[] = ['key' => $key, 'id' => $profile['id'], 'label' => $profile['label']];
            }
            $cleared = in_array($state['follower']['profile_id'], array_column($removed, 'id'), true);
            if ($cleared) {
                ConfigManager::shared()->setEditable(self::FOLLOWER_SETTING, 0);
            }

            return ['removed' => $removed, 'follower_cleared' => $cleared];
        });

        return $done + ['preview' => $this->preview([])];
    }

    /**
     * Reads the starters, the default NPC profile they would copy, the follower profile and their revision.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $db = $this->connection;
        $starterRows = $db->fetchAllAssociative(
            "SELECT id, label, metadata, " . EntityEditor::PROFILE_REVISION . " AS revision FROM public.core_profiles
             WHERE metadata->'starter'->>'key' = ANY (CAST(? AS text[])) ORDER BY id",
            [self::textArray(array_keys(self::PROFILES))]
        );
        // Labels a new starter could collide with, ignoring case.
        $candidates = [];
        foreach (self::PROFILES as $shipped) {
            $candidates[] = mb_strtolower($shipped['label']);
            for ($index = 1; $index <= self::MAX_NAME_TRIES; $index++) {
                $candidates[] = mb_strtolower(self::nameFor($shipped['label'], $index));
            }
        }
        $labels = array_map(mb_strtolower(...), $db->fetchFirstColumn(
            'SELECT label FROM public.core_profiles WHERE LOWER(label) = ANY (CAST(? AS text[])) ORDER BY id',
            [self::textArray($candidates)]
        ));

        $profiles = [];
        foreach (self::PROFILES as $key => $shipped) {
            $profiles[$key] = ['key' => $key, 'name' => $shipped['label'], 'id' => null, 'label' => null, 'version' => $shipped['version'],
                'stored_version' => null, 'status' => 'missing', 'summary' => $shipped['summary'], 'changes' => $shipped['changes'],
                'metadata' => null, 'revision' => null];
        }
        foreach ($starterRows as $row) {
            $metadata = json_decode((string) $row['metadata'], true);
            $key = $metadata[self::METADATA_KEY]['key'];
            if ($profiles[$key]['id'] !== null) {
                // A clone that kept the marker is an ordinary profile; the oldest one is the starter.
                continue;
            }
            $version = $metadata[self::METADATA_KEY]['version'] ?? null;
            $version = is_int($version) ? $version : null;
            $current = self::PROFILES[$key];
            $original = $version === $current['version'] ? $current['settings'] : (self::HISTORY[$key][$version ?? 0] ?? null);
            $profiles[$key] = [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
                'stored_version' => $version,
                'status' => $original === null || !self::holds($metadata, $original) ? 'edited'
                    : ($version === $current['version'] ? 'current' : 'upgradable'),
                'metadata' => $metadata,
                'revision' => (string) $row['revision'],
            ] + $profiles[$key];
        }
        foreach ($profiles as $key => $profile) {
            if ($profile['id'] === null) {
                $profiles[$key]['label'] = self::freeName(self::PROFILES[$key]['label'], $labels);
                $labels[] = mb_strtolower($profiles[$key]['label']);
            }
        }

        $defaultRow = $db->fetchAssociative(
            "SELECT id, label, metadata, " . implode(', ', self::COPIED_COLUMNS) . " FROM public.core_profiles WHERE default_npc = '1' ORDER BY id LIMIT 1"
        );
        $default = null;
        if ($defaultRow !== false) {
            $metadata = json_decode((string) ($defaultRow['metadata'] ?? ''), true);
            $default = [
                'id' => (int) $defaultRow['id'],
                'label' => (string) ($defaultRow['label'] ?? ''),
                // Another starter's marker is never copied; a list or scalar document copies as no settings.
                'metadata' => is_array($metadata) && !array_is_list($metadata) ? array_diff_key($metadata, [self::METADATA_KEY => true]) : [],
                'row' => array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
                    array_intersect_key($defaultRow, array_flip(array_diff(self::COPIED_COLUMNS, ['prompt'])))) + ['prompt' => $defaultRow['prompt']],
            ];
        }

        $stored = ConfigSetting::image(self::FOLLOWER_SETTING);
        $followerId = ConfigManager::shared()->getInt('general', self::FOLLOWER_SETTING, 0);
        $followerLabel = $followerId > 0 ? $db->fetchOne('SELECT label FROM public.core_profiles WHERE id = ?', [$followerId]) : false;
        $starterId = $profiles[self::FOLLOWER_STARTER]['id'];
        $follower = [
            'starter' => self::FOLLOWER_STARTER,
            'profile_id' => $followerId > 0 ? $followerId : null,
            'label' => is_string($followerLabel) ? $followerLabel : null,
            'status' => $followerId <= 0 ? 'empty' : ($followerId === $starterId ? 'starter' : 'other'),
        ];

        $revision = hash('sha256', json_encode([
            array_map(static fn (array $row): array => [(int) $row['id'], (string) $row['label'], (string) $row['revision']], $starterRows),
            $labels,
            $default === null ? null : [$default['id'], $default['label']],
            $stored['config_value'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return ['profiles' => $profiles, 'default' => $default, 'follower' => $follower, 'revision' => $revision];
    }

    /** Serializes starter writes, locks the follower setting row, reads the state again and refuses when it changed. */
    private function lockedState(string $revision): array
    {
        $this->connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('synth.profile-starters'), 0)");
        ConfigSetting::image(self::FOLLOWER_SETTING, true);
        $state = $this->state();
        if (!hash_equals($state['revision'], $revision)) {
            throw EditError::conflict('Profiles changed since the preview. Open Starter profiles again and check them.', 'stale_revision');
        }

        return $state;
    }

    /** Runs $work in one management transaction of the shared session (the driver refuses BEGIN). */
    private function inTransaction(\Closure $work): array
    {
        $driver = $this->connection->getDriver();
        if (!$driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            throw new \LogicException('Starter profiles need the shared database session.');
        }

        return $driver->session()->withManagementTransaction(static fn (): array => $work());
    }

    /**
     * Whether every shipped key still holds its shipped value. Switches saved by the profile page as "1" and numbers
     * saved as text count as unchanged.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $settings
     */
    private static function holds(array $metadata, array $settings): bool
    {
        foreach ($settings as $key => $value) {
            $stored = $metadata[$key] ?? null;
            $same = is_bool($value) ? in_array($stored, $value ? [true, 1, '1'] : [false, 0, '0'], true)
                : (is_int($stored) || is_string($stored)) && (string) $stored === (string) $value;
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /**
     * The shipped name, or "name (starter)", "name (starter 2)" … when a profile already has it, ignoring case.
     *
     * @param list<string> $taken Lowercase labels.
     */
    private static function freeName(string $label, array $taken): string
    {
        for ($index = 0; $index <= self::MAX_NAME_TRIES; $index++) {
            $candidate = self::nameFor($label, $index);
            if (!in_array(mb_strtolower($candidate), $taken, true)) {
                return $candidate;
            }
        }
        throw EditError::conflict('Could not choose a free name for the ' . $label . ' starter. Rename one of your profiles.', 'name_taken');
    }

    private static function nameFor(string $label, int $index): string
    {
        return match ($index) {
            0 => $label,
            1 => $label . self::NAME_SUFFIX,
            default => $label . ' (starter ' . $index . ')',
        };
    }

    /** A PostgreSQL text[] literal of plain labels. */
    private static function textArray(array $values): string
    {
        return '{' . implode(',', array_map(static fn (string $value): string => '"' . addcslashes($value, '"\\') . '"', $values)) . '}';
    }

    /** Reads the one property Create and Remove take. */
    private static function revisionOf(array $body): string
    {
        $revision = $body['expected_revision'] ?? null;
        if (array_keys($body) !== ['expected_revision'] || !is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
            throw EditError::invalid('Send expected_revision: the revision of the starter preview you reviewed.', 'bad_body');
        }

        return $revision;
    }
}
