<?php

/**
 * Natural-dialogue song performance action (PerformSong).
 *
 * Server-owned action: never emitted as a client action frame. Requires:
 * - music.performance.v1 capability and live client physical safety (performer_role: 'musician' | 'other')
 * - Active MUSIC_CONNECTOR_ID > 0 and Option B MusicianResolver approval
 * - Gate 2 closed decision confirmation via DecisionManager\ChoiceQuestion ('dialogue.song_request', 8000ms, fail-closed)
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Closure;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\DecisionRoute;
use Synth\Managers\DecisionManager\TypedChoice;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\Music\MusicianResolver;
use Synth\Managers\Music\SongPerformance;
use Synth\Managers\Music\SongRepertoire;
use Throwable;

final class PerformSongAction
{
    public const ACTION = 'PerformSong';
    public const CAPABILITY = 'music.performance.v1';
    public const REPRISE_SUFFIX = 'music-reprise';
    public const APOLOGY_LINE = 'I cannot perform that song right now.';

    /** @var (Closure(): TypedChoice)|null Test seam for Gate 2 decision chooser. */
    private static ?Closure $decisionChooserFactory = null;

    public static function setDecisionChooserFactory(?Closure $factory): void
    {
        self::$decisionChooserFactory = $factory;
    }

    /** One argument-free choice. Only the server selects the music connector and musical direction. */
    public static function actions(): array
    {
        return [[
            'name' => self::ACTION,
            'description' => 'Perform a sung song now when asked for a song. Introduce its subject in one short spoken sentence using relevant public details you know. '
                . 'Do not write the lyrics, just indicate your intention to sing. Never select this for talk about music or a future performance.',
        ]];
    }

    /** Songs need the global music connector; 0 is Off. */
    public static function hasMusicConnector(?ConfigManager $config = null): bool
    {
        try {
            $config ??= ConfigManager::shared();

            return (int) $config->effective('MUSIC_CONNECTOR_ID') > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** True when the client advertised music.performance.v1 on the request event. */
    public static function eventHasCapability(array $event): bool
    {
        $caps = $event['capabilities'] ?? null;

        return is_array($caps) && in_array(self::CAPABILITY, $caps, true);
    }

    /**
     * Extract live client performer_role ('musician' | 'other') when music.performance.v1 is negotiated.
     * Absent or invalid roles return null (never eligible).
     */
    public static function eventPerformerRole(array $event): ?string
    {
        if (!self::eventHasCapability($event)) {
            return null;
        }
        $role = $event['payload']['performer_role'] ?? null;

        return in_array($role, ['musician', 'other'], true) ? $role : null;
    }

    /**
     * Option B server eligibility check.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     * @param array<string, mixed> $npcIdentity
     * @param array<string, mixed> $npcProfile
     */
    public static function allowed(
        ConfigManager $config,
        ?string $role,
        ?array $profileSettings = null,
        ?array $npcSettings = null,
        array $npcIdentity = [],
        array $npcProfile = []
    ): bool {
        return MusicianResolver::canPerform($config, $role, $profileSettings, $npcSettings, $npcIdentity, $npcProfile);
    }

    /**
     * Gate 2 authorization: confirm via DecisionManager\ChoiceQuestion that the player genuinely
     * requested a musical performance right now. Always fails closed on error, timeout, or cancel.
     */
    public static function requested(string $line, Closure $cancelled, ?TypedChoice $chooser = null): bool
    {
        if ($cancelled() || trim($line) === '') {
            return false;
        }

        try {
            $decision = $chooser
                ?? (self::$decisionChooserFactory !== null
                    ? (self::$decisionChooserFactory)()
                    : DecisionRoute::choice(DecisionRoute::actionConnector()));

            $answer = $decision->choose(new ChoiceQuestion(
                purpose: 'dialogue.song_request',
                instruction: 'Did the speaker ask for a musical performance now? Accept a natural request in any language. '
                    . 'Decline negations, quoted speech, comments about music, future plans and requests to stop.',
                context: ['line' => mb_substr($line, 0, 1000)],
                options: [['id' => 'sing', 'description' => 'A request for a song now']],
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: 8000,
                cancelWhen: $cancelled
            ));
        } catch (Throwable $e) {
            if (class_exists('SYNTHProtocolCancelled') && $e instanceof \SYNTHProtocolCancelled) {
                throw $e;
            }
            // A failed decision never authorizes a song or discards the ordinary spoken reply.
            return false;
        }

        return $answer->isFromModel() === true && $answer->chosen === 'sing' && !$cancelled();
    }

    /**
     * Evaluate whether PerformSong may be offered on the current pipeline turn.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed>|null $npcData
     */
    public static function offeredForTurn(array $event, ?array $npcData = null): bool
    {
        $role = self::eventPerformerRole($event);
        if ($role === null) {
            return false;
        }

        try {
            $config = ConfigManager::shared();
            if (!self::hasMusicConnector($config)) {
                return false;
            }
            $isRechat = (($event['type'] ?? '') === 'trigger' && ($event['payload']['kind'] ?? '') === 'rechat');
            if ($isRechat) {
                $rechatActions = filter_var(\Synth\Bootstrap::config('RECHAT_ALLOW_ACTIONS') ?? false, FILTER_VALIDATE_BOOLEAN);
                if (!$rechatActions || !(bool) $config->effective('MUSIC_AUTONOMOUS')) {
                    return false;
                }
            }
            [$profileSettings, $npcSettings, $identity, $profile] = self::extractNpcContext($event, $npcData);

            return self::allowed($config, $role, $profileSettings, $npcSettings, $identity, $profile);
        } catch (Throwable) {
            return false;
        }
    }

    /** True when PerformSong is currently in Bootstrap's ENABLED_FUNCTIONS and offered for this turn. */
    public static function isOfferedInBootstrap(): bool
    {
        if (!filter_var(\Synth\Bootstrap::config('FUNCTIONS_ARE_ENABLED') ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        $enabled = \Synth\Bootstrap::config('ENABLED_FUNCTIONS');
        if (!is_array($enabled) || !in_array(self::ACTION, $enabled, true)) {
            return false;
        }
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (!is_array($event) || !self::eventHasCapability($event)) {
            return false;
        }

        return self::hasMusicConnector();
    }

    /**
     * Fulfill a server-intercepted PerformSong action after the dialogue model completes.
     * Adds music_song_intro to the spoken introduction and appends the sung audio line (music_song: true).
     * Ends Rechat after the song; on failure emits a clean apology fallback without leaking secrets.
     *
     * @param array<int, string> $talkedSoFar
     */
    public static function fulfillBufferedTurn(TurnContext $turn, array &$talkedSoFar): void
    {
        if (!\Synth\Bootstrap::config('SYNTH_PENDING_PERFORM_SONG')) {
            return;
        }
        \Synth\Bootstrap::set('SYNTH_PENDING_PERFORM_SONG', false);

        if (function_exists('synth_protocol_response_is_narrator') && \synth_protocol_response_is_narrator()) {
            return;
        }

        $event = is_array($turn->wireEvent) ? $turn->wireEvent : (\Synth\Bootstrap::requestEvent()['json'] ?? []);
        $role = self::eventPerformerRole($event);
        if ($role === null) {
            return;
        }

        $config = ConfigManager::shared();
        $musicId = (int) $config->effective('MUSIC_CONNECTOR_ID');
        if ($musicId <= 0) {
            return;
        }

        $isRechat = (($event['type'] ?? '') === 'trigger' && ($event['payload']['kind'] ?? '') === 'rechat');
        if ($isRechat) {
            $rechatActions = filter_var(\Synth\Bootstrap::config('RECHAT_ALLOW_ACTIONS') ?? false, FILTER_VALIDATE_BOOLEAN);
            if (!$rechatActions || !(bool) $config->effective('MUSIC_AUTONOMOUS')) {
                return;
            }
        }
        $rawTopic = trim((string) ($event['payload']['text'] ?? $turn->gameRequest[3] ?? ''));
        $topic = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $rawTopic)), 0, 300);

        $cancelled = static function (): bool {
            if (function_exists('synth_protocol_request_cancelled')) {
                return (bool) \synth_protocol_request_cancelled();
            }

            return connection_aborted() !== 0;
        };

        if ($topic === '' || $cancelled()) {
            return;
        }
        if (!$isRechat && !self::requested($topic, $cancelled)) {
            return;
        }

        $npcData = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
        $npcData = is_array($npcData) ? $npcData : null;
        [$profileSettings, $npcSettings, $identity, $profile] = self::extractNpcContext($event, $npcData);
        if (!self::allowed($config, $role, $profileSettings, $npcSettings, $identity, $profile)) {
            return;
        }

        $playthrough = (string) ($event['playthrough_id'] ?? $identity['playthrough_id'] ?? 'default');
        $npcId = (int) ($npcData['id'] ?? 0);
        $performerName = trim((string) ($npcData['npc_name'] ?? \Synth\Bootstrap::config('SYNTH_NAME') ?? 'Musician'));
        $worldLoc = $event['payload']['world']['location'] ?? null;
        $legacyLoc = $event['payload']['location'] ?? null;
        $location = is_string($worldLoc) && trim($worldLoc) !== ''
            ? trim($worldLoc)
            : (is_array($legacyLoc) && is_string($legacyLoc['name'] ?? null)
                ? trim($legacyLoc['name'])
                : (is_string($legacyLoc) && trim($legacyLoc) !== ''
                    ? trim($legacyLoc)
                    : trim((string) (\Synth\Bootstrap::config('SYNTH_LOCATION') ?? ''))));
        $gamets = isset($turn->gameRequest[2]) && is_numeric($turn->gameRequest[2]) ? (int) $turn->gameRequest[2] : null;
        $requestId = (string) ($event['request_id'] ?? ('music-' . bin2hex(random_bytes(8))));
        $connectorData = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
        $llmConnectorId = is_array($connectorData) && isset($connectorData['id']) ? (int) $connectorData['id'] : null;
        $introText = (bool) $config->effective('MUSIC_MEMORIES') ? trim(implode(' ', $talkedSoFar)) : '';

        // Mark existing buffered spoken intro lines with music_song_intro = true.
        self::markBufferedIntroLines(true);

        try {
            $song = SongPerformance::prepare(
                musicId: $musicId,
                topic: $topic,
                playthrough: $playthrough,
                npcId: $npcId,
                performerName: $performerName,
                llmConnectorId: $llmConnectorId,
                requestId: $requestId,
                cancelled: $cancelled,
                introduction: $introText,
                location: $location,
                gamets: $gamets,
                config: $config,
                npcSettings: $npcSettings
            );

            $wavBytes = file_get_contents($song['audio']['audio_path']);
            if (!is_string($wavBytes) || $wavBytes === '') {
                throw new \RuntimeException('Prepared song audio unreadable.');
            }

            $serverRoot = rtrim((string) (\Synth\Bootstrap::config('ENGINE_PATH') ?? dirname(__DIR__, 2)), '/\\');
            $utteranceId = $requestId . ':music-song';
            $speech = SongRepertoire::publishToMediaStore(
                $serverRoot,
                $turn->db,
                $wavBytes,
                $utteranceId,
                static function () use ($cancelled): void {
                    if ($cancelled()) {
                        throw new \RuntimeException('Song cancelled.');
                    }
                    if (function_exists('synth_protocol_assert_request_active')) {
                        \synth_protocol_assert_request_active();
                    }
                }
            );

            // Append sung WAV line and terminate any active Rechat chain after the performance.
            self::terminateRechatChain($turn->db, $event);
            $buffered = \Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_LINES');
            $buffered = is_array($buffered) ? $buffered : [];
            $buffered[] = [
                'schema' => 'synth.response.line.v1',
                'action' => 'say',
                'speaker' => $performerName,
                'text' => $song['lyrics'],
                'subtitle' => $song['lyrics'],
                'speech_role' => 'npc',
                'metadata' => [
                    'music_song' => true,
                    'prebuilt_speech' => $speech,
                ],
            ];
            \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', $buffered);
            $talkedSoFar[] = $song['lyrics'];
        } catch (Throwable $failure) {
            if (class_exists('SYNTHProtocolCancelled') && $failure instanceof \SYNTHProtocolCancelled) {
                throw $failure;
            }
            // Never log provider bodies, credentials, or lyrics.
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'Music', "Song request {$requestId} failed (" . $failure::class . ').');
            self::markBufferedIntroLines(false);
            if (function_exists('synth_buffer_speech_response_line')) {
                \synth_buffer_speech_response_line(
                    $performerName,
                    self::APOLOGY_LINE,
                    '',
                    (string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''),
                    '',
                    '',
                    1.0
                );
                $talkedSoFar[] = self::APOLOGY_LINE;
            }
        }
    }

    /**
     * Idle ('bored') DB-backed local reprise hook, called strictly AFTER DialogueManager\SongLibrary::ambient().
     * Never triggers a new generation job; claims the performer's most recent cached song once after cooldown.
     */
    public static function boredReprise(object $db, array $event): bool
    {
        if (($event['type'] ?? '') !== 'trigger' || ($event['payload']['kind'] ?? '') !== 'bored'
            || ($event['protocol_version'] ?? null) !== 2
            || !self::eventHasCapability($event)
            || !in_array('dialogue.audio', $event['capabilities'] ?? [], true)) {
            return false;
        }
        $role = self::eventPerformerRole($event);
        if ($role === null) {
            return false;
        }

        try {
            $config = ConfigManager::shared();
            if (!(bool) $config->effective('MUSIC_AUTONOMOUS') || !(bool) $config->effective('MUSIC_CACHE')
                || !self::hasMusicConnector($config)) {
                return false;
            }

            $pair = function_exists('synth_ambient_npc_projection') ? \synth_ambient_npc_projection($event) : null;
            if (!is_array($pair) || empty($pair['speaker'])) {
                return false;
            }
            $speaker = $pair['speaker'];
            $playthrough = (string) ($speaker['playthrough_id'] ?? $event['playthrough_id'] ?? '');
            $npcId = (int) ($pair['npc_id'] ?? $pair['actor_identity_id'] ?? 0);
            if ($playthrough === '' || $npcId <= 0) {
                return false;
            }

            $npcData = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
            [$profileSettings, $npcSettings, $identity, $profile] = self::extractNpcContext($event, is_array($npcData) ? $npcData : null);
            if (!self::allowed($config, $role, $profileSettings, $npcSettings, $identity !== [] ? $identity : $speaker, $profile)) {
                return false;
            }

            $probe = SongPerformance::reprise($config, $playthrough, $npcId, null, null, null, $npcSettings);
            if ($probe === null) {
                return false;
            }
            $claimed = SongPerformance::reprise($config, $playthrough, $npcId, $probe['hash'], null, null, $npcSettings);
            if ($claimed === null || !is_string($claimed['audio_path'])) {
                return false;
            }
            $wavBytes = file_get_contents($claimed['audio_path']);
            if (!is_string($wavBytes) || $wavBytes === '') {
                return false;
            }

            $lineId = ((string) ($event['request_id'] ?? 'reprise')) . ':' . self::REPRISE_SUFFIX;
            $serverRoot = rtrim((string) (\Synth\Bootstrap::config('ENGINE_PATH') ?? dirname(__DIR__, 2)), '/\\');
            $speech = SongRepertoire::publishToMediaStore(
                $serverRoot,
                $db,
                $wavBytes,
                $lineId,
                static function (): void {
                    if (function_exists('synth_protocol_assert_request_active')) {
                        \synth_protocol_assert_request_active();
                    }
                }
            );

            \synth_protocol_assert_request_active();
            \synth_protocol_ensure_response_started();
            \synth_protocol_write_response_line('dialogue', [
                'speaker' => $speaker,
                'text' => $claimed['lyrics'],
                'music_song' => true,
                'speech' => $speech,
            ], self::REPRISE_SUFFIX, ['speech_role' => 'npc']);

            return true;
        } catch (Throwable) {
            // Never suppress normal idle dialogue when a local reprise is unavailable.
            return false;
        }
    }

    private static function markBufferedIntroLines(bool $flag): void
    {
        $buffered = \Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_LINES');
        if (!is_array($buffered)) {
            return;
        }
        foreach ($buffered as &$line) {
            if (!is_array($line) || strtolower(trim((string) ($line['action'] ?? ''))) !== 'say') {
                continue;
            }
            if (!isset($line['metadata']) || !is_array($line['metadata'])) {
                $line['metadata'] = [];
            }
            if ($flag) {
                $line['metadata']['music_song_intro'] = true;
            } else {
                unset($line['metadata']['music_song_intro']);
            }
        }
        unset($line);
        \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', $buffered);
    }

    /** Mark any active Rechat chain terminal after a performed song so follow-up rounds do not run. */
    private static function terminateRechatChain(object $db, array $event): void
    {
        if (!function_exists('synth_protocol_owns_rechat') || !\synth_protocol_owns_rechat($event)) {
            return;
        }
        if (empty(\Synth\Bootstrap::claimedRequest()) || !method_exists($db, 'withNativeRequestLock')) {
            return;
        }
        $requestId = (string) ($event['request_id'] ?? '');
        if ($requestId === '') {
            return;
        }
        try {
            $db->withNativeRequestLock(static function ($connection, array $owner) use ($event, $requestId): void {
                if ($owner !== $event) {
                    return;
                }
                $chains = \Synth\Core\DbManager\Dao\RechatChainDao::current()->forRoot((string) ($event['session_id'] ?? ''), $requestId);
                if (!is_array($chains) || count($chains) !== 1) {
                    return;
                }
                $chain = $chains[0];
                if (($chain['terminal_reason'] ?? null) === null && isset($chain['id'])) {
                    \Synth\Core\DbManager\Dao\RechatChainDao::current()->setTerminal($chain['id'], 'budget_exhausted');
                }
            });
        } catch (Throwable) {
            // Admission also refuses continuing off any music_song parent line as defense-in-depth.
        }
    }

    /**
     * Extract profile/NPC settings, actor identity, and biography fields for Option B MusicianResolver.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed>|null $npcData
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    private static function extractNpcContext(array $event, ?array $npcData): array
    {
        $profileRow = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA');
        $profileSettings = null;
        if (is_array($profileRow)) {
            $rawProfileMeta = $profileRow['metadata'] ?? null;
            if (is_string($rawProfileMeta) && $rawProfileMeta !== '') {
                $decoded = json_decode($rawProfileMeta, true);
                $rawProfileMeta = is_array($decoded) ? $decoded : null;
            }
            if (is_array($rawProfileMeta)) {
                $profileSettings = $rawProfileMeta;
            }
        }
        $npcSettings = null;
        $profile = [];
        if (is_array($npcData)) {
            $meta = $npcData['metadata'] ?? null;
            if (is_string($meta) && $meta !== '') {
                $decoded = json_decode($meta, true);
                $meta = is_array($decoded) ? $decoded : null;
            }
            if (is_array($meta)) {
                $npcSettings = $meta;
            }
            $profile = $npcData;
            if (is_array($npcSettings)) {
                $profile['metadata'] = $npcSettings;
            }
        }
        $target = \Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY');
        $identity = is_array($target) ? $target : (is_array($event['payload']['target'] ?? null) ? $event['payload']['target'] : []);

        return [$profileSettings, $npcSettings, $identity, $profile];
    }
}
