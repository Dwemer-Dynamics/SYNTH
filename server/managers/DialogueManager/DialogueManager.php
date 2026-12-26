<?php

namespace Synth\Managers\DialogueManager;

use Synth\Core\AdmittedTurn;
use Synth\Core\LlmDriver;
use Synth\Core\TurnOutput;
use Synth\Core\TurnRejected;
use Synth\Core\DbManager\Dao\UtteranceDao;
use Synth\Managers\CharacterManager\CharacterManager;
use Synth\Managers\ContextManager\ContextManager;
use Synth\Managers\ContextManager\SceneNote;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;
use Synth\Managers\PromptManager\PromptManager;
use Synth\Managers\SessionManager\SessionManager;
use Synth\Managers\SpeechManager\SpeechManager;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager;
use Synth\Drivers\Llm\FirstTextDeadline;

require_once dirname(__DIR__, 2).'/core/contracts/dialogue.php';
require_once dirname(__DIR__, 2).'/core/entities/dialogue.php';
require_once dirname(__DIR__, 2).'/core/dbmanager/dao/UtteranceDao.php';
require_once dirname(__DIR__, 2).'/lib/legacy_logger.php';
require_once dirname(__DIR__).'/ExtensionManager/ExtensionManager.php';

// One explicit conversation turn: sequential admission, context, prompt, provider stream, utterance
// records, speech and completion. Once admitted there is no legacy fallback; failures are terminal.
// Delivery receipts for the emitted lines are recorded by ReceiptManager.
final class DialogueManager
{
    public const MAX_LINES = 12;
    public const MAX_OUTPUT_BYTES = 16384;
    public const MAX_LINE_CHARS = 1000;
    // Specific terminal details; anything else is reported as provider_failed.
    private const FAILURES = ['provider_unsupported', 'provider_stream_incomplete', 'provider_stream_malformed',
        'provider_output_oversized', 'provider_output_too_many_lines', 'provider_line_oversized'];

    public function __construct(private SessionManager $sessions, private CharacterManager $characters,
        private ContextManager $context, private PromptManager $prompts, private LlmDriver $llm,
        private SpeechManager $speech, private UtteranceDao $utterances, private TurnOutput $output, private SongLibrary $songs,
        private ?WorldKnowledgeManager $knowledge = null, private ?\Closure $legacy = null) {}

    // Scene notes, line routing and extension stores use the shared session. Scope it to each call,
    // leaving provider streaming and reply ownership on the native request.
    private function withSession(callable $call): mixed
    {
        return $this->legacy === null ? $call() : ($this->legacy)($call);
    }

    public function converse(array $event, ?\SYNTHClaimedRequest $owner = null): void
    {
        $timing = new DialogueStageTiming();
        try {
            try {
                if (SongLibrary::requested($event)) {
                    $this->performSong($event, $timing);
                    return;
                }
                $turn = $this->admit($event);
            } catch (TurnRejected $rejected) {
                $timing->mark('rejected');
                \Logger::warn('[native-turn] Conversation turn rejected: ' . $rejected->getMessage());
                $this->output->reject($rejected->getMessage());
                return;
            }
            $offer = $owner ? \Synth\Managers\CharacterManager\FillerMedia::offer($owner, $turn) : null;
            try { $this->run($turn, $timing); }
            finally { $offer?->close(); }
        } catch (\SYNTHProtocolCancelled $error) {
            $timing->mark('cancelled');
            throw $error;
        } finally {
            $timing->emit(is_string($event['request_id'] ?? null) ? $event['request_id'] : '');
        }
    }

    // Keep the original typed choice outside model, filler and text rewriting paths.
    private function performSong(array $event, DialogueStageTiming $timing): void
    {
        $this->output->assertActive();
        $request = $this->sessions->admit($event);
        $character = $this->characters->resolve($request);
        $suffix = $this->output->allocateLine();
        $lineId = $request->lineId($suffix);
        if (!\synth_protocol_valid_id($lineId)) throw new TurnRejected('song_request_invalid');
        $this->output->assertActive();
        [$name, $wav] = $this->songs->select($request, $character, $this->output);
        try {
            $speech = $wav === null ? null : $this->songs->speech($wav, $lineId, $this->output);
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable) {
            throw new TurnRejected('song_media_unavailable');
        }

        // A fallback caption names the selection without claiming that anyone heard it.
        $text = $wav === null ? $name : '[Song request: '.$name.']';
        $this->output->assertActive();
        $this->utterances->recordInput($request, $request->playerName().': '.($wav === null ? '/song' : $request->text())
            .' (Talking to '.$character->displayName().')');
        $this->utterances->recordLine($request, $character, $lineId, $text);
        $this->output->assertActive();
        $this->output->dialogue($suffix, $lineId, ['speaker' => $character->identity,
            'native_turn' => true, 'text' => $text] + ($speech === null ? [] : ['speech' => $speech]));
        $this->output->assertActive();
        $state = $this->output->complete();
        if ($state !== null) $timing->terminal($state);
    }

    // The first unmet requirement is the reported reason.
    public function admit(array $event): AdmittedTurn
    {
        $request = $this->sessions->admit($event);
        $character = $this->characters->resolve($request);
        if (!$this->llm->supports($character->connector)) throw new TurnRejected('llm_connector_unsupported');
        // Voice is optional: a profile without a portable TTS connector is admitted and answers as text.
        // Extension filter (API 1.1 dialogue.request.received): may rewrite the player's text; never throws.
        $received = $this->withSession(fn() => ExtensionManager::filterHook(Hooks::DIALOGUE_REQUEST_RECEIVED, ['request_id' => strval($request->event['request_id'] ?? ''),
            'character_key' => $character->key, 'npc_name' => $character->displayName(), 'player_name' => $request->playerName(),
            'text' => $request->text()]));
        if ($received['text'] !== $request->text()) {
            $changed = $request->event;
            $changed['payload']['text'] = $received['text'];
            $request = new \Synth\Core\TurnRequest($changed, $request->context);
        }
        return new AdmittedTurn($request, $character, $this->speech->settings(
            $character, $request->context['payload']['actor_states'] ?? []));
    }

    // Build the reply from the claimed snapshot and publish each accepted line once.
    public function run(AdmittedTurn $turn, ?DialogueStageTiming $timing = null): void
    {
        $timing ??= new DialogueStageTiming();
        $timing->mark('admitted');
        $request = $turn->request;
        $character = $turn->character;
        // Read prior history before this turn's own input row is inserted.
        try {
            $situation = $this->context->situation($request, $character);
            $history = $this->context->history($request, $character);
            $timing->mark('game_reads');
            // One locked quest read serves both the prompt block and World Knowledge participant access.
            $quest = $this->context->questKnowledge($request, $character);
            $timing->mark('quest_facts');
            // Deterministic lore selection; it degrades to no articles and never calls a provider.
            $knowledge = $this->knowledge?->context($request, $character, $history, $quest) ?? '';
            // Saved read only; an unavailable or disabled diary is simply absent.
            $latestDiary = $this->context->latestDiary($request, $character);
            $timing->mark('knowledge_read');
            $messages = $this->prompts->messages($character, $situation, $history,
                \Synth\Managers\ContextManager\PlayerMood::promptText($request->event, $request->text()),
                $this->context->skills($request, $character), $knowledge,
                $quest['reports'] || $quest['participant_background'] ? \synthQuestKnowledgePrompt($quest) : '', $latestDiary,
                implode("\n", array_filter([$this->context->noteKnowledge($request, $character), $this->context->recentReads($character)])),
                $this->withSession(fn() => SceneNote::promptSection($request->event, time())));
            // Extension hook (no-op without enabled extensions; never throws).
            $messages = $this->withSession(fn() => ExtensionManager::dialoguePrompt($messages, ['character_key' => $character->key,
                'npc_name' => $character->displayName(), 'player_name' => isset($situation['player']) ? $request->playerName() : '', 'world' => $situation['world'] ?? []]));
            $timing->mark('context_built');
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable) { $this->output->fail('provider_failed', 'history_unavailable'); return; }
        $this->utterances->recordInput($request, $request->playerName().': '.$request->text()
            .' (Talking to '.(\synth_control_everyone_input($request->event) ? 'everyone' : $character->displayName()).')');
        $buffer = ''; $count = 0; $total = 0; $voiceNoted = false; $spoken = []; $committed = false;
        if ($turn->speech === null) {
            \Logger::info('[native-turn] The speaking profile has no TTS connector; the reply is delivered as text only.');
            $voiceNoted = true;
        }
        // Over-limit output stops provider consumption and ends the turn as an error; nothing is truncated.
        $callId = $plan = null;
        $emit = function (string $text) use (&$callId, &$plan, $turn, $timing, &$count, &$voiceNoted, &$spoken, &$committed): void {
            $this->output->assertActive();
            // Extension filter (API 1.1 dialogue.reply.parsed): one parsed line; an empty text drops it. Never throws.
            $parsed = $this->withSession(fn() => ExtensionManager::filterHook(Hooks::DIALOGUE_REPLY_PARSED, ['request_id' => strval($turn->request->event['request_id'] ?? ''),
                'character_key' => $turn->character->key, 'npc_name' => $turn->character->displayName(), 'line_index' => $count, 'text' => $text]));
            $text = trim($parsed['text']);
            if ($text === '') return;
            if ($count >= self::MAX_LINES) throw new \LengthException('provider_output_too_many_lines');
            if (mb_strlen($text) > self::MAX_LINE_CHARS) throw new \LengthException('provider_line_oversized');
            $timing->mark('line1_chunked');
            // From here a line is recorded and sent, so the turn can no longer move to a backup connector.
            $committed = true;
            $suffix = $this->output->allocateLine();
            $lineId = $turn->request->lineId($suffix);
            $this->utterances->recordLine($turn->request, $turn->character, $lineId, $text, $callId, $plan);
            $timing->mark('line1_recorded');
            // A line whose speech cannot be queued is still delivered: no `speech` block means text only.
            $speech = $this->speech->speak($turn->character, $turn->speech, $lineId, $text);
            if ($count === 0 && $turn->speech !== null) {
                $timing->mark($speech === null ? 'line1_tts_failed' : 'line1_tts_queued');
            }
            if ($speech === null && !$voiceNoted) {
                \Logger::warn('[native-turn] Speech could not be queued (' . ($this->speech->lastFailure() ?? 'unknown') . '); the reply is delivered as text only.');
                $voiceNoted = true;
            }
            $this->output->assertActive();
            $payload = ['speaker' => $turn->character->identity, 'native_turn' => true, 'text' => $text];
            if ($speech !== null) $payload['speech'] = $speech;
            $this->withSession(fn() => $this->output->dialogue($suffix, $lineId, $payload));
            $timing->mark('line1_published');
            $count++;
            $spoken[] = $text;
        };
        // The profile's backup connectors (LLM_FALLBACK_ENABLED), then the Backup Chat Model, are tried in order, each once, only while no line has left
        // the server: after a provider failure or an empty reply. Over-limit output is the reply's fault and is not retried.
        // Each attempt starts from the same messages with an empty buffer and is its own request-log entry.
        $connectors = [$character->connector];
        foreach ($character->fallbackConnectors as $backup) if ($this->llm->supports($backup)) $connectors[] = $backup;
        $last = count($connectors) - 1;
        $backupAfter = $last > 0 ? BackupChat::afterSeconds() : 0;
        foreach ($connectors as $attempt => $connector) {
            if ($attempt > 0) \Logger::info("[native-turn] Trying backup dialogue connector {$attempt}; nothing was sent yet.");
            $buffer = ''; $total = 0;
            // Group the provider's opening once, even if an extension drops that line before publication.
            $firstLine = true;
            $firstText = FirstTextDeadline::arm($attempt < $last ? $backupAfter : 0);
            try {
                $timing->mark('llm_sent');
                $callId = null;
                $plan = $attempt === 0 && !$character->fallbackConnectors ? ($connector['preview_plan'] ?? null) : null;
                $onText = function (string $delta) use (&$buffer, &$total, &$firstLine, $emit, $timing, $firstText): void {
                    $this->output->assertActive();
                    $timing->mark('llm_first_update');
                    if ($delta !== '') {
                        $timing->mark('llm_first_text');
                        $firstText->release();
                    }
                    $total += strlen($delta);
                    if ($total > self::MAX_OUTPUT_BYTES) throw new \LengthException('provider_output_oversized');
                    $buffer .= $delta;
                    foreach (self::takeSentences($buffer, false, $firstLine) as $line) {
                        $firstLine = false;
                        $emit($line);
                    }
                    if (mb_strlen(trim($buffer)) > self::MAX_LINE_CHARS
                        && !ReplySentences::pendingBoundaryFits($buffer, self::MAX_LINE_CHARS)) {
                        throw new \LengthException('provider_line_oversized');
                    }
                };
                if ($plan !== null && $this->llm instanceof \Synth\Drivers\Llm\LlmWrapper) {
                    $this->llm->stream($connector, $messages, $onText, $callId);
                } else {
                    $this->llm->stream($connector, $messages, $onText);
                }
                $this->output->assertActive();
                $timing->mark('llm_done');
                foreach (self::takeSentences($buffer, true, $firstLine) as $line) $emit($line);
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                // Only transient provider failures may change models before output.
                if (!$committed && $attempt < $last && $error instanceof \RuntimeException
                    && in_array($error->getMessage(), [
                        'provider_failed', 'provider_stream_incomplete', 'provider_stream_malformed',
                    ], true)) continue;
                $this->output->fail('provider_failed', in_array($error->getMessage(), self::FAILURES, true)
                    ? $error->getMessage() : 'provider_failed');
                return;
            } finally {
                $firstText->release();
            }
            if ($count > 0) break;
        }
        if ($count === 0) { $this->output->fail('provider_empty', 'provider_empty'); return; }
        // Own completion: no legacy relationship/inline side effects run for this route.
        $this->output->assertActive();
        $state = $this->output->complete();
        if ($state !== null) $timing->terminal($state);
        if ($state !== 'complete') return;
        // Publish only after the claimed reply committed and its terminal line flushed.
        $this->withSession(fn() => ExtensionManager::publish(Hooks::DIALOGUE_REPLY_COMPLETED, ['request_id' => strval($request->event['request_id'] ?? ''),
            'character_key' => $character->key, 'npc_name' => $character->displayName(), 'player_name' => $request->playerName(),
            'lines' => $spoken, 'world' => $situation['world'] ?? []]));
    }

    // CHIM 4 ReplyChunker parity: 15-char min on line 1, 120-char min on later lines,
    // 200-char max with natural ,;:—– clause cutting at >= 30 chars. Always flush on $final.
    public static function takeSentences(string &$buffer, bool $final, bool $firstLine = true): array
    {
        $lines = [];
        $maxSentence = min(self::MAX_LINE_CHARS, ReplySentences::MAX_SENTENCE_CHARS);

        while (true) {
            $buffer = ltrim($buffer);
            if ($buffer === '') {
                break;
            }
            $firstBoundary = null;
            foreach (ReplySentences::boundaries($buffer, $final) as $pair) {
                $firstBoundary = $pair;
                break;
            }

            // Cut an oversized single sentence (>200 chars) at a natural clause mark (>=30 chars),
            // including mid-stream on Line 1 so long unpunctuated openings never stall or overflow.
            $candidate = $firstBoundary === null ? $buffer : substr($buffer, 0, $firstBoundary[0]);
            if (mb_strlen(trim($candidate), 'UTF-8') > $maxSentence) {
                $cut = ReplySentences::clauseCutPosition($candidate, $buffer, $maxSentence, ReplySentences::MIN_CUT_CHARS);
                if ($cut !== null) {
                    $piece = trim(substr($buffer, 0, $cut));
                    if ($piece !== '') {
                        $lines[] = $piece;
                        $firstLine = false;
                    }
                    $buffer = ltrim(substr($buffer, $cut));
                    continue;
                }
            }

            if ($firstBoundary === null) {
                break;
            }

            $minChars = $firstLine ? ReplySentences::FIRST_LINE_MIN_CHARS : ReplySentences::LATER_LINE_MIN_CHARS;
            $shortEnd = 0;
            $emitted = false;
            foreach (ReplySentences::boundaries($buffer, $final) as [$end, $next]) {
                $line = trim(substr($buffer, 0, $end));
                $lineLen = mb_strlen($line, 'UTF-8');
                // Joining another sentence must never turn two legal lines into an oversized one.
                if ($shortEnd > 0 && $lineLen > $maxSentence) {
                    $lines[] = trim(substr($buffer, 0, $shortEnd));
                    $buffer = ltrim(substr($buffer, $shortEnd));
                    $firstLine = false;
                    $emitted = true;
                    break;
                }
                if ($lineLen < $minChars) {
                    $shortEnd = $next;
                    continue;
                }
                if ($lineLen > $maxSentence) {
                    $cut = ReplySentences::clauseCutPosition($line, $buffer, $maxSentence, ReplySentences::MIN_CUT_CHARS);
                    if ($cut !== null) {
                        $piece = trim(substr($buffer, 0, $cut));
                        if ($piece !== '') {
                            $lines[] = $piece;
                            $firstLine = false;
                        }
                        $buffer = ltrim(substr($buffer, $cut));
                        $emitted = true;
                        break;
                    }
                }
                $lines[] = $line;
                $buffer = ltrim(substr($buffer, $next));
                $firstLine = false;
                $emitted = true;
                break;
            }
            if ($emitted) {
                continue;
            }
            if ($shortEnd > 0 && mb_strlen(trim($buffer), 'UTF-8') > $maxSentence
                && ($final || !ReplySentences::pendingBoundaryFits($buffer, $maxSentence))) {
                $lines[] = trim(substr($buffer, 0, $shortEnd));
                $buffer = ltrim(substr($buffer, $shortEnd));
                $firstLine = false;
                continue;
            }
            break;
        }

        if ($final && trim($buffer) !== '') {
            while (mb_strlen(trim($buffer), 'UTF-8') > $maxSentence) {
                $cut = ReplySentences::clauseCutPosition($buffer, $buffer, $maxSentence, ReplySentences::MIN_CUT_CHARS);
                if ($cut === null) {
                    break;
                }
                $piece = trim(substr($buffer, 0, $cut));
                if ($piece === '') {
                    break;
                }
                $lines[] = $piece;
                $buffer = ltrim(substr($buffer, $cut));
            }
            $rest = trim($buffer);
            if ($rest !== '') {
                $lines[] = $rest;
            }
            $buffer = '';
        }
        return $lines;
    }
}
