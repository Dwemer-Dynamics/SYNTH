<?php

/**
 * The daily rumor scan: turns what was said in a finished game day, such as the player claiming a title or rank, into
 * World Knowledge rumors that spread, or renews an existing live rumor from the past 7 game days via `same_as`.
 *
 * Once the loaded game is on a later game day, the newest finished day with dialogue in the load's saved history is
 * read once (WorldKnowledgeGameplayDao::rumorScanDay): its player and NPC lines, background chatter, the day's facts,
 * and active live rumors from the past 7 game days. The prompt is rendered from `templates/scan.md` and sent to the
 * Summaries connector (CORE_CONNECTOR_SUMMARY) outside any transaction.
 *
 * Inside one load-fenced marker transaction (WorldKnowledgeGameplay::storeRumorScan):
 * - Proposals with `same_as` matching one of the shown live rumors renew that existing row in place (`renewed_gamets`,
 *   `expires_gamets`, `renew_key`, `audience_tags`) without creating a duplicate row.
 * - New proposals about the player or a registered NPC are scored and stored using WorldKnowledgeGameplaySettings and
 *   RumorSeverity (honoring configurable thresholds, lifetimes, reach, and spread days).
 * - In shadow mode (WORLDKNOWLEDGE_GAMEPLAY_SHADOW = true), rumors and renewals are still recorded cleanly in storage,
 *   while WorldKnowledgeGameplaySettings::reachesPrompts() stays false so nothing leaks into prompts.
 */
declare(strict_types=1);

namespace Synth\Workers\RumorScan;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use RuntimeException;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\PromptManager\PromptControls;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\RumorSubject;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Workers\RuntimeWorker;
use Throwable;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class RumorScanWorker extends RuntimeWorker
{
    public const NAME = 'rumor-scan';
    public const SETTING = 'WORLDKNOWLEDGE_RUMOR_SCANNER';
    private const PURPOSE = 'worldknowledge_rumor_scan';
    private const MAX_TOKENS = 800;
    // Lines read from one day before the character budget is applied.
    private const MAX_LINES = 400;
    private const MAX_LINE = 240;
    private const MAX_TEXT = 300;
    private const MAX_AUDIENCE = 16;
    public const LIVE_RUMOR_DAYS = 7;
    private const MAX_LIVE_RUMORS = 20;
    private const PRIVATE_LINE = '/^\s*(the\s+)?narrator:|\((whispering|speaking privately) to /iu';

    /**
     * @param (Closure(): object)|null $runtime Replaces the runtime boot; used by tests.
     * @param array<string, string|true> $options Command-line options; none used.
     * @param (Closure(list<array{role: string, content: string}>, int): string)|null $complete
     *        Replaces the Summaries connector completion in tests.
     * @param string $templateDirectory Directory holding `scan.md`.
     * @param WorldKnowledgeGameplaySettings|null $settings Replaces global settings lookup in tests.
     */
    public function __construct(
        ?Closure $runtime = null,
        array $options = [],
        private readonly ?Closure $complete = null,
        private readonly string $templateDirectory = __DIR__ . '/templates',
        private readonly ?WorldKnowledgeGameplaySettings $settings = null,
    ) {
        parent::__construct($runtime, $options);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Reads each finished game day once, proposes new World Knowledge rumors from templates/scan.md, and renews '
            . 'matching live rumors via same_as (LLM, one call per day, off by default).';
    }

    protected function countPending(object $db): int
    {
        $settings = $this->resolvedSettings();
        $load = $this->isReady($settings) ? WorldKnowledgeGameplay::rumorScanLoad() : null;

        return $load !== null && WorldKnowledgeGameplay::rumorScanDay($load, GameplayKnowledge::GAMETS_PER_DAY, 1) !== null ? 1 : 0;
    }

    protected function runUnit(object $db): int
    {
        $settings = $this->resolvedSettings();
        if (!$this->isReady($settings)) {
            return 0;
        }
        $load = WorldKnowledgeGameplay::rumorScanLoad();
        $day = $load === null ? null : WorldKnowledgeGameplay::rumorScanDay($load, GameplayKnowledge::GAMETS_PER_DAY, self::MAX_LINES);
        if ($day === null) {
            return 0;
        }

        $em = $this->entityManager($db);
        $connection = $em->getConnection();
        $liveRumors = self::fetchLiveRumors($connection, $load['playthrough_id'], $day['gamets']);

        $max = $settings->scanRumorsPerDay;
        $log = self::log($day, $load['player'], $settings->scanLogChars);
        $proposals = [];
        if ($log !== null) {
            $prompt = $this->renderPrompt($day, $log, $liveRumors, $load['player'], $max);
            // A failed call throws: the day keeps no marker and is asked again on a later run.
            $answer = $this->invokeCompletion(
                [['role' => 'user', 'content' => $prompt]],
                self::tokenLimit()
            );
            $proposals = self::parseProposals($answer, $max, $load, $day, $liveRumors, $db);
        }

        $renewedCount = 0;
        $createdCount = 0;
        $stored = WorldKnowledgeGameplay::storeRumorScan(
            $load,
            $day['day'],
            $day['gamets'],
            static function () use ($em, $load, $day, $proposals, $settings, &$renewedCount, &$createdCount): void {
                $registered = self::registeredSubjectTags($load['playthrough_id']);
                foreach ($proposals as $number => $proposal) {
                    if ($proposal['same_as'] !== null) {
                        if (self::renewExistingRumor(
                            $em->getConnection(),
                            $load['playthrough_id'],
                            $proposal['same_as'],
                            $day['gamets'],
                            $proposal['audience'],
                            $settings
                        )) {
                            $renewedCount++;
                        }
                        continue;
                    }
                    $isNpc = $proposal['subject_tag'] !== GameplayLearning::PLAYER_TAG && isset($registered[$proposal['subject_tag']]);
                    $profiled = $isNpc || $proposal['subject_tag'] === GameplayLearning::PLAYER_TAG;
                    $about = $isNpc
                        ? RumorSubject::npc(null, $load['playthrough_id'], $proposal['subject_tag'], $proposal['subject_name'])
                        : ['famous' => false, 'factions' => []];
                    $score = RumorSeverity::score(
                        'rumor',
                        $profiled,
                        false,
                        false,
                        count(array_unique($proposal['audience'])),
                        $settings->severity,
                        $about['famous']
                    );
                    $chosenSeverity = $proposal['severity'] !== null && RumorSeverity::isSeverity($proposal['severity'])
                        ? $proposal['severity']
                        : $settings->severity->fromScore($score);
                    $rating = $settings->severity->rateSeverity(
                        $chosenSeverity,
                        $score,
                        $day['gamets'],
                        $proposal['place'],
                        $proposal['regions'],
                        $settings->rumorDays,
                        $about['factions']
                    );
                    $spread = self::capSpreadTags($rating['spread']);
                    $renewKey = $proposal['place'] !== ''
                        ? mb_substr('rumor:' . $proposal['subject_tag'] . ':' . $proposal['place'], 0, 200, 'UTF-8')
                        : null;
                    if (WorldKnowledgeGameplay::addFact(
                        null,
                        $load['playthrough_id'],
                        $proposal['subject_tag'],
                        mb_substr($proposal['subject_name'], 0, 120, 'UTF-8'),
                        'rumor',
                        mb_substr($proposal['text'], 0, self::MAX_TEXT, 'UTF-8'),
                        array_slice(array_values(array_unique($proposal['audience'])), 0, self::MAX_AUDIENCE),
                        $spread,
                        'rumor:' . $day['day'] . ':' . $number,
                        $day['gamets'],
                        ['severity' => $rating['severity'], 'score' => $rating['score'], 'expires' => $rating['expires']],
                        $renewKey
                    )) {
                        $createdCount++;
                    }
                }
            },
            $day['fact_ids']
        );

        self::logInfo('[' . self::NAME . '] game day ' . $day['day'] . ': '
            . ($stored
                ? $createdCount . ' new rumors, ' . $renewedCount . ' renewed'
                    . ($settings->shadow ? ' (shadow mode)' : '')
                : 'taken or load changed')
            . ($log === null ? ' (quiet day, no call).' : '.'));

        return $stored ? 1 : 0;
    }

    /**
     * Loads `templates/scan.md` from the configured template directory and substitutes all placeholders.
     *
     * @param array{day: int, gamets: int} $day
     * @param list<array{id: int, fact_text: string}> $liveRumors
     */
    public function renderPrompt(array $day, string $log, array $liveRumors, string $playerName, int $max): string
    {
        $templatePath = rtrim($this->templateDirectory, '/\\') . '/scan.md';
        $template = @file_get_contents($templatePath);
        if ($template === false) {
            throw new RuntimeException('The rumor scanner template is missing.');
        }

        $displayPlayer = self::oneLine($playerName) ?: 'the Sole Survivor';
        $rumorLines = [];
        foreach ($liveRumors as $rumor) {
            $rendered = str_replace(GameplayKnowledge::PLAYER, $displayPlayer, (string) $rumor['fact_text']);
            $rumorLines[] = '- #' . (int) $rumor['id'] . ': ' . mb_substr(self::oneLine($rendered), 0, self::MAX_LINE, 'UTF-8');
        }

        return strtr($template, [
            '{{instruction}}' => self::instructionWording(),
            '{{date}}' => 'game day ' . ($day['day'] + 1),
            '{{name}}' => $displayPlayer,
            '{{player}}' => GameplayKnowledge::PLAYER,
            '{{log}}' => $log,
            '{{rumors}}' => $rumorLines === [] ? '(none)' : implode("\n", $rumorLines),
            '{{max}}' => (string) $max,
        ]);
    }

    /**
     * Parses the model's JSON answer into validated new rumors and `same_as` live-rumor renewals.
     *
     * @param array{playthrough_id: string, player: string, worldspace: string} $load
     * @param array{gamets: int, lines: list<array{location: string}>, hearers: list<string>} $day
     * @param list<array{id: int, fact_text: string}> $liveRumors
     * @return list<array{same_as: ?int, subject_tag: string, subject_name: string, text: string, audience: list<string>, place: string, regions: list<string>, severity: ?string}>
     */
    public static function parseProposals(
        string $answer,
        int $max,
        array $load,
        array $day,
        array $liveRumors = [],
        ?object $db = null,
    ): array {
        try {
            $decoded = json_decode(
                trim((string) preg_replace('/\A```(?:json)?\s*|\s*```\z/i', '', trim($answer))),
                true,
                8,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            return [];
        }
        $list = is_array($decoded) && is_array($decoded['rumors'] ?? null)
            ? array_values(array_filter($decoded['rumors'], 'is_array'))
            : [];

        $knownLiveIds = [];
        foreach ($liveRumors as $live) {
            $knownLiveIds[(int) $live['id']] = true;
        }

        $player = self::oneLine($load['player']);
        $playerTag = GameplayKnowledge::tag($player);
        $registered = [];
        try {
            foreach (Npc::namesForPlaythrough($db, $load['playthrough_id'], 2000) as $name) {
                $tag = GameplayKnowledge::tag($name);
                if ($tag !== '') {
                    $registered[$tag] = $name;
                }
            }
        } catch (Throwable) {
            $registered = [];
        }

        $places = [];
        foreach ($day['lines'] as $line) {
            $tag = GameplayKnowledge::tag($line['location']);
            if ($tag !== '') {
                $places[$tag] ??= true;
            }
        }
        $fallbackPlace = GameplayKnowledge::tag($day['lines'][0]['location'] ?? '');
        $regions = array_values(array_filter(
            \synthWorldKnowledgeNormalizeRegionTags($load['worldspace']),
            static fn (string $tag): bool => GameplayKnowledge::tag($tag) === $tag
        ));

        $audience = [];
        foreach ($day['hearers'] as $name) {
            $tag = GameplayKnowledge::tag($name);
            if ($tag !== '' && $tag !== $playerTag && count($audience) < self::MAX_AUDIENCE) {
                $audience[$tag] = true;
            }
        }
        $audienceList = array_keys($audience);

        $proposals = [];
        $seenRenewals = [];
        foreach (array_slice($list, 0, $max) as $item) {
            $rawSameAs = $item['same_as'] ?? null;
            $hasSameAs = $rawSameAs !== null && $rawSameAs !== '' && $rawSameAs !== false;
            $sameAs = null;
            if (is_int($rawSameAs) && isset($knownLiveIds[$rawSameAs])) {
                $sameAs = $rawSameAs;
            } elseif (is_string($rawSameAs) && preg_match('/^#?([1-9][0-9]*)$/', trim($rawSameAs), $match) === 1) {
                $parsed = (int) $match[1];
                if (isset($knownLiveIds[$parsed])) {
                    $sameAs = $parsed;
                }
            }
            if ($hasSameAs && $sameAs === null) {
                continue;
            }

            $rawSeverity = is_string($item['severity'] ?? null) ? strtolower(trim($item['severity'])) : null;
            $severity = RumorSeverity::isSeverity($rawSeverity) ? $rawSeverity : null;

            if ($sameAs !== null) {
                if (isset($seenRenewals[$sameAs])) {
                    continue;
                }
                $seenRenewals[$sameAs] = true;
                $proposals[] = [
                    'same_as' => $sameAs,
                    'subject_tag' => '',
                    'subject_name' => '',
                    'text' => '',
                    'audience' => $audienceList,
                    'place' => '',
                    'regions' => $regions,
                    'severity' => $severity,
                ];
                continue;
            }

            $text = is_string($item['text'] ?? null) ? self::oneLine($item['text']) : '';
            $subject = is_string($item['subject'] ?? null) ? self::oneLine($item['subject']) : '';
            if ($text === '' || mb_strlen($text, 'UTF-8') > self::MAX_TEXT || $subject === '') {
                continue;
            }
            $subjectTag = GameplayKnowledge::tag($subject);
            $isPlayer = ($player !== '' && mb_strtolower($subject, 'UTF-8') === mb_strtolower($player, 'UTF-8'))
                || in_array(mb_strtolower($subject, 'UTF-8'), ['player', 'the player', 'the sole survivor', GameplayKnowledge::PLAYER], true);
            if (!$isPlayer && ($subjectTag === '' || $subjectTag === $playerTag || !isset($registered[$subjectTag]))) {
                continue;
            }
            $readers = $audienceList;
            if ($readers === [] && !$isPlayer) {
                $readers = [$subjectTag];
            }
            if ($readers === []) {
                continue;
            }
            $place = is_string($item['place'] ?? null) ? GameplayKnowledge::tag($item['place']) : '';
            $proposals[] = [
                'same_as' => null,
                'subject_tag' => $isPlayer ? GameplayLearning::PLAYER_TAG : $subjectTag,
                'subject_name' => $isPlayer ? 'the Sole Survivor' : $registered[$subjectTag],
                'text' => $player === '' ? $text : str_ireplace($player, GameplayKnowledge::PLAYER, $text),
                'audience' => $readers,
                'place' => isset($places[$place]) ? $place : $fallbackPlace,
                'regions' => $regions,
                'severity' => $severity,
            ];
        }

        return $proposals;
    }

    /**
     * The day as Markdown lines, the player's lines and the day's facts kept first within $maxChars, then put back in
     * time order; null for a quiet day (no player line and no fact).
     *
     * @param array{lines: list<array{type: string, data: string, gamets: int, location: string}>, facts: list<array{fact_text: string, gamets: int}>} $day
     */
    public static function log(array $day, string $player, int $maxChars): ?string
    {
        $items = [];
        $notable = false;
        foreach ($day['facts'] as $fact) {
            $notable = true;
            $items[] = [0, $fact['gamets'], 'Known: ' . str_replace(GameplayKnowledge::PLAYER, $player !== '' ? $player : 'the Sole Survivor', $fact['fact_text'])];
        }
        foreach ($day['lines'] as $line) {
            $text = self::oneLine($line['data']);
            if ($text === '' || preg_match(self::PRIVATE_LINE, $text) === 1) {
                continue;
            }
            $byPlayer = in_array($line['type'], ['inputtext', 'inputtext_s'], true);
            $notable = $notable || $byPlayer;
            $at = $line['location'] === '' ? '' : '(' . self::oneLine($line['location']) . ') ';
            $items[] = [$byPlayer ? 0 : ($line['type'] === 'chat' ? 1 : 2), $line['gamets'], $at . ($line['type'] === 'backgroundchat' ? 'Overheard: ' : '') . $text];
        }
        if (!$notable) {
            return null;
        }
        usort($items, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $kept = [];
        $size = 0;
        foreach ($items as $index => [, $gamets, $text]) {
            $minutes = intdiv(($gamets % GameplayKnowledge::GAMETS_PER_DAY) * 1440, GameplayKnowledge::GAMETS_PER_DAY);
            $text = sprintf('- [%02d:%02d] ', intdiv($minutes, 60), $minutes % 60) . mb_substr($text, 0, self::MAX_LINE, 'UTF-8');
            if ($size + mb_strlen($text, 'UTF-8') + 1 > $maxChars) {
                break;
            }
            $size += mb_strlen($text, 'UTF-8') + 1;
            $kept[] = [$gamets, $index, $text];
        }
        sort($kept);

        return implode("\n", array_column($kept, 2));
    }

    private function resolvedSettings(): WorldKnowledgeGameplaySettings
    {
        return $this->settings ?? WorldKnowledgeGameplaySettings::load();
    }

    private function isReady(WorldKnowledgeGameplaySettings $settings): bool
    {
        if (!$settings->enabled || !$settings->rumors || !$settings->scanner) {
            return false;
        }
        if ($this->complete !== null) {
            return true;
        }

        return (int) (\Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_SUMMARY') ?? 0) > 0;
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     */
    private function invokeCompletion(array $messages, int $maxTokens): string
    {
        if ($this->complete !== null) {
            return (string) ($this->complete)($messages, $maxTokens);
        }
        $connectorId = (int) (\Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_SUMMARY') ?? 0);

        return BglInnerLife::connectorCompletion($connectorId, $messages, self::PURPOSE, $maxTokens);
    }

    private function entityManager(object $db): EntityManagerInterface
    {
        try {
            return Database::getEntityManager();
        } catch (\LogicException) {
            return EntityManagerFactory::forSharedSession($db);
        }
    }

    /**
     * Fetches active live rumors from the past 7 game days up to $gamets so the model can return `same_as` to renew
     * an existing rumor instead of creating a duplicate.
     *
     * @return list<array{id: int, fact_text: string, severity: ?string, renew_key: ?string, gamets: int, expires_gamets: ?int}>
     */
    private static function fetchLiveRumors(Connection $connection, string $playthroughId, int $gamets): array
    {
        $since = max(0, $gamets - self::LIVE_RUMOR_DAYS * GameplayKnowledge::GAMETS_PER_DAY);
        $rows = $connection->fetchAllAssociative(
            "SELECT id, fact_text, severity, renew_key, gamets, expires_gamets
               FROM public.core_worldknowledge_fact
              WHERE playthrough_id = ?
                AND NOT suppressed
                AND judge IS DISTINCT FROM 'none'
                AND gamets <= ?
                AND gamets >= ?
                AND (expires_gamets IS NULL OR expires_gamets >= ?)
              ORDER BY gamets DESC, id DESC
              LIMIT " . self::MAX_LIVE_RUMORS,
            [$playthroughId, $gamets, $since, $gamets]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'fact_text' => (string) $row['fact_text'],
            'severity' => $row['severity'] === null ? null : (string) $row['severity'],
            'renew_key' => $row['renew_key'] === null ? null : (string) $row['renew_key'],
            'gamets' => (int) $row['gamets'],
            'expires_gamets' => $row['expires_gamets'] === null ? null : (int) $row['expires_gamets'],
        ], $rows);
    }

    /**
     * Renews an existing live rumor in place using existing `renew_key`, `renewed_gamets`, `expires_gamets`, and
     * `audience_tags` columns without creating a duplicate row. Runs inside the marker transaction.
     *
     * @param list<string> $audienceTags
     */
    private static function renewExistingRumor(
        Connection $connection,
        string $playthroughId,
        int $factId,
        int $gamets,
        array $audienceTags,
        WorldKnowledgeGameplaySettings $settings,
    ): bool {
        $dayTicks = GameplayKnowledge::GAMETS_PER_DAY;
        $windowTicks = $settings->rumorsMaxAgeDays * $dayTicks;

        $row = $connection->fetchAssociative(
            "SELECT id, severity, gamets, renewed_gamets, expires_gamets, renew_key
               FROM public.core_worldknowledge_fact
              WHERE id = ?
                AND playthrough_id = ?
                AND NOT suppressed
                AND judge IS DISTINCT FROM 'none'
                AND gamets <= ?
                AND (expires_gamets IS NULL OR expires_gamets >= ?)
              FOR UPDATE",
            [$factId, $playthroughId, $gamets, $gamets]
        );
        if (!is_array($row)) {
            return false;
        }

        $renewed = (int) ($row['renewed_gamets'] ?? 0);
        $last = max((int) $row['gamets'], ($renewed > 0 && $renewed <= $gamets) ? $renewed : 0);
        if (intdiv($last, $dayTicks) >= intdiv($gamets, $dayTicks)) {
            return false;
        }

        $severity = is_string($row['severity'] ?? null) && RumorSeverity::isSeverity($row['severity'])
            ? (string) $row['severity']
            : RumorSeverity::NOTABLE;
        $lifetimeDays = $settings->severity->lifetime($severity);
        $newExpires = $gamets + $lifetimeDays * $dayTicks;
        $fallbackRenewKey = 'scan-renew:' . $factId;
        $cleanAudience = array_slice(array_values(array_unique(array_filter(
            $audienceTags,
            static fn (string $tag): bool => preg_match('/^[a-z0-9_]{1,64}$/D', $tag) === 1
        ))), 0, self::MAX_AUDIENCE);

        $connection->executeStatement(
            'UPDATE public.core_worldknowledge_fact f
                SET renewed_gamets = ?,
                    renew_key = COALESCE(f.renew_key, CAST(? AS text)),
                    expires_gamets = GREATEST(COALESCE(f.expires_gamets, f.gamets + CAST(? AS bigint)), CAST(? AS bigint)),
                    audience_tags = ARRAY(
                        SELECT u.t
                          FROM unnest(f.audience_tags || CAST(? AS text[])) WITH ORDINALITY u(t, n)
                         GROUP BY u.t
                         ORDER BY min(u.n)
                         LIMIT 16
                    )
              WHERE f.id = ?
                AND NOT f.suppressed',
            [
                $gamets,
                $fallbackRenewKey,
                $windowTicks,
                $newExpires,
                '{' . implode(',', $cleanAudience) . '}',
                $factId,
            ]
        );

        return true;
    }

    /** @return array<string, true> */
    private static function registeredSubjectTags(string $playthroughId): array
    {
        $tags = [];
        try {
            foreach (Npc::namesForPlaythrough(null, $playthroughId, 2000) as $name) {
                $tag = GameplayKnowledge::tag($name);
                if ($tag !== '') {
                    $tags[$tag] = true;
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $tags;
    }

    /**
     * @param list<array{after: int, tags: list<string>}> $spread
     * @return list<array{after: int, tags: list<string>}>
     */
    private static function capSpreadTags(array $spread): array
    {
        $remaining = 16;
        $result = [];
        foreach ($spread as $step) {
            if ($remaining <= 0) {
                break;
            }
            $tags = array_slice(array_values(array_unique(array_filter(
                $step['tags'],
                static fn (mixed $tag): bool => is_string($tag) && preg_match('/^[a-z0-9_]{1,64}$/D', $tag) === 1
            ))), 0, $remaining);
            if ($tags !== []) {
                $result[] = ['after' => (int) $step['after'], 'tags' => $tags];
                $remaining -= count($tags);
            }
        }

        return $result;
    }

    private static function instructionWording(): string
    {
        try {
            return PromptControls::fixed('rumor_scan');
        } catch (Throwable) {
            return 'Write each rumor as one short sentence of gossip';
        }
    }

    private static function tokenLimit(): int
    {
        try {
            return PromptControls::tokens('rumor_scan', self::MAX_TOKENS) ?? self::MAX_TOKENS;
        } catch (Throwable) {
            return self::MAX_TOKENS;
        }
    }

    private static function logInfo(string $message): void
    {
        if (class_exists('Logger', false) && method_exists('Logger', 'info')) {
            \Logger::info($message);
        }
    }

    /** A text on one line, without control characters. */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}]+/u', ' ', $text)));
    }
}
