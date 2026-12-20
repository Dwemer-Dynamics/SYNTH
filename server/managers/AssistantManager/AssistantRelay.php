<?php

// Bind read-only Assistant callbacks to one explicitly paired dashboard turn.

declare(strict_types=1);

namespace Synth\Managers\AssistantManager;

use Closure;
use RuntimeException;

final class AssistantRelay {
    private const UUID = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D';
    private const TOOLS = [
        'synth_runtime' => 'Check PHP requirements in the SYNTH web process.',
        'synth_help' => 'Explain where to diagnose a SYNTH dialogue problem.',
    ];

    /** The transport always uses the same identity as the callback check. */
    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly Closure $request
    ) {
    }

    /** Serialize the dashboard and callbacks on a private, pre-provisioned runtime file. */
    public function handle(string $action, object $body, #[\SensitiveParameter] string $header): array {
        if ($action === 'tool' && !hash_equals($this->token, $header)) {
            throw new RuntimeException();
        }
        $file = @fopen('/run/synth-assistant/turn', 'r+b');
        if (!$file || !flock($file, LOCK_EX)) {
            throw new RuntimeException();
        }
        try {
            $raw = stream_get_contents($file, 16385);
            $state = $raw === '' ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $result = $this->advance($action, $body, $state);
            $json = json_encode($state, JSON_THROW_ON_ERROR);
            if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                throw new RuntimeException();
            }
            return $result;
        } finally {
            fclose($file);
        }
    }

    /** A tab owns one conversation. Only active polling extends callback access. */
    private function advance(string $action, object $body, array &$state): array {
        $identity = hash('sha256', $this->token);
        if (($state['expires'] ?? 0) <= time() || ($state['identity'] ?? '') !== $identity) {
            $state = [];
        }
        if ($action === 'tool') {
            return $this->tool($body, $state);
        }
        if (!is_string($body->owner ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $body->owner)
            || count((array) $body) !== ($action === 'ask' ? 3 : ($action === 'poll' ? 2 : 1))) {
            throw new RuntimeException();
        }
        $owner = hash('sha256', $body->owner);
        if ($action === 'pair') {
            if (isset($state['request'])) {
                return ['state' => 'busy'];
            }
            $caps = $this->capabilities();
            $tools = [];
            foreach (self::TOOLS as $name => $description) {
                $tools[] = ['name' => $name, 'description' => $description, 'inputSchema' => [
                    'type' => 'object', 'properties' => (object) [], 'additionalProperties' => false,
                ]];
            }
            $manifest = ($this->request)('client/tools', [
                'tools' => $tools,
                'instructions' => 'Help with Fallout 4 SYNTH. Read only. Never claim to change services, settings or game state.',
            ]);
            $revision = $manifest['revision'] ?? null;
            if (!is_int($revision) || $revision < 1 || $this->capabilities() !== [$caps[0], $revision]) {
                throw new RuntimeException();
            }
            $state = ['identity' => $identity, 'owner' => $owner, 'expires' => time() + 900,
                'caps' => [$caps[0], $revision], 'next' => bin2hex(random_bytes(16))];
            return ['state' => 'paired', 'engine' => $caps[0], 'next' => $state['next']];
        }
        if (!hash_equals($state['owner'] ?? '', $owner)) {
            throw new RuntimeException();
        }
        if ($action === 'disconnect') {
            $id = $state['request'] ?? null;
            $state = [];
            if ($id !== null) {
                try {
                    $reply = ($this->request)("requests/$id/cancel", []);
                    return ['state' => match ($reply['cancellation_requested'] ?? null) {
                        true => 'cancel_requested',
                        false => 'cancel_not_requested',
                        default => 'cancel_unknown',
                    }];
                } catch (\Throwable) {
                    return ['state' => 'cancel_unknown'];
                }
            }
            return ['state' => 'disconnected'];
        }
        if (($body->turn ?? null) !== $state['next']) {
            throw new RuntimeException();
        }
        if ($action === 'ask' && !isset($state['request'])) {
            if (!is_string($body->message ?? null) || trim($body->message) === '' || strlen($body->message) > 8000
                || $this->capabilities() !== $state['caps']) {
                throw new RuntimeException();
            }
            $conversation = $state['conversation'] ?? (($this->request)('conversations', [])['id'] ?? '');
            if (!is_string($conversation) || !preg_match(self::UUID, $conversation)) {
                throw new RuntimeException();
            }
            $result = ($this->request)("conversations/$conversation/requests", [
                'message' => $body->message, 'idempotency_key' => $state['next'],
            ]);
            if (!is_string($result['id'] ?? null) || !preg_match(self::UUID, $result['id'])) {
                throw new RuntimeException();
            }
            $state['conversation'] = $conversation;
            $state['request'] = $result['id'];
            $state['calls'] = [];
            $state['expires'] = time() + 60;
            return ['state' => 'submitted'];
        }
        if ($action !== 'poll' || !isset($state['request'])) {
            throw new RuntimeException();
        }
        $result = $this->status($state);
        $status = $result['state'] ?? '';
        if (in_array($status, ['queued', 'running'], true)) {
            $state['expires'] = time() + 60;
            return ['state' => $status];
        }
        if (!in_array($status, ['completed', 'failed', 'cancelled', 'outcome_unknown'], true)) {
            throw new RuntimeException();
        }
        if ($status === 'outcome_unknown') {
            // Retire the pairing so even a stale dashboard cannot retry this turn.
            $state = [];
            return ['state' => $status, 'answer' => 'Check Launcher history before reconnecting.'];
        }
        unset($state['request'], $state['calls']);
        $state['expires'] = time() + 900;
        $state['next'] = bin2hex(random_bytes(16));
        return ['state' => $status, 'next' => $state['next'],
            'answer' => $status !== 'cancelled' && is_string($result['answer'] ?? null) ? $result['answer'] : ''];
    }

    /** Check identity before registering anything and pin the selected engine and manifest for submission. */
    private function capabilities(): array {
        $caps = ($this->request)('capabilities');
        if (($caps['version'] ?? null) !== 1 || ($caps['client'] ?? null) !== 'synth'
            || ($caps['kind'] ?? null) !== 'web' || !in_array('chat', $caps['permissions'] ?? [], true)
            || ($caps['tools']['callback'] ?? null) !== true || ($caps['game_actions'] ?? null) !== false
            || !in_array($caps['engine'] ?? null, ['codex', 'openrouter'], true)) {
            throw new RuntimeException();
        }
        return [$caps['engine'], $caps['tools']['revision'] ?? null];
    }

    /** Read only the request recorded from Core's submission reply. */
    private function status(array $state): array {
        $result = ($this->request)('requests/' . $state['request']);
        if (($result['id'] ?? null) !== $state['request'] || ($result['conversation'] ?? null) !== $state['conversation']) {
            throw new RuntimeException();
        }
        return $result;
    }

    /** Neither tool has arguments, save context, or access to logs, settings or game actions. */
    private function tool(object $body, array &$state): array {
        if (!isset($state['request']) || count((array) $body) !== 5
            || ($body->request ?? null) !== $state['request'] || ($body->conversation ?? null) !== $state['conversation']
            || !is_string($body->call ?? null) || !preg_match('/^[!-~]{1,200}$/D', $body->call)
            || count($state['calls']) >= 40 || in_array($body->call, $state['calls'], true)
            || !is_string($body->tool ?? null) || !isset(self::TOOLS[$body->tool])
            || !is_object($body->arguments ?? null) || (array) $body->arguments !== []
            || ($this->status($state)['state'] ?? '') !== 'running') {
            throw new RuntimeException();
        }
        $state['calls'][] = $body->call;
        $text = match ($body->tool) {
            'synth_runtime' => sprintf('PHP 8.2 or newer: %s. PostgreSQL extension loaded: %s. Database connectivity untested.',
                PHP_VERSION_ID >= 80200 ? 'yes' : 'no', extension_loaded('pgsql') ? 'yes' : 'no'),
            'synth_help' => 'Open Control Panel > Diagnostics > Server Logs. Filter by request ID. Pin entries for Diagnose. '
                . 'Diagnose uses the Summaries connector separately and sends pinned entries only when you ask.',
        };
        return ['success' => true, 'text' => $text];
    }
}
