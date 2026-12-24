<?php

/** Quickstart reads credential status only and saves the choices submitted by the user. */
declare(strict_types=1);

namespace Synth\Managers\Setup;

use InvalidArgumentException;
use Synth\Core\DbManager\Connectors\STTConnector;
use Synth\Core\DbManager\Connectors\ApiBadge as BadgeStore;
use Synth\Core\Entities\System\ApiBadge;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\Profile;
use Synth\Managers\ConfigManager\WebSettings;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;

final class Quickstart
{
    public const MINIME_URL = 'http://127.0.0.1:8092/';
    /** Form field prefix => the label a new key gets (the API Keys page's presets). */
    public const KEYS = ['openrouter' => 'OpenRouter', 'nanogpt' => 'Nano-GPT', 'deepgram' => 'Deepgram'];
    private const TTS_CHOICES = ['omnivoice', 'pockettts', 'chatterbox', 'xtts-fastapi', 'inworld'];
    private const TTS_RECOMMENDED = ['omnivoice', 'pockettts', 'chatterbox'];
    private const STT_CHOICES = ['parakeet', 'deepgram'];
    private const NAMES = ['omnivoice' => 'OmniVoice', 'pockettts' => 'PocketTTS', 'chatterbox' => 'Chatterbox', 'xtts-fastapi' => 'XTTS',
        'parakeet' => 'Parakeet', 'deepgram' => 'Deepgram', 'localwhisper' => 'Local Whisper', 'whisper' => 'Whisper', 'gemini' => 'Gemini',
        'azure' => 'Azure', 'inworld' => 'Inworld', 'cartesia' => 'Cartesia', 'none' => 'Disabled'];
    private const GENERAL_CONNECTORS = ['CORE_CONNECTOR_SMALL' => 'Small Tasks Model', 'CORE_CONNECTOR_DECISION' => 'Decision Model',
        'SENTIMENTS_CONNECTOR_ID' => 'Sentiment Relationships Model',
        'CORE_CONNECTOR_SUMMARY' => 'Event Summaries Model', 'CORE_CONNECTOR_MEDIUMTERM' => 'Recollections Model',
        'CORE_CONNECTOR_SCENECLASSIFIER' => 'Scene Mood Model', 'CORE_CONNECTOR_PROFILES' => 'Biography Model',
        'CORE_CONNECTOR_DIRECTOR' => 'Director Model', 'RELLLM_CONNECTOR' => 'Relationship Model',
        'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 'Lore Lookup Model'];
    /** Global feature switches paused by local-model Quickstart unless Single Model Mode is on. */
    public const LOCAL_PAUSE_SETTINGS = ['SENTIMENTS_ENABLED' => 'Sentiment Relationships'];
    // "Use OpenRouter" fills these Global slots when they are empty (A82-6). Keep all feature switches as saved.
    private const OPENROUTER_SLOTS = [
        'small' => ['setting' => 'CORE_CONNECTOR_SMALL', 'name' => 'Small Tasks Model',
            'label' => 'Quickstart OpenRouter Small'],
        'two_step' => ['setting' => 'CORE_CONNECTOR_TWO_STEP', 'name' => 'Actions Backup',
            'label' => 'Quickstart OpenRouter Two-Step'],
        'vision' => ['setting' => 'GLOBAL_ITT_CONNECTOR_ID', 'name' => 'PipVision',
            'label' => 'Quickstart OpenRouter Vision'],
    ];
    // OpenRouter model ids drift; update them here (managers/Setup/README.md lists them).
    public const OPENROUTER_TWO_STEP_MODEL = 'google/gemini-2.5-flash-lite';
    public const OPENROUTER_VISION_MODEL = 'google/gemini-2.5-flash';
    private const OPENROUTER_CHAT_URL = 'https://openrouter.ai/api/v1/chat/completions';
    public const PROMPT_SIZES = ['recommended', 'reduced', 'simple'];
    public const PROMPT_SIZE_SETTING = 'QUICKSTART_PROMPT_SIZE';
    // Global value per prompt size. Recommended is each key's default.
    private const PROMPT_PRESETS = [
        'CONTEXT_HISTORY' => ['recommended' => 50, 'reduced' => 20, 'simple' => 10],
        'COMPACT_NPC_CONTEXT_HISTORY' => ['recommended' => true, 'reduced' => true, 'simple' => true],
        'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => ['recommended' => true, 'reduced' => true, 'simple' => false],
        'WORLDKNOWLEDGE_AMOUNT' => ['recommended' => '1', 'reduced' => '1', 'simple' => '1'],
        'WORLDKNOWLEDGE_RESULT_LIMIT' => ['recommended' => 3, 'reduced' => 2, 'simple' => 1],
        // Small events NPCs do not remember, in conf_schema order. Reduced drops the noisiest kinds; Simple keeps only crimes,
        // fast travel, downed, mod events, lock picks, terminal hacks and cleared locations. Both drop perks taken and perk
        // magazines read, as CHIM's Reduced drops skill_increase. Simple also drops survival illnesses, as CHIM's Simple
        // drops disease_contracted, and speech challenge results.
        'WORLD_EVENTS_IGNORED' => ['recommended' => [], 'reduced' => ['furniture_used', 'items_harvested', 'player_perk_gained',
            'player_magazine_read'],
            'simple' => ['furniture_used', 'item_picked_up', 'container_exchange', 'items_crafted', 'settlement_built', 'items_harvested',
                'player_perk_gained', 'player_illness', 'player_magazine_read', 'player_speech_challenge']],
        'PLAYER_CONSUME_HISTORY' => ['recommended' => true, 'reduced' => false, 'simple' => false],
    ];
    // PROMPT_CONTEXT_OPTIONS toggles each size switches off. Recommended switches them all on; other toggles never change.
    private const PROMPT_SECTIONS_OFF = [
        'recommended' => [],
        'reduced' => ['enabled_sections' => ['group_descriptions', 'points_of_interest'],
            'enabled_character_subsections' => ['skills', 'rpg_skills', 'quest_topics'],
            'enabled_appearance_subsections' => ['target_equipment', 'inventory'],
            'enabled_nearby_actor_subsections' => ['equipment_descriptions', 'custom_state']],
        'simple' => ['enabled_sections' => ['knowledge', 'group_descriptions', 'points_of_interest', 'nearby_items'],
            'enabled_character_subsections' => ['skills', 'rpg_skills', 'quest_topics', 'storyline_starring'],
            'enabled_appearance_subsections' => ['target_equipment', 'inventory', 'equipment'],
            'enabled_general_subsections' => ['active_quests'],
            'enabled_nearby_actor_subsections' => ['equipment_descriptions', 'custom_state', 'appearance', 'equipment', 'basic_summary']],
    ];
    private const PROMPT_LABELS = ['CONTEXT_HISTORY' => 'Context history', 'COMPACT_NPC_CONTEXT_HISTORY' => 'Compact NPC history',
        'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => 'Memory summary in compact history', 'WORLDKNOWLEDGE_AMOUNT' => 'World Knowledge topics',
        'WORLDKNOWLEDGE_RESULT_LIMIT' => 'World Knowledge articles', 'PROMPT_CONTEXT_OPTIONS' => 'Prompt sections',
        'WORLD_EVENTS_IGNORED' => 'Small events NPCs do not remember', 'PLAYER_CONSUME_HISTORY' => 'Companions notice chems and food'];

    public function __construct(private readonly string $root)
    {
        foreach (['drivers/llm/Native/model_dynmodel.php', 'lib/settings.php', 'drivers/llm/Native/llm_randomizer.php',
            'managers/TtsStudio/Native/quickstart_service_choices.php', 'lib/core/local_llm_setup.php'] as $file) {
            require_once $root . '/' . $file;
        }
    }

    /**
     * What the page shows: whether each key is saved (never the key), the TTS and STT choices, Player2, the other
     * connectors and the local model setup (without its key).
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $stt = new \Synth\Core\DbManager\Connectors\STTConnector();
        $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $sttId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $sttRow = $sttId > 0 ? $stt->getById($sttId) : null;
        $sttDriver = $stt->normalizeDriverValue(is_array($sttRow) ? ($sttRow['driver'] ?? '') : (\Synth\Bootstrap::config('STTFUNCTION') ?? ''));
        $ttsRow = synthResolvePreferredTtsConnectorRow();
        $ttsDriver = self::ttsDriver($tts, $ttsRow['driver'] ?? (\Synth\Bootstrap::config('TTSFUNCTION') ?? ''));
        $ttsOptions = $tts->getDriverOptions();
        $sttOptions = $stt->getDriverOptions();
        $ttsValues = synth_quickstart_service_choices(array_merge(self::TTS_CHOICES, array_intersect(['none'], $ttsOptions)), $ttsDriver, $ttsOptions);
        $sttValues = synth_quickstart_service_choices(array_merge(self::STT_CHOICES, array_intersect(['none'], $sttOptions)), $sttDriver, $sttOptions);
        $general = [];
        foreach (self::GENERAL_CONNECTORS as $setting => $name) {
            $id = synthGetGeneralSettingInt($setting, 0);
            $label = $id > 0 ? trim((string) (\Synth\Core\Entities\System\LlmConnector::labelById($id) ?? '')) : '';
            if ($label !== '') {
                $general[] = ['name' => $name, 'label' => $label];
            }
        }
        $local = synthLocalLlmCurrentSetup();
        unset($local['api_key']);
        $store = new BadgeStore();
        // A sealed shared key occupies the preset but cannot supply a secret. Repair it in API Keys.
        $keys = $unavailable = [];
        foreach (self::KEYS as $slug => $label) {
            $row = $store->getByLabel(strtolower($label));
            $keys[$slug] = $row && ($slug === 'deepgram'
                ? STTConnector::deepgramKey([]) !== ''
                : trim(BadgeStore::keyForConnector([], $label)) !== '');
            $unavailable[$slug] = !empty($row) && !$keys[$slug];
        }

        return [
            'keys' => $keys,
            'unavailable_keys' => $unavailable,
            'key_store_message' => ApiBadge::storeUnavailableMessage(),
            'tts' => ['value' => in_array($ttsDriver, $ttsValues, true) ? $ttsDriver : '', 'choices' => self::choices($ttsValues, self::TTS_RECOMMENDED)],
            'stt' => ['value' => in_array($sttDriver, $sttValues, true) ? $sttDriver : '', 'choices' => self::choices($sttValues, self::STT_CHOICES)],
            'player2_force_all_llm' => (bool) \LLMRandomizer::isPlayer2ForceEnabled(),
            'single_model' => synthGetGeneralSettingBool('SINGLE_MODEL_MODE', false),
            'general_connectors' => $general,
            'openrouter_slots' => $this->openRouterPlan(),
            'local_llm' => ['setup' => $local, 'catalog' => synthLocalLlmServerCatalog()],
        ];
    }

    /**
     * Save and Continue. $body: provider keys (blank keeps), routing and speech settings, and use_openrouter (fill the
     * empty Small, two-step and vision slots with connectors on the shared OpenRouter key).
     * @return array{openrouter?: array<string, string>} with use_openrouter, each slot's outcome: filled, kept or off
     * @throws InvalidArgumentException when a key or service is not acceptable; nothing after that step is saved
     * @throws \RuntimeException when a connector could not be saved
     */
    public function save(array $body): array
    {
        $store = new BadgeStore();
        $keys = [];
        foreach (self::KEYS as $slug => $label) {
            $key = $body[$slug . '_api_key'] ?? '';
            $key = is_string($key) ? trim($key) : null;
            if ($key === null || strlen($key) > 4096 || preg_match('//u', $key) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                throw new InvalidArgumentException($label . ' API key must be one line of text without control characters.');
            }
            if ($key !== '') {
                if ($store->getByLabel(strtolower($label))) {
                    throw new InvalidArgumentException($label . ' already has a shared entry. Manage it in API Keys and reload Quickstart.');
                }
                $keys[$slug] = $key;
            }
        }
        $sttDriver = $ttsDriver = null;
        if (array_key_exists('stt', $body)) {
            $stt = new \Synth\Core\DbManager\Connectors\STTConnector();
            $sttDriver = is_string($body['stt']) ? $stt->normalizeDriverValue($body['stt']) : '';
            if ($sttDriver === '' || !in_array($sttDriver, array_map([$stt, 'normalizeDriverValue'], $stt->getDriverOptions()), true)) {
                throw new InvalidArgumentException('The selected STT service is not supported.');
            }
            // Validate the same binding we will select. An explicit reference never falls back to a shared preset.
            $target = $this->existingStt($stt, $sttDriver);
            if ($sttDriver === 'deepgram') {
                $bound = isset($target['api_key_id']) || isset($target['local_api_key_id']);
                $canAdd = !$bound && isset($keys['deepgram']);
                if (STTConnector::deepgramEndpoint($target) === null || (!$canAdd && STTConnector::deepgramKey($target) === '')) {
                    throw new InvalidArgumentException($bound || !empty($target['url'])
                        ? 'Check the saved Deepgram connector and key in STT before switching.'
                        : 'Add a Deepgram key before switching speech recognition.');
                }
            }
        }
        if (array_key_exists('single_model', $body) && !is_bool($body['single_model'])) {
            throw new InvalidArgumentException('Single Model Mode must be on or off.');
        }
        $useRouter = $body['use_openrouter'] ?? false;
        if (!is_bool($useRouter)) {
            throw new InvalidArgumentException('Use OpenRouter must be on or off.');
        }
        $routerRef = $routerPlan = null;
        if ($useRouter) {
            // The key saved in this request, or the usable shared key state() reports. Rows store its reference, never the secret.
            $saved = isset($keys['openrouter']) ? [] : $store->getByLabel('openrouter');
            $routerRef = $saved && trim(BadgeStore::keyForConnector([], self::KEYS['openrouter'])) !== ''
                ? BadgeStore::normalizeId($saved['id'] ?? null) : null;
            if (!isset($keys['openrouter']) && $routerRef === null) {
                throw new InvalidArgumentException('Add an OpenRouter key before using OpenRouter for empty slots.');
            }
            $routerPlan = $this->openRouterPlan();
        }
        if (array_key_exists('tts', $body)) {
            $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
            $ttsDriver = is_string($body['tts']) ? $tts->normalizeDriverValue($body['tts']) : '';
            if ($ttsDriver === '' || !in_array($ttsDriver, $tts->getDriverOptions(), true)) {
                throw new InvalidArgumentException('The selected TTS service is not supported.');
            }
        }

        foreach ($keys as $slug => $key) {
            $created = $store->create(['store' => 'shared', 'label' => self::KEYS[$slug], 'api_key' => $key]);
            if ($created === '') {
                $message = ApiBadge::storeUnavailableMessage();
                throw new \RuntimeException($message !== '' ? $message : 'Could not save the ' . self::KEYS[$slug] . ' API key.');
            }
            if ($slug === 'openrouter') {
                $routerRef = BadgeStore::normalizeId($created);
            }
        }
        if (isset($body['single_model']) && !synthSetGeneralSetting('SINGLE_MODEL_MODE',
            $body['single_model'] ? 'true' : 'false', synthGetSchemaDescription('SINGLE_MODEL_MODE'))) {
            throw new \RuntimeException('Could not save Single Model Mode.');
        }
        if (is_bool($body['player2_force_all_llm'] ?? null)) {
            \LLMRandomizer::setPlayer2ForceEnabled($body['player2_force_all_llm']);
        }
        if ($ttsDriver !== null && $this->applyTts($tts, $ttsDriver) <= 0) {
            throw new \RuntimeException('Could not save the selected TTS connector.');
        }
        if ($sttDriver !== null) {
            $sttId = (int) ($target['id'] ?? 0) ?: $this->createStt($stt, $sttDriver);
            if ($sttId <= 0) {
                throw new \RuntimeException('Could not save the selected STT connector.');
            }
            if (!synthSetGeneralSetting('GLOBAL_STT_CONNECTOR_ID', $sttId, synthGetSchemaDescription('GLOBAL_STT_CONNECTOR_ID'))) {
                throw new \RuntimeException('Could not select the STT connector.');
            }
        }
        if ($routerPlan === null) {
            return [];
        }
        if ($routerRef === null) {
            throw new \RuntimeException('Could not read the saved OpenRouter key.');
        }
        $outcome = [];
        foreach ($routerPlan as $item) {
            $outcome[$item['slot']] = $item['state'] === 'empty' ? 'filled' : $item['state'];
            if ($item['state'] !== 'empty') {
                continue;
            }
            $spec = self::OPENROUTER_SLOTS[$item['slot']];
            $id = $this->openRouterConnector($item['slot'], $routerRef);
            if ($id <= 0) {
                throw new \RuntimeException('Could not save the OpenRouter ' . $spec['name'] . ' connector.');
            }
            if (!synthSetGeneralSetting($spec['setting'], $id, synthGetSchemaDescription($spec['setting']))) {
                throw new \RuntimeException('Could not select the OpenRouter ' . $spec['name'] . ' connector.');
            }
        }

        return ['openrouter' => $outcome];
    }

    /**
     * Each "Use OpenRouter" slot: empty (OpenRouter would fill it), kept (a connector is already chosen; never replaced)
     * or off (vision, when no PipVision driver serves OpenRouter). Reads only.
     * @return list<array{slot: string, name: string, state: string, label: string}>
     */
    private function openRouterPlan(): array
    {
        $itt = new \Synth\Core\DbManager\Connectors\ITTConnector();
        $plan = [];
        foreach (self::OPENROUTER_SLOTS as $slot => $spec) {
            $id = synthGetGeneralSettingInt($spec['setting'], 0);
            $label = '';
            if ($id > 0) {
                $row = $slot === 'vision' ? $itt->getById($id) : (new \Synth\Core\DbManager\Connectors\LLMConnector())->getById($id);
                $label = trim((string) (is_array($row) ? ($row['label'] ?? '') : '')) ?: '#' . $id;
            }
            $state = match (true) {
                $id > 0 => 'kept',
                $slot === 'vision' && !in_array('openrouter', $itt->getDriverOptions(), true) => 'off',
                default => 'empty',
            };
            $plan[] = ['slot' => $slot, 'name' => $spec['name'], 'state' => $state, 'label' => $label];
        }

        return $plan;
    }

    /**
     * The connector a "Use OpenRouter" slot points to: the oldest with its Quickstart label, driver, model and the same
     * shared key reference, or a new one. Returns its id, or 0 when it could not be saved.
     */
    private function openRouterConnector(string $slot, string $ref): int
    {
        $label = self::OPENROUTER_SLOTS[$slot]['label'];
        if ($slot === 'vision') {
            $itt = new \Synth\Core\DbManager\Connectors\ITTConnector();
            $ids = [];
            foreach ($itt->readAll() as $row) {
                if (($row['label'] ?? '') === $label && ($row['driver'] ?? '') === 'openrouter' && ($row['api_key_id'] ?? null) === $ref
                    && ($itt->decodeMetadata($row['metadata'] ?? [])['model'] ?? '') === self::OPENROUTER_VISION_MODEL) {
                    $ids[] = (int) $row['id'];
                }
            }

            return $ids !== [] ? min($ids) : $itt->create(['driver' => 'openrouter', 'label' => $label, 'url' => self::OPENROUTER_CHAT_URL,
                'api_key_id' => $ref, 'metadata' => ['model' => self::OPENROUTER_VISION_MODEL]]);
        }
        $model = self::OPENROUTER_TWO_STEP_MODEL;
        $url = self::OPENROUTER_CHAT_URL;
        $llm = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $ids = [];
        foreach ($llm->readAll() as $row) {
            if (is_array($row) && ($row['label'] ?? '') === $label && ($row['driver'] ?? '') === 'openrouterjson'
                && ($row['model'] ?? '') === $model && ($row['url'] ?? '') === $url
                && \Synth\Managers\DecisionManager\DecisionRoute::supportsChat($row) && ($row['api_key_id'] ?? null) === $ref) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids !== [] ? min($ids) : (int) $llm->create(['driver' => 'openrouterjson', 'label' => $label, 'metadata' => '{}',
            'url' => $url, 'model' => $model, 'provider' => 'openrouter', 'service' => 'openrouter', 'max_tokens' => 750, 'api_key_id' => $ref]);
    }

    /**
     * What applying a prompt size would do. Writes nothing. `current` is the size the managed Global values match, or
     * custom; `conflicts` are keys holding a value of the user's own (not the default and not any size's value);
     * `changes` are the keys apply would write; `overrides` counts profiles and NPCs overriding a managed key, which
     * Quickstart never changes; `revision` covers every managed Global row and is required by apply.
     * @return array<string, mixed>
     */
    public function plan(mixed $size): array
    {
        return self::promptPlan(self::promptSize($size))[0];
    }

    /**
     * Applies a prompt size as Global values through WebSettings::patchMany, all in one transaction. A default value
     * removes the Global row, except for the seeded (managed) settings, which keep a row at the default. A conflicting
     * key listed in $keep is left as it is and records the size as custom. A changed revision is refused (409) before
     * any write, and every write names the row it replaces.
     * @return array{size: string, prompt_size: string, kept: list<string>, changed: list<string>}
     */
    public function applyPromptSize(mixed $size, mixed $revision, mixed $keep): array
    {
        $size = self::promptSize($size);
        $managed = [...array_keys(self::PROMPT_PRESETS), 'PROMPT_CONTEXT_OPTIONS'];
        if (!is_array($keep) || !array_is_list($keep) || array_filter($keep, 'is_string') !== $keep || array_diff($keep, $managed) !== []) {
            throw new InvalidArgumentException('Choose Keep my value or Use preset for each conflict.');
        }
        [$plan, $items, $raw] = self::promptPlan($size);
        if (!is_string($revision) || !hash_equals($plan['revision'], $revision)) {
            throw new \DomainException('Settings changed since Quickstart opened. Check the choices and apply again.', 409);
        }
        $own = array_column($plan['conflicts'], 'key');
        $values = $expected = $kept = [];
        foreach ($plan['changes'] as $key) {
            if (in_array($key, $own, true) && in_array($key, $keep, true)) {
                $kept[] = $key;
                continue;
            }
            if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                $value = self::promptOptionsFor($raw, $size);
            } else {
                // A managed (seeded) setting keeps its row at the default: a missing one reads as pending updates.
                $target = self::PROMPT_PRESETS[$key][$size];
                $value = $target === self::PROMPT_PRESETS[$key]['recommended'] && !in_array($key, \synthGetManagedGeneralSettingIds(), true)
                    ? ['clear' => true] : $target;
            }
            $values[$key] = $value;
            $expected[$key] = $items[$key]['revision'];
        }
        $record = $kept !== [] ? 'custom' : $size;
        if ($items[self::PROMPT_SIZE_SETTING]['source'] !== 'global' || $items[self::PROMPT_SIZE_SETTING]['value'] !== $record) {
            $values[self::PROMPT_SIZE_SETTING] = $record;
            $expected[self::PROMPT_SIZE_SETTING] = $items[self::PROMPT_SIZE_SETTING]['revision'];
        }
        WebSettings::patchMany($values, $expected, true);

        return ['size' => $size, 'prompt_size' => $record, 'kept' => $kept,
            'changed' => array_values(array_diff(array_keys($values), [self::PROMPT_SIZE_SETTING]))];
    }

    private static function promptSize(mixed $size): string
    {
        if (!is_string($size) || !in_array($size, self::PROMPT_SIZES, true)) {
            throw new InvalidArgumentException('Choose Recommended, Reduced or Simple.');
        }
        return $size;
    }

    /**
     * Reads every managed Global row once. Returns the plan, the rows (WebSettings::item) and the stored
     * PROMPT_CONTEXT_OPTIONS text ('' without a Global row). Each key is compared as text; PROMPT_CONTEXT_OPTIONS as the
     * managed toggles that are off.
     * @return array{0: array<string, mixed>, 1: array<string, array>, 2: string}
     */
    private static function promptPlan(string $size): array
    {
        $items = $state = [];
        foreach ([...array_keys(self::PROMPT_PRESETS), 'PROMPT_CONTEXT_OPTIONS', self::PROMPT_SIZE_SETTING] as $key) {
            $items[$key] = WebSettings::item($key);
        }
        foreach (self::PROMPT_PRESETS as $key => $values) {
            $state[$key] = \synthSettingsStringifyValue($items[$key]['source'] === 'global' ? $items[$key]['value'] : $values['recommended']);
        }
        $raw = $items['PROMPT_CONTEXT_OPTIONS']['source'] === 'global' ? (string) $items['PROMPT_CONTEXT_OPTIONS']['value'] : '';
        $state['PROMPT_CONTEXT_OPTIONS'] = self::sectionsOff(\synthNormalizePromptContextOptions($raw));

        $target = static fn (string $key, string $name): string => $key === 'PROMPT_CONTEXT_OPTIONS'
            ? self::sectionsOff(self::PROMPT_SECTIONS_OFF[$name], true) : \synthSettingsStringifyValue(self::PROMPT_PRESETS[$key][$name]);
        $show = static fn (string $key, string $value): string => $key !== 'PROMPT_CONTEXT_OPTIONS' ? $value
            : ($value === '' ? 'all on' : count(explode(',', $value)) . ' off: ' . str_replace(['enabled_sections.', 'enabled_general_subsections.',
                'enabled_character_subsections.', 'enabled_appearance_subsections.', 'enabled_nearby_actor_subsections.', '_', ','],
                ['', '', 'character ', 'appearance ', 'nearby actor ', ' ', ', '], $value));
        $conflicts = $changes = [];
        $matches = array_fill_keys(self::PROMPT_SIZES, true);
        foreach ($state as $key => $value) {
            $own = true;
            foreach (self::PROMPT_SIZES as $name) {
                $same = $value === $target($key, $name);
                $own = $own && !$same;
                $matches[$name] = $matches[$name] && $same;
            }
            if ($own) {
                $conflicts[] = ['key' => $key, 'label' => self::PROMPT_LABELS[$key], 'yours' => $show($key, $value),
                    'preset' => $show($key, $target($key, $size))];
            }
            if ($value !== $target($key, $size)) {
                $changes[] = $key;
            }
        }
        $keys = array_keys($state);
        $plan = [
            'size' => $size,
            'current' => array_search(true, $matches, true) ?: 'custom',
            'recorded' => $items[self::PROMPT_SIZE_SETTING]['source'] === 'global' ? $items[self::PROMPT_SIZE_SETTING]['value'] : null,
            'conflicts' => $conflicts,
            'changes' => $changes,
            'overrides' => ['profiles' => Profile::countSettingOverrides($keys), 'npcs' => Npc::countSettingOverrides($keys)],
            'revision' => hash('sha256', serialize(array_map(static fn (array $item): string => $item['revision'], $items))),
        ];

        return [$plan, $items, $raw];
    }

    /** The managed toggles that are off, as sorted "bucket.id" text. With $listed, the toggles $options lists are the off ones. */
    private static function sectionsOff(array $options, bool $listed = false): string
    {
        $names = [];
        foreach (self::PROMPT_SECTIONS_OFF['simple'] as $bucket => $ids) {
            foreach ($ids as $id) {
                if (in_array($id, $options[$bucket] ?? [], true) === $listed) {
                    $names[] = $bucket . '.' . $id;
                }
            }
        }
        sort($names, SORT_STRING);

        return implode(',', $names);
    }

    /**
     * The stored PROMPT_CONTEXT_OPTIONS text with only the managed toggles changed for $size. Other buckets, ids and their
     * order are kept; a bucket that is not stored starts from the effective (normalized) list.
     */
    private static function promptOptionsFor(string $raw, string $size): string
    {
        $stored = $raw !== '' ? json_decode($raw, true) : null;
        $stored = is_array($stored) ? $stored : [];
        $effective = \synthNormalizePromptContextOptions($raw);
        foreach (self::PROMPT_SECTIONS_OFF['simple'] as $bucket => $ids) {
            $list = array_key_exists($bucket, $stored) && is_array($stored[$bucket]) ? $stored[$bucket] : ($effective[$bucket] ?? []);
            $off = self::PROMPT_SECTIONS_OFF[$size][$bucket] ?? [];
            $list = array_values(array_filter($list, static fn (mixed $id): bool => !in_array($id, $off, true)));
            // A switched-on toggle goes back to its catalog position, so Recommended restores the default text.
            $order = array_flip(\synthGetDefaultPromptContextOptions()[$bucket] ?? []);
            foreach (array_diff($ids, $off) as $id) {
                if (in_array($id, $list, true)) {
                    continue;
                }
                $at = count($list);
                foreach ($list as $index => $other) {
                    if (is_string($other) && isset($order[$other]) && $order[$other] > $order[$id]) {
                        $at = $index;
                        break;
                    }
                }
                array_splice($list, $at, 0, [$id]);
            }
            $stored[$bucket] = $list;
        }

        return \synthSettingsStringifyValue($stored);
    }

    /**
     * Test both v2 responses using fixed, non-player text at the local default only.
     * @return array{compatible: bool, http_code: int, latency_ms: int, url: string}
     */
    public static function probeMiniMe(): array
    {
        $start = microtime(true);
        $client = new MiniMeClient(['USE_TEXT2VEC' => true, 'TXTAI_URL' => self::MINIME_URL]);
        $result = $client->analyze('Do you remember the market?', true, static function (): void {
            // Setup has no dialogue request to cancel.
        }, 4000);

        return [
            'http_code' => $result['http_code'],
            'compatible' => $result['trigger'] !== null && $result['embedding'] !== null,
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'url' => self::MINIME_URL,
        ];
    }

    /** @return list<array{value: string, label: string, recommended: bool}> */
    private static function choices(array $values, array $recommended): array
    {
        $choices = [];
        foreach ($values as $value) {
            $choices[] = ['value' => $value, 'label' => self::NAMES[$value] ?? $value, 'recommended' => in_array($value, $recommended, true)];
        }
        usort($choices, static fn (array $a, array $b): int => (int) $b['recommended'] <=> (int) $a['recommended']);

        return $choices;
    }

    private static function ttsDriver(\Synth\Core\DbManager\Connectors\TTSConnector $connector, mixed $driver): string
    {
        $driver = $connector->normalizeDriverValue($driver);

        return $driver === '' ? 'none' : $driver;
    }

    // Prefer the active binding, then the oldest matching connector. Validation must not create a default.
    private function existingStt(\Synth\Core\DbManager\Connectors\STTConnector $connector, string $driver): array
    {
        $activeId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $match = [];
        foreach ($connector->readAll() as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || $connector->normalizeDriverValue($row['driver'] ?? '') !== $driver) {
                continue;
            }
            if ($id === $activeId) {
                return $row;
            }
            if (!$match || $id < $match['id']) {
                $match = $row;
            }
        }

        return $match;
    }

    private function createStt(\Synth\Core\DbManager\Connectors\STTConnector $connector, string $driver): int
    {
        return (int) $connector->create(['driver' => $driver,
            'label' => $connector->uniqueLabel($driver === 'none' ? 'Disabled STT' : 'Global ' . $connector->getDisplayName($driver), 0),
            'metadata' => '[]',
            'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
            'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null]);
    }

    // Makes the driver's TTS connector the preferred one: the default profiles, profiles without one and those on the old
    // preferred connector move to it, and the player's voice follows when it used the old one or none.
    private function applyTts(\Synth\Core\DbManager\Connectors\TTSConnector $connector, string $driver): int
    {
        $previousId = (int) (synthResolvePreferredTtsConnectorRow()['id'] ?? 0);
        $row = synthResolvePreferredTtsConnectorRow($driver);
        if (!$row) {
            $createdId = $connector->create(['driver' => $driver,
                'label' => $driver === 'none' ? 'Disabled TTS' : 'Default ' . $connector->getDisplayName($driver),
                'metadata' => json_encode($connector->applyForcedMetadataDefaults($driver, []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
                'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null,
                'voice_field' => $driver === 'none' ? null : $connector->getVoiceFieldForDriver($driver)]);
            $row = $createdId > 0 ? $connector->getById($createdId) : null;
        }
        $selectedId = (int) ($row['id'] ?? 0);
        if ($selectedId <= 0) {
            return 0;
        }
        Profile::applyQuickstartTts($previousId, $selectedId);
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $current = (int) ($player->get('tts_connector_id') ?? 0);
            if ($current <= 0 || $current === $previousId || $current === $selectedId) {
                $player->set('tts_connector_id', (string) $selectedId);
            }
        } catch (\Throwable) {
            // The player row may not exist before the first game session.
        }

        return $selectedId;
    }
}
