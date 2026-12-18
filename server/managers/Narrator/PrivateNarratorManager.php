<?php

namespace Synth\Managers\Narrator;

use Synth\Core\LlmDriver;
use Synth\Core\NarratorOutput;
use Synth\Core\NarratorRejected;
use Synth\Core\DbManager\Dao\PrivateNarratorDao;
use Synth\Drivers\Tts\TtsWrapper;

require_once dirname(__DIR__, 2).'/core/contracts/narrator.php';
require_once dirname(__DIR__, 2).'/core/dbmanager/dao/PrivateNarratorDao.php';

// One private narrator request: a state/select/cancel command, a typed, push-to-talk or scene turn, or the receipt
// of a reply. Narrator content is kept in its own tables and never becomes NPC dialogue, history, diary or memory.
// Provider and speech calls run outside every database transaction; the player's input is committed first.
final class PrivateNarratorManager
{
    public const STATE_TRANSCRIPT = 24;
    public const PROMPT_HISTORY = 12;
    public const MAX_REPLY_CHARS = 1000;
    public const MAX_OUTPUT_BYTES = 8192;
    private const RECEIPT_STATES = ['audio_completed' => 'spoken', 'interrupted' => 'interrupted', 'failed' => 'failed'];
    private const SCENE_FACTS = ['location', 'cell', 'worldspace', 'weather', 'interior'];

    /** @var list<string>|null the trigger kinds the settings switch on, when the client negotiated narrator.triggers.v1 */
    private ?array $triggers = null;
    /** @var array<string, mixed> NarratorSettings::read() for this request */
    private array $settings = [];
    // The client negotiated narrator.offers.v1, so its states carry the playthrough's pending Narration page update.
    private bool $offers = false;
    private bool $conversation = false;

    /**
     * @param \Closure(array):string $transcribe uploaded push-to-talk media to text through the configured STT
     * @param \Closure():array $context the request's claimed context snapshot (synth_protocol_original_context shape)
     */
    public function __construct(private PrivateNarratorDao $narrators, private LlmDriver $llm,
        private TtsWrapper $speech, private NarratorOutput $output, private \Closure $transcribe,
        private \Closure $context, private ?\Closure $legacy = null) {}

    public function handle(array $event): void
    {
        try {
            $this->conversation = in_array(PrivateNarratorProtocol::CONVERSATION_CAPABILITY, $event['capabilities'] ?? [], true);
            $this->offers = in_array(PrivateNarratorProtocol::OFFERS_CAPABILITY, $event['capabilities'] ?? [], true);
            if (in_array(PrivateNarratorProtocol::TRIGGER_CAPABILITY, $event['capabilities'] ?? [], true)) {
                $this->settings = NarratorSettings::read();
                $this->triggers = PrivateNarratorTriggers::enabled($this->settings,
                    in_array(PrivateNarratorProtocol::SMART_WAIT_CAPABILITY, $event['capabilities'] ?? [], true));
            }
            match ($event['type']) {
                'narrator_command' => $this->command($event['payload']),
                'narrator_turn' => $this->turn($event),
                'narrator_receipt' => $this->receipt($event['payload']),
            };
        } catch (NarratorRejected $rejected) {
            $this->output->terminal($rejected->getMessage());
        }
    }

    private function command(array $payload): void
    {
        // Talking objects (docs/TALKING-OBJECTS.md) have no storage yet; they are validated at ingress and refused here.
        if ($payload['action'] === 'bind_object' || ($payload['action'] === 'transcript' && array_key_exists('definition_id', $payload))) {
            throw new NarratorRejected('narrator_object_unavailable');
        }
        $stateId = match ($payload['action']) {
            'select' => $this->narrators->select($payload['definition_id']),
            'retire' => $this->narrators->retireFromSave($payload['definition_id']),
            'accept_offer' => $this->narrators->answerOffer($payload['offer_id'], true, $this->conversation),
            'decline_offer' => $this->narrators->answerOffer($payload['offer_id'], false, $this->conversation),
            'cancel' => $this->narrators->cancelLane(),
            default => $this->lane()['state_id'],
        };
        $this->emitState($stateId, $payload['cursor'] ?? null);
        $this->output->complete();
    }

    private function turn(array $event): void
    {
        $payload = $event['payload'];
        if (array_key_exists('object', $payload)) throw new NarratorRejected('narrator_object_unavailable');
        $lane = $this->lane();
        $state = $this->narrators->state($lane['state_id']);
        if (intval($lane['state_id'] ?? 0) !== $payload['state_id']) throw new NarratorRejected('narrator_state_changed');
        if ($state['selected'] === null) throw new NarratorRejected('narrator_not_selected');
        $speaker = $payload['definition_id'];
        $joining = $payload['kind'] === 'guest';
        if (!$joining && $state['selected'] !== $speaker) throw new NarratorRejected('narrator_selection_changed');
        $prefs = $this->conversation && count($state['applied']) > 1 && in_array($payload['kind'], ['typed', 'voice', 'guest'], true)
            ? $this->narrators->conversation($lane['playthrough_id'], $state) : null;
        if ($joining && !in_array($speaker, $prefs['included'] ?? [], true)) throw new NarratorRejected('narrator_invitation_stale');
        $revision = $this->narrators->revision($state['applied'][$speaker]);
        if ($revision === null) throw new NarratorRejected('narrator_definition_unknown');
        $source = $this->narrators->profile($revision['profile_id'] === null ? null : intval($revision['profile_id']));
        if ($source === null || !$this->llm->supports($source['connector'])) throw new NarratorRejected('narrator_provider_unsupported');
        $name = trim($revision['name']);
        $speech = $this->speech->settings(['npc_name' => $name, 'voiceid' => trim($revision['voice'])], $source['profile']);
        if ($speech === null) throw new NarratorRejected('narrator_speech_unavailable');
        $context = ($this->context)();
        $player = trim(strval($context['player']['display_name'] ?? '')) ?: 'Player';
        // Push-to-talk carries no scene facts. Typed turns add the copied facts that exist; scene commentary needs them.
        $scene = $joining || $payload['kind'] === 'voice' ? [] : self::sceneFacts($context);
        if ($payload['kind'] === 'scene' && $scene === []) throw new NarratorRejected('narrator_scene_unavailable');
        // An automatic cue is admitted (switch, chance, cooldown) before anything is recorded; a refusal is silent.
        $cue = null;
        if ($payload['kind'] === 'trigger') {
            $skipped = PrivateNarratorTriggers::admit($this->narrators, $payload['trigger']['kind'], $this->settings);
            if ($skipped !== null) {
                $this->output->emit('status', 'status', ['code' => 'narrator_trigger_skipped', 'detail' => $skipped]);
                $this->output->complete();
                return;
            }
            $cue = $this->legacy(fn(): array => PrivateNarratorTriggers::cue($payload['trigger'], $context));
        }
        $text = match ($payload['kind']) {
            'typed' => trim($payload['text']),
            'voice' => $this->transcribe($payload['media']),
            'scene' => 'Comment on the current scene.',
            'trigger' => $cue['label'],
            'guest' => '',
        };
        $this->output->assertActive();
        $guests = [];
        $invite = null;
        if ($joining) {
            $stateId = $state['state_id'];
            $invite = $this->narrators->claimGuest($state, $revision, $prefs);
            $guests = array_slice($invite['guests'], 1);
        } else {
            $stateId = $this->narrators->recordInput($payload['state_id'], $speaker, intval($revision['revision_id']),
                $payload['kind'], mb_substr($player, 0, 64), mb_substr($text, 0, 4096), intval($revision['edit_generation']), $prefs);
            if ($prefs && random_int(1, 100) <= $prefs['chance']) {
                $guests = $prefs['included'];
                shuffle($guests);
                $guests = array_slice($guests, 0, $prefs['limit']);
            }
        }
        $this->emitState($stateId);
        try {
            // Share only opted-in speakers on this branch. Keep one prompt budget across all speakers.
            if ($prefs) {
                $members = [$state['selected'], ...$prefs['included']];
                $history = array_filter($this->narrators->transcript($state['transcript_head'], self::PROMPT_HISTORY),
                    static fn(array $line): bool => in_array($line['definition_id'], $members, true));
                foreach ($history as $key => $line) {
                    if ($line['role'] === 'narrator' && $line['definition_id'] !== $speaker) {
                        $history[$key]['role'] = 'other';
                        $history[$key]['text'] = $line['speaker_name'].': '.$line['text'];
                    }
                }
            } else {
                $history = $this->narrators->transcript($state['persona_heads'][$speaker] ?? null, self::PROMPT_HISTORY, $speaker);
            }
            $messages = $this->messages($revision, $player, $scene, $history, $text, $payload['kind'],
                strval($speech['LLM_LANG'] ?? ''), $cue);
            if ($prefs && !$this->narrators->canSendHistory($prefs, $invite)) {
                $this->narrators->failPending();
                throw new \SYNTHProtocolCancelled('narrator_invitation_stale');
            }
            $reply = $this->generate($source['connector'], $messages);
            $this->output->assertActive();
            $lineId = $event['request_id'].':narrator';
            $voiced = $this->speech->synthesize($name, $lineId, $reply, $speech, ['request_id' => $event['request_id'],
                'turn_id' => $event['turn_id'], 'utterance_id' => $lineId, 'generation' => $event['generation']]);
            $this->output->assertActive();
            $this->narrators->recordGenerated($reply, $guests ? ['guests' => $guests, 'revision' => $prefs['revision'],
                'origin' => $invite['origin'] ?? $event['request_id']] : null);
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable $error) {
            $this->narrators->failPending();
            $code = in_array($error->getMessage(), ['provider_output_oversized', 'provider_empty', 'speech_unavailable',
                'provider_stream_incomplete', 'provider_stream_malformed'], true) ? $error->getMessage() : 'provider_failed';
            $this->output->fail('narrator_failed', $code);
            return;
        }
        $this->output->emit('narrator_reply', 'narrator', ['narrator' => ['definition_id' => $speaker,
            'revision_id' => intval($revision['revision_id']), 'display_name' => $name],
            'parent_state_id' => $stateId, 'text' => $reply, 'speech' => $voiced]);
        // Only the player's own words can ask for a game action; scene, cue and object turns never offer one.
        if (in_array($payload['kind'], ['typed', 'voice'], true) && !array_key_exists('object', $payload))
            $this->offerAction($event, $context, $player, $text, $reply, $source['connector']);
        $this->output->complete();
    }

    // After the reply, one closed choice may add a player-confirmed action line (PrivateNarratorActions). Any failure
    // leaves the heard reply alone and offers nothing.
    private function offerAction(array $event, array $context, string $player, string $said, string $reply, array $connector): void
    {
        try {
            $offered = $this->legacy(fn(): array => PrivateNarratorActions::offered($event));
            if ($offered === [] || !is_array($context['player'] ?? null)) return;
            $choice = PrivateNarratorActions::parseChoice($this->generate($connector,
                PrivateNarratorActions::choiceMessages($offered, $player, $said, $reply)), $offered);
            if ($choice === null) return;
            $arguments = $this->legacy(fn(): ?array => PrivateNarratorActions::arguments($choice, $player));
            if ($arguments === null) return;
            $action = PrivateNarratorActions::wire($event, $context['player'], $choice['code'], $arguments, 1);
            $ticks = $context['payload']['world']['game_time_ticks'] ?? 0;
            $this->output->assertActive();
            $this->narrators->recordActionIntent($action + ['server_code' => $choice['code']], is_int($ticks) ? $ticks : 0);
            $this->output->emit('action', 'action:1', ['action' => $action]);
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'PrivateNarrator', 'No narrator action was offered ('.$error::class.').');
        }
    }

    // Runs $work inside the legacy adapter scope (database and settings globals) when the route provides one.
    private function legacy(\Closure $work): mixed
    {
        return $this->legacy === null ? $work() : ($this->legacy)($work);
    }

    private function receipt(array $payload): void
    {
        $receipt = $this->narrators->recordReceipt($payload, self::RECEIPT_STATES[$payload['outcome']]);
        [$stored, $stateId] = $receipt;
        if ($stored === 'cancelled') throw new NarratorRejected('narrator_reply_stale');
        $this->output->emit('status', 'status', ['code' => 'narrator_receipt_accepted', 'detail' => $stored]);
        $this->emitState($stateId, null, $this->conversation ? ($receipt[2] ?? null) : null);
        $this->output->complete();
    }

    private function lane(): array
    {
        $lane = $this->narrators->lane();
        if ($lane === null) throw new NarratorRejected('narrator_state_unavailable');
        return $lane;
    }

    private function transcribe(array $media): string
    {
        try { $text = trim(($this->transcribe)($media)); }
        catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\SYNTHSpeechNotRecognized) { throw new NarratorRejected('speech_not_recognized'); }
        catch (\Throwable) { throw new NarratorRejected('stt_failed'); }
        if ($text === '') throw new NarratorRejected('speech_not_recognized');
        return $text;
    }

    // One bounded reply line; over-limit output stops consumption and fails the reply, nothing is truncated.
    private function generate(array $connector, array $messages): string
    {
        $buffer = '';
        $this->llm->stream($connector, $messages, function (string $delta) use (&$buffer): void {
            $this->output->assertActive();
            $buffer .= $delta;
            if (strlen($buffer) > self::MAX_OUTPUT_BYTES) throw new \LengthException('provider_output_oversized');
        });
        $reply = trim(preg_replace('/\s+/u', ' ', $buffer) ?? '');
        if ($reply === '') throw new \RuntimeException('provider_empty');
        if (mb_strlen($reply) > self::MAX_REPLY_CHARS) throw new \LengthException('provider_output_oversized');
        return $reply;
    }

    /** @param array{label: string, request: string, facts: string}|null $cue an admitted automatic line */
    private function messages(array $revision, string $player, array $scene, array $history, string $text, string $kind, string $language,
        ?array $cue = null): array
    {
        $name = trim($revision['name']);
        $system = "You are {$name}, a private narrator in Fallout 4 who speaks only to {$player}. Nobody in the world can hear"
            ." you, and nothing you say reaches any character. Reply in your own voice with spoken words only, in at most"
            ." four sentences, without markup, stage directions or invented events.";
        if ($language !== '') $system .= "\nReply in the configured language: ".mb_substr($language, 0, 64).'.';
        foreach (['personality' => 'Personality', 'background' => 'Background', 'style' => 'Speaking style'] as $field => $label) {
            $value = trim(strval($revision[$field] ?? ''));
            if ($value !== '') $system .= "\n{$label}: ".$value;
        }
        $background = $this->narrators->playerBackground();
        if ($background !== '') $system .= "\nAbout {$player}: ".mb_substr($background, 0, 4000);
        if ($scene !== []) $system .= "\nCurrent scene: ".json_encode($scene, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($cue !== null && $cue['facts'] !== '') $system .= "\n".$cue['facts'];
        $messages = [['role' => 'system', 'content' => $system]];
        foreach ($history as $entry) $messages[] = ['role' => $entry['role'] === 'narrator' ? 'assistant' : 'user',
            'content' => mb_substr(strval($entry['text']), 0, 1000)];
        $messages[] = ['role' => 'user', 'content' => match ($kind) {
            'scene' => 'Comment privately on the current scene described above.',
            'trigger' => $cue['request'],
            'guest' => 'Join this private conversation as yourself. React briefly to the last speaker. Do not speak for anyone else.',
            default => $text,
        }];
        return $messages;
    }

    // Only facts the client copied into the claimed snapshot; never a guessed actor or target.
    private static function sceneFacts(?array $context): array
    {
        $world = is_array($context['payload']['world'] ?? null) ? $context['payload']['world'] : [];
        $facts = [];
        foreach (self::SCENE_FACTS as $key) {
            $value = $world[$key] ?? null;
            if (is_bool($value)) $facts[$key] = $value;
            elseif (is_string($value) && trim($value) !== '') $facts[$key] = mb_substr(trim($value), 0, 255);
        }
        return isset($facts['location']) || isset($facts['cell']) ? $facts : [];
    }

    private function emitState(?int $stateId, ?string $cursor = null, ?string $guest = null): void
    {
        $state = $this->narrators->state($stateId);
        $reference = static fn($row) => ['definition_id' => $row['definition_id'],
            'revision_id' => intval($row['revision_id']), 'display_name' => mb_substr(trim($row['name']), 0, 64)];
        $definitions = [];
        foreach ($state['applied'] as $revisionId) $definitions[] = $reference($this->narrators->revision($revisionId));
        [$entries, $nextCursor] = $this->narrators->transcriptPage($state, $cursor);
        $payload = ['state_id' => $state['state_id'], 'definitions' => $definitions,
            'available' => array_map($reference, $this->narrators->library()), 'transcript' => array_map(
            static fn($entry) => ['role' => $entry['role'], 'display_name' => mb_substr(trim($entry['speaker_name']), 0, 64),
                'text' => mb_substr(strval($entry['text']), 0, 4096)],
            $entries)];
        if ($guest !== null) $payload['guest_id'] = $guest;
        if ($nextCursor !== null) $payload['next_cursor'] = $nextCursor;
        if ($this->triggers !== null) $payload['triggers'] = $this->triggers;
        if ($this->offers && ($offer = $this->narrators->pendingOffer($stateId, $this->conversation)) !== null) {
            $payload['offer'] = ['offer_id' => intval($offer['offer_id']), 'definition_id' => $offer['definition_id'],
                'revision_id' => intval($offer['revision_id']), 'display_name' => mb_substr(trim($offer['name']), 0, 64)];
            if ($offer['switch_selection'] === 't') $payload['offer']['switch_selection'] = true;
        }
        if ($state['selected'] !== null) {
            $revision = $this->narrators->revision($state['applied'][$state['selected']]);
            $payload['selected'] = ['definition_id' => $state['selected'], 'revision_id' => intval($revision['revision_id']),
                'display_name' => mb_substr(trim($revision['name']), 0, 64)];
        }
        $this->output->emit('narrator_state', 'state', $payload);
    }
}
