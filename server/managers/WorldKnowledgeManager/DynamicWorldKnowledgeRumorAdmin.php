<?php

/**
 * Happening-grouped Rumor & Learned Knowledge admin for Gameplay World Knowledge (Phase 2B,
 * while preserving SYNTH's optimistic playthrough/load_key/revision concurrency guards on suppress
 * and restore).
 *
 * Reads and groups rumors across core_worldknowledge_update (gameplay_kind = 'fact', with child
 * 'spread' and 'renew' rows) and core_worldknowledge_fact so both cursor-worker rows and legacy
 * rumor-scanner/judge rows appear in one unified happening-grouped timeline:
 *   witnesses -> region -> faction -> neighbours -> commonwealth
 *
 * Supports:
 * - listRumors(): happening-grouped with reach timeline, severity badge, judge status
 *   (pending | spread | none | lore), expiry & days remaining, renewal history, and state summary.
 * - listLearned(): unified learned rows (knows + fact) for the Learned vs. Rumors toggle.
 * - addRumor(): manual rumor/fact with type (rumor | fact | general | ...), where (everywhere or
 *   region/place tag), text, lifetime_days.
 * - extendRumor(): extends a live rumor by 1..365 game days past its expiry (once per game day via renew child row).
 * - suppressRumor() / restoreRumor(): requires validated playthrough, load_key, and 32-hex revision
 *   concurrency guard; applies across the entire happening group.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use InvalidArgumentException;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_topic.php';

final class DynamicWorldKnowledgeRumorAdmin
{
    public const EVERYWHERE = 'everywhere';
    public const EVERYWHERE_TOPIC = 'commonwealth';
    public const DEFAULT_TYPE = 'rumor';
    public const DEFAULT_LIFETIME_DAYS = 7;
    public const MAX_DAYS = 365;
    public const MAX_TEXT = 400;
    public const MAX_LIST = 200;

    public const STATES = ['live', 'pending', 'suppressed', 'expired', 'lore'];
    private const TYPE_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';
    private const REVISION_PATTERN = '/\A[a-f0-9]{32}\z/';

    /**
     * Lists rumors grouped one row per happening, newest first, with reach timeline,
     * severity badge, judge status, expiry/days remaining, renewal history, and state summary. The summary's
     * "today" counts the rumors made on the save's current game day by source ("manual", else the rumor type).
     *
     * @param list<string> $states Filter by state(s): live, pending, suppressed, expired, lore (empty = all).
     * @return array<string, mixed>
     */
    public static function listRumors(
        array $states = [],
        ?string $source = null,
        ?string $severity = null,
        ?string $region = null,
        ?string $query = null,
        int $limit = 50,
        int $offset = 0,
        ?string $playthroughId = null,
        ?object $db = null
    ): array {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $offset = max(0, $offset);
        $settings = WorldKnowledgeGameplaySettings::load();
        $legendaryLore = $settings->severity->legendaryLore;
        $scope = self::resolveScope($playthroughId, $db);
        $resolvedPlaythrough = $scope['playthrough_id'];

        $emptySummary = [
            'total' => 0,
            'live' => 0,
            'pending' => 0,
            'suppressed' => 0,
            'expired' => 0,
            'lore' => 0,
            'today' => [],
        ];
        if ($resolvedPlaythrough === null || $resolvedPlaythrough === '') {
            return [
                'playthrough_id' => null,
                'load_key' => null,
                'gamets' => 0,
                'legendary_lore' => $legendaryLore,
                'summary' => $emptySummary,
                'total' => 0,
                'limit' => $limit,
                'offset' => $offset,
                'items' => [],
            ];
        }

        $nowGamets = $scope['gamets'];
        $loadKey = $scope['load_key'];
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);

        $happenings = self::collectUpdateHappenings($conn, $resolvedPlaythrough, $nowGamets, $loadKey, $settings);
        $factHappenings = self::collectFactHappenings($conn, $resolvedPlaythrough, $nowGamets, $loadKey, $settings);

        // Merge fact-table happenings that are not already represented in core_worldknowledge_update.
        $existingKeys = [];
        foreach ($happenings as $h) {
            $existingKeys[$h['happening_key']] = true;
        }
        foreach ($factHappenings as $fh) {
            if (!isset($existingKeys[$fh['happening_key']])) {
                $happenings[] = $fh;
            }
        }

        usort($happenings, static fn (array $a, array $b): int => ($b['gamets'] <=> $a['gamets']) ?: ($b['id'] <=> $a['id']));

        $summary = $emptySummary;
        $filtered = [];
        $q = $query !== null ? mb_strtolower(trim($query), 'UTF-8') : '';
        $dayStart = intdiv($nowGamets, GameplayKnowledge::GAMETS_PER_DAY) * GameplayKnowledge::GAMETS_PER_DAY;
        $stateFilter = array_values(array_intersect(array_map('strtolower', $states), self::STATES));

        foreach ($happenings as $item) {
            $summary['total']++;
            if (isset($summary[$item['state']])) {
                $summary[$item['state']]++;
            }
            if ($nowGamets > 0 && $item['gamets'] >= $dayStart) {
                $madeBy = $item['by_hand'] ? 'manual' : $item['rumor_type'];
                $summary['today'][$madeBy] = ($summary['today'][$madeBy] ?? 0) + 1;
            }

            if ($stateFilter !== [] && !in_array($item['state'], $stateFilter, true)) {
                continue;
            }
            if ($source !== null && $source !== '') {
                $itemSource = $item['by_hand'] ? 'manual' : 'gameplay';
                if ($source !== $itemSource && $source !== $item['source']) {
                    continue;
                }
            }
            if ($severity !== null && $severity !== '' && strtolower((string) $item['severity']) !== strtolower($severity)) {
                continue;
            }
            if ($region !== null && $region !== '') {
                $regionNorm = strtolower(trim($region));
                $matchedRegion = ($item['where'] === $regionNorm)
                    || in_array($regionNorm, $item['topics'], true);
                if (!$matchedRegion) {
                    foreach ($item['reach'] as $step) {
                        if (in_array($regionNorm, $step['tags'] ?? [], true)) {
                            $matchedRegion = true;
                            break;
                        }
                    }
                }
                if (!$matchedRegion) {
                    continue;
                }
            }
            if ($q !== '') {
                $hay = mb_strtolower($item['text'] . ' ' . implode(' ', $item['topics']) . ' ' . ($item['subject_name'] ?? ''), 'UTF-8');
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $filtered[] = $item;
        }

        $total = count($filtered);
        $paged = array_slice($filtered, $offset, $limit);

        return [
            'playthrough_id' => $resolvedPlaythrough,
            'load_key' => $loadKey,
            'gamets' => $nowGamets,
            'legendary_lore' => $legendaryLore,
            'summary' => $summary,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'items' => $paged,
        ];
    }

    /**
     * Unified Learned view (knows + fact rows from core_worldknowledge_update, or the spread steps when asked for) for the Learned vs. Rumors toggle.
     *
     * @return array<string, mixed>
     */
    public static function listLearned(
        ?string $kind = null,
        ?string $status = null,
        ?string $query = null,
        int $limit = 50,
        int $offset = 0,
        ?string $playthroughId = null,
        ?object $db = null
    ): array {
        $resolvedKind = in_array($kind, ['knows', 'fact', 'spread'], true) ? $kind : 'learned';

        return DynamicWorldKnowledgeAdmin::listUpdates(
            $playthroughId,
            null,
            $status,
            'gameplay',
            $resolvedKind,
            $query,
            $limit,
            $offset,
            $db
        );
    }

    /**
     * Adds a hand-written rumor or fact: {where, type?, text, lifetime_days?, severity?, playthrough?, load_key?}.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws EditError
     */
    public static function addRumor(array $input, ?string $playthroughId = null, ?object $db = null): array
    {
        $allowed = ['where', 'type', 'text', 'lifetime_days', 'severity', 'playthrough', 'load_key'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw EditError::invalid('Send where, text, and optionally type, lifetime_days, severity, playthrough, load_key.', 'bad_field');
        }

        $whereRaw = $input['where'] ?? null;
        if (!is_string($whereRaw) || trim($whereRaw) === '') {
            throw EditError::invalid('Choose a place/region tag or "everywhere".', 'invalid_where');
        }
        $whereClean = strtolower(trim($whereRaw));
        $everywhere = $whereClean === self::EVERYWHERE;
        $regionTag = $everywhere ? self::EVERYWHERE : (WorldKnowledgeGameplayRules::regionTag($whereClean) ?? GameplayKnowledge::tag($whereClean));
        if ($regionTag === '') {
            throw EditError::invalid('where must be a valid region/place tag or "everywhere".', 'invalid_where');
        }

        $typeRaw = $input['type'] ?? self::DEFAULT_TYPE;
        if (!is_string($typeRaw) || preg_match(self::TYPE_PATTERN, $type = strtolower(trim($typeRaw))) !== 1) {
            throw EditError::invalid('type must be one short lowercase word (e.g. rumor, fact, general).', 'invalid_type');
        }

        $textRaw = $input['text'] ?? null;
        $text = is_string($textRaw) ? trim(preg_replace('/\s+/u', ' ', $textRaw) ?? '') : '';
        if ($text === '' || mb_strlen($text, 'UTF-8') > self::MAX_TEXT || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            throw EditError::invalid('Write the rumor in 1 to ' . self::MAX_TEXT . ' printable characters.', 'invalid_text');
        }

        $days = $input['lifetime_days'] ?? self::DEFAULT_LIFETIME_DAYS;
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
            throw EditError::invalid('lifetime_days must be 1 to ' . self::MAX_DAYS . ' game days.', 'invalid_days');
        }

        $severity = $input['severity'] ?? RumorSeverity::NOTABLE;
        if (!is_string($severity) || !in_array(strtolower($severity), RumorSeverity::LEVELS, true)) {
            throw EditError::invalid('severity must be minor, notable, major, or legendary.', 'invalid_severity');
        }
        $severity = strtolower($severity);

        $settings = WorldKnowledgeGameplaySettings::load();
        if (!$settings->enabled || $settings->shadow) {
            throw EditError::conflict('Turn on Gameplay World Knowledge (and turn off shadow mode) to add rumors.', 'disabled');
        }

        $scope = self::resolveMutationScope($playthroughId, $input, $db);

        $gamets = $scope['gamets'];
        $expiresGamets = $gamets + $days * GameplayKnowledge::GAMETS_PER_DAY;
        $topic = $everywhere ? self::EVERYWHERE_TOPIC : $regionTag;
        $audience = $everywhere ? ['common'] : [$regionTag];
        $happeningKey = 'manual:' . bin2hex(random_bytes(8));

        $provenance = [
            'rule' => $type === 'fact' ? 'manual_fact' : 'manual_rumor',
            'rumor_type' => $type,
            'where' => $everywhere ? self::EVERYWHERE : $regionTag,
            'severity' => $severity,
            'happening_key' => $happeningKey,
            'judge' => 'spread',
            'by_hand' => true,
        ];

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $updateId = (int) $conn->fetchOne(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, expires_gamets)
             VALUES (:p, :gamets, 0, :topic, :text, 'manual', 'active', CAST(:prov AS jsonb),
                     'fact', :audience, :expires)
             RETURNING update_id",
            [
                'p' => $scope['playthrough_id'],
                'gamets' => $gamets,
                'topic' => $topic,
                'text' => $text,
                'prov' => json_encode($provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'audience' => implode(',', $audience),
                'expires' => $expiresGamets,
            ]
        );

        $revision = self::computeRevision('update', $updateId, 'active', $expiresGamets, $scope['load_key']);

        return [
            'id' => $updateId,
            'update_id' => $updateId,
            'fact_id' => $updateId,
            'source_table' => 'update',
            'happening_key' => $happeningKey,
            'playthrough_id' => $scope['playthrough_id'],
            'load_key' => $scope['load_key'],
            'topic' => $topic,
            'where' => $everywhere ? self::EVERYWHERE : $regionTag,
            'type' => $type,
            'severity' => $severity,
            'text' => $text,
            'audience' => $everywhere ? RumorSeverity::ALL_REGIONS : [$regionTag],
            'gamets' => $gamets,
            'expires_gamets' => $expiresGamets,
            'revision' => $revision,
        ];
    }

    /**
     * Extends a live rumor by 1..365 game days past its latest expiry, once per game day and at most 365 game days
     * after it was made.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws EditError
     */
    public static function extendRumor(int $id, array $input, ?string $playthroughId = null, ?object $db = null): array
    {
        if (array_diff(array_keys($input), ['days', 'playthrough', 'load_key', 'source_table']) !== []) {
            throw EditError::invalid('Send days (1 to 365) and optional playthrough/load_key.', 'bad_field');
        }
        $days = $input['days'] ?? null;
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
            throw EditError::invalid('Send days: 1 to ' . self::MAX_DAYS . '.', 'invalid_days');
        }
        $settings = WorldKnowledgeGameplaySettings::load();
        if (!$settings->enabled || $settings->shadow) {
            throw EditError::conflict('Turn on Gameplay World Knowledge (and turn off shadow mode) to extend rumors.', 'disabled');
        }

        $sourceTable = self::validateSourceTable($input);
        $scope = self::resolveMutationScope($playthroughId, $input, $db);

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $row = null;
        if ($sourceTable !== 'fact') {
            $row = $conn->fetchAssociative(
                "SELECT update_id, playthrough_id, gamets, topic, status, audience_tags, expires_gamets,
                        provenance ->> 'happening_key' AS happening_key
                 FROM public.core_worldknowledge_update
                 WHERE update_id = :id AND playthrough_id = :p AND gameplay_kind = 'fact'",
                ['id' => $id, 'p' => $scope['playthrough_id']]
            );
        }
        if ($sourceTable === 'update' && !is_array($row)) {
            throw EditError::notFound('No live rumor has that id.');
        }
        if (is_array($row)) {
            if ((string) $row['status'] !== 'active') {
                throw EditError::notFound('No live rumor has that id.');
            }
            $now = max($scope['gamets'], (int) $row['gamets']);
            // Told until: the latest expiry among the happening's rows and their renewals, as the Rumors list shows it.
            $toldUntil = $conn->fetchOne(
                "SELECT MAX(t.expires_gamets)
                 FROM public.core_worldknowledge_update f
                 JOIN public.core_worldknowledge_update t
                   ON t.update_id = f.update_id OR (t.parent_update_id = f.update_id AND t.gameplay_kind = 'renew')
                 WHERE f.playthrough_id = :p AND f.gameplay_kind = 'fact' AND t.status = 'active'
                   AND (f.update_id = :id OR f.provenance ->> 'happening_key' = NULLIF(CAST(:happening AS text), ''))",
                ['p' => $scope['playthrough_id'], 'id' => $id, 'happening' => (string) ($row['happening_key'] ?? '')]
            );
            $currentExpires = is_numeric($toldUntil) ? (int) $toldUntil : null;
            if ($currentExpires !== null && $currentExpires < $now) {
                throw EditError::notFound('This rumor has already expired.');
            }
            $newExpires = min(
                (int) $row['gamets'] + self::MAX_DAYS * GameplayKnowledge::GAMETS_PER_DAY,
                ($currentExpires ?? $now) + $days * GameplayKnowledge::GAMETS_PER_DAY
            );

            $todayBucket = intdiv($now, GameplayKnowledge::GAMETS_PER_DAY);
            $alreadyRenewedToday = $conn->fetchOne(
                "SELECT 1 FROM public.core_worldknowledge_update
                 WHERE parent_update_id = :id AND gameplay_kind = 'renew' AND (gamets / 10000000) = :day",
                ['id' => $id, 'day' => $todayBucket]
            ) !== false;
            if ($alreadyRenewedToday) {
                throw EditError::conflict('This rumor was already renewed today (game time).', 'renewed_today');
            }

            if ($currentExpires !== null && $newExpires <= $currentExpires) {
                throw EditError::conflict('A rumor is told for at most ' . self::MAX_DAYS . ' game days.', 'max_days');
            }
            $conn->executeStatement(
                "INSERT INTO public.core_worldknowledge_update
                    (playthrough_id, gamets, gametm, topic, source, status, provenance,
                     gameplay_kind, audience_tags, parent_update_id, expires_gamets)
                 VALUES (:p, :gamets, 0, :topic, 'gameplay', 'active', CAST(:prov AS jsonb),
                         'renew', :audience, :parent, :expires)",
                [
                    'p' => $scope['playthrough_id'],
                    'gamets' => $now,
                    'topic' => (string) $row['topic'],
                    'prov' => json_encode(['rule' => 'manual_extend', 'days' => $days], JSON_THROW_ON_ERROR),
                    'audience' => $row['audience_tags'],
                    'parent' => $id,
                    'expires' => $newExpires,
                ]
            );

            return [
                'id' => $id,
                'update_id' => $id,
                'fact_id' => $id,
                'source_table' => 'update',
                'extended' => true,
                'expires_gamets' => $newExpires,
                'revision' => self::computeRevision('update', $id, (string) $row['status'], $newExpires, $scope['load_key']),
            ];
        }

        // Legacy core_worldknowledge_fact row (explicit source_table = 'fact' or fallback when omitted).
        $extendedFact = GameplayLearning::extendRumor($id, [
            'days' => $days,
            'playthrough' => $scope['playthrough_id'],
            'load_key' => $scope['load_key'] ?? '',
        ]);
        $factRev = $conn->fetchOne(
            'SELECT md5(json_build_array(CAST(:loadKey AS text), id, xmin)::text) FROM public.core_worldknowledge_fact WHERE id = :id',
            ['loadKey' => (string) ($scope['load_key'] ?? ''), 'id' => $id]
        );

        return [
            'id' => $id,
            'update_id' => $id,
            'fact_id' => $id,
            'source_table' => 'fact',
            'extended' => true,
            'expires_gamets' => (int) ($extendedFact['expires_gamets'] ?? 0),
            'revision' => is_string($factRev) ? $factRev : null,
        ];
    }

    /**
     * Suppresses a rumor (and all sibling update rows in the same happening) with optimistic
     * playthrough / load_key / revision concurrency guards.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws EditError
     */
    public static function suppressRumor(int $id, array $input, ?string $playthroughId = null, ?object $db = null): array
    {
        return self::setSuppressed($id, $input, true, $playthroughId, $db);
    }

    /**
     * Restores a suppressed rumor (and all sibling update rows in the same happening) with optimistic
     * playthrough / load_key / revision concurrency guards.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws EditError
     */
    public static function restoreRumor(int $id, array $input, ?string $playthroughId = null, ?object $db = null): array
    {
        return self::setSuppressed($id, $input, false, $playthroughId, $db);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws EditError
     */
    private static function setSuppressed(int $id, array $input, bool $suppressed, ?string $playthroughId, ?object $db): array
    {
        if ($id < 1
            || !is_string($input['playthrough'] ?? null) || trim($input['playthrough']) === ''
            || !is_string($input['load_key'] ?? null) || trim($input['load_key']) === ''
            || !is_string($input['revision'] ?? null) || preg_match(self::REVISION_PATTERN, $input['revision']) !== 1) {
            throw EditError::invalid('Refresh to review this rumor before editing (playthrough, load_key, and 32-hex revision are required).', 'invalid_review');
        }
        $allowed = ['playthrough', 'load_key', 'revision', 'source_table'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw EditError::invalid('Unexpected fields on rumor visibility update.', 'bad_field');
        }

        $sourceTable = self::validateSourceTable($input);
        $scope = self::resolveMutationScope($playthroughId, $input, $db);

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $row = null;
        if ($sourceTable !== 'fact') {
            $row = $conn->fetchAssociative(
                "SELECT update_id, status, expires_gamets, provenance
                 FROM public.core_worldknowledge_update
                 WHERE update_id = :id AND playthrough_id = :p AND gameplay_kind = 'fact'",
                ['id' => $id, 'p' => $scope['playthrough_id']]
            );
        }
        if ($sourceTable === 'update' && !is_array($row)) {
            throw EditError::notFound('No rumor has that id.');
        }
        if (is_array($row)) {
            $latestRenew = (int) ($conn->fetchOne(
                "SELECT COALESCE(MAX(expires_gamets), 0) FROM public.core_worldknowledge_update
                 WHERE parent_update_id = :id AND gameplay_kind = 'renew' AND status = 'active'",
                ['id' => $id]
            ) ?: 0);
            $effectiveExpires = max((int) ($row['expires_gamets'] ?? 0), $latestRenew);
            $expectedRev = self::computeRevision('update', $id, (string) $row['status'], $effectiveExpires > 0 ? $effectiveExpires : null, $scope['load_key']);
            if (!hash_equals($expectedRev, $input['revision'])) {
                throw EditError::conflict('The rumor or load changed. Refresh before writing.', 'rumor_changed');
            }

            $targetStatus = $suppressed ? 'suppressed' : 'active';
            $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : [];
            $happeningKey = is_array($prov) && is_string($prov['happening_key'] ?? null) ? $prov['happening_key'] : null;

            if ($happeningKey !== null && $happeningKey !== '') {
                $affected = $conn->executeStatement(
                    "UPDATE public.core_worldknowledge_update SET status = :status
                     WHERE playthrough_id = :p AND gameplay_kind = 'fact'
                       AND provenance ->> 'happening_key' = :hkey",
                    ['status' => $targetStatus, 'p' => $scope['playthrough_id'], 'hkey' => $happeningKey]
                );
            } else {
                $affected = $conn->executeStatement(
                    "UPDATE public.core_worldknowledge_update SET status = :status
                     WHERE update_id = :id AND playthrough_id = :p",
                    ['status' => $targetStatus, 'id' => $id, 'p' => $scope['playthrough_id']]
                );
            }

            $newRevision = self::computeRevision('update', $id, $targetStatus, $effectiveExpires > 0 ? $effectiveExpires : null, $scope['load_key']);

            return [
                'id' => $id,
                'update_id' => $id,
                'fact_id' => $id,
                'source_table' => 'update',
                'suppressed' => $suppressed,
                'status' => $targetStatus,
                'affected' => $affected,
                'revision' => $newRevision,
            ];
        }

        // Legacy core_worldknowledge_fact (explicit source_table = 'fact' or fallback when omitted).
        if ($sourceTable === 'fact') {
            $exists = $conn->fetchOne(
                'SELECT 1 FROM public.core_worldknowledge_fact WHERE id = :id AND playthrough_id = :p',
                ['id' => $id, 'p' => $scope['playthrough_id']]
            );
            if ($exists === false) {
                throw EditError::notFound('No rumor has that id.');
            }
        }
        $res = GameplayLearning::setRumorSuppressed($id, [
            'playthrough' => $input['playthrough'],
            'load_key' => $input['load_key'],
            'revision' => $input['revision'],
        ], $suppressed);
        $newFactRev = $conn->fetchOne(
            'SELECT md5(json_build_array(CAST(:loadKey AS text), id, xmin)::text) FROM public.core_worldknowledge_fact WHERE id = :id',
            ['loadKey' => (string) $input['load_key'], 'id' => $id]
        );

        return [
            'id' => $id,
            'update_id' => $id,
            'fact_id' => (int) ($res['fact_id'] ?? $id),
            'source_table' => 'fact',
            'suppressed' => (bool) ($res['suppressed'] ?? $suppressed),
            'status' => $suppressed ? 'suppressed' : 'active',
            'affected' => 1,
            'revision' => is_string($newFactRev) ? $newFactRev : null,
        ];
    }

    /**
     * Builds happening-grouped rumor entries from public.core_worldknowledge_update.
     *
     * @return list<array<string, mixed>>
     */
    private static function collectUpdateHappenings(
        \Doctrine\DBAL\Connection $conn,
        string $playthroughId,
        int $nowGamets,
        ?string $loadKey,
        WorldKnowledgeGameplaySettings $settings
    ): array {
        $rows = $conn->fetchAllAssociative(
            "SELECT update_id, gamets, topic, basic_text, advanced_text, source, status,
                    provenance, audience_tags, expires_gamets, created_at
             FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND gameplay_kind = 'fact'
             ORDER BY gamets DESC, update_id DESC
             LIMIT 1000",
            ['p' => $playthroughId]
        );
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['update_id'], $rows);
        $childRows = $conn->fetchAllAssociative(
            "SELECT update_id, parent_update_id, gamets, gameplay_kind, audience_tags, provenance, expires_gamets, status
             FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND parent_update_id IN (" . implode(',', $ids) . ")
               AND gameplay_kind IN ('spread', 'renew')
             ORDER BY gamets ASC, update_id ASC",
            ['p' => $playthroughId]
        );
        $childrenByParent = [];
        foreach ($childRows as $child) {
            $childrenByParent[(int) $child['parent_update_id']][] = $child;
        }

        // Group sibling rows by happening_key (or fallback to individual update_id).
        $groups = [];
        foreach ($rows as $row) {
            $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : [];
            if (!is_array($prov)) {
                $prov = [];
            }
            $hKey = is_string($prov['happening_key'] ?? null) && $prov['happening_key'] !== ''
                ? $prov['happening_key']
                : ('update:' . (int) $row['update_id']);
            $groups[$hKey][] = ['row' => $row, 'prov' => $prov];
        }

        $order = [
            WorldKnowledgeGameplayRules::STEP_WITNESS,
            WorldKnowledgeGameplayRules::STEP_REGION,
            WorldKnowledgeGameplayRules::STEP_FACTION,
            WorldKnowledgeGameplayRules::STEP_NEIGHBOUR,
            WorldKnowledgeGameplayRules::STEP_COMMON,
        ];

        $result = [];
        foreach ($groups as $hKey => $members) {
            // Primary row is the earliest (lowest update_id) in the happening.
            usort($members, static fn (array $a, array $b): int => ((int) $a['row']['update_id']) <=> ((int) $b['row']['update_id']));
            $primary = $members[0]['row'];
            $prov = $members[0]['prov'];
            $primaryId = (int) $primary['update_id'];
            $gamets = (int) $primary['gamets'];
            $text = trim((string) ($primary['basic_text'] ?? $primary['advanced_text'] ?? ''));
            $status = (string) $primary['status'];
            $source = (string) $primary['source'];
            $byHand = $source === 'manual' || ($prov['by_hand'] ?? false) === true;
            $severity = is_string($prov['severity'] ?? null) && in_array($prov['severity'], RumorSeverity::LEVELS, true)
                ? $prov['severity']
                : RumorSeverity::NOTABLE;
            $score = isset($prov['score']) ? (int) $prov['score'] : null;
            $judge = is_string($prov['judge'] ?? null) ? $prov['judge'] : ($status === 'pending' ? 'pending' : ($byHand ? 'spread' : null));

            $topics = [];
            $updateIds = [];
            $witnesses = [];
            $allChildren = [];
            $expires = $primary['expires_gamets'] === null ? null : (int) $primary['expires_gamets'];

            foreach ($members as $m) {
                $r = $m['row'];
                $uid = (int) $r['update_id'];
                $updateIds[] = $uid;
                $topics[] = (string) $r['topic'];
                foreach (WorldKnowledgeValues::parseTags((string) ($r['audience_tags'] ?? '')) as $tag) {
                    $witnesses[$tag] = true;
                }
                if ($r['expires_gamets'] !== null) {
                    $expires = max($expires ?? 0, (int) $r['expires_gamets']);
                }
                foreach ($childrenByParent[$uid] ?? [] as $c) {
                    $allChildren[] = $c;
                }
            }
            $topics = array_values(array_unique($topics));
            $witnessList = array_keys($witnesses);

            $renewalHistory = [];
            $reachMap = array_fill_keys($order, null);
            if ($byHand) {
                $whereVal = is_string($prov['where'] ?? null) ? $prov['where'] : self::EVERYWHERE;
                $stepName = $whereVal === self::EVERYWHERE ? WorldKnowledgeGameplayRules::STEP_COMMON : WorldKnowledgeGameplayRules::STEP_REGION;
                $reachMap[$stepName] = [
                    'tags' => $whereVal === self::EVERYWHERE ? ['common'] : [$whereVal],
                    'gamets' => $gamets,
                    'reached' => true,
                ];
                $witnessList = [];
            } elseif ($witnessList !== []) {
                $reachMap[WorldKnowledgeGameplayRules::STEP_WITNESS] = [
                    'tags' => $witnessList,
                    'gamets' => $gamets,
                    'reached' => true,
                ];
            }

            foreach ($allChildren as $child) {
                $cProv = is_string($child['provenance'] ?? null) ? json_decode($child['provenance'], true) : [];
                if (!is_array($cProv)) {
                    $cProv = [];
                }
                if ($child['gameplay_kind'] === 'renew' && $child['status'] === 'active') {
                    $cExp = $child['expires_gamets'] === null ? null : (int) $child['expires_gamets'];
                    if ($cExp !== null) {
                        $expires = max($expires ?? 0, $cExp);
                    }
                    $renewalHistory[] = [
                        'update_id' => (int) $child['update_id'],
                        'gamets' => (int) $child['gamets'],
                        'expires_gamets' => $cExp,
                        'rule' => (string) ($cProv['rule'] ?? 'renew'),
                    ];
                } elseif ($child['gameplay_kind'] === 'spread' && $child['status'] === 'active') {
                    $stepName = self::normalizeStepName((string) ($cProv['step'] ?? ''));
                    if ($stepName !== null && array_key_exists($stepName, $reachMap)) {
                        $tags = WorldKnowledgeValues::parseTags((string) ($child['audience_tags'] ?? ''));
                        $prev = $reachMap[$stepName];
                        $reachMap[$stepName] = [
                            'tags' => array_values(array_unique([...($prev['tags'] ?? []), ...$tags])),
                            'gamets' => min($prev['gamets'] ?? PHP_INT_MAX, (int) $child['gamets']),
                            'reached' => true,
                        ];
                    }
                }
            }

            // Determine rumor state: suppressed, pending, lore (expired legendary with legendary_lore), expired, or live.
            $isExpired = $expires !== null && $nowGamets > 0 && $expires <= $nowGamets;
            if ($status === 'suppressed' || $judge === 'none') {
                $state = 'suppressed';
            } elseif ($status === 'pending') {
                $state = 'pending';
            } elseif ($isExpired && $severity === RumorSeverity::LEGENDARY && $settings->severity->legendaryLore) {
                $state = 'lore';
                $judge = 'lore';
            } elseif ($isExpired) {
                $state = 'expired';
            } else {
                $state = 'live';
            }

            // Planned future reach steps from provenance.plan (capped by severity).
            $plan = is_array($prov['plan'] ?? null) ? $prov['plan'] : [];
            $judged = $judge !== 'pending' && $judge !== null;
            $next = null;
            foreach ($order as $stepName) {
                if ($byHand || !$settings->rumors || $reachMap[$stepName] !== null) {
                    continue;
                }
                $planTags = self::planTagsForStep($plan, $stepName);
                $stepDays = WorldKnowledgeGameplayRules::stepDays($stepName, $settings->rumorDays);
                if ($planTags === [] || $stepDays === null) {
                    continue;
                }
                $due = $judged ? $gamets + $stepDays * GameplayKnowledge::GAMETS_PER_DAY : null;
                if ($due !== null && $expires !== null && $due >= $expires) {
                    continue;
                }
                $reachMap[$stepName] = [
                    'tags' => $planTags,
                    'gamets' => null,
                    'due_gamets' => $due,
                    'reached' => false,
                ];
                if ($next === null && in_array($state, ['live', 'pending'], true)) {
                    $next = ['step' => $stepName, 'due_gamets' => $due];
                }
            }

            $reach = [];
            foreach ($order as $stepName) {
                if ($reachMap[$stepName] !== null) {
                    $reach[] = ['step' => $stepName] + $reachMap[$stepName];
                }
            }

            $daysRemaining = null;
            if ($expires !== null && $state === 'live') {
                $daysRemaining = max(0, (int) ceil(($expires - max($nowGamets, $gamets)) / GameplayKnowledge::GAMETS_PER_DAY));
            }

            $result[] = [
                'id' => $primaryId,
                'update_ids' => $updateIds,
                'source_table' => 'update',
                'happening_key' => $hKey,
                'topics' => $topics,
                'subject_name' => is_string($prov['subject_name'] ?? null) ? $prov['subject_name'] : WorldKnowledgeUpdateRules::subjectName($topics[0] ?? ''),
                'text' => $text,
                'state' => $state,
                'severity' => $severity,
                'score' => $score,
                'judge' => $judge ?? 'pending',
                'judge_confidence' => null,
                'source' => $source,
                'by_hand' => $byHand,
                'rumor_type' => is_string($prov['rumor_type'] ?? null) ? $prov['rumor_type'] : ($byHand ? self::DEFAULT_TYPE : (string) ($prov['rule'] ?? 'rumor')),
                'where' => is_string($prov['where'] ?? null) ? $prov['where'] : ($topics[0] ?? self::EVERYWHERE),
                'witnesses' => $witnessList,
                'gamets' => $gamets,
                'expires_gamets' => $expires,
                'days_remaining' => $daysRemaining,
                'reach' => $reach,
                'next' => $next,
                'renewals' => count($renewalHistory),
                'renewal_history' => $renewalHistory,
                'revision' => self::computeRevision('update', $primaryId, $status, $expires, $loadKey),
                'load_key' => $loadKey,
                'playthrough_id' => $playthroughId,
            ];
        }

        return $result;
    }

    /**
     * Bridges existing core_worldknowledge_fact rows (from RumorScan/RumorJudge/GameplayLearning)
     * into the exact same happening-grouped rumor schema.
     *
     * @return list<array<string, mixed>>
     */
    private static function collectFactHappenings(
        \Doctrine\DBAL\Connection $conn,
        string $playthroughId,
        int $nowGamets,
        ?string $loadKey,
        WorldKnowledgeGameplaySettings $settings
    ): array {
        $rows = $conn->fetchAllAssociative(
            'SELECT id, subject_tag, subject_name, rule, fact_text, audience_tags, spread,
                    source_key, gamets, severity, score, expires_gamets, judge, judge_confidence, renew_key,
                    source, renewed_gamets, suppressed,
                    md5(json_build_array(CAST(:loadKey AS text), id, xmin)::text) AS revision
             FROM public.core_worldknowledge_fact
             WHERE playthrough_id = :p
             ORDER BY gamets DESC, id DESC
             LIMIT 500',
            ['p' => $playthroughId, 'loadKey' => (string) ($loadKey ?? '')]
        );
        if ($rows === []) {
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $gamets = (int) $row['gamets'];
            $expires = $row['expires_gamets'] === null ? ($gamets + GameplayKnowledge::MAX_AGE_DAYS * GameplayKnowledge::GAMETS_PER_DAY) : (int) $row['expires_gamets'];
            $severity = is_string($row['severity'] ?? null) && in_array($row['severity'], RumorSeverity::LEVELS, true)
                ? $row['severity'] : RumorSeverity::NOTABLE;
            $suppressed = (bool) $row['suppressed'];
            $judge = $row['judge'] === null ? 'pending' : (string) $row['judge'];
            $isExpired = $nowGamets > 0 && $expires <= $nowGamets;

            if ($suppressed || $judge === 'none') {
                $state = 'suppressed';
            } elseif ($judge === 'pending' && $settings->rumorJudge) {
                $state = 'pending';
            } elseif ($isExpired && $severity === RumorSeverity::LEGENDARY && $settings->severity->legendaryLore) {
                $state = 'lore';
                $judge = 'lore';
            } elseif ($isExpired) {
                $state = 'expired';
            } else {
                $state = 'live';
            }

            $audience = self::parsePgTextArray((string) ($row['audience_tags'] ?? ''));
            $spreadJson = is_string($row['spread'] ?? null) ? json_decode($row['spread'], true) : [];
            $reach = [];
            if ($audience !== []) {
                $reach[] = [
                    'step' => WorldKnowledgeGameplayRules::STEP_WITNESS,
                    'tags' => $audience,
                    'gamets' => $gamets,
                    'reached' => true,
                ];
            }
            $next = null;
            if (is_array($spreadJson)) {
                $stepNames = [
                    WorldKnowledgeGameplayRules::STEP_REGION,
                    WorldKnowledgeGameplayRules::STEP_NEIGHBOUR,
                    WorldKnowledgeGameplayRules::STEP_COMMON,
                ];
                foreach (array_values($spreadJson) as $idx => $step) {
                    if (!is_array($step) || !isset($step['after'])) {
                        continue;
                    }
                    $stepName = $stepNames[$idx] ?? WorldKnowledgeGameplayRules::STEP_COMMON;
                    $after = (int) $step['after'];
                    $tags = array_values(array_filter(is_array($step['tags'] ?? null) ? $step['tags'] : [], 'is_string'));
                    $reached = !$suppressed && $judge !== 'none' && $after <= min($nowGamets > 0 ? $nowGamets : $gamets, $expires);
                    $reach[] = [
                        'step' => $stepName,
                        'tags' => $tags,
                        'gamets' => $reached ? $after : null,
                        'due_gamets' => $reached ? null : $after,
                        'reached' => $reached,
                    ];
                    if (!$reached && $next === null && in_array($state, ['live', 'pending'], true)) {
                        $next = ['step' => $stepName, 'due_gamets' => $after];
                    }
                }
            }

            $daysRemaining = $state === 'live'
                ? max(0, (int) ceil(($expires - max($nowGamets, $gamets)) / GameplayKnowledge::GAMETS_PER_DAY))
                : null;
            $renewalHistory = [];
            if ($row['renewed_gamets'] !== null) {
                $renewalHistory[] = [
                    'gamets' => (int) $row['renewed_gamets'],
                    'expires_gamets' => $expires,
                    'rule' => 'renew',
                ];
            }

            $factRevision = (string) ($row['revision'] ?? '');

            $result[] = [
                'id' => $id,
                'update_ids' => [$id],
                'source_table' => 'fact',
                'happening_key' => is_string($row['source_key'] ?? null) && $row['source_key'] !== '' ? $row['source_key'] : ('fact:' . $id),
                'topics' => [(string) $row['subject_tag']],
                'subject_name' => (string) $row['subject_name'],
                'text' => (string) $row['fact_text'],
                'state' => $state,
                'severity' => $severity,
                'score' => $row['score'] === null ? null : (int) $row['score'],
                'judge' => $judge,
                'judge_confidence' => $row['judge_confidence'] === null ? null : (float) $row['judge_confidence'],
                'source' => (string) $row['source'],
                'by_hand' => (string) $row['source'] === 'manual',
                'rumor_type' => (string) $row['rule'],
                'where' => (string) $row['subject_tag'],
                'witnesses' => $audience,
                'gamets' => $gamets,
                'expires_gamets' => $expires,
                'days_remaining' => $daysRemaining,
                'reach' => $reach,
                'next' => $next,
                'renewals' => count($renewalHistory),
                'renewal_history' => $renewalHistory,
                'revision' => $factRevision,
                'load_key' => $loadKey,
                'playthrough_id' => $playthroughId,
            ];
        }

        return $result;
    }

    /**
     * Resolves active playthrough_id, load_key, and latest gamets.
     *
     * @return array{playthrough_id: ?string, load_key: ?string, gamets: int}
     */
    /**
     * Validates optional source_table field ('update' | 'fact') on rumor mutations.
     *
     * @param array<string, mixed> $input
     */
    private static function validateSourceTable(array $input): ?string
    {
        if (!array_key_exists('source_table', $input) || $input['source_table'] === null || $input['source_table'] === '') {
            return null;
        }
        if (!is_string($input['source_table']) || !in_array($input['source_table'], ['update', 'fact'], true)) {
            throw EditError::invalid('source_table must be update or fact.', 'bad_field');
        }

        return $input['source_table'];
    }

    /**
     * Resolves authoritative active scope for mutating rumor calls without allowing untrusted client
     * playthrough/load_key fields to override WorldKnowledgeGameplay::rumorScanLoad().
     *
     * @param array<string, mixed> $input
     * @return array{playthrough_id: string, load_key: ?string, gamets: int}
     */
    private static function resolveMutationScope(?string $playthroughId, array $input, ?object $db): array
    {
        $scope = self::resolveScope($playthroughId, $db, true);
        if ($scope['playthrough_id'] === null || $scope['playthrough_id'] === '') {
            throw EditError::conflict('One active playthrough is required. Load a save first.', 'no_load');
        }
        if ($playthroughId !== null && $playthroughId !== '' && $playthroughId !== $scope['playthrough_id']) {
            throw EditError::conflict('The playthrough changed. Refresh before writing.', 'load_changed');
        }
        if (array_key_exists('playthrough', $input)) {
            if (!is_string($input['playthrough']) || trim($input['playthrough']) === '') {
                throw EditError::invalid('playthrough must be a non-empty string.', 'invalid_review');
            }
            if ($input['playthrough'] !== $scope['playthrough_id']) {
                throw EditError::conflict('The playthrough changed. Refresh before writing.', 'load_changed');
            }
        }
        if (array_key_exists('load_key', $input)) {
            if (!is_string($input['load_key']) || trim($input['load_key']) === '') {
                throw EditError::invalid('load_key must be a non-empty string.', 'invalid_review');
            }
            if ($scope['load_key'] === null || $input['load_key'] !== $scope['load_key']) {
                throw EditError::conflict('The loaded game changed. Refresh before writing.', 'load_changed');
            }
        }

        return [
            'playthrough_id' => $scope['playthrough_id'],
            'load_key' => $scope['load_key'],
            'gamets' => $scope['gamets'],
        ];
    }

    private static function resolveScope(?string $playthroughId, ?object $db, bool $authoritativeLoad = false): array
    {
        $load = null;
        try {
            $load = \Synth\Core\DbManager\Dao\WorldKnowledgeGameplayDao::current($db)->rumorScanLoad();
        } catch (Throwable) {
            $load = null;
        }

        $resolved = $authoritativeLoad && is_array($load) && is_string($load['playthrough_id'] ?? null) && $load['playthrough_id'] !== ''
            ? (string) $load['playthrough_id']
            : ($playthroughId !== null && $playthroughId !== ''
                ? $playthroughId
                : (is_array($load) ? (string) ($load['playthrough_id'] ?? '') : (WorldKnowledgeWorldState::activePlaythroughId($db) ?? '')));
        if ($resolved === '') {
            return ['playthrough_id' => null, 'load_key' => null, 'gamets' => 0];
        }

        $loadKey = is_array($load) && ($load['playthrough_id'] ?? '') === $resolved && is_string($load['load_key'] ?? null)
            ? $load['load_key']
            : md5('playthrough:' . $resolved);
        $gamets = is_array($load) && ($load['playthrough_id'] ?? '') === $resolved
            ? (int) ($load['gamets'] ?? 0)
            : 0;

        if ($gamets <= 0) {
            try {
                $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
                $gamets = (int) ($conn->fetchOne(
                    'SELECT GREATEST(
                        COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_update WHERE playthrough_id = :p), 0),
                        COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_fact WHERE playthrough_id = :p), 0),
                        COALESCE((SELECT MAX(gamets) FROM public.core_context_event WHERE gamets > 0), 0)
                     )',
                    ['p' => $resolved]
                ) ?: 0);
            } catch (Throwable) {
                $gamets = 0;
            }
        }

        return ['playthrough_id' => $resolved, 'load_key' => $loadKey, 'gamets' => $gamets];
    }

    /** Deterministic 32-hex optimistic concurrency revision token for one update row. */
    public static function computeRevision(string $table, int $id, string $status, ?int $expiresGamets, ?string $loadKey): string
    {
        return md5($table . '|' . $id . '|' . $status . '|' . ($expiresGamets ?? 0) . '|' . ($loadKey ?? ''));
    }

    private static function normalizeStepName(string $step): ?string
    {
        return match (strtolower(trim($step))) {
            'witness', 'witnesses' => WorldKnowledgeGameplayRules::STEP_WITNESS,
            'region', 'hold', 'local' => WorldKnowledgeGameplayRules::STEP_REGION,
            'faction' => WorldKnowledgeGameplayRules::STEP_FACTION,
            'neighbour', 'neighbours' => WorldKnowledgeGameplayRules::STEP_NEIGHBOUR,
            'common', 'commonwealth', 'world' => WorldKnowledgeGameplayRules::STEP_COMMON,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $plan
     * @return list<string>
     */
    private static function planTagsForStep(array $plan, string $stepName): array
    {
        $aliases = match ($stepName) {
            WorldKnowledgeGameplayRules::STEP_REGION => ['region', 'hold'],
            WorldKnowledgeGameplayRules::STEP_FACTION => ['faction'],
            WorldKnowledgeGameplayRules::STEP_NEIGHBOUR => ['neighbours', 'neighbour'],
            WorldKnowledgeGameplayRules::STEP_COMMON => ['commonwealth', 'common'],
            default => [$stepName],
        };
        foreach ($aliases as $key) {
            if (is_array($plan[$key] ?? null)) {
                return array_values(array_filter($plan[$key], 'is_string'));
            }
        }

        return [];
    }

    /** @return list<string> */
    private static function parsePgTextArray(string $raw): array
    {
        $trimmed = trim($raw, '{} ');
        if ($trimmed === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $v): string => trim($v, "\" \t"),
            explode(',', $trimmed)
        ), static fn (string $v): bool => $v !== ''));
    }
}
