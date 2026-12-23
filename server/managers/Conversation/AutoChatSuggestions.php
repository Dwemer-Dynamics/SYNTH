<?php

declare(strict_types=1);

namespace Synth\Managers\Conversation;

use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\Entities\System\ChatPanel;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Drivers\Llm\PlayerRewriteDriver;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ContextManager\ContextManager;
use Synth\Managers\PromptManager\PromptControls;
use Synth\Managers\SaveState\SaveState;

// Suggestions are drafts. Only an ordinary player send may enter dialogue history.
final class AutoChatSuggestions {
    private const PROMPT = 'player_auto_chat_suggestions';

    // Require the same idle, acknowledged target throughout the single provider call.
    public static function handle(object $db, array $input): array {
        require_once dirname(__DIR__, 2).'/drivers/llm/Native/provider_stream.php';
        require_once __DIR__.'/Rechat/synth_autochat.php';
        require_once __DIR__.'/Rechat/synth_player_rewrite.php';
        require_once dirname(__DIR__).'/ListenerManager/Native/request.php';
        require_once dirname(__DIR__).'/SaveState/SaveState.php';
        $ids = ['session_id', 'playthrough_id', 'context_request_id'];
        $numbers = ['generation', 'context_sequence', 'opening', 'request_id'];
        $keys = [...$ids, ...$numbers, 'type', 'form_id', 'origin_plugin', 'previous'];
        $headset = ($input['runtime_variant'] ?? null) === 'vr';
        if ($headset) {
            $keys[] = 'runtime_variant';
        }
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input))
            || $input['type'] !== 'chat.suggestions.v1' || !is_array($input['previous'])
            || !is_string($input['form_id']) || !preg_match('/^0x(?!FF|00000000|00000014)[A-F0-9]{8}$/D', $input['form_id'])
            || !is_string($input['origin_plugin']) || strlen($input['origin_plugin']) > 255) {
            throw new \InvalidArgumentException();
        }
        foreach ($ids as $id) {
            if (!is_string($input[$id]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$id])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach ($numbers as $id) {
            if (!is_int($input[$id]) || $input[$id] < 1 || $input[$id] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }
        $settings = ConfigManager::shared();
        $active = static function () use ($input, $settings, $headset): void {
            if (connection_aborted() || !RuntimeContext::canReadGlobals($input, vrSuggestions: $headset)
                || $settings->get('conf', 'synth_mode') !== 'AUTOCHAT'
                || $settings->getBool('general', 'player.spectator')) {
                throw new \DomainException();
            }
        };
        $active();
        $context = ChatPanel::suggestionContext($db, $input);
        $target = $context['target'] ?? [];
        $player = trim($context['player']['display_name'] ?? '');
        $name = trim($target['display_name'] ?? '');
        if ($player === '' || $name === '' || ($target['form_id'] ?? null) !== $input['form_id']
            || ($target['origin_plugin'] ?? null) !== $input['origin_plugin'] || isset($target['runtime_actor_id'])
            || ($target['playthrough_id'] ?? null) !== $input['playthrough_id']) {
            throw new \DomainException();
        }
        $previous = $input['previous'] ? self::pair($input['previous'], $player) : [];
        $connectors = new LLMConnector();
        $id = \Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_AUTO_CHAT');
        $connector = $id > 0 ? $connectors->getById($id) : null;
        if (!is_array($connector)) {
            throw new \UnexpectedValueException();
        }
        $event = ['protocol_version' => 2, 'type' => 'context', 'runtime_variant' => $headset ? 'vr' : 'flat',
            'session_id' => $input['session_id'], 'generation' => $input['generation'],
            'context_sequence' => $input['context_sequence'], 'capabilities' => [], 'payload' => []];
        $rows = ChatPanel::suggestionHistory($db, $event, $name, SaveState::CONTEXT_STATES, ContextManager::HISTORY_ROWS);
        $profile = $settings->getMany('player', ['bio', 'speech_style']);
        $messages = \SynthPlayerRewrite::messages($player, $name, '', $profile,
            synth_autochat_pair_history($rows, $name), PromptControls::fixed(self::PROMPT), $previous);
        $connector['max_tokens'] = PromptControls::tokens(self::PROMPT);
        $driver = new LlmWrapper([new PlayerRewriteDriver($active,
            static fn(array $row): array => $connectors->dialogueProviderConfig($row)
                + ['http_timeout' => 7], deadlineSeconds: 7.0)]);
        $text = '';
        $active();
        $driver->stream($connector, $messages, static function (string $chunk) use (&$text): void {
            if (strlen($text) + strlen($chunk) > 4096) {
                throw new \LengthException();
            }
            $text .= $chunk;
        });
        $active();
        $pair = self::pair(json_decode($text, false, 3), $player);
        if (array_intersect($pair, $previous)) {
            throw new \UnexpectedValueException();
        }
        unset($input['previous']);
        return $input + ['replies' => $pair];
    }

    // Reject the entire pair if either line would change in the normal text pipeline.
    public static function pair(mixed $lines, string $player): array {
        if (!is_array($lines) || !array_is_list($lines) || count($lines) !== 2) {
            throw new \UnexpectedValueException();
        }
        foreach ($lines as $line) {
            self::validateLine($line, $player);
        }
        if (mb_strtolower($lines[0]) === mb_strtolower($lines[1])) {
            throw new \UnexpectedValueException();
        }
        return $lines;
    }

    // Apply the draft constraints again before accepting a selected line for speech.
    public static function validateLine(mixed $line, string $player): void {
        if (!is_string($line) || strlen($line) > 512 || preg_match('/^\/|[<>|*]|\p{Cf}|^[^:]{1,64}:/u', $line)
            || \SynthPlayerRewrite::accept($line, $player) !== $line
            || synth_sanitize_pipeline_input_fragment($line) !== $line) {
            throw new \UnexpectedValueException();
        }
    }
}
