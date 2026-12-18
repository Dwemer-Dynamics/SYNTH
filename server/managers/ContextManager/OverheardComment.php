<?php

/**
 * Binds a v2 overheard_reaction trigger to the two NPC lines a follower just overheard.
 *
 * The trigger names one stored first-observed dialogue line (Native/observed_dialogue.php) of this session and
 * generation. Its partner is the newest earlier stored line within PAIR_MS by another speaker: both scene lines of the
 * same witness cell, or both misc lines. Both lines are at most FRESH_MS old, and this is the first trigger that
 * claims the line. Only followers who witnessed both lines and spoke neither may answer. The fact is built from the
 * stored rows only: the client sends nothing but the line's ID.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use RuntimeException;
use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Core\DbManager\Dao\ProtocolEventDao;

final class OverheardComment
{
    public const FRESH_MS = 45000;
    public const PAIR_MS = 20000;
    // Characters kept of each heard line.
    private const LINE_LENGTH = 160;

    /**
     * The bound comment with the actor keys that may say it, or null when the line is unknown, stale, unpaired, heard
     * by no follower of both lines, or already claimed.
     *
     * @param object $db The request's database connection.
     * @param array<string, mixed> $event The admitted overheard_reaction trigger.
     * @param array<string, mixed> $context synth_protocol_current_context() for it.
     * @return array{event_id: string, kind: string, text: string, hearers: list<string>}|null
     * @throws RuntimeException When a read failed.
     */
    public static function bind($db, array $event, array $context): ?array
    {
        $eventId = (string) $event['payload']['event_id'];
        $playthrough = (string) $context['player']['playthrough_id'];
        $rows = HistoryEventDao::current($db)->recentObservedDialogues((string) $event['session_id'], (int) $event['generation'],
            $playthrough, intdiv(self::FRESH_MS, 1000));
        if ($rows === false) {
            throw new RuntimeException('overheard_reaction_history_read_failed');
        }
        $lines = [];
        foreach ($rows as $row) {
            $binding = json_decode((string) $row['observation'], true);
            $input = is_array($binding) ? ($binding['input'] ?? null) : null;
            if (!is_array($input) || !is_int($binding['capture_age_ms'] ?? null)) {
                continue;
            }
            $age = $binding['capture_age_ms'] + (float) $row['elapsed_ms'];
            if ($age <= self::FRESH_MS) {
                $lines[] = ['input' => $input, 'age' => $age];
            }
        }
        $heard = null;
        foreach ($lines as $line) {
            if (($line['input']['observation_id'] ?? null) === $eventId) {
                $heard = $line;
                break;
            }
        }
        if ($heard === null) {
            return null;
        }
        $partner = null;
        foreach ($lines as $line) {
            if ($line['age'] >= $heard['age'] && $line['age'] - $heard['age'] <= self::PAIR_MS
                && ($line['input']['observation_id'] ?? null) !== $eventId && self::pairs($line['input'], $heard['input'])) {
                $partner = $line['input'];
                break;
            }
        }
        if ($partner === null) {
            return null;
        }
        $speakers = [self::key($partner['speaker']), self::key($heard['input']['speaker'])];
        $hearers = array_values(array_diff(array_intersect(self::witnesses($partner), self::witnesses($heard['input'])), $speakers));
        if ($hearers === []) {
            return null;
        }
        $first = ProtocolEventDao::current($db)->firstReactionRequestId((string) $event['session_id'], (int) $event['generation'], $eventId, $playthrough);
        if ($first === false) {
            throw new RuntimeException('overheard_reaction_claim_read_failed');
        }
        if ($first !== $event['request_id']) {
            return null;
        }

        $text = EventCommentCatalog::fact(EventCommentCatalog::OVERHEARD,
            ['first' => $partner['speaker']['display_name'], 'second' => $heard['input']['speaker']['display_name']])
            . ' "' . self::heardLine($partner['text']) . '" / "' . self::heardLine($heard['input']['text']) . '"';

        return ['event_id' => $eventId, 'kind' => EventCommentCatalog::OVERHEARD, 'text' => $text, 'hearers' => $hearers];
    }

    /** Whether the context's target, the NPC who would speak, is a follower who heard both lines and spoke neither. */
    public static function canSpeak(array $comment, array $context): bool
    {
        $target = is_array($context['target'] ?? null) ? EventCommentSpeaker::key($context['target']) : null;
        if ($target === null || !in_array($target, $comment['hearers'], true)) {
            return false;
        }
        foreach ($context['payload']['actor_states'] ?? [] as $state) {
            if (is_array($state['actor'] ?? null) && EventCommentSpeaker::key($state['actor']) === $target) {
                return ($state['teammate'] ?? false) === true;
            }
        }
        return false;
    }

    /**
     * The prompt entry of a bound overheard comment. $allowed is the chance roll's result (EventCommentChance::allows).
     *
     * @param array{text: string} $comment
     * @return array{cue: list<string>, player_request: list<string>, extra: array<string, bool>}
     */
    public static function prompt(array $comment, string $template, bool $allowed): array
    {
        return [
            'cue' => ['Make one brief in-character remark about what you just overheard: ' . $comment['text']
                . ' Do not claim you took part in their conversation. Do not invent anything else they said.'
                . ' Do not ask a follow-up question, continue the conversation, or request an action. Output spoken dialogue only. '
                . $template],
            'player_request' => [$comment['text']],
            'extra' => $allowed ? [] : ['dontuse' => true],
        ];
    }

    // Two stored lines form one conversation: scene lines in the same witness cell, or two misc lines, by different speakers.
    private static function pairs(array $earlier, array $later): bool
    {
        $kind = $later['topic_kind'] ?? null;
        if (($earlier['topic_kind'] ?? null) !== $kind || !in_array($kind, ['scene', 'misc'], true)
            || self::key($earlier['speaker']) === self::key($later['speaker'])) {
            return false;
        }
        return $kind === 'misc' || self::scene($earlier) === self::scene($later);
    }

    /** @return list<string> The actor keys of one stored line's witnesses (never its speaker). */
    private static function witnesses(array $input): array
    {
        return array_values(array_filter(array_map(static fn (mixed $actor): ?string => is_array($actor) ? self::key($actor) : null,
            $input['witnesses']['actors'] ?? [])));
    }

    // The witness cell and worldspace of one stored line, as one comparable string.
    private static function scene(array $input): string
    {
        $reference = static fn (mixed $form): string => is_array($form)
            ? strtoupper((string) ($form['form_id'] ?? '')) . '|' . strtolower((string) ($form['origin_plugin'] ?? '')) : '';
        return $reference($input['witnesses']['scene']['cell'] ?? null) . '@' . $reference($input['witnesses']['scene']['worldspace'] ?? null);
    }

    private static function key(mixed $actor): string
    {
        return is_array($actor) ? (string) EventCommentSpeaker::key($actor) : '';
    }

    // One heard line as quoted text: control characters and braces become spaces, cut to LINE_LENGTH characters.
    private static function heardLine(mixed $text): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F{}]+/u', ' ', (string) $text)), 0, self::LINE_LENGTH);
    }
}
