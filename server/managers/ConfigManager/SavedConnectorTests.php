<?php

// Build a saved-only test plan. Each request owns one snapshot and at most one provider call.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\DbManager\Characters\CoreProfile;
use Synth\Core\DbManager\Connectors\{ITTConnector, LLMConnector, STTConnector, TTSConnector};
use Synth\Core\DbManager\Editor\ConnectorReadiness;
use Synth\Core\DbManager\Settings\Player;
use Synth\Core\Entities\System\LlmConnector as Models;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Drivers\Llm\ModelSlot;
use Synth\Drivers\Llm\PlayerRewriteDriver;
use Synth\Managers\DecisionManager\DecisionRoute;

final class SavedConnectorTests
{
    private const CHAT = [
        'CORE_CONNECTOR_SMALL' => 'Small tasks',
        'CORE_CONNECTOR_LARGE' => 'Large tasks',
        'CORE_CONNECTOR_CHAT_BACKUP' => 'Backup chat',
        'CORE_CONNECTOR_TWO_STEP' => 'Actions backup',
        'CORE_CONNECTOR_PLAYER' => 'Player respeech',
        'CORE_CONNECTOR_AUTO_CHAT' => 'Auto Chat',
        'CORE_CONNECTOR_DIARY' => 'Diaries',
        'CORE_CONNECTOR_SUMMARY' => 'Event summaries',
        'CORE_CONNECTOR_MEDIUMTERM' => 'Recollections',
        'CORE_CONNECTOR_SCENECLASSIFIER' => 'Scene mood',
        'CORE_CONNECTOR_PROFILES' => 'Biography',
        'CORE_CONNECTOR_DIRECTOR' => 'Director',
        'RELLLM_CONNECTOR' => 'Relationships',
        'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 'Lore lookup',
        'BGL_LIFE_CONNECTOR' => 'Background Life',
        'QUEST_DRAFTS_CONNECTOR' => 'Quest writing',
    ];

    private string $planRevision;
    private array $slots = [];
    private array $jobs = [];
    private array $rows = [];

    // Include explicit assignments even when their feature is switched off. Never turn it on.
    public function __construct(private readonly ConnectorReadiness $readiness)
    {
        $settings = array_column(ConfigManager::shared()->all('general'), 'value', 'id');
        $profile = (new CoreProfile())->getDefaultNpc();
        $this->add('Default NPC dialogue', 'llm', $profile['llm_primary_id'] ?? null);
        foreach (Models::chatModes() as $mode) {
            $this->add('Chat mode · ' . $mode['name'], 'llm', $mode['connector_id']);
        }
        foreach (self::CHAT as $key => $label) {
            $value = $settings[$key] ?? null;
            $explicitOff = ($value === '0' || $value === 0)
                && in_array($key, ['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM'], true);
            if (!$explicitOff && in_array($key, ['CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_AUTO_CHAT', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
                'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_DIRECTOR', 'RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR'], true)
                && in_array($value, [null, '', '0', 0], true)) {
                if ($key === 'RELLLM_CONNECTOR') {
                    $value = \Synth\Managers\Relationships\RelationshipSettings::connectorId($settings) ?? 0;
                } elseif ($key === 'BGL_LIFE_CONNECTOR') {
                    $value = \Synth\Managers\BglManager\BglInnerLife::connectorId($settings) ?? 0;
                } else {
                    $value = ModelSlot::role($key, $settings);
                }
                if ($value > 0) {
                    if (in_array($key, ['CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_AUTO_CHAT'], true)) {
                        $label .= $value === (int) ($settings['CORE_CONNECTOR_PLAYER'] ?? 0) ? ' (Reword)' : ' (Small)';
                    } elseif ($value === (int) ($settings['CORE_CONNECTOR_LARGE'] ?? 0)) {
                        $label .= ' (Large)';
                    } elseif (in_array($key, ['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR'], true)
                        && $value === (int) ($settings['CORE_CONNECTOR_PROFILES'] ?? 0)) {
                        $label .= ' (Biography)';
                    } else {
                        $label .= ' (Standard)';
                    }
                }
            }
            $this->add($label, 'llm', $value);
        }
        $decision = $settings['CORE_CONNECTOR_DECISION'] ?? '';
        if ($decision === '' || $decision === '0') {
            $this->add('Decisions (Small)', 'choice', $settings['CORE_CONNECTOR_SMALL'] ?? '');
        } else {
            $this->add('Decisions', 'decision', $decision);
        }
        // Each decision feature may name a decision model or a chat model of its own.
        foreach (['CORE_CONNECTOR_QUEST_PROGRESS' => 'Quest progress', 'CORE_CONNECTOR_SPEECH_TARGET' => 'Voice targeting',
            'CORE_CONNECTOR_CONVERSATIONS' => 'Who answers'] as $key => $label) {
            $own = $settings[$key] ?? '';
            $this->add($label, DecisionRoute::dedicated((int) $own) ? 'decision' : 'choice', $own);
        }
        $this->add('Speech input', 'stt', $settings['GLOBAL_STT_CONNECTOR_ID'] ?? '');
        $this->add('PipVision', 'itt', $settings['GLOBAL_ITT_CONNECTOR_ID'] ?? '');
        $player = new Player();
        $this->add('Player voice', 'tts', $player->get('tts_connector_id'), [
            trim((string) $player->get('tts_voice_override')),
            trim((string) $player->get('tts_voice_id_override')),
            trim((string) $player->get('tts_language_override')),
        ], $player);
        $this->add('Default NPC voice', 'tts', $profile['tts_connector_id'] ?? null);
        // Consent covers the reviewed batch, including assignments outside the requested group.
        $this->planRevision = hash('sha256', serialize([
            $settings['SINGLE_MODEL_MODE'] ?? '', $this->slots, array_column($this->jobs, 'revision'),
        ]));
    }

    // Group identical probes only. Speech overrides and typed questions change the request.
    private function add(string $label, string $kind, mixed $value, array $voice = [], ?Player $player = null): void
    {
        $slot = ['label' => $label, 'type' => $kind, 'status' => 'skipped'];
        if ($value === null || $value === '' || $value === '0' || $value === 0) {
            $this->slots[] = $slot + ['message' => 'No saved assignment'];
            return;
        }
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
            || (int) $value > 2147483647) {
            $this->slots[] = $slot + ['message' => 'Invalid saved assignment'];
            return;
        }
        $id = (int) $value;
        $slot['connector_id'] = $id;
        $type = in_array($kind, ['choice', 'decision'], true) ? 'llm' : $kind;
        $key = "$type:$id";
        try {
            if (!isset($this->rows[$key])) {
                $store = match ($type) {
                    'llm' => new LLMConnector(), 'tts' => new TTSConnector(),
                    'stt' => new STTConnector(), 'itt' => new ITTConnector(),
                };
                // TTS getById repairs stored settings. Consent must cover the unmodified row.
                $row = $store->readOne($id);
                $check = $this->readiness->inspect($type, $id);
                if (!is_array($row) || (int) $row['id'] !== $id
                    || $check['readiness']['status'] !== ConnectorReadiness::CONFIGURED) {
                    $this->slots[] = $slot + ['message' => $check['readiness']['message']];
                    return;
                }
                if (!SavedConnectorProbe::hasDestination($kind, $row)) {
                    $this->slots[] = $slot + ['message' => 'Check the saved endpoint or region'];
                    return;
                }
                $this->rows[$key] = [$row, $check['key']];
            }
            [$row, $binding] = $this->rows[$key];
            if (($kind === 'llm' || $kind === 'choice') && !PlayerRewriteDriver::supportsDecisionChat($row)) {
                $this->slots[] = $slot + ['message' => 'Unsupported for a bounded chat test'];
                return;
            }
            if ($kind === 'decision' && !JevDecisionsDriver::supportsSavedRow($row)) {
                $this->slots[] = $slot + ['message' => 'Choose a dedicated Decisions model'];
                return;
            }
            if ($type === 'tts') {
                if ($player && strtolower(trim($row['driver'])) === '11labs') {
                    // Match player_tts. Keep zero-valued knobs and explicit false distinct from unset.
                    $metadata = [];
                    foreach (['model_id', 'speed', 'stability', 'similarity_boost', 'style', 'v3_audio_tags',
                        'use_speaker_boost'] as $field) {
                        $raw = trim((string) $player->get('tts_elevenlabs_' . $field));
                        if ($raw !== '') {
                            $metadata[$field] = $field === 'use_speaker_boost' ? strtolower($raw) === 'true' : $raw;
                        }
                    }
                    if ($metadata) {
                        $voice[] = ['driver' => '11labs', 'metadata' => $metadata];
                    }
                }
                // A speaker ID cannot name a voice. Only use an explicitly saved NPC fallback.
                if (!$player) {
                    $fallback = (new TTSConnector())->decodeMetadata($row['metadata'] ?? null)['fallback_male'] ?? null;
                    $voice = [is_string($fallback) ? trim($fallback) : '', '', ''];
                }
                if (!SavedConnectorProbe::supportsVoice($row, $voice)) {
                    $this->slots[] = $slot + ['message' => 'Cannot test this voice in one request without risking a sample upload or a different voice.'];
                    return;
                }
            }
            $job = $kind . ':' . $id . ($voice ? ':' . hash('sha256', serialize($voice)) : '');
            $previous = $this->jobs[$job]['revision'] ?? '';
            $revision = hash('sha256', serialize([$job, $label, $previous, $row, $binding]));
            $this->jobs[$job] = compact('revision', 'kind', 'row', 'voice');
            $slot['status'] = 'ready';
            $this->slots[] = $slot + ['job_key' => $job];
        } catch (\Throwable) {
            $this->slots[] = $slot + ['message' => 'Check this connector and its saved settings'];
        }
    }

    // Never expose row data, credentials, endpoint URLs or voice metadata.
    public function plan(): array
    {
        $jobs = [];
        foreach (array_keys($this->jobs) as $key) {
            $jobs[] = ['job_key' => $key, 'revision' => $this->revision($key)];
        }
        return ['slots' => $this->slots, 'jobs' => $jobs];
    }

    private function revision(string $key): string
    {
        return hash('sha256', $this->planRevision . ':' . $key);
    }

    // A new snapshot is built for every POST. Stale or removed jobs cannot select a replacement.
    public function run(string $key, string $revision): array
    {
        $job = $this->jobs[$key] ?? null;
        $stale = ['status' => 'stale', 'message' => 'Saved settings changed. Reopen the test.'];
        if (!$job || !hash_equals($this->revision($key), $revision)) {
            return $stale;
        }
        $start = hrtime(true);
        $changed = false;
        try {
            $passed = !connection_aborted() && ModelSlot::during(ModelSlot::QUEUED,
                static fn (): bool => SavedConnectorProbe::run($job['kind'], $job['row'], $job['voice']),
                beforeDispatch: function () use (&$changed): void {
                    // Some drivers catch transport exceptions. Preserve stale status across their fallback.
                    $changed = true;
                    $fresh = new self($this->readiness);
                    if (!hash_equals($this->planRevision, $fresh->planRevision) || connection_aborted()) {
                        throw new \RuntimeException('Saved test cancelled');
                    }
                    $changed = false;
                });
        } catch (\Throwable) {
            $passed = false;
        }
        if ($changed) {
            return $stale;
        }
        return ['status' => $passed ? 'pass' : 'fail', 'elapsed_ms' => (int) ((hrtime(true) - $start) / 1000000),
            'message' => $passed ? 'Answered' : 'No valid result. Check the saved connector.'];
    }
}
